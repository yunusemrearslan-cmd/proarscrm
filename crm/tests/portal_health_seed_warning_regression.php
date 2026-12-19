<?php
/**
 * Proars CRM - Admin sağlık sayfası portal rol tohum uyarısı regresyon testi
 *
 * Admin sağlık sayfasında "Portal Rol Yetkileri" kartının bayat bir rol
 * yetkisi varken uyarı, tüm bilinen satırlar tohumla uyumluyken OK
 * gösterdiğini doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/portal_health_seed_warning_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$username = "qa_healthseeddash_{$suffix}";
$password = 'HealthSeed123!';
$portalUserId = 0;
$originalAllowed = null;
$cookieFile = tempnam(sys_get_temp_dir(), 'portal_health_seed_');
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_health_seed_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function qa_health_seed_cleanup(PDO $pdo, string $username, int $portalUserId, ?int $originalAllowed, string|false $cookieFile): void
{
    if ($originalAllowed !== null) {
        $pdo->prepare('UPDATE portal_role_capabilities SET allowed = ? WHERE role_key = ? AND module_key = ? AND capability_key = ?')
            ->execute([$originalAllowed, 'viewer', 'tickets', 'create']);
    }
    if ($portalUserId > 0) {
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$portalUserId]);
        $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$username]);
    }
    if (is_string($cookieFile) && $cookieFile !== '' && is_file($cookieFile)) {
        @unlink($cookieFile);
    }
}

if ($cookieFile === false) {
    fwrite(STDERR, "Çerez dosyası oluşturulamadı.\n");
    exit(2);
}

register_shutdown_function(static function () use ($pdo, $username, &$portalUserId, &$originalAllowed, $cookieFile): void {
    qa_health_seed_cleanup($pdo, $username, $portalUserId, $originalAllowed, $cookieFile);
});

function qa_health_seed_request(string $url, ?array $post, string $cookieFile): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return [$status, substr($raw, $headerSize)];
}

try {
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
                   VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
        ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Health Seed {$suffix}"]);
    $portalUserId = (int)$pdo->lastInsertId();

    [$loginStatus, $loginHtml] = qa_health_seed_request($baseUrl . 'index.php', null, $cookieFile);
    preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
    qa_health_seed_check('Giriş sayfasından CSRF jetonu alındı', $loginStatus === 200 && !empty($csrfMatch[1]), 'status=' . $loginStatus);

    qa_health_seed_request($baseUrl . 'index.php', [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $csrfMatch[1] ?? '',
    ], $cookieFile);

    $healthUrl = $baseUrl . 'modules/admin/health.php';
    $originalAllowed = (int)$pdo->query("SELECT allowed FROM portal_role_capabilities
                                          WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")
        ->fetchColumn();

    $pdo->prepare('UPDATE portal_role_capabilities SET allowed = 0 WHERE role_key = ? AND module_key = ? AND capability_key = ?')
        ->execute(['viewer', 'tickets', 'create']);
    [$cleanStatus, $cleanBody] = qa_health_seed_request($healthUrl, null, $cookieFile);
    qa_health_seed_check(
        'Sağlık sayfası bilinen bayat satır yokken OK gösterir',
        $cleanStatus === 200
            && str_contains($cleanBody, 'Portal Rol Yetkileri')
            && str_contains($cleanBody, 'Bilinen bayat portal rol yetkisi yok.')
            && !str_contains($cleanBody, 'bilinen bayat portal rol yetkisi var'),
        'status=' . $cleanStatus
    );

    $pdo->prepare('UPDATE portal_role_capabilities SET allowed = 1 WHERE role_key = ? AND module_key = ? AND capability_key = ?')
        ->execute(['viewer', 'tickets', 'create']);
    [$staleStatus, $staleBody] = qa_health_seed_request($healthUrl, null, $cookieFile);
    qa_health_seed_check(
        'Sağlık sayfası bayat viewer.tickets.create satırında uyarı gösterir',
        $staleStatus === 200
            && str_contains($staleBody, 'Portal Rol Yetkileri')
            && str_contains($staleBody, 'bilinen bayat portal rol yetkisi var')
            && str_contains($staleBody, 'viewer · tickets · create: tohum=0, mevcut=1'),
        'status=' . $staleStatus
    );
} catch (Throwable $e) {
    qa_health_seed_check('Test çalıştırılabildi', false, $e->getMessage());
}

echo "\n=== PORTAL SAĞLIK TOHUM UYARISI TEST ÖZETİ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
echo 'Toplam: ' . ($results['pass'] + $results['fail']) . "\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);

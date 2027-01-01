<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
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
require_once __DIR__ . '/qa_http_helper.php';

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
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo, &$portalUserId, &$originalAllowed): void {
    // Restore original value so shared state is not polluted.
    try {
        if ($originalAllowed !== null) {
            $pdo->prepare("UPDATE portal_role_capabilities SET allowed = ? WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")
                ->execute([$originalAllowed]);
        } else {
            $pdo->prepare("UPDATE portal_role_capabilities SET allowed = 0 WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")
                ->execute();
        }
    } catch (Throwable $e) {
        // Ignore cleanup errors.
    }
    qa_http_cleanup($pdo);
});

try {
    $client = new QaHttpClient($baseUrl, true);
    $cookieFiles = [$client->cookieFile];
    $createdUserIds = [$portalUserId];
    $createdUsernames = [$username];
    $createdActivityIds = [];
    $cleanedUp = false;
    $cleanupErrors = [];

    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
                   VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
        ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Health Seed {$suffix}"]);
    $portalUserId = (int)$pdo->lastInsertId();
    $createdUserIds = [$portalUserId];

    $loginPage = $client->request('GET', 'index.php');
    $csrf = $client->csrf($loginPage['body']);
    qa_http_check('Giriş sayfasından CSRF jetonu alındı', $loginPage['status'] === 200 && $csrf !== '', 'status=' . $loginPage['status']);

    $client->request('POST', 'index.php', [
        'username' => $username,
        'password' => $password,
        'csrf_token' => $csrf,
    ]);

    $healthUrl = $baseUrl . 'modules/admin/health.php';
    $originalAllowed = (int)$pdo->query("SELECT allowed FROM portal_role_capabilities
                                          WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")
        ->fetchColumn();

    $pdo->prepare('UPDATE portal_role_capabilities SET allowed = 0 WHERE role_key = ? AND module_key = ? AND capability_key = ?')
        ->execute(['viewer', 'tickets', 'create']);
    $clean = $client->request('GET', $healthUrl);
    $cleanStatus = $clean['status'];
    $cleanBody = $clean['body'];
    qa_http_check(
        'Sağlık sayfası bilinen bayat satır yokken OK gösterir',
        $cleanStatus === 200
            && str_contains($cleanBody, 'Portal Rol Yetkileri')
            && str_contains($cleanBody, 'Bilinen bayat portal rol yetkisi yok.')
            && !str_contains($cleanBody, 'bilinen bayat portal rol yetkisi var'),
        'status=' . $cleanStatus
    );

    $pdo->prepare('UPDATE portal_role_capabilities SET allowed = 1 WHERE role_key = ? AND module_key = ? AND capability_key = ?')
        ->execute(['viewer', 'tickets', 'create']);
    $stale = $client->request('GET', $healthUrl);
    $staleStatus = $stale['status'];
    $staleBody = $stale['body'];
    qa_http_check(
        'Sağlık sayfası bayat viewer.tickets.create satırında uyarı gösterir',
        $staleStatus === 200
            && str_contains($staleBody, 'Portal Rol Yetkileri')
            && str_contains($staleBody, 'bilinen bayat portal rol yetkisi var')
            && str_contains($staleBody, 'viewer · tickets · create: tohum=0, mevcut=1'),
        'status=' . $staleStatus
    );
} catch (Throwable $e) {
    qa_http_check('Test çalıştırılabildi', false, $e->getMessage());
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

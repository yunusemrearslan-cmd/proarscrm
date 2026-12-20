<?php
/**
 * Proars CRM - Portal RBAC geriye dönük uyumluluk ve eski oturum regresyon testi
 *
 * - Eski kayıtta boş rol kalan portal kullanıcısı viewer (güvenli) varsayılanıyla çalışır.
 * - Pasif veya silinmiş hesabın eski oturumu 403 yerine giriş sayfasına yönlenir
 *   ve oturum temizlenir.
 * - Yerleşik roller için yetki kaydı yoksa güvenli varsayılanlar uygulanır.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/portal_rbac_compat_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$crmBaseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$portalBaseEnv = trim((string)(getenv('PORTAL_TEST_BASE_URL') ?: ''));
if ($portalBaseEnv !== '') {
    $portalBaseUrl = rtrim($portalBaseEnv, '/') . '/';
} else {
    $derived = preg_replace('#/crm/?$#', '/portal/', $crmBaseUrl);
    if (!is_string($derived) || $derived === $crmBaseUrl) {
        fwrite(STDERR, "HATA: Portal adresi türetilemedi. PORTAL_TEST_BASE_URL girin.\n");
        exit(2);
    }
    $portalBaseUrl = $derived;
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$password = 'PortalCompat!' . bin2hex(random_bytes(5));
$customerId = 0;
$portalUserId = 0;
$cookieFile = tempnam(sys_get_temp_dir(), 'portal_compat_');
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_compat_check(string $name, bool $condition, string $detail = ''): void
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

function qa_compat_cleanup(PDO $pdo, int &$portalUserId, int &$customerId, string|false $cookieFile): void
{
    if ($portalUserId > 0) {
        $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$portalUserId]);
        $portalUserId = 0;
    }
    if ($customerId > 0) {
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
        $customerId = 0;
    }
    if (is_string($cookieFile) && $cookieFile !== '' && is_file($cookieFile)) {
        @unlink($cookieFile);
    }
}

if ($cookieFile === false) {
    fwrite(STDERR, "HATA: Çerez dosyası oluşturulamadı.\n");
    exit(2);
}

register_shutdown_function(static function () use ($pdo, &$portalUserId, &$customerId, $cookieFile): void {
    qa_compat_cleanup($pdo, $portalUserId, $customerId, $cookieFile);
});

function qa_compat_request(string $url, ?array $post, string $cookieFile, bool $follow = false): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('HTTP isteği başarısız: ' . $err);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $headerSize);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $headers, $m)) {
        $location = trim($m[1]);
    }
    return [$status, substr($raw, $headerSize), $location];
}

try {
    /* Yerleşik rol varsayılanları: kayıt yokken kullanıcı kilitlenmez. */
    $adminDefault = portalFallbackRolePermissions('admin');
    $editorDefault = portalFallbackRolePermissions('editor');
    $viewerDefault = portalFallbackRolePermissions('viewer');
    $blankDefault = portalFallbackRolePermissions('');
    qa_compat_check('Admin varsayılanı tüm modülleri ve işlemleri açar',
        $adminDefault['tickets']['manage'] && $adminDefault['profile']['update'] && $adminDefault['contracts']['view']);
    qa_compat_check('Editor varsayılanı eski erişimi korur',
        $editorDefault['quotes']['view'] && $editorDefault['tickets']['create'] && $editorDefault['profile']['update']
        && !$editorDefault['tickets']['manage']);
    qa_compat_check('Viewer varsayılanı yalnız görüntüleme verir',
        $viewerDefault['quotes']['view'] && !$viewerDefault['tickets']['create'] && !$viewerDefault['profile']['update']);
    qa_compat_check('Boş rol viewer güvenli varsayılanına düşer',
        $blankDefault === $viewerDefault);
    $unknownDefault = portalFallbackRolePermissions('bilinmeyen_rol');
    qa_compat_check('Bilinmeyen rol için yetki verilmez',
        !$unknownDefault['quotes']['view'] && !$unknownDefault['tickets']['create']
        && !$unknownDefault['profile']['update']);

    /* Boş rol alanlı eski kullanıcı ile HTTP testi */
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Compat {$suffix}", "qa_compat_customer_{$suffix}@example.test"]);
    $customerId = (int)$pdo->lastInsertId();

    $email = "qa_compat_portal_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, '', 1)")
        ->execute([$customerId, $email, password_hash($password, PASSWORD_DEFAULT), "QA Compat {$suffix}"]);
    $portalUserId = (int)$pdo->lastInsertId();

    /* Eski boş rol: portalRolePermissions viewer döner. */
    $legacyPerms = portalRolePermissions($pdo, '');
    qa_compat_check('DB boş rol için viewer yetkileri döner',
        $legacyPerms['quotes']['view'] && !$legacyPerms['tickets']['create'] && !$legacyPerms['profile']['update']);

    [$status, , $loginLoc] = qa_compat_request($portalBaseUrl . 'index.php', ['email' => $email, 'password' => $password], $cookieFile);
    qa_compat_check('Boş rol alanlı eski kullanıcı giriş yapabilir',
        $status === 302 && str_ends_with((string)(parse_url($loginLoc, PHP_URL_PATH) ?: $loginLoc), 'dashboard.php'),
        'status=' . $status . ' loc=' . $loginLoc);

    [$dashStatus, $dashBody] = qa_compat_request($portalBaseUrl . 'dashboard.php', null, $cookieFile);
    qa_compat_check('Boş rol alanlı kullanıcı paneli görür, menüde izinli bölümler çıkar',
        $dashStatus === 200 && str_contains($dashBody, 'quotes.php') && str_contains($dashBody, 'tickets.php')
        && str_contains($dashBody, 'profile.php'),
        'status=' . $dashStatus);

    [$ticketNewStatus] = qa_compat_request($portalBaseUrl . 'ticket_new.php', null, $cookieFile);
    qa_compat_check('Boş rol viewer olarak talep oluşturamaz (403)',
        $ticketNewStatus === 403, 'status=' . $ticketNewStatus);

    /* Pasif hesabın eski oturumu 403 değil giriş sayfasına yönlenmeli */
    $pdo->prepare('UPDATE portal_users SET is_active = 0 WHERE id = ?')->execute([$portalUserId]);
    [$staleStatus, , $staleLoc] = qa_compat_request($portalBaseUrl . 'dashboard.php', null, $cookieFile);
    $stalePath = (string)(parse_url($staleLoc, PHP_URL_PATH) ?: $staleLoc);
    qa_compat_check('Pasif hesabın eski oturumu giriş sayfasına yönlenir (403 değil)',
        $staleStatus === 302 && str_ends_with($stalePath, 'index.php'),
        'status=' . $staleStatus . ' loc=' . $staleLoc);

    /* Pasiflik sonrası eski oturum temizlenmeli; hesap yeniden açılsa bile eski çerez giriş yapmamalı */
    $pdo->prepare('UPDATE portal_users SET is_active = 1 WHERE id = ?')->execute([$portalUserId]);
    [$afterStatus, , $afterLoc] = qa_compat_request($portalBaseUrl . 'dashboard.php', null, $cookieFile);
    $afterPath = (string)(parse_url($afterLoc, PHP_URL_PATH) ?: $afterLoc);
    qa_compat_check('Pasiflik sonrası eski oturum temizlenir; yeniden aktifleşen hesaba eski çerezle girilemez',
        $afterStatus === 302 && str_ends_with($afterPath, 'index.php'),
        'status=' . $afterStatus . ' loc=' . $afterLoc);
} catch (Throwable $e) {
    qa_compat_check('Test çalıştırılabildi', false, $e->getMessage());
}

echo "\n=== PORTAL RBAC GERİYE DÖNÜK UYUMLULUK TESTİ ÖZETİ ===\n";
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

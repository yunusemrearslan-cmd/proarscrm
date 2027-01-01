<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - Portal RBAC geriye dönük uyumluluk ve eski oturum regresyon testi

 - Eski kayıtta boş rol kalan portal kullanıcısı viewer (güvenli) varsayılanıyla çalışır.
 - Pasif hesabın eski oturumu 403 yerine giriş sayfasına yönlenir ve oturum temizlenir.
 - Yerleşik roller için yetki kaydı yoksa güvenli varsayılanlar uygulanır.

 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/portal_rbac_compat_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';
require_once __DIR__ . '/qa_http_helper.php';

$crmBaseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/' ;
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
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

$client = new QaHttpClient($portalBaseUrl);
$cookieFiles = [$client->cookieFile];
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cleanedUp = false;
$cleanupErrors = [];

function qa_compat_cleanup(PDO $pdo, int &$portalUserId, int &$customerId): void {
    qaCleanup($pdo, function (PDO $pdo) use (&$portalUserId, &$customerId) {
        if ($portalUserId > 0) {
            $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$portalUserId]);
            $portalUserId = 0;
        }
        if ($customerId > 0) {
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
            $customerId = 0;
        }
    });
}

register_shutdown_function(static function () use ($pdo, &$portalUserId, &$customerId): void {
    qa_compat_cleanup($pdo, $portalUserId, $customerId);
});

try {
    /* portalRolePermissions ve normalize role kontrolü */
    qa_http_check('Boş rol viewer olarak normalize olur', portalNormalizeRoleKey('') === 'viewer', 'got=' . portalNormalizeRoleKey(''));
    $unknownRole = 'nonexistent_role_' . $suffix;
    $unknownPerms = portalRolePermissions($pdo, $unknownRole);
    $allFalseExceptDashboard = true;
    foreach ($unknownPerms as $moduleKey => $caps) {
        foreach ($caps as $capKey => $allowed) {
            $expected = ($moduleKey === 'dashboard' && $capKey === 'view');
            if ($allowed !== $expected) {
                $allFalseExceptDashboard = false;
                break 2;
            }
        }
    }
    qa_http_check('portalRolePermissions kayıtsız rol için güvenli varsayılan döner', $allFalseExceptDashboard, 'unexpected permission found');

    /* Ensure viewer role capabilities exist (may have been truncated by prior tests) */
    $viewerCaps = [
        ['dashboard', 'view', 1],
        ['quotes', 'view', 1],
        ['tickets', 'view', 1],
        ['profile', 'view', 1],
    ];
    $insertCap = $pdo->prepare('INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)');
    foreach ($viewerCaps as [$mk, $ck, $al]) {
        $insertCap->execute(['viewer', $mk, $ck, $al]);
    }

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

    $login = $client->request('POST', 'index.php', ['email' => $email, 'password' => $password]);
    $status = $login['status'];
    $loginLoc = $login['location'];
    qa_http_check('Boş rol alanlı eski kullanıcı giriş yapabilir', $status === 302 && str_ends_with((string)(parse_url($loginLoc, PHP_URL_PATH) ?: $loginLoc), 'dashboard.php'), 'status=' . $status . ' loc=' . $loginLoc);

    $dash = $client->request('GET', 'dashboard.php');
    $dashStatus = $dash['status'];
    $dashBody = $dash['body'];
    qa_http_check('Boş rol alanlı kullanıcı paneli görür, menüde izinli bölümler çıkar', $dashStatus === 200 && str_contains($dashBody, 'quotes.php') && str_contains($dashBody, 'tickets.php') && str_contains($dashBody, 'profile.php'), 'status=' . $dashStatus);

    $ticketNewStatus = $client->request('GET', 'ticket_new.php')['status'];
    qa_http_check('Boş rol viewer olarak talep oluşturamaz (403)', $ticketNewStatus === 403, 'status=' . $ticketNewStatus);

    /* Pasif hesabın eski oturumu girişe yönlenmeli ve oturum temizlenmeli. */
    $pdo->prepare('UPDATE portal_users SET is_active = 0 WHERE id = ?')->execute([$portalUserId]);
    $stale = $client->request('GET', 'dashboard.php');
    $staleStatus = $stale['status'];
    $staleLoc = $stale['location'];
    $stalePath = (string)(parse_url($staleLoc, PHP_URL_PATH) ?: $staleLoc);
    $pdo->prepare('UPDATE portal_users SET is_active = 1 WHERE id = ?')->execute([$portalUserId]);
    $after = $client->request('GET', 'dashboard.php');
    $afterStatus = $after['status'];
    $afterLoc = $after['location'];
    $afterPath = (string)(parse_url($afterLoc, PHP_URL_PATH) ?: $afterLoc);
    qa_http_check('Pasif hesabın eski oturumu girişe yönlenir ve oturum temizlenir', $staleStatus === 302 && str_ends_with($stalePath, 'index.php') && $afterStatus === 302 && str_ends_with($afterPath, 'index.php'), 'stale=' . $staleStatus . ' ' . $staleLoc . '; after=' . $afterStatus . ' ' . $afterLoc);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırılabildi', false, $e->getMessage());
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

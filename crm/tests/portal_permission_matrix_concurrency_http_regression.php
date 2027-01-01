<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Portal yetki matrisi eşzamanlı kaydetme (optimistic concurrency) regresyon testi
 *
 * İki ayrı yönetici oturumu ile portal yetki matrisini kaydeder; ikinci oturum
 * eski sürüm jetonuyla kaydetmeye çalıştığında reddedilir ve ilk kaydın
 * üzerine yazmaz. Geçici yönetici ve matris geri yüklenir, sonunda temizlenir.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8099/crm/ php crm/tests/portal_permission_matrix_concurrency_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/qa_bootstrap.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;

$pdo->exec('TRUNCATE TABLE portal_role_capabilities');
$projectRoot = dirname(__DIR__, 2);
$migFiles = [
    'crm/sql/migrate_116_portal_module_rbac.sql',
    'crm/sql/migrate_118_portal_order_capabilities.sql',
    'crm/sql/migrate_123_portal_role_default_corrections.sql',
    'crm/sql/migrate_131_portal_remove_unused_capabilities.sql',
];
foreach ($migFiles as $mf) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($projectRoot . '/crm/sql/run_migration.php') . ' ' . escapeshellarg($projectRoot . '/' . $mf) . ' --force';
    exec($cmd . ' 2>&1', $out, $rc);
}
$originalPermissionMatrix = portalRolePermissionMatrix($pdo);

global $createdUserIds, $cookieFiles, $originalPermissionMatrix, $cleanedUp;

register_shutdown_function(static function () use ($pdo, &$createdUserIds, &$cookieFiles, &$originalPermissionMatrix, &$cleanedUp): void {
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;
    qaCleanup($pdo, function (PDO $pdo) use (&$createdUserIds, &$cookieFiles, &$originalPermissionMatrix): void {
        if (is_array($originalPermissionMatrix) && $originalPermissionMatrix) {
            portalApplyRolePermissionMatrix($pdo, $originalPermissionMatrix);
        }
        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($userIds) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE changed_by IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN (SELECT username FROM users WHERE id IN ($in))")->execute($userIds);
            $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
        qa_http_cleanup($pdo);
    });
});

$matrixVersionFrom = static function (string $html): string {
    return preg_match('/name="matrix_version"\s+value="([^"]+)"/', $html, $m) === 1
        ? html_entity_decode($m[1], ENT_QUOTES)
        : '';
};

if (!qa_http_probe($baseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: CRM sunucusuna ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    $adminUsername = "qa_pm_admin_{$suffix}";
    $adminPassword = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), "QA PM Admin {$suffix}"]);
    $adminId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $login = static function () use ($baseUrl, $adminUsername, $adminPassword): QaHttpClient {
        $client = new QaHttpClient($baseUrl);
        $page = $client->request('GET', 'index.php');
        $res = $client->request('POST', 'index.php', [
            'csrf_token' => $client->csrf($page['body']),
            'username' => $adminUsername,
            'password' => $adminPassword,
        ]);
        if ($res['status'] !== 302 || !str_contains($res['location'], 'dashboard.php')) {
            throw new RuntimeException('Admin login failed');
        }
        return $client;
    };

    $clientA = $login();
    $cookieFiles[] = $clientA->cookieFile;
    $clientB = $login();
    $cookieFiles[] = $clientB->cookieFile;

    $pageA = $clientA->request('GET', 'modules/settings/portal_roles.php');
    qa_http_check('Yönetici A portal_roles sayfasını açar', $pageA['status'] === 200, 'status=' . $pageA['status']);
    $versionA = $matrixVersionFrom($pageA['body']);
    qa_http_check('Yönetici A sürüm jetonu alır', $versionA !== '', 'version=' . $versionA);

    $pageB = $clientB->request('GET', 'modules/settings/portal_roles.php');
    qa_http_check('Yönetici B portal_roles sayfasını açar', $pageB['status'] === 200, 'status=' . $pageB['status']);
    $versionB = $matrixVersionFrom($pageB['body']);
    qa_http_check('Yönetici B aynı sürüm jetonunu alır', $versionB === $versionA, 'A=' . $versionA . ' B=' . $versionB);

    // Build perm arrays: A turns viewer tickets view off; B tries to turn it on.
    $basePerm = [];
    foreach (portalRoleCatalog() as $roleKey => $role) {
        foreach (portalModules() as $moduleKey => $module) {
            foreach ($module['capabilities'] as $cap) {
                if ($moduleKey === 'dashboard' && $cap === 'view') {
                    continue; // always on
                }
                $basePerm[$roleKey][$moduleKey][$cap] = !empty($originalPermissionMatrix[$roleKey][$moduleKey][$cap]) ? 1 : 0;
            }
        }
    }
    // A: viewer tickets view off
    $permA = $basePerm;
    unset($permA['viewer']['tickets']['view']);
    // B: viewer tickets view on (stale attempt)
    $permB = $basePerm;
    $permB['viewer']['tickets']['view'] = 1;

    $postA = $clientA->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $clientA->csrf($pageA['body']),
        'action' => 'save',
        'matrix_version' => $versionA,
        'perm' => $permA,
    ]);
    qa_http_check('Yönetici A kaydı 302 ile döner', $postA['status'] === 302, 'status=' . $postA['status']);

    $afterA = $pdo->query("SELECT allowed FROM portal_role_capabilities WHERE role_key='viewer' AND module_key='tickets' AND capability_key='view'")->fetchColumn();
    qa_http_check('Yönetici A değişikliği uygulandı (viewer tickets view kapalı)', (int)$afterA === 0, 'allowed=' . $afterA);

    $postB = $clientB->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $clientB->csrf($pageB['body']),
        'action' => 'save',
        'matrix_version' => $versionB,
        'perm' => $permB,
    ]);
    qa_http_check('Yönetici B eski sürümle kaydetmeye çalışır (302)', $postB['status'] === 302, 'status=' . $postB['status']);

    // Confirm B's change did not overwrite A's.
    $afterB = $pdo->query("SELECT allowed FROM portal_role_capabilities WHERE role_key='viewer' AND module_key='tickets' AND capability_key='view'")->fetchColumn();
    qa_http_check('İkinci (eski) kaydetme A değişikliğini ezmedi (viewer tickets view kapalı kaldı)', (int)$afterB === 0, 'allowed=' . $afterB);

    // Confirm rejection flash message present in B's response location (follow redirect).
    $followB = $clientB->request('GET', 'modules/settings/portal_roles.php');
    $rejected = str_contains($followB['body'], 'başka bir yönetici tarafından değiştirildi');
    qa_http_check('Eski kaydetme reddedildi mesajı gösterilir', $rejected, 'flash not found');

} catch (Throwable $e) {
    fwrite(STDERR, "HATA: {$e->getMessage()}\n");
    exit(2);
}

echo "\n=== PORTAL İZİN MATRİSİ EŞZAMANLILIK ÖZETİ ===\n";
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

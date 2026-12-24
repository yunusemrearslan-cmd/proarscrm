<?php
/**
 * Proars CRM - Portal rol seçimi ve user_role geçmişi HTTP regresyon testi
 *
 * CRM yöneticisi ile müşteri portal hesabı sayfasından rol seçimini kaydeder,
 * user_role geçmişi kaydını doğrular ve Portal Rolleri sayfasından geri alır.
 * Ayrıca portal_roles.php üzerinden CSRF jetonuyla izin matrisini kaydeder
 * ve permissions geçmiş kaydını geri alır. Kendi geçici yönetici, müşteri,
 * portal kullanıcısı ve geçmiş kayıtlarını oluşturur, izin matrisini eski
 * hâline döndürür ve sonunda temizler.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_role_history_regression.php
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
$createdCustomerIds = [];
$createdPortalUserIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
// Reset portal role capabilities to seed defaults (in case a prior run left them dirty),
// then capture the clean baseline.
$pdo->exec('TRUNCATE TABLE portal_role_capabilities');
$projectRoot = dirname(__DIR__, 2);
putenv('CRM_DB_NAME=' . (getenv('CRM_DB_NAME') ?: 'proars_crm_qa'));
$migFiles = [
    'crm/sql/migrate_116_portal_module_rbac.sql',
    'crm/sql/migrate_117_portal_rbac_history.sql',
    'crm/sql/migrate_118_portal_order_capabilities.sql',
    'crm/sql/migrate_123_portal_role_default_corrections.sql',
    'crm/sql/migrate_131_portal_remove_unused_capabilities.sql',
];
foreach ($migFiles as $mf) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($projectRoot . '/crm/sql/run_migration.php') . ' ' . escapeshellarg($projectRoot . '/' . $mf) . ' --force';
    exec($cmd . ' 2>&1', $out, $rc);
}
$originalPermissionMatrix = portalRolePermissionMatrix($pdo);
$freshPermissionMatrix = static function (PDO $pdo): array {
    unset($GLOBALS['__portal_role_permission_cache']);
    return portalRolePermissionMatrix($pdo);
};
$matrixVersionFrom = static function (string $html): string {
    return preg_match('/name="matrix_version"\s+value="([^"]+)"/', $html, $m) === 1
        ? html_entity_decode($m[1], ENT_QUOTES)
        : '';
};

function qa_prh_cleanup(PDO $pdo): void
{
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    global $createdUserIds, $createdCustomerIds, $createdPortalUserIds, $cookieFiles, $originalPermissionMatrix;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        if (is_array($originalPermissionMatrix) && $originalPermissionMatrix) {
            portalApplyRolePermissionMatrix($pdo, $originalPermissionMatrix);
        }
        $portalUserIds = array_values(array_filter(array_map('intval', $createdPortalUserIds)));
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE portal_user_id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE customer_id IN ($in)")->execute($customerIds);
        }
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_users WHERE id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
        }
        if ($userIds) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE changed_by IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN (SELECT username FROM users WHERE id IN ($in))")->execute($userIds);
            $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }

    qa_http_cleanup($pdo);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable $e) {
        // FK_CHECKS cleanup error ignored
    }

}

register_shutdown_function(static function () use ($pdo): void {
    qa_prh_cleanup($pdo);
});

/* Sunucu erişimi */
if (!qa_http_probe($baseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: CRM sunucusuna ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    /* Geçici yönetici, müşteri ve portal kullanıcısı */
    $adminUsername = "qa_prh_admin_{$suffix}";
    $adminPassword = 'Qa!' . bin2hex(random_bytes(8));
    $adminFullName = "QA Portal Role Admin {$suffix}";
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), $adminFullName]);
    $adminId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $customerEmail = "qa_prh_customer_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Portal Role Customer {$suffix}", $customerEmail]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $portalEmail = "qa_prh_portal_{$suffix}@example.test";
    $portalPassword = 'PortalQa!' . bin2hex(random_bytes(5));
    $portalFullName = "QA Portal Role User {$suffix}";
    $portalHashBefore = password_hash($portalPassword, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO portal_users (customer_id, email, password_hash, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'viewer', 1)")
        ->execute([$customerId, $portalEmail, $portalHashBefore, $portalFullName]);
    $portalUserId = (int)$pdo->lastInsertId();
    $createdPortalUserIds[] = $portalUserId;

    $client = new QaHttpClient($baseUrl);
    $cookieFiles[] = $client->cookieFile;
    $loginPage = $client->request('GET', 'index.php');
    $loginRes = $client->request('POST', 'index.php', [
        'csrf_token' => $client->csrfFrom($loginPage['body']),
        'username' => $adminUsername,
        'password' => $adminPassword,
    ]);
    qa_http_check('Geçici yönetici ile CRM girişi yapılır', $loginRes['status'] === 302 && str_contains($loginRes['location'], 'dashboard.php'));

    $portalPath = 'modules/customers/portal.php?customer_id=' . $customerId;
    $page = $client->request('GET', $portalPath);
    $selectOk = preg_match('/<select\b[^>]*name="role"[^>]*>(.*?)<\/select>/is', $page['body'], $sel) === 1
        && preg_match('/value="viewer"\s+selected/i', $sel[1]) === 1
        && str_contains($sel[1], 'value="editor"')
        && str_contains($sel[1], 'value="admin"');
    qa_http_check('Müşteri portal sayfası rol seçimini mevcut rol viewer seçili olarak gösterir',
        $page['status'] === 200 && str_contains($page['body'], 'Portal Erişimi') && $selectOk,
        'status=' . $page['status']);


    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $noCsrf = $client->request('POST', $portalPath, [
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $afterNoCsrf = $client->request('GET', $portalPath);
    $roleAfterNoCsrf = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyAfterNoCsrf = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();
    qa_http_check('CSRF jetonu olmadan rol değişikliği reddedilir',
        $noCsrf['status'] === 302 && str_contains($afterNoCsrf['body'], 'Güvenlik doğrulaması başarısız')
        && $roleAfterNoCsrf === 'viewer' && $historyAfterNoCsrf === 0,
        'status=' . $noCsrf['status'] . ' role=' . $roleAfterNoCsrf . ' history=' . $historyAfterNoCsrf);

    $save = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => '',
    ]);
    $afterSave = $client->request('GET', $portalPath);
    $roleAfterSave = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $hashAfterSave = (string)$pdo->query('SELECT password_hash FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyStmt = $pdo->prepare("SELECT * FROM portal_rbac_history WHERE portal_user_id = ? AND event_type = 'user_role' ORDER BY id DESC LIMIT 1");
    $historyStmt->execute([$portalUserId]);
    $history = $historyStmt->fetch(PDO::FETCH_ASSOC);
    $historyBefore = $history ? json_decode((string)$history['before_data'], true) : null;
    $historyAfter = $history ? json_decode((string)$history['after_data'], true) : null;
    $saveOk = $save['status'] === 302
        && str_contains($save['location'], 'modules/customers/portal.php?customer_id=' . $customerId)
        && str_contains($afterSave['body'], 'Portal hesabı güncellendi.')
        && str_contains($afterSave['body'], 'Yetkili Kullanıcı')
        && $roleAfterSave === 'editor'
        && $hashAfterSave === $portalHashBefore
        && $history
        && $history['role_key'] === 'editor'
        && (int)$history['customer_id'] === $customerId
        && (int)$history['changed_by'] === $adminId
        && $history['changed_by_name'] === $adminFullName
        && str_contains((string)$history['target_label'], $portalEmail)
        && $historyBefore === ['role' => 'viewer']
        && $historyAfter === ['role' => 'editor']
        && str_contains((string)$history['summary'], 'Görüntüleme → Yetkili Kullanıcı');
    qa_http_check('Portal rolü editor olarak kaydedilir, parola korunur ve user_role geçmişi yazılır', $saveOk,
        'status=' . $save['status'] . ' role=' . $roleAfterSave . ' history=' . ($history ? 'var' : 'yok'));

    $historyId = (int)($history['id'] ?? 0);
    $historyCountAfterSave = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();

    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $invalid = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'superadmin',
        'password' => '',
    ]);
    $afterInvalid = $client->request('GET', $portalPath);
    $roleAfterInvalid = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $historyCountAfterInvalid = (int)$pdo->query('SELECT COUNT(*) FROM portal_rbac_history WHERE portal_user_id = ' . $portalUserId)->fetchColumn();
    qa_http_check('Geçersiz portal rolü reddedilir',
        $invalid['status'] === 302
        && str_contains($afterInvalid['body'], 'Geçersiz portal rolü seçildi.')
        && $roleAfterInvalid === 'editor'
        && $historyCountAfterInvalid === $historyCountAfterSave,
        'status=' . $invalid['status'] . ' role=' . $roleAfterInvalid);


    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $historyVisible = $rolesPage['status'] === 200
        && str_contains($rolesPage['body'], 'Yetki ve Rol Geçmişi')
        && str_contains($rolesPage['body'], 'Kullanıcı rolü')
        && str_contains($rolesPage['body'], $portalEmail)
        && str_contains($rolesPage['body'], 'Görüntüleme → Yetkili Kullanıcı')
        && str_contains($rolesPage['body'], 'name="history_id" value="' . $historyId . '"')
        && str_contains($rolesPage['body'], 'name="action" value="revert"');
    qa_http_check('Portal Rolleri sayfası user_role kaydını ve Geri al formunu gösterir', $historyVisible,
        'status=' . $rolesPage['status'] . ' history_id=' . $historyId);

    $csrf = $client->csrfFrom($rolesPage['body']);
    $revert = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $historyId,
    ], true);
    $roleAfterRevert = (string)$pdo->query('SELECT role FROM portal_users WHERE id = ' . $portalUserId)->fetchColumn();
    $revertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $historyId)->fetch(PDO::FETCH_ASSOC);
    qa_http_check('user_role geçmişi geri alınınca portal kullanıcısının rolü viewer olur',
        $revert['status'] === 200
        && str_contains($revert['location'], 'modules/settings/portal_roles.php')
        && str_contains($revert['body'], 'Kullanıcı rolü önceki hâline döndürüldü.')
        && $roleAfterRevert === 'viewer'
        && $revertedRow
        && !empty($revertedRow['reverted_at'])
        && $revertedRow['reverted_by_name'] === $adminFullName,
        'status=' . $revert['status'] . ' location=' . $revert['location'] . ' role=' . $roleAfterRevert);







    /* Yetki matrisi kaydetme ve permissions geçmişinden geri alma */
    $modifiedMatrix = $originalPermissionMatrix;
    $modifiedMatrix['viewer']['tickets']['create'] = empty($modifiedMatrix['viewer']['tickets']['create']);
    if ($modifiedMatrix === $originalPermissionMatrix) {
        $modifiedMatrix['editor']['tickets']['manage'] = empty($modifiedMatrix['editor']['tickets']['manage']);
    }

    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $savePermissions = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'save',
        'matrix_version' => $matrixVersionFrom($rolesPage['body']),
        'perm' => $modifiedMatrix,
    ], true);
    $savedMatrix = $freshPermissionMatrix($pdo);
    $permHistoryStmt = $pdo->prepare("SELECT * FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = ? ORDER BY id DESC LIMIT 1");
    $permHistoryStmt->execute([$adminId]);
    $permHistory = $permHistoryStmt->fetch(PDO::FETCH_ASSOC);
    $permHistoryBefore = $permHistory ? json_decode((string)$permHistory['before_data'], true) : null;
    $permHistoryAfter = $permHistory ? json_decode((string)$permHistory['after_data'], true) : null;
    $permissionSaveOk = $savePermissions['status'] === 200
        && str_contains($savePermissions['body'], 'Portal rol yetkileri kaydedildi')
        && $savedMatrix === $modifiedMatrix
        && $permHistory
        && $permHistory['target_label'] === 'Rol yetki matrisi'
        && (int)$permHistory['changed_by'] === $adminId
        && $permHistory['changed_by_name'] === $adminFullName
        && $permHistoryBefore === $originalPermissionMatrix
        && $permHistoryAfter === $modifiedMatrix;
    qa_http_check('Portal rol yetkisi CSRF jetonuyla kaydedilir ve permissions geçmişi yazılır', $permissionSaveOk,
        'status=' . $savePermissions['status'] . ' history=' . ($permHistory ? 'var' : 'yok'));

    $permissionHistoryId = (int)($permHistory['id'] ?? 0);
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $permissionHistoryVisible = $rolesPage['status'] === 200
        && str_contains($rolesPage['body'], 'Rol yetki matrisi')
        && str_contains($rolesPage['body'], 'name="history_id" value="' . $permissionHistoryId . '"')
        && str_contains($rolesPage['body'], 'name="action" value="revert"');
    qa_http_check('Portal Rolleri sayfası permissions geçmiş kaydını ve Geri al formunu gösterir', $permissionHistoryVisible,
        'status=' . $rolesPage['status'] . ' history_id=' . $permissionHistoryId);

    $csrf = $client->csrfFrom($rolesPage['body']);
    $revertPermissions = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $permissionHistoryId,
    ], true);
    $revertedMatrix = $freshPermissionMatrix($pdo);
    $permRevertedRow = $pdo->query('SELECT reverted_at, reverted_by_name FROM portal_rbac_history WHERE id = ' . $permissionHistoryId)->fetch(PDO::FETCH_ASSOC);
    qa_http_check('permissions geçmişi geri alınınca izin matrisi önceki hâline döner',
        $revertPermissions['status'] === 200
        && str_contains($revertPermissions['body'], 'Rol yetki matrisi önceki hâline döndürüldü.')
        && $revertedMatrix === $originalPermissionMatrix
        && $permRevertedRow
        && !empty($permRevertedRow['reverted_at'])
        && $permRevertedRow['reverted_by_name'] === $adminFullName,
        'status=' . $revertPermissions['status'] . ' history_id=' . $permissionHistoryId);

    /* Eski permissions kaydının geri alınması reddedilir */
    $staleMatrix = $originalPermissionMatrix;
    $staleMatrix['viewer']['tickets']['create'] = empty($staleMatrix['viewer']['tickets']['create']);
    if ($staleMatrix === $originalPermissionMatrix) {
        $staleMatrix['editor']['tickets']['manage'] = empty($staleMatrix['editor']['tickets']['manage']);
    }
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'save',
        'matrix_version' => $matrixVersionFrom($rolesPage['body']),
        'perm' => $staleMatrix,
    ], true);
    $staleHistoryId = (int)$pdo->query("SELECT id FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = " . (int)$adminId . " ORDER BY id DESC LIMIT 1")->fetchColumn();

    $newerMatrix = $staleMatrix;
    $newerMatrix['viewer']['tickets']['view'] = empty($newerMatrix['viewer']['tickets']['view']);
    if ($newerMatrix === $staleMatrix) {
        $newerMatrix['editor']['quotes']['view'] = empty($newerMatrix['editor']['quotes']['view']);
    }
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'save',
        'matrix_version' => $matrixVersionFrom($rolesPage['body']),
        'perm' => $newerMatrix,
    ], true);

    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $staleRevert = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $staleHistoryId,
    ], true);
    qa_http_check('Eski permissions kaydı geri alma reddedilir',
        $staleRevert['status'] === 200
        && str_contains($staleRevert['body'], 'Rol yetki matrisi bu kayıttan sonra değişti.'),
        'status=' . $staleRevert['status']);

    // restore original matrix
    $latestHistoryId = (int)$pdo->query("SELECT id FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = " . (int)$adminId . " ORDER BY id DESC LIMIT 1")->fetchColumn();
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $latestHistoryId,
    ], true);

    /* İki yönetici aynı matrisi açar; ilk kayıt sonrası eski form reddedilir */
    portalApplyRolePermissionMatrix($pdo, $originalPermissionMatrix);
    $pageA = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrfA = $client->csrfFrom($pageA['body']);
    $versionA = $matrixVersionFrom($pageA['body']);
    $matrixA = $originalPermissionMatrix;
    $matrixA['viewer']['tickets']['create'] = empty($matrixA['viewer']['tickets']['create']);
    $saveA = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrfA,
        'action' => 'save',
        'matrix_version' => $versionA,
        'perm' => $matrixA,
    ], true);
    $matrixAfterA = $freshPermissionMatrix($pdo);
    $historyCountAfterA = (int)$pdo->query("SELECT COUNT(*) FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = " . (int)$adminId)->fetchColumn();

    $matrixB = $originalPermissionMatrix;
    $matrixB['viewer']['tickets']['view'] = empty($matrixB['viewer']['tickets']['view']);
    $pageB = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrfB = $client->csrfFrom($pageB['body']);
    $saveB = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrfB,
        'action' => 'save',
        'matrix_version' => $versionA,
        'perm' => $matrixB,
    ], true);
    $matrixAfterB = $freshPermissionMatrix($pdo);
    $historyCountAfterB = (int)$pdo->query("SELECT COUNT(*) FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = " . (int)$adminId)->fetchColumn();
    qa_http_check('İki yönetici aynı anda kaydederse eski form yeni değişikliği ezmez',
        $saveA['status'] === 200
        && str_contains($saveA['body'], 'Portal rol yetkileri kaydedildi')
        && $matrixAfterA === $matrixA
        && $saveB['status'] === 200
        && str_contains($saveB['body'], 'başka bir yönetici tarafından değiştirildi')
        && $matrixAfterB === $matrixA
        && $historyCountAfterB === $historyCountAfterA,
        'A=' . $saveA['status'] . ' B=' . $saveB['status'] . ' history=' . $historyCountAfterA . '/' . $historyCountAfterB);
    portalApplyRolePermissionMatrix($pdo, $originalPermissionMatrix);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
    qa_prh_cleanup($pdo);
}

echo "\n=== PORTAL ROL SEÇİMİ VE GEÇMİŞ TESTİ ÖZETİ ===\n";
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

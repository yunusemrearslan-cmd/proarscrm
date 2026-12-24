<?php
/**
 * Proars CRM - Portal rol/yetki denetim izi HTTP regresyon testi
 *
 * Portal hesabı oluşturma, rol değiştirme, yetki matrisi değiştirme ve geri
 * alma işlemlerinin kim, ne, önce/sonra, zaman ve IP bilgileriyle
 * kaydedildiğini ve yönetici ekranında göründüğünü doğrular.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8095/crm/ php crm/tests/portal_rbac_audit_trail_http_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/qa_bootstrap.php';
require_once __DIR__ . '/fk_checks_helper.php';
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
$originalMatrix = portalRolePermissionMatrix($pdo);

function qa_audit_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdCustomerIds, $createdPortalUserIds, $cookieFiles, $originalMatrix;
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        qa_fk_checks_off($pdo);
        portalApplyRolePermissionMatrix($pdo, $originalMatrix);
        $portalUserIds = array_values(array_filter(array_map('intval', $createdPortalUserIds)));
        $customerIds = array_values(array_filter(array_map('intval', $createdCustomerIds)));
        $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
        if ($portalUserIds) {
            $in = implode(',', array_fill(0, count($portalUserIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE portal_user_id IN ($in)")->execute($portalUserIds);
            $pdo->prepare("DELETE FROM audit_log WHERE table_name = 'portal_users' AND record_id IN ($in)")->execute($portalUserIds);
            $pdo->prepare("DELETE FROM portal_users WHERE id IN ($in)")->execute($portalUserIds);
        }
        if ($customerIds) {
            $in = implode(',', array_fill(0, count($customerIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE customer_id IN ($in)")->execute($customerIds);
            $pdo->prepare("DELETE FROM customers WHERE id IN ($in)")->execute($customerIds);
        }
        if ($userIds) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare("DELETE FROM portal_rbac_history WHERE changed_by IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN (SELECT username FROM users WHERE id IN ($in))")->execute($userIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
        qa_fk_checks_on($pdo);
    } catch (Throwable $e) {
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }

    qa_http_cleanup($pdo);
}

register_shutdown_function(static function () use ($pdo): void {
    qa_audit_cleanup($pdo);
});

if (!qa_http_probe($baseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: CRM sunucusuna ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    $adminUsername = "qa_audit_admin_{$suffix}";
    $adminPassword = 'Qa!' . bin2hex(random_bytes(8));
    $adminFullName = "QA Portal Audit Admin {$suffix}";
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
                   VALUES (?, ?, ?, ?, 'admin', 1)")
        ->execute([$adminUsername, "{$adminUsername}@example.invalid", password_hash($adminPassword, PASSWORD_DEFAULT), $adminFullName]);
    $adminId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $customerEmail = "qa_audit_customer_{$suffix}@example.test";
    $pdo->prepare("INSERT INTO customers (customer_type, company_name, email, is_active, created_at, updated_at)
                   VALUES ('corporate', ?, ?, 1, NOW(), NOW())")
        ->execute(["QA Portal Audit Customer {$suffix}", $customerEmail]);
    $customerId = (int)$pdo->lastInsertId();
    $createdCustomerIds[] = $customerId;

    $client = new QaHttpClient($baseUrl);
    $cookieFiles[] = $client->cookieFile;
    $loginPage = $client->request('GET', 'index.php');
    $loginRes = $client->request('POST', 'index.php', [
        'csrf_token' => $client->csrfFrom($loginPage['body']),
        'username' => $adminUsername,
        'password' => $adminPassword,
    ]);
    qa_http_check('Geçici yönetici ile CRM girişi yapılır', $loginRes['status'] === 302 && str_contains($loginRes['location'], 'dashboard.php'));

    $portalEmail = "qa_audit_portal_{$suffix}@example.test";
    $portalPassword = 'PortalAudit!' . bin2hex(random_bytes(4));
    $portalFullName = "QA Portal Audit User {$suffix}";
    $portalPath = 'modules/customers/portal.php?customer_id=' . $customerId;

    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $createRes = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'editor',
        'password' => $portalPassword,
    ]);
    $portalUserId = (int)$pdo->query('SELECT id FROM portal_users WHERE customer_id = ' . $customerId)->fetchColumn();
    if ($portalUserId > 0) {
        $createdPortalUserIds[] = $portalUserId;
    }
    $createHistory = $pdo->query("SELECT * FROM portal_rbac_history WHERE portal_user_id = {$portalUserId} AND event_type = 'user_role' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $createBefore = $createHistory ? json_decode((string)$createHistory['before_data'], true) : null;
    $createAfter = $createHistory ? json_decode((string)$createHistory['after_data'], true) : null;
    $createAudit = $pdo->query("SELECT * FROM audit_log WHERE table_name = 'portal_users' AND record_id = {$portalUserId} AND action = 'permission_change' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    qa_http_check(
        'Portal hesabı oluşturma rol değişikliği kim, önce/sonra, zaman ve IP ile geçmişe yazılır',
        $createRes['status'] === 302
            && $portalUserId > 0
            && $createHistory
            && $createHistory['role_key'] === 'editor'
            && (int)$createHistory['changed_by'] === $adminId
            && $createHistory['changed_by_name'] === $adminFullName
            && (string)$createHistory['created_at'] !== ''
            && (string)($createHistory['ip_address'] ?? '') !== ''
            && $createBefore === ['role' => null]
            && $createAfter === ['role' => 'editor']
            && str_contains((string)$createHistory['summary'], 'Yetkili Kullanıcı'),
        'status=' . $createRes['status'] . ' portal_user=' . $portalUserId
    );
    $createAuditOld = $createAudit ? json_decode((string)$createAudit['old_values'], true) : null;
    $createAuditNew = $createAudit ? json_decode((string)$createAudit['new_values'], true) : null;
    qa_http_check(
        'Portal hesabı oluşturma denetim kaydı eski/yeni rol ve IP içerir',
        $createAudit
            && (int)$createAudit['user_id'] === $adminId
            && $createAuditOld === ['role' => null]
            && $createAuditNew === ['role' => 'editor']
            && (string)($createAudit['ip_address'] ?? '') !== '',
        $createAudit ? 'audit_id=' . $createAudit['id'] : 'audit kaydı yok'
    );

    // Rol güncelleme: editor -> viewer
    $page = $client->request('GET', $portalPath);
    $csrf = $client->csrfFrom($page['body']);
    $updateRes = $client->request('POST', $portalPath, [
        'csrf_token' => $csrf,
        'customer_id' => $customerId,
        'action' => 'save',
        'email' => $portalEmail,
        'full_name' => $portalFullName,
        'role' => 'viewer',
        'password' => '',
    ]);
    $roleHistory = $pdo->query("SELECT * FROM portal_rbac_history WHERE portal_user_id = {$portalUserId} AND event_type = 'user_role' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $roleBefore = $roleHistory ? json_decode((string)$roleHistory['before_data'], true) : null;
    $roleAfter = $roleHistory ? json_decode((string)$roleHistory['after_data'], true) : null;
    $updateAudit = $pdo->query("SELECT * FROM audit_log WHERE table_name = 'portal_users' AND record_id = {$portalUserId} AND action = 'permission_change' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $updateAuditOld = $updateAudit ? json_decode((string)$updateAudit['old_values'], true) : null;
    $updateAuditNew = $updateAudit ? json_decode((string)$updateAudit['new_values'], true) : null;
    $roleHistoryId = (int)($roleHistory['id'] ?? 0);
    qa_http_check(
        'Rol değişikliği eski/yeni değer, kim, zaman ve IP ile kaydedilir',
        $updateRes['status'] === 302
            && $roleHistory
            && (int)$roleHistory['changed_by'] === $adminId
            && $roleHistory['changed_by_name'] === $adminFullName
            && (string)$roleHistory['created_at'] !== ''
            && (string)($roleHistory['ip_address'] ?? '') !== ''
            && $roleBefore === ['role' => 'editor']
            && $roleAfter === ['role' => 'viewer']
            && $updateAudit
            && $updateAuditOld === ['role' => 'editor']
            && $updateAuditNew === ['role' => 'viewer']
            && (string)($updateAudit['ip_address'] ?? '') !== '',
        'status=' . $updateRes['status'] . ' history=' . ($roleHistory ? 'var' : 'yok')
    );

    // Portal Rolleri sayfası yöneticiye IP ve önceki/yeni değerleri gösterir
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $roleHistoryIp = (string)($roleHistory['ip_address'] ?? '');
    qa_http_check(
        'Portal Rolleri sayfası yöneticiye IP adresini ve önceki/yeni değerleri gösterir',
        $rolesPage['status'] === 200
            && str_contains($rolesPage['body'], 'data-label="IP"')
            && $roleHistoryIp !== ''
            && str_contains($rolesPage['body'], $roleHistoryIp)
            && str_contains($rolesPage['body'], 'Önceki / yeni değerler')
            && str_contains($rolesPage['body'], '&quot;role&quot;: &quot;editor&quot;')
            && str_contains($rolesPage['body'], '&quot;role&quot;: &quot;viewer&quot;'),
        'status=' . $rolesPage['status'] . ' ip=' . $roleHistoryIp
    );

    // Yetki matrisi değişikliği
    $originalMatrix = portalRolePermissionMatrix($pdo);
    $modifiedMatrix = $originalMatrix;
    $modifiedMatrix['viewer']['tickets']['create'] = empty($modifiedMatrix['viewer']['tickets']['create']);
    if ($modifiedMatrix === $originalMatrix) {
        $modifiedMatrix['editor']['tickets']['manage'] = empty($modifiedMatrix['editor']['tickets']['manage']);
    }
    $form = [];
    foreach ($modifiedMatrix as $roleKey => $modules) {
        foreach ($modules as $moduleKey => $caps) {
            foreach ($caps as $capabilityKey => $allowed) {
                if (!empty($allowed)) {
                    $form['perm[' . $roleKey . '][' . $moduleKey . '][' . $capabilityKey . ']'] = '1';
                }
            }
        }
    }
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $matrixVersion = preg_match('/name="matrix_version"\s+value="([^"]+)"/', $rolesPage['body'], $mv) === 1
        ? html_entity_decode($mv[1], ENT_QUOTES)
        : '';
    $savePermissions = $client->request('POST', 'modules/settings/portal_roles.php', array_merge([
        'csrf_token' => $csrf,
        'action' => 'save',
        'matrix_version' => $matrixVersion,
    ], $form), true);
    unset($GLOBALS['__portal_role_permission_cache']);
    $permHistory = $pdo->query("SELECT * FROM portal_rbac_history WHERE event_type = 'permissions' AND changed_by = " . $adminId . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $permBefore = $permHistory ? json_decode((string)$permHistory['before_data'], true) : null;
    $permAfter = $permHistory ? json_decode((string)$permHistory['after_data'], true) : null;
    $permHistoryId = (int)($permHistory['id'] ?? 0);
    $permAudit = $pdo->query("SELECT * FROM audit_log WHERE module_key = 'portal.permissions' AND table_name = 'portal_role_capabilities' AND action = 'permission_change' AND user_id = " . $adminId . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $permAuditOld = $permAudit ? json_decode((string)$permAudit['old_values'], true) : null;
    $permAuditNew = $permAudit ? json_decode((string)$permAudit['new_values'], true) : null;
    qa_http_check(
        'Yetki matrisi değişikliği kim, önce/sonra, zaman ve IP ile kaydedilir',
        $savePermissions['status'] === 200
            && str_contains($savePermissions['body'], 'Portal rol yetkileri kaydedildi')
            && $permHistory
            && $permHistory['target_label'] === 'Rol yetki matrisi'
            && (int)$permHistory['changed_by'] === $adminId
            && $permHistory['changed_by_name'] === $adminFullName
            && (string)$permHistory['created_at'] !== ''
            && (string)($permHistory['ip_address'] ?? '') !== ''
            && $permBefore === $originalMatrix
            && $permAfter === $modifiedMatrix,
        'status=' . $savePermissions['status'] . ' history=' . ($permHistory ? 'var' : 'yok')
    );
    qa_http_check(
        'Yetki matrisi denetim kaydı eski/yeni matrisi, değişiklik listesini ve IP içerir',
        $permAudit
            && $permAuditOld === ['önce' => $originalMatrix]
            && is_array($permAuditNew)
            && ($permAuditNew['sonra'] ?? null) === $modifiedMatrix
            && !empty($permAuditNew['değişiklikler'])
            && (string)($permAudit['ip_address'] ?? '') !== '',
        $permAudit ? 'audit_id=' . $permAudit['id'] : 'audit kaydı yok'
    );

    // Geri alma da IP ve eski/yeni değerlerle kaydedilir
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $revertRes = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $permHistoryId,
    ], true);
    $permReverted = $pdo->query("SELECT reverted_at, reverted_by_name, reverted_by_ip FROM portal_rbac_history WHERE id = {$permHistoryId}")->fetch(PDO::FETCH_ASSOC);
    $revertAudit = $pdo->query("SELECT * FROM audit_log WHERE module_key = 'portal.permissions' AND table_name = 'portal_rbac_history' AND record_id = {$permHistoryId} AND action = 'permission_change' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $revertAuditNew = $revertAudit ? json_decode((string)$revertAudit['new_values'], true) : null;
    $revertAuditOld = $revertAudit ? json_decode((string)$revertAudit['old_values'], true) : null;
    qa_http_check(
        'Yetki matrisi geri alma yapan, zaman, IP ve eski/yeni değerlerle kaydedilir',
        $revertRes['status'] === 200
            && str_contains($revertRes['body'], 'Rol yetki matrisi önceki hâline döndürüldü.')
            && $permReverted
            && !empty($permReverted['reverted_at'])
            && $permReverted['reverted_by_name'] === $adminFullName
            && (string)($permReverted['reverted_by_ip'] ?? '') !== ''
            && $revertAudit
            && is_array($revertAuditNew)
            && ($revertAuditNew['işlem'] ?? '') === 'history_revert'
            && ($revertAuditNew['önce'] ?? null) === $modifiedMatrix
            && ($revertAuditNew['sonra'] ?? null) === $originalMatrix
            && is_array($revertAuditOld)
            && ($revertAuditOld['önce'] ?? null) === $modifiedMatrix
            && (string)($revertAudit['ip_address'] ?? '') !== '',
        'status=' . $revertRes['status'] . ' reverted=' . ($permReverted ? 'var' : 'yok')
    );
    qa_http_check(
        'Geri alınan yetki kaydı yönetici ekranında geri alan IP adresiyle görünür',
        str_contains($revertRes['body'], 'IP: ' . (string)$permReverted['reverted_by_ip'])
            && str_contains($revertRes['body'], 'Geri alındı')
    );

    // Rol geri alma da aynı alanları doldurur
    $rolesPage = $client->request('GET', 'modules/settings/portal_roles.php');
    $csrf = $client->csrfFrom($rolesPage['body']);
    $roleRevertRes = $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'revert',
        'history_id' => $roleHistoryId,
    ], true);
    $roleReverted = $pdo->query("SELECT reverted_at, reverted_by_name, reverted_by_ip FROM portal_rbac_history WHERE id = {$roleHistoryId}")->fetch(PDO::FETCH_ASSOC);
    $roleAfterRevert = (string)$pdo->query("SELECT role FROM portal_users WHERE id = {$portalUserId}")->fetchColumn();
    qa_http_check(
        'Kullanıcı rolü geri alma yapan, zaman ve IP ile kaydedilir',
        $roleRevertRes['status'] === 200
            && $roleAfterRevert === 'editor'
            && $roleReverted
            && !empty($roleReverted['reverted_at'])
            && $roleReverted['reverted_by_name'] === $adminFullName
            && (string)($roleReverted['reverted_by_ip'] ?? '') !== '',
        'status=' . $roleRevertRes['status'] . ' role=' . $roleAfterRevert
    );
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
}

echo "\n=== PORTAL ROL/YETKİ DENETİM İZİ TESTİ ÖZETİ ===\n";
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

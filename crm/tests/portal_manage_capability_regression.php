<?php
/**
 * Proars CRM - Portal "manage" yetkisinin kapsamlı yetki regresyon testi
 *
 * Yalnızca tickets modülünde "manage" yetkisi açık olan geçici bir rol
 * oluşturur ve manage yetkisinin ticket görüntüleme, oluşturma,
 * değiştirme ve onaylama yetkilerini verdiğini; diğer modüllerin ise
 * kapalı kaldığını doğrular.
 *
 * Kullanım:
 *   php crm/tests/portal_manage_capability_regression.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$tempRoleKey = 'qa_manage_' . $suffix;
$createdPortalUserId = 0;
$createdCustomerId = 0;
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function qa_manage_check(string $name, bool $condition, string $detail = ''): void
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

function qa_manage_cleanup(PDO $pdo, string $tempRoleKey, int $createdPortalUserId, int $createdCustomerId): void {
    qaCleanup($pdo, function (PDO $pdo) use ($tempRoleKey, $createdPortalUserId, $createdCustomerId) {
        if ($createdPortalUserId > 0) {
            $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$createdPortalUserId]);
        }
        if ($createdCustomerId > 0) {
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$createdCustomerId]);
        }
        $pdo->prepare('DELETE FROM portal_role_capabilities WHERE role_key = ?')->execute([$tempRoleKey]);
        $pdo->prepare('DELETE FROM portal_roles WHERE role_key = ?')->execute([$tempRoleKey]);
        unset($GLOBALS['__portal_role_permission_cache']);
    });
}

register_shutdown_function(static function () use ($pdo, $tempRoleKey, &$createdPortalUserId, &$createdCustomerId): void {
    qa_manage_cleanup($pdo, $tempRoleKey, $createdPortalUserId, $createdCustomerId);
});

try {
    $pdo->prepare('INSERT INTO portal_roles (role_key, label, description, sort_order, is_system) VALUES (?,?,?,?,0)')
        ->execute([$tempRoleKey, 'QA Manage', 'Geçici test rolü', 99]);

    $modules = portalModules();
    $insertCap = $pdo->prepare('INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed) VALUES (?,?,?,?)');
    foreach ($modules as $moduleKey => $module) {
        foreach ($module['capabilities'] as $capability) {
            $allowed = ($moduleKey === 'tickets' && $capability === 'manage') ? 1 : 0;
            $insertCap->execute([$tempRoleKey, $moduleKey, $capability, $allowed]);
        }
    }

    $customerStmt = $pdo->prepare('INSERT INTO customers (company_name, first_name, last_name, email) VALUES (?,?,?,?)');
    $customerStmt->execute(['QA Manage Co', 'QA', 'Manage', 'qa_manage_' . $suffix . '@test.local']);
    $createdCustomerId = (int)$pdo->lastInsertId();

    $portalStmt = $pdo->prepare('INSERT INTO portal_users (customer_id, email, full_name, role, is_active, password_hash) VALUES (?,?,?,?,1,?)');
    $portalStmt->execute([$createdCustomerId, 'qa_manage_' . $suffix . '@test.local', 'QA Manage', $tempRoleKey, password_hash('TestPass123!', PASSWORD_BCRYPT)]);
    $createdPortalUserId = (int)$pdo->lastInsertId();

    $_SESSION['portal_user_id'] = $createdPortalUserId;
    unset($GLOBALS['__portal_role_permission_cache']);

    qa_manage_check('manage ticket view verir', portalCan('tickets', 'view'));
    qa_manage_check('manage ticket create verir', portalCan('tickets', 'create'));
    qa_manage_check('manage ticket update verir', portalCan('tickets', 'update'));
    qa_manage_check('manage kendi yetkisini verir', portalCan('tickets', 'manage'));
    qa_manage_check('quotes view kapalı kalır', !portalCan('quotes', 'view'));
    qa_manage_check('orders view kapalı kalır', !portalCan('orders', 'view'));
    qa_manage_check('contracts view kapalı kalır', !portalCan('contracts', 'view'));
    qa_manage_check('profile view kapalı kalır', !portalCan('profile', 'view'));
} catch (Throwable $e) {
    qa_manage_check('test çalıştırma', false, $e->getMessage());
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} kaldı.\n";
exit($results['fail'] > 0 ? 1 : 0);

// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
?>
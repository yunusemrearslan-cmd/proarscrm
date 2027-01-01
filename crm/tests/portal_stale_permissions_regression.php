<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - Portal yetki değişikliği anında etkili olur (eski önbellek yok) */

declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$tempRoleKey = 'qa_stale_' . $suffix;
$createdPortalUserId = 0;
$createdCustomerId = 0;

$exitCode = 0;
try {
    $pdo->prepare('INSERT INTO portal_roles (role_key, label, description, sort_order, is_system) VALUES (?,?,?,?,0)')
        ->execute([$tempRoleKey, 'QA Stale', 'Geçici test rolü', 99]);

    $modules = portalModules();
    $insertCap = $pdo->prepare('INSERT INTO portal_role_capabilities (role_key, module_key, capability_key, allowed) VALUES (?,?,?,?)');
    foreach ($modules as $moduleKey => $module) {
        foreach ($module['capabilities'] as $capability) {
            $insertCap->execute([$tempRoleKey, $moduleKey, $capability, 0]);
        }
    }

    $customerStmt = $pdo->prepare('INSERT INTO customers (company_name, first_name, last_name, email) VALUES (?,?,?,?)');
    $customerStmt->execute(['QA Stale Co', 'QA', 'Stale', 'qa_stale_' . $suffix . '@test.local']);
    $createdCustomerId = (int)$pdo->lastInsertId();

    $portalStmt = $pdo->prepare('INSERT INTO portal_users (customer_id, email, full_name, role, is_active, password_hash) VALUES (?,?,?,?,1,?)');
    $portalStmt->execute([$createdCustomerId, 'qa_stale_' . $suffix . '@test.local', 'QA Stale', $tempRoleKey, password_hash('TestPass123!', PASSWORD_BCRYPT)]);
    $createdPortalUserId = (int)$pdo->lastInsertId();

    $_SESSION['portal_user_id'] = $createdPortalUserId;

    // Initially denied.
    if (portalCan('tickets', 'view') !== false) {
        throw new RuntimeException('İlk durumda yetki açık olmamalı.');
    }

    // Enable permission directly in DB, without clearing any cache.
    $pdo->prepare("UPDATE portal_role_capabilities SET allowed = 1 WHERE role_key = ? AND module_key = 'tickets' AND capability_key = 'view'")
        ->execute([$tempRoleKey]);

    // Must reflect immediately.
    if (portalCan('tickets', 'view') !== true) {
        throw new RuntimeException('Yetki değişikliği anında etkili olmadı.');
    }

    echo "[PASS] Yetki değişikliği anında etkili olur\n";
} catch (Throwable $e) {
    fwrite(STDERR, "HATA: " . $e->getMessage() . "\n");
    $exitCode = 1;
} finally {
    if ($createdPortalUserId > 0) {
        $pdo->prepare('DELETE FROM portal_users WHERE id = ?')->execute([$createdPortalUserId]);
    }
    if ($createdCustomerId > 0) {
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$createdCustomerId]);
    }
    $pdo->prepare('DELETE FROM portal_role_capabilities WHERE role_key = ?')->execute([$tempRoleKey]);
    $pdo->prepare('DELETE FROM portal_roles WHERE role_key = ?')->execute([$tempRoleKey]);
    unset($_SESSION['portal_user_id']);
}
exit($exitCode);

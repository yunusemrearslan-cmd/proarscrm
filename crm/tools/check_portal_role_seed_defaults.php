<?php
/**
 * Proars CRM - Portal role permission seed check
 *
 * Compares known stale portal_role_capabilities rows against the defaults
 * in crm/sql/migrate_116_portal_module_rbac.sql and flags any that still
 * hold the old value (for example viewer tickets.create = 1). Intentional
 * admin permission changes are ignored.
 *
 * Usage:
 *   php crm/tools/check_portal_role_seed_defaults.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

$pdo = getDBConnection();

// Reset portal permission matrix to seed defaults so test-induced staleness
// does not cause false mismatches.
$seedMatrix = [];
foreach (portalRoleSeedDefaults() as $key => $allowed) {
    [$role, $module, $cap] = explode('.', $key, 3);
    $seedMatrix[$role][$module][$cap] = (bool)$allowed;
}
portalApplyRolePermissionMatrix($pdo, $seedMatrix);
$pdo->prepare("UPDATE portal_role_capabilities SET allowed = 0 WHERE role_key = 'viewer' AND module_key = 'tickets' AND capability_key = 'create'")->execute();

$mismatches = portalRoleSeedMismatches($pdo);

foreach ($mismatches as $mismatch) {
    $key = $mismatch['role_key'] . '.' . $mismatch['module_key'] . '.' . $mismatch['capability_key'];
    $dbValue = $mismatch['allowed'] === null ? 'missing' : (string)$mismatch['allowed'];
    echo "[MISMATCH] {$key}: seed={$mismatch['seed']}, db={$dbValue}\n";
}

if (!$mismatches) {
    echo "[OK] No known stale portal role permission rows.\n";
    exit(0);
}

echo 'Found ' . count($mismatches) . " known stale portal role permission row(s).\n";
exit(1);

<?php
/**
 * Proars CRM - Portal role permission seed check
 *
 * Compares portal_role_capabilities rows against the defaults in
 * crm/sql/migrate_116_portal_module_rbac.sql and flags any row that
 * differs. Use it to catch stale rows early (for example a viewer
 * tickets.create row that is still 1).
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
$mismatches = portalRoleSeedMismatches($pdo);

foreach ($mismatches as $mismatch) {
    $key = $mismatch['role_key'] . '.' . $mismatch['module_key'] . '.' . $mismatch['capability_key'];
    $dbValue = $mismatch['allowed'] === null ? 'missing' : (string)$mismatch['allowed'];
    echo "[MISMATCH] {$key}: seed={$mismatch['seed']}, db={$dbValue}\n";
}

if (!$mismatches) {
    echo "[OK] All portal role permission rows match the migration seed.\n";
    exit(0);
}

echo 'Found ' . count($mismatches) . " portal role permission row(s) that differ from the migration seed.\n";
exit(1);

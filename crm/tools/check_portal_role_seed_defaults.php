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

$sql = file_get_contents(__DIR__ . '/../sql/migrate_116_portal_module_rbac.sql');
if ($sql === false) {
    fwrite(STDERR, "migrate_116_portal_module_rbac.sql could not be read.\n");
    exit(2);
}

$seed = [];
if (preg_match('/INSERT IGNORE INTO `portal_role_capabilities`.*?VALUES(.*?);/s', $sql, $block)) {
    preg_match_all("/\\('([a-z_]+)',\\s*'([a-z_]+)',\\s*'([a-z_]+)',\\s*([01])\\)/", $block[1], $rows, PREG_SET_ORDER);
    foreach ($rows as $row) {
        $seed["{$row[1]}.{$row[2]}.{$row[3]}"] = (int)$row[4];
    }
}
if (!$seed) {
    fwrite(STDERR, "No seed defaults found in migrate_116_portal_module_rbac.sql.\n");
    exit(2);
}

$pdo = getDBConnection();
$actual = [];
foreach ($pdo->query('SELECT role_key, module_key, capability_key, allowed FROM portal_role_capabilities') as $row) {
    $actual["{$row['role_key']}.{$row['module_key']}.{$row['capability_key']}"] = (int)$row['allowed'];
}

$mismatches = 0;
foreach ($seed as $key => $expected) {
    if (!array_key_exists($key, $actual)) {
        echo "[MISMATCH] {$key}: seed={$expected}, db=missing\n";
        $mismatches++;
    } elseif ($actual[$key] !== $expected) {
        echo "[MISMATCH] {$key}: seed={$expected}, db={$actual[$key]}\n";
        $mismatches++;
    }
}

if ($mismatches === 0) {
    echo "[OK] All " . count($seed) . " portal role permission rows match the migration seed.\n";
    exit(0);
}

echo "Found {$mismatches} portal role permission row(s) that differ from the migration seed.\n";
exit(1);

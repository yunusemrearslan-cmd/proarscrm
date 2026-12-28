<?php
/**
 * Proars CRM - Restored database seed (CLI).
 *
 * Ensures a restored database always has app_modules, quote_statuses, core
 * settings and an active admin user. Safe to run more than once: missing rows
 * are inserted, existing values are kept.
 *
 * Usage:
 *   php crm/tools/seed_restored_database.php
 *   CRM_DB_NAME=proars_crm_restore_test php crm/tools/seed_restored_database.php
 *
 * When no active admin exists, the seed creates/reactivates the "admin"
 * account. Its password comes from CRM_SEED_ADMIN_PASSWORD. If that variable
 * is empty, a random password is generated and printed once.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/restore_seed.php';

$pdo = getDBConnection();
$adminPassword = (string)getenv('CRM_SEED_ADMIN_PASSWORD');

try {
    $result = restoreSeedDatabase($pdo, $adminPassword !== '' ? $adminPassword : null);
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$inserted = $result['inserted'];
$totals = $result['totals'];
echo "Restore seed complete (DB: " . DB_NAME . ").\n";
echo "Inserted: app_modules={$inserted['app_modules']}, quote_statuses={$inserted['quote_statuses']}, settings={$inserted['settings']}, admin={$result['admin_action']}\n";
echo "Totals: app_modules={$totals['app_modules']}, quote_statuses={$totals['quote_statuses']}, settings={$totals['settings']}, active_admins={$totals['active_admins']}\n";
if ($result['generated_password'] !== null) {
    echo "Generated admin password (admin / admin@proarscrm.com): {$result['generated_password']}\n";
    echo "Change it after first login.\n";
}
exit(0);

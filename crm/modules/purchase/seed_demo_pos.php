<?php
/**
 * Seed demo POs for dashboard testing
 * Run: php crm/modules/purchase/seed_demo_pos.php
 * To remove: delete the 3 POs by po_no above, or truncate purchase_order_items first
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

$pdo = getDBConnection();

// Run the seed SQL
$sql = file_get_contents(__DIR__ . '/../../sql/migrate_070_purchase_demo_seed.sql');
$stmt = $pdo->multiQuery($sql);
if (!$stmt) {
    die("Error running seed: " . $pdo->errorInfo[2]);
}

// Process results
do {
    // For INSERT IGNORE statements, there are no result sets
} while ($stmt->more_results() && $stmt->next_result());

echo "Demo PO seed data inserted successfully.\n";
echo "POs added:\n";
echo "  - PO-2026-001: received (Arena Bilgisayar, TRY, 178800.00)\n";
echo "  - PO-2026-002: pending_approval (Index Grup, USD, 12960.00)\n";
echo "  - PO-2026-003: cancelled (Ertek Teknoloji, TRY, 2508.00)\n";
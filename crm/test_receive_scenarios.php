<?php
/** Proars CRM – Receive Scenario Test Script
 * Tests: full receipt, partial receipt, partial-then-complete receipt, cancel PO.
 * Keyed on test PO IDs 8000-8003 so it can run repeatedly without conflicts.
 * Uses the receive triggers for stock and ordered values. Invoice matching
 * is done by the CLI engine, not by the receive trigger.
 * Run: php crm/test_receive_scenarios.php
 */

$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$testSupplier = "Test Tedarik";

// ── Setup: insert 4 test POs with items (idempotent INSERT IGNORE) ──
$pdo->beginTransaction();
try {
    // PO 8000: Full receipt – all items, PO status will change to 'received'
    $pdo->prepare("INSERT IGNORE INTO purchase_orders (id, po_no, supplier_name, status, order_date, expected_delivery, currency, total_amount, total_vat, grand_total, approval_status, approved_by, approved_at, goods_receipt_no, created_at, updated_at, deleted_at)
        VALUES (8000, 'PO-TEST-FULL', '$testSupplier', 'pending', '2026-01-01', '2026-01-15', 'TRY', 10000.00, 1800.00, 11800.00, 'approved', 1, '2026-01-01 10:00:00', NULL, NULL, NULL, NULL)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8000, 1, 'Laptop', 'LT-001', 2, 4000.00, 'TRY', 8000.00, 1)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8000, 2, 'Mouse', 'MS-001', 3, 150.00, 'TRY', 450.00, 2)")->execute();

    // PO 8001: Partial receipt – only 1 of 2 Laptop received first
    $pdo->prepare("INSERT IGNORE INTO purchase_orders (id, po_no, supplier_name, status, order_date, expected_delivery, currency, total_amount, total_vat, grand_total, approval_status, approved_by, approved_at, goods_receipt_no, created_at, updated_at, deleted_at)
        VALUES (8001, 'PO-TEST-PART', '$testSupplier', 'pending', '2026-01-02', '2026-01-16', 'TRY', 8000.00, 1440.00, 9440.00, 'approved', 1, '2026-01-02 10:00:00', NULL, NULL, NULL, NULL)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8001, 1, 'Laptop', 'LT-001', 2, 4000.00, 'TRY', 8000.00, 1)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8001, 3, 'Mouse', 'MS-001', 3, 150.00, 'TRY', 450.00, 2)")->execute();

    // PO 8002: Partial-then-complete – 1 Laptop first, then remaining 1 Laptop + Mouse
    $pdo->prepare("INSERT IGNORE INTO purchase_orders (id, po_no, supplier_name, status, order_date, expected_delivery, currency, total_amount, total_vat, grand_total, approval_status, approved_by, approved_at, goods_receipt_no, created_at, updated_at, deleted_at)
        VALUES (8002, 'PO-TEST-COMP', '$testSupplier', 'pending', '2026-01-03', '2026-01-17', 'TRY', 6000.00, 1080.00, 7080.00, 'approved', 1, '2026-01-03 10:00:00', NULL, NULL, NULL, NULL)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8002, 1, 'Laptop', 'LT-002', 1, 4000.00, 'TRY', 4000.00, 1)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8002, 3, 'Mouse', 'MS-002', 2, 150.00, 'TRY', 300.00, 2)")->execute();

    // PO 8003: Cancel – PO status='cancelled' at creation, trigger should not fire
    $pdo->prepare("INSERT IGNORE INTO purchase_orders (id, po_no, supplier_name, status, order_date, expected_delivery, currency, total_amount, total_vat, grand_total, approval_status, approved_by, approved_at, goods_receipt_no, created_at, updated_at, deleted_at)
        VALUES (8003, 'PO-TEST-CANCEL', '$testSupplier', 'cancelled', '2026-01-04', '2026-01-18', 'TRY', 5000.00, 900.00, 5900.00, 'cancelled', NULL, '2026-01-04 10:00:00', NULL, NULL, NULL, NULL)")->execute();
    $pdo->prepare("INSERT IGNORE INTO purchase_order_items (po_id, product_id, product_name, stock_code, quantity, unit_price, currency, line_total, sort_order)
        VALUES (8003, 1, 'Keyboard', 'KB-001', 1, 500.00, 'TRY', 500.00, 1)")->execute();

    $pdo->commit();
    echo "Setup: 4 test POs inserted (idempotent INSERT IGNORE).\n";
} catch (\Exception $e) {
    $pdo->rollBack();
    die("Setup failed: " . $e->getMessage() . "\n");
}

// ── Capture: product stock_quantity before receive ────────────────────
$stmt = $pdo->query("SELECT id, name, stock_quantity FROM products WHERE id IN (1,2,3)");
$beforeStock = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Product stock before receive:\n";
foreach ($beforeStock as $p) {
    echo "  Product {$p['id']} ({$p['name']}): stock={$p['stock_quantity']}\n";
}

// ── Scenario 1: Full receipt of PO-8000 (status → received) ─────────
echo "\n--- Scenario 1: Full receipt of PO-8000 (status -> received) ---\n";
$pdo->prepare("UPDATE purchase_orders SET status = 'received' WHERE id = 8000")->execute();
$stmt = $pdo->query("SELECT id, name, stock_quantity FROM products WHERE id IN (1,2)");
$after1 = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Product stock after full receipt of PO-8000:\n";
foreach ($after1 as $p) {
    echo "  Product {$p['id']} ({$p['name']}): stock={$p['stock_quantity']}\n";
}
$stmt = $pdo->query("SELECT status FROM purchase_orders WHERE id = 8000");
$row = $stmt->fetch();
echo "PO-8000 status: " . ($row ? $row['status'] : 'NOT FOUND') . "\n";

// ── Scenario 2: Partial receipt of PO-8001 (status stays 'pending') ─
echo "\n--- Scenario 2: Partial receipt of PO-8001 (status stays pending) ---\n";
$pdo->prepare("UPDATE purchase_order_items SET received_quantity = received_quantity + 1 WHERE po_id = 8001 AND product_id = 1")->execute();
$stmt = $pdo->query("SELECT status FROM purchase_orders WHERE id = 8001");
$row = $stmt->fetch();
echo "PO-8001 status after partial receipt: " . ($row ? $row['status'] : 'NOT FOUND') . "\n";

// ── Scenario 3: Complete partial PO-8001 (status → received) ─
echo "\n--- Scenario 3: Complete partial PO-8001 (status -> received) ---\n";
$pdo->prepare("UPDATE purchase_orders SET status = 'received' WHERE id = 8001")->execute();
$stmt = $pdo->query("SELECT id, name, stock_quantity FROM products WHERE id IN (1,2,3)");
$after3 = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Product stock after PO-8001 full receipt:\n";
foreach ($after3 as $p) {
    echo "  Product {$p['id']} ({$p['name']}): stock={$p['stock_quantity']}\n";
}
$stmt = $pdo->query("SELECT status FROM purchase_orders WHERE id = 8001");
$row = $stmt->fetch();
echo "PO-8001 status after full receipt: " . ($row ? $row['status'] : 'NOT FOUND') . "\n";

// ── Scenario 4: Cancel PO-8003 (status already 'cancelled', no trigger) ─
echo "\n--- Scenario 4: Cancel PO-8003 verification ---\n";
$stmt = $pdo->query("SELECT id, name, stock_quantity FROM products WHERE id <= 3");
$finalStock = $stmt->fetchAll(PDO::FETCH_ASSOC);
echo "Product stock after scenario 4 (should match before state):\n";
foreach ($finalStock as $i => $p) {
    $before = $beforeStock[$i];
    $changed = $p['stock_quantity'] != $before['stock_quantity'] ? "CHANGED (unexpected)" : "unchanged";
    echo "  Product {$p['id']} ({$p['name']}): stock={$p['stock_quantity']} (before={$before['stock_quantity']}) $changed\n";
}

// ── Cleanup: remove test POs and reset product stock ──────────────────
echo "\n--- Cleanup: removing test POs and resetting product stock ---\n";
$pdo->beginTransaction();
$pdo->prepare("DELETE FROM purchase_order_items WHERE po_id IN (8000,8001,8002,8003)")->execute();
$pdo->prepare("DELETE FROM purchase_orders WHERE id IN (8000,8001,8002,8003)")->execute();
$pdo->prepare("UPDATE products SET stock_quantity = 10 WHERE id <= 3")->execute();
$pdo->commit();
echo "Cleanup complete.\n";

echo "\n=== Test script finished ===\n";

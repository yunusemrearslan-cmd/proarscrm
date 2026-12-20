<?php
/**
 * 5-point goods receipt check.
 *
 * Creates a temporary product, purchase order (PO) and invoice inside one DB
 * transaction, performs the same writes as modules/purchase/receive.php,
 * asserts the five receipt effects, then rolls the transaction back.
 *
 * Checks:
 *   1. PO status becomes "received".
 *   2. goods_receipt_no is written and a purchase_order_receipts row exists.
 *   3. A stock_movements row is written for the received PO line.
 *   4. products.stock_quantity increases by the received quantity.
 *   5. invoice_items.match_status stays "unmatched"; the receive trigger
 *      only copies ordered values. The CLI engine sets the match status.
 *
 * The invoice is linked to the first existing order/customer because the
 * invoices table requires those foreign keys.
 *
 * Run: php crm/check_receive_flow.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

require_once __DIR__ . '/../config/database.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-42s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

$qty = 5;
$unitPrice = 100.00;
$lineTotal = $qty * $unitPrice;
$stockBefore = 10;

$suffix = date('YmdHis') . '-' . bin2hex(random_bytes(2));
$poNo = 'QA-RCV-' . $suffix;
$invoiceNo = 'QA-INV-' . substr($suffix, -8);
$stockCode = 'QA-' . $suffix;
$grn = sprintf('GRN-%s-%03d', date('Ymd'), random_int(0, 999));

$pdo->beginTransaction();

try {
    // invoices.order_id and invoices.customer_id are NOT NULL foreign keys.
    $order = $pdo->query("SELECT id, customer_id FROM orders ORDER BY id LIMIT 1")->fetch();
    if (!$order) {
        throw new RuntimeException('No existing order/customer found for the temporary invoice.');
    }

    $productName = 'QA Receive Product ' . $suffix;

    $stmt = $pdo->prepare(
        "INSERT INTO products
            (stock_code, name, unit_price, currency, stock_quantity, is_active, cost_price)
         VALUES (?, ?, 0, 'TRY', ?, 1, 0)"
    );
    $stmt->execute([$stockCode, $productName, $stockBefore]);
    $productId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare(
        "INSERT INTO purchase_orders
            (po_no, supplier_name, status, order_date, expected_delivery, currency,
             total_amount, total_vat, grand_total, approval_status, approved_by, approved_at)
         VALUES (?, 'QA Supplier', 'confirmed', CURDATE(), CURDATE(), 'TRY',
                 ?, 0, ?, 'approved', 1, NOW())"
    );
    $stmt->execute([$poNo, $lineTotal, $lineTotal]);
    $poId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare(
        "INSERT INTO purchase_order_items
            (po_id, product_id, product_name, stock_code, quantity, received_quantity,
             unit_price, currency, line_subtotal, line_total, sort_order)
         VALUES (?, ?, ?, ?, ?, 0, ?, 'TRY', ?, ?, 1)"
    );
    $stmt->execute([$poId, $productId, $productName, $stockCode, $qty, $unitPrice, $lineTotal, $lineTotal]);
    $poItemId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare(
        "INSERT INTO invoices
            (invoice_no, order_id, po_id, customer_id, status, match_status,
             payment_status, total_amount, total_vat, total_currency, issue_date, invoice_date)
         VALUES (?, ?, ?, ?, 'draft', 'unmatched', 'pending', ?, 0, 'TRY', CURDATE(), CURDATE())"
    );
    $stmt->execute([$invoiceNo, (int)$order['id'], $poId, (int)$order['customer_id'], $lineTotal]);
    $invoiceId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare(
        "INSERT INTO invoice_items
            (invoice_id, po_item_id, product_id, stock_code, product_name,
             ordered_quantity, ordered_unit_price, ordered_currency, ordered_line_total,
             invoiced_quantity, invoiced_unit_price, invoiced_currency, invoiced_line_total, match_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'TRY', ?, ?, ?, 'TRY', ?, 'unmatched')"
    );
    $stmt->execute([
        $invoiceId, $poItemId, $productId, $stockCode, $productName,
        $qty, $unitPrice, $lineTotal, $qty, $unitPrice, $lineTotal,
    ]);
    $invoiceItemId = (int)$pdo->lastInsertId();

    /*
     * Same writes as modules/purchase/receive.php (POST branch):
     * increment received quantity, add the receipt row, set PO status/GRN.
     * The AFTER UPDATE triggers write stock, stock movement and ordered
     * values. Match status is left to the CLI engine.
     */
    $pdo->prepare(
        'UPDATE purchase_order_items SET received_quantity = received_quantity + ? WHERE id = ? AND po_id = ?'
    )->execute([$qty, $poItemId, $poId]);

    $sum = $pdo->prepare(
        'SELECT COALESCE(SUM(CASE WHEN quantity > received_quantity THEN 1 ELSE 0 END), 0)
           FROM purchase_order_items WHERE po_id = ?'
    );
    $sum->execute([$poId]);
    $openLines = (int)$sum->fetchColumn();
    $newStatus = $openLines === 0 ? 'received' : 'confirmed';

    $pdo->prepare(
        'INSERT INTO purchase_order_receipts (po_id, received_at, goods_receipt_no, received_by)
         VALUES (?, NOW(), ?, 1)'
    )->execute([$poId, $grn]);

    $pdo->prepare(
        'UPDATE purchase_orders
            SET status = ?, goods_receipt_no = ?, updated_at = CURRENT_TIMESTAMP
          WHERE id = ? AND deleted_at IS NULL'
    )->execute([$newStatus, $grn, $poId]);

    // 1) PO status
    $poStmt = $pdo->prepare('SELECT status, goods_receipt_no FROM purchase_orders WHERE id = ?');
    $poStmt->execute([$poId]);
    $po = $poStmt->fetch();
    check('1. PO status is received', ($po['status'] ?? '') === 'received', 'status=' . ($po['status'] ?? 'missing'));

    // 2) goods_receipt_no + receipt row
    $rcStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM purchase_order_receipts WHERE po_id = ? AND goods_receipt_no = ?'
    );
    $rcStmt->execute([$poId, $grn]);
    $receiptRows = (int)$rcStmt->fetchColumn();
    check(
        '2. goods_receipt_no written',
        ($po['goods_receipt_no'] ?? '') === $grn && $receiptRows === 1,
        'po=' . ($po['goods_receipt_no'] ?? '-') . ' receipt_rows=' . $receiptRows
    );

    // 3) stock movement
    $mvStmt = $pdo->prepare(
        "SELECT COUNT(*) AS movement_count, COALESCE(SUM(quantity), 0) AS movement_qty
           FROM stock_movements
          WHERE movement_type = 'purchase'
            AND reference_type = 'purchase_order'
            AND reference_id = ?
            AND product_id = ?"
    );
    $mvStmt->execute([$poId, $productId]);
    $mv = $mvStmt->fetch();
    check(
        '3. Stock movement written',
        (int)$mv['movement_count'] === 1 && (int)$mv['movement_qty'] === $qty,
        'rows=' . (int)$mv['movement_count'] . ' qty=' . (int)$mv['movement_qty']
    );

    // 4) product stock
    $psStmt = $pdo->prepare('SELECT stock_quantity FROM products WHERE id = ?');
    $psStmt->execute([$productId]);
    $stockAfter = (int)$psStmt->fetchColumn();
    check(
        '4. Product stock increased',
        $stockAfter === $stockBefore + $qty,
        "stock {$stockBefore} -> {$stockAfter}"
    );

    // 5) invoice line match status
    $iiStmt = $pdo->prepare(
        'SELECT match_status, quantity_variance, amount_variance, ordered_quantity, ordered_line_total FROM invoice_items WHERE id = ?'
    );
    $iiStmt->execute([$invoiceItemId]);
    $item = $iiStmt->fetch();
    check(
        '5. Invoice line waits for engine',
        ($item['match_status'] ?? '') === 'unmatched'
            && (int)($item['ordered_quantity'] ?? -1) === $qty
            && (float)($item['ordered_line_total'] ?? -1) === (float)$lineTotal,
        'status=' . ($item['match_status'] ?? 'missing')
            . ' ordered_qty=' . ($item['ordered_quantity'] ?? '-')
            . ' ordered_total=' . ($item['ordered_line_total'] ?? '-')
    );
} catch (Throwable $e) {
    check('Setup / receipt flow', false, $e->getMessage());
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "Cleanup: temporary rows rolled back\n";
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);

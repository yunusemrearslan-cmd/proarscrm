<?php
/**
 * Check the CLI three-way match engine.
 *
 * Creates a temporary invoice with one item, runs a dry-run, then runs the
 * real match. Verifies the item, invoice, and payment rows, and removes all
 * temporary rows at the end.
 *
 * Run: php crm/check_three_way_match.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$invoiceId = 0;
$zeroInvoiceId = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-52s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

function runMatch(int $invoiceId, bool $dryRun): array
{
    $command = escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(__DIR__ . '/../modules/purchase/workflow/three_way_match.php')
        . ' --invoice=' . $invoiceId
        . ($dryRun ? ' --dry-run' : '')
        . ' 2>&1';

    $output = [];
    $exitCode = 0;
    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

try {
    $poItem = $pdo->query("
        SELECT id, po_id, product_name, quantity, unit_price, currency, line_total
        FROM purchase_order_items
        WHERE line_total > 0
        ORDER BY id DESC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if (!$poItem) {
        throw new RuntimeException('A purchase order item is required.');
    }

    $customerId = (int)$pdo->query('SELECT id FROM customers ORDER BY id LIMIT 1')->fetchColumn();
    $orderId = (int)$pdo->query('SELECT id FROM orders ORDER BY id LIMIT 1')->fetchColumn();
    if ($customerId <= 0 || $orderId <= 0) {
        throw new RuntimeException('A customer and an order are required.');
    }

    $lineTotal = (float)$poItem['line_total'];
    $invoiceTotal = round($lineTotal * 1.18, 2);
    $invoiceVat = round($invoiceTotal - $lineTotal, 2);
    $invoiceNo = 'QA-TWM-' . date('His') . random_int(1000, 9999);

    $insertInvoice = $pdo->prepare("
        INSERT INTO invoices
            (invoice_no, order_id, po_id, customer_id, status, payment_status,
             total_amount, total_vat, grand_total, total_currency, currency_doc,
             issue_date, invoice_date)
        VALUES (?, ?, ?, ?, 'draft', 'pending', ?, ?, ?, ?, ?, CURDATE(), CURDATE())
    ");
    $insertInvoice->execute([
        $invoiceNo,
        $orderId,
        (int)$poItem['po_id'],
        $customerId,
        $invoiceTotal,
        $invoiceVat,
        $invoiceTotal,
        $poItem['currency'],
        $poItem['currency'],
    ]);
    $invoiceId = (int)$pdo->lastInsertId();

    $insertItem = $pdo->prepare("
        INSERT INTO invoice_items
            (invoice_id, po_item_id, product_name, ordered_quantity, ordered_unit_price,
             ordered_currency, ordered_line_total, invoiced_quantity, invoiced_unit_price,
             invoiced_currency, invoiced_line_total, quantity_variance, amount_variance, match_status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 'unmatched')
    ");
    $insertItem->execute([
        $invoiceId,
        (int)$poItem['id'],
        $poItem['product_name'],
        (int)$poItem['quantity'],
        (float)$poItem['unit_price'],
        $poItem['currency'],
        $lineTotal,
        (int)$poItem['quantity'],
        (float)$poItem['unit_price'],
        $poItem['currency'],
        $lineTotal,
    ]);
    $itemId = (int)$pdo->lastInsertId();

    // Zero-item guard: create an invoice with no lines and run a dry-run.
    $zeroInvoiceNo = 'QA-TWM-Z-' . date('His') . random_int(1000, 9999);
    $insertZero = $pdo->prepare("
        INSERT INTO invoices
            (invoice_no, order_id, po_id, customer_id, status, payment_status,
             total_amount, total_vat, grand_total, total_currency, currency_doc,
             issue_date, invoice_date)
        VALUES (?, ?, ?, ?, 'draft', 'pending', 0, 0, 0, 'TRY', 'TRY', CURDATE(), CURDATE())
    ");
    $insertZero->execute([$zeroInvoiceNo, $orderId, (int)$poItem['po_id'], $customerId]);
    $zeroInvoiceId = (int)$pdo->lastInsertId();

    [$zeroExit, $zeroOutput] = runMatch($zeroInvoiceId, true);
    check(
        'zero-item invoice is skipped',
        $zeroExit === 0 && strpos($zeroOutput, 'fatura kalemi yok') !== false,
        'exit=' . $zeroExit
    );

    $zeroRow = $pdo->prepare('SELECT match_status, payment_status FROM invoices WHERE id = ?');
    $zeroRow->execute([$zeroInvoiceId]);
    $zeroState = $zeroRow->fetch(PDO::FETCH_ASSOC);
    check(
        'zero-item invoice is not updated',
        $zeroState && $zeroState['match_status'] === null && $zeroState['payment_status'] === 'pending',
        json_encode($zeroState)
    );

    [$dryExit, $dryOutput] = runMatch($invoiceId, true);
    check(
        'dry-run reports matched',
        $dryExit === 0 && strpos($dryOutput, 'matched (DRY-RUN') !== false,
        'exit=' . $dryExit
    );

    $before = $pdo->prepare('SELECT match_status, payment_status FROM invoices WHERE id = ?');
    $before->execute([$invoiceId]);
    $beforeState = $before->fetch(PDO::FETCH_ASSOC);
    $beforeItem = $pdo->prepare('SELECT match_status FROM invoice_items WHERE id = ?');
    $beforeItem->execute([$itemId]);
    $beforeItemState = $beforeItem->fetch(PDO::FETCH_ASSOC);
    $beforePayments = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE invoice_id = ?');
    $beforePayments->execute([$invoiceId]);

    check(
        'dry-run writes no invoice or item changes',
        $beforeState['match_status'] === null
            && $beforeState['payment_status'] === 'pending'
            && $beforeItemState['match_status'] === 'unmatched'
            && (int)$beforePayments->fetchColumn() === 0,
        json_encode($beforeState)
    );

    [$realExit, $realOutput] = runMatch($invoiceId, false);
    check(
        'real run reports matched and releases payment',
        $realExit === 0
            && strpos($realOutput, 'matched (payment_released)') !== false
            && strpos($realOutput, 'Ödeme: serbest bırakıldı') !== false,
        'exit=' . $realExit
    );

    $after = $pdo->prepare('SELECT match_status, payment_status FROM invoices WHERE id = ?');
    $after->execute([$invoiceId]);
    $afterState = $after->fetch(PDO::FETCH_ASSOC);
    $afterItem = $pdo->prepare('SELECT match_status, quantity_variance, amount_variance FROM invoice_items WHERE id = ?');
    $afterItem->execute([$itemId]);
    $afterItemState = $afterItem->fetch(PDO::FETCH_ASSOC);
    $afterPayments = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE invoice_id = ?');
    $afterPayments->execute([$invoiceId]);
    $paymentCount = (int)$afterPayments->fetchColumn();

    check(
        'invoice is marked payment_released',
        $afterState['match_status'] === 'payment_released' && $afterState['payment_status'] === 'released',
        json_encode($afterState)
    );
    check(
        'item is matched with zero variance',
        $afterItemState['match_status'] === 'matched'
            && (int)$afterItemState['quantity_variance'] === 0
            && abs((float)$afterItemState['amount_variance']) < 0.01,
        json_encode($afterItemState)
    );
    check(
        'one payment row is created',
        $paymentCount === 1,
        'payments=' . $paymentCount
    );
} catch (Throwable $e) {
    check('check setup', false, $e->getMessage());
} finally {
    if ($invoiceId > 0) {
        $pdo->prepare('DELETE FROM payments WHERE invoice_id = ?')->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$invoiceId]);
    }
    if ($zeroInvoiceId > 0) {
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$zeroInvoiceId]);
        $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$zeroInvoiceId]);
    }
    echo "Cleanup: temporary invoice rows removed\n";
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);

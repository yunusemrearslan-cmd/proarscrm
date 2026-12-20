<?php
/**
 * Purchase receive handler smoke check.
 *
 * Creates a temporary product, PO, PO line and invoice in the real database,
 * then runs modules/purchase/receive.php in a child CLI process with a test
 * session. Asserts:
 *   1. PO status is "received".
 *   2. goods_receipt_no and a purchase_order_receipts row are written.
 *   3. One stock movement is written for the received line.
 *   4. The CLI engine sets the invoice line match_status to "matched".
 *   5. Product stock increased.
 *
 * The handler commits its own transaction. This check therefore deletes all
 * temporary rows afterwards instead of using a parent transaction rollback.
 *
 * Run: php crm/check_receive_handler.php
 * Exit: 0 = pass, 1 = fail.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

/* ------------------------------------------------------------------ */
/* Child mode: run the real handler with a test session.              */
/* ------------------------------------------------------------------ */
if (($argv[1] ?? '') === '--child') {
    $poId = (int)($argv[2] ?? 0);
    $poItemId = (int)($argv[3] ?? 0);
    $receiptNo = (string)($argv[4] ?? '');
    $qty = (int)($argv[5] ?? 0);

    if ($poId <= 0 || $poItemId <= 0 || $receiptNo === '' || $qty <= 0) {
        fwrite(STDERR, "Invalid child arguments.\n");
        exit(2);
    }

    ob_start();
    require __DIR__ . '/../config/app.php';

    // The working copy's functions.php is incomplete. These stubs cover only
    // the auth/CSRF gate; the receive transaction is the real handler code.
    if (!function_exists('startSecureSession')) {
        function startSecureSession(): void
        {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
        }
    }
    if (!function_exists('isLoggedIn')) {
        function isLoggedIn(): bool { return true; }
    }
    if (!function_exists('setFlashMessage')) {
        function setFlashMessage(string $message, string $type = 'info'): void {}
    }
    if (!function_exists('redirect')) {
        class SmokeRedirect extends Exception {}
        function redirect(string $url): void { throw new SmokeRedirect($url); }
    }
    if (!function_exists('validateCSRFToken')) {
        function validateCSRFToken(): bool { return true; }
    }
    if (!function_exists('csrfField')) {
        function csrfField(): string { return ''; }
    }
    if (!function_exists('e')) {
        function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    }

    startSecureSession();
    $_SESSION['user_id'] = 1;
    $_SESSION['user_role'] = 'admin';
    $_SESSION['csrf_token'] = 'smoke-csrf-token';

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/crm/modules/purchase/receive.php';
    $_GET = [];
    $_POST = [
        'action' => 'receive',
        'po_id' => $poId,
        'goods_receipt_no' => $receiptNo,
        'line_qty' => [$poItemId => $qty],
        'csrf_token' => 'smoke-csrf-token',
    ];

    try {
        require __DIR__ . '/../modules/purchase/receive.php';
        $code = 3; // Handler returned without its usual redirect.
    } catch (SmokeRedirect $e) {
        $code = 0;
    } catch (Throwable $e) {
        ob_end_clean();
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(4);
    }

    ob_end_clean();
    exit($code);
}

/* ------------------------------------------------------------------ */
/* Parent mode: setup, invoke child, assert, clean up.                */
/* ------------------------------------------------------------------ */
require_once __DIR__ . '/../config/database.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-42s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

$suffix = date('YmdHis') . '-' . bin2hex(random_bytes(2));
$qty = 5;
$unitPrice = 100.00;
$lineTotal = $qty * $unitPrice;
$invoiceTotal = round($lineTotal * 1.18, 2);
$invoiceVat = round($invoiceTotal - $lineTotal, 2);
$stockBefore = 10;
$poNo = 'SMOKE-RCV-' . $suffix;
$invoiceNo = 'SMOKE-INV-' . substr($suffix, -8);
$stockCode = 'SMOKE-' . $suffix;
$productName = 'Smoke Receive Product ' . $suffix;
$receiptNo = 'SMOKE-GRN-' . $suffix;

$productId = 0;
$poId = 0;
$poItemId = 0;
$invoiceId = 0;
$invoiceItemId = 0;
$setupOk = false;

try {
    $order = $pdo->query('SELECT id, customer_id FROM orders ORDER BY id LIMIT 1')->fetch();
    if (!$order) {
        throw new RuntimeException('No existing order/customer found for the temporary invoice.');
    }

    $pdo->beginTransaction();

    $pdo->prepare(
        "INSERT INTO products
            (stock_code, name, unit_price, currency, stock_quantity, is_active, cost_price)
         VALUES (?, ?, 0, 'TRY', ?, 1, 0)"
    )->execute([$stockCode, $productName, $stockBefore]);
    $productId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO purchase_orders
            (po_no, supplier_name, status, order_date, expected_delivery, currency,
             total_amount, total_vat, grand_total, approval_status, approved_by, approved_at)
         VALUES (?, 'Smoke Supplier', 'confirmed', CURDATE(), CURDATE(), 'TRY',
                 ?, 0, ?, 'approved', 1, NOW())"
    )->execute([$poNo, $lineTotal, $lineTotal]);
    $poId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO purchase_order_items
            (po_id, product_id, product_name, stock_code, quantity, received_quantity,
             unit_price, currency, line_subtotal, line_total, sort_order)
         VALUES (?, ?, ?, ?, ?, 0, ?, 'TRY', ?, ?, 1)"
    )->execute([$poId, $productId, $productName, $stockCode, $qty, $unitPrice, $lineTotal, $lineTotal]);
    $poItemId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO invoices
            (invoice_no, order_id, po_id, customer_id, status, match_status,
             payment_status, total_amount, total_vat, total_currency, issue_date, invoice_date)
         VALUES (?, ?, ?, ?, 'draft', 'unmatched', 'pending', ?, ?, 'TRY', CURDATE(), CURDATE())"
    )->execute([$invoiceNo, (int)$order['id'], $poId, (int)$order['customer_id'], $invoiceTotal, $invoiceVat]);
    $invoiceId = (int)$pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO invoice_items
            (invoice_id, po_item_id, product_id, stock_code, product_name,
             ordered_quantity, ordered_unit_price, ordered_currency, ordered_line_total,
             invoiced_quantity, invoiced_unit_price, invoiced_currency, invoiced_line_total, match_status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'TRY', ?, ?, ?, 'TRY', ?, 'unmatched')"
    )->execute([
        $invoiceId, $poItemId, $productId, $stockCode, $productName,
        $qty, $unitPrice, $lineTotal, $qty, $unitPrice, $lineTotal,
    ]);
    $invoiceItemId = (int)$pdo->lastInsertId();

    $pdo->commit();
    $setupOk = true;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    check('Setup', false, $e->getMessage());
}

$childOut = '';
$childErr = '';
$childExit = 1;

if ($setupOk) {
    $command = [PHP_BINARY, __FILE__, '--child', (string)$poId, (string)$poItemId, $receiptNo, (string)$qty];
    $proc = proc_open($command, [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (is_resource($proc)) {
        $childOut = stream_get_contents($pipes[1]);
        $childErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $childExit = proc_close($proc);
    } else {
        $childErr = 'Could not start the handler child process.';
    }

    if ($childExit !== 0) {
        echo "Handler child output:\n" . $childOut . $childErr . "\n";
    }

    $engineOutput = [];
    $engineExit = 0;
    exec(
        escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg(__DIR__ . '/../modules/purchase/workflow/three_way_match.php')
        . ' --invoice=' . $invoiceId . ' 2>&1',
        $engineOutput,
        $engineExit
    );
    if ($engineExit !== 0) {
        echo "Engine output:\n" . implode("\n", $engineOutput) . "\n";
    }

    $stmt = $pdo->prepare('SELECT status, goods_receipt_no FROM purchase_orders WHERE id = ?');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    check(
        '1. PO status is received',
        ($po['status'] ?? '') === 'received',
        'status=' . ($po['status'] ?? 'missing') . ' exit=' . $childExit
    );

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM purchase_order_receipts WHERE po_id = ? AND goods_receipt_no = ?'
    );
    $stmt->execute([$poId, $receiptNo]);
    $receiptRows = (int)$stmt->fetchColumn();
    check(
        '2. goods_receipt_no written',
        ($po['goods_receipt_no'] ?? '') === $receiptNo && $receiptRows === 1,
        'po=' . ($po['goods_receipt_no'] ?? '-') . ' receipt_rows=' . $receiptRows
    );

    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS movement_count, COALESCE(SUM(quantity), 0) AS movement_qty
           FROM stock_movements
          WHERE movement_type = 'purchase'
            AND reference_type = 'purchase_order'
            AND reference_id = ?
            AND product_id = ?"
    );
    $stmt->execute([$poId, $productId]);
    $mv = $stmt->fetch();
    check(
        '3. One stock movement written',
        (int)$mv['movement_count'] === 1 && (int)$mv['movement_qty'] === $qty,
        'rows=' . (int)$mv['movement_count'] . ' qty=' . (int)$mv['movement_qty']
    );

    $stmt = $pdo->prepare(
        'SELECT match_status, quantity_variance, amount_variance FROM invoice_items WHERE id = ?'
    );
    $stmt->execute([$invoiceItemId]);
    $item = $stmt->fetch();
    check(
        '4. Engine marks invoice line matched',
        $engineExit === 0
            && ($item['match_status'] ?? '') === 'matched'
            && (int)($item['quantity_variance'] ?? -1) === 0
            && (float)($item['amount_variance'] ?? -1) === 0.0,
        'status=' . ($item['match_status'] ?? 'missing')
            . ' qty_var=' . ($item['quantity_variance'] ?? '-')
            . ' amt_var=' . ($item['amount_variance'] ?? '-')
            . ' engine_exit=' . $engineExit
    );

    $stmt = $pdo->prepare('SELECT stock_quantity FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $stockAfter = (int)$stmt->fetchColumn();
    check(
        '5. Product stock increased',
        $stockAfter === $stockBefore + $qty,
        "stock {$stockBefore} -> {$stockAfter}"
    );
}

/* Explicit cleanup: the handler commits, so there is no outer rollback. */
$cleanupOk = true;
try {
    if ($poId > 0) {
        $pdo->prepare(
            "DELETE FROM stock_movements
              WHERE movement_type = 'purchase'
                AND reference_type = 'purchase_order'
                AND reference_id = ?"
        )->execute([$poId]);
        $pdo->prepare('DELETE FROM purchase_order_receipts WHERE po_id = ?')->execute([$poId]);
    }
    if ($invoiceId > 0) {
        $pdo->prepare('DELETE FROM payments WHERE invoice_id = ?')->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$invoiceId]);
        $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$invoiceId]);
    }
    if ($poId > 0) {
        $pdo->prepare('DELETE FROM purchase_order_items WHERE po_id = ?')->execute([$poId]);
        $pdo->prepare('DELETE FROM purchase_orders WHERE id = ?')->execute([$poId]);
    }
    if ($productId > 0) {
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    }
} catch (Throwable $e) {
    $cleanupOk = false;
    echo "Cleanup error: " . $e->getMessage() . "\n";
}

check('Cleanup temporary rows', $cleanupOk, $cleanupOk ? 'deleted' : 'failed');
if ($setupOk && $childExit !== 0) {
    check('Handler exit code', false, 'exit=' . $childExit);
}

printf("\nResult: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);

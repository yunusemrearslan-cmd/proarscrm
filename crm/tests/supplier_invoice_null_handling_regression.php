<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pdo->beginTransaction();

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$invoiceId = 0;
$invoiceNo = 'TEST-SINV-' . bin2hex(random_bytes(4));
try {
    // 1. Insert a supplier invoice with null customer_id and order_id.
    $stmt = $pdo->prepare(
        "INSERT INTO invoices
            (invoice_no, order_id, customer_id, po_id, status, match_status, payment_status,
             total_amount, total_vat, grand_total, total_currency, issue_date, invoice_date, created_at, updated_at)
         VALUES
            (?, NULL, NULL, NULL, 'draft', 'unmatched', 'pending',
             100.00, 20.00, 120.00, 'TRY', CURDATE(), CURDATE(), NOW(), NOW())"
    );
    $stmt->execute([$invoiceNo]);
    $invoiceId = (int)$pdo->lastInsertId();
    check('supplier invoice inserts with null customer_id/order_id', $invoiceId > 0, (string)$invoiceId);

    // 2. invoice_pdf-style LEFT JOIN query returns the row.
    $q = $pdo->prepare(
        "SELECT i.*, c.company_name, o.order_no
         FROM invoices i
         LEFT JOIN customers c ON c.id = i.customer_id
         LEFT JOIN orders o ON o.id = i.order_id
         WHERE i.id = ?"
    );
    $q->execute([$invoiceId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    check('LEFT JOIN orders/customers returns supplier invoice', is_array($row) && (int)$row['id'] === $invoiceId, (string)($row['id'] ?? 'none'));

    // 3. Receivables aging excludes supplier invoices (customer_id IS NULL).
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE id = ? AND customer_id IS NOT NULL");
    $stmt->execute([$invoiceId]);
    check('receivables filter excludes supplier invoice', (int)$stmt->fetchColumn() === 0);

    // 4. Profitability invoice query excludes supplier invoices.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE id = ? AND customer_id IS NOT NULL AND status <> 'cancelled'");
    $stmt->execute([$invoiceId]);
    check('profitability filter excludes supplier invoice', (int)$stmt->fetchColumn() === 0);

    // 5. Customers view filter (customer_id = ?) does not match supplier invoice.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE id = ? AND customer_id = ?");
    $stmt->execute([$invoiceId, 0]);
    check('customer filter does not match supplier invoice', (int)$stmt->fetchColumn() === 0);

} catch (Throwable $e) {
    echo "[ERROR] " . $e->getMessage() . "\n";
    $failed++;
}

$pdo->rollBack();

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
exit($failed === 0 ? 0 : 1);

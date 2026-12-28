<?php
/**
 * Three-way match engine - CLI only.
 *
 * Usage:
 *   php crm/modules/purchase/workflow/three_way_match.php
 *   php crm/modules/purchase/workflow/three_way_match.php --invoice=123
 *   php crm/modules/purchase/workflow/three_way_match.php --invoice=123 --dry-run
 */

// CLI-only guard: prevent HTTP access with 404 instead of stack trace.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

$CRM_ROOT = dirname(__DIR__, 3);
require_once $CRM_ROOT . '/config/database.php';

$argv = $argv ?? [];
$dryRun = in_array('--dry-run', $argv, true);
$singleInvoiceId = 0;

foreach ($argv as $arg) {
    if (strpos($arg, '--invoice=') === 0) {
        $value = substr($arg, strlen('--invoice='));
        if ($value !== '' && ctype_digit($value)) {
            $singleInvoiceId = (int)$value;
            break;
        }
    }
}

$pdo = getDBConnection();
require_once $CRM_ROOT . '/includes/notifications.php';

const QTY_TOLERANCE_PCT = 5.0;
const AMT_TOLERANCE_PCT = 3.0;
const OVERPAYMENT_PCT = 0.5;
const VAT_STANDARD_PCT = 18.0;
const UNMATCHED_LIMIT_RATIO = 0.2;
const EPSILON = 1e-6;

const PAYMENT_PENDING = 'pending';
const PAYMENT_RELEASED = 'released';

const INVOICE_STATUS = [
    'matched'     => 'payment_released',
    'overpayment' => 'overpayment_review_required',
    'partial'     => 'partial',
    'unmatched'   => 'unmatched',
];

function withinTolerance(float $delta, float $expected, float $percent): bool
{
    return $expected > 0
        ? abs($delta) / $expected * 100 <= $percent
        : abs($delta) < EPSILON;
}

function itemStatus(float $qtyDelta, float $expectedQty, float $amountDelta, float $expectedAmount): string
{
    $qtyWithin = withinTolerance($qtyDelta, $expectedQty, QTY_TOLERANCE_PCT);
    $amountWithin = withinTolerance($amountDelta, $expectedAmount, AMT_TOLERANCE_PCT);

    if ($qtyWithin && $amountWithin) {
        return 'matched';
    }
    if ($amountWithin) {
        return 'partial';
    }
    return $amountDelta > 0 ? 'overpayment' : 'unmatched';
}

function invoiceStatus(array $counts, float $invoiceTotal, float $poTotal): string
{
    $items = array_sum($counts);
    if ($items === 0) {
        return 'unmatched';
    }

    // Extract actual VAT rate from PO items
    $poVatRate = null;
    if (isset($poItemIds)) {
        $vstmt = $pdo->prepare('SELECT vat_rate FROM purchase_order_items WHERE id IN (' . implode(',', array_fill(0, count($poItemIds), '?')) . ')');
        $vstmt->execute($poItemIds);
        foreach ($vstmt->fetchAll(PDO::FETCH_ASSOC) as $vitem) {
            if ($poVatRate === null) {
                $poVatRate = (float)$vitem['vat_rate'];
            }
        }
    }
    if ($poVatRate === null) {
        $poVatRate = 18.0; // fallback
    }

    // Compare net with net: convert PO gross total to net using actual VAT rate
    // invoiceTotal is net (excludes VAT); poTotal is gross (includes VAT)
    $poNet = $poTotal > 0 ? $poTotal / (1 + $poVatRate / 100) : 0;
    // Only flag overpayment when invoice total is ABOVE the PO net total
    // Under-invoicing (invoiceTotal < poNet) should not be overpayment
    if ($counts['overpayment'] > 0) {
        return 'overpayment';
    }
    if ($poTotal > 0 && $invoiceTotal > $poNet) {
        $diffPct = ($invoiceTotal - $poNet) / $poNet * 100;
        if ($diffPct >= OVERPAYMENT_PCT) {
            return 'overpayment';
        }
    }
    if ($poTotal == 0) {
        return $invoiceTotal == 0 ? 'matched' : 'unmatched';
    }
    if ($counts['unmatched'] > $items * UNMATCHED_LIMIT_RATIO) {
        return 'unmatched';
    }

    return $counts['matched'] === $items ? 'matched' : 'partial';
}

if ($singleInvoiceId <= 0) {
    $stmt = $pdo->query("
        SELECT i.id, i.invoice_no, i.total_amount, i.total_currency, i.issue_date,
               po.supplier_name
        FROM invoices i
        JOIN purchase_orders po ON i.po_id = po.id
        WHERE EXISTS (
            SELECT 1 FROM invoice_items ii
            WHERE ii.invoice_id = i.id
              AND (ii.match_status IS NULL OR ii.match_status = 'unmatched')
        )
        ORDER BY i.issue_date, i.id
    ");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $count = count($invoices);

    echo "Three-way match engine — CLI mode\n";
    echo "==================================\n\n";
    echo "Eşleştirilmemiş faturalar ($count):\n";
    foreach ($invoices as $inv) {
        echo "  #" . $inv['id'] . " – " . $inv['invoice_no'] . " – " . $inv['supplier_name']
            . " – " . $inv['total_amount'] . " " . ($inv['total_currency'] ?? 'TRY')
            . " (" . $inv['issue_date'] . ")\n";
    }
    echo "\nUsage: php " . basename(__FILE__) . " --invoice=NNNN [--dry-run]\n";
    exit(0);
}

$loadInvoice = $pdo->prepare('SELECT * FROM invoices WHERE id = ?');
$loadItems = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id');
$updateItem = $pdo->prepare(
    'UPDATE invoice_items SET quantity_variance = ?, amount_variance = ?, match_status = ?, updated_at = NOW() WHERE id = ?'
);
$updateHeader = $pdo->prepare('UPDATE invoices SET match_status = ?, updated_at = NOW() WHERE id = ?');
$releasePayment = $pdo->prepare(
    'UPDATE invoices SET payment_status = ?, updated_at = NOW() WHERE id = ? AND payment_status = ?'
);

$loadInvoice->execute([$singleInvoiceId]);
$invoice = $loadInvoice->fetch(PDO::FETCH_ASSOC);
if (!$invoice) {
    echo "  #{$singleInvoiceId}: fatura bulunamadı, atlandı\n";
    exit(0);
}

// Draft ve cancelled fatura ödeme serbest bırakılamaz
$invoiceStatus = strtolower(trim((string)($invoice['status'] ?? '')));
if ($invoiceStatus === 'draft' || $invoiceStatus === 'cancelled') {
    echo "  #{$singleInvoiceId}: UYARI - {$invoiceStatus} fatura, mutabakat yapılamaz ve ödeme serbest bırakılamaz.\n";
    exit(1);
}

// Draft fatura pending kalır - mutabakat yapılamaz
if ($invoiceStatus === 'draft') {
    // Faturayı pending olarak tut, ödeme serbest bırakılmaz
    $storedStatus = 'pending';
    $updateHeader->execute([$storedStatus, $singleInvoiceId]);
    echo "  #{$singleInvoiceId}: Draft fatura pending tutuluyor, ödeme serbest bırakılmadı.\n";
    exit(0);
}

$loadItems->execute([$singleInvoiceId]);
$items = $loadItems->fetchAll(PDO::FETCH_ASSOC);
if (count($items) === 0) {
    echo "  #{$singleInvoiceId}: fatura kalemi yok, atlandı\n";
    exit(0);
}

$poItemIds = array_values(array_unique(array_map(
    'intval',
    array_column($items, 'po_item_id')
)));
$poItems = [];
if ($poItemIds) {
    $placeholders = implode(',', array_fill(0, count($poItemIds), '?'));
    $stmt = $pdo->prepare("SELECT * FROM purchase_order_items WHERE id IN ($placeholders)");
    $stmt->execute($poItemIds);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $poItem) {
        $poItems[(int)$poItem['id']] = $poItem;
    }
}

$counts = ['matched' => 0, 'partial' => 0, 'overpayment' => 0, 'unmatched' => 0];
$poTotal = 0.0;
$countedPoLines = [];
$itemResults = [];

foreach ($items as $item) {
    $poItem = $poItems[(int)($item['po_item_id'] ?? 0)] ?? null;
    $qtyDelta = 0.0;
    $amountDelta = 0.0;

    if ($poItem === null) {
        $status = 'unmatched';
    } elseif (($item['invoiced_currency'] ?? 'TRY') !== ($poItem['currency'] ?? 'TRY')) {
        $status = 'unmatched';
    } else {
        $qtyDelta = (float)$item['invoiced_quantity'] - (float)$poItem['quantity'];
        $amountDelta = (float)$item['invoiced_line_total'] - (float)$poItem['line_total'];
        $status = itemStatus(
            $qtyDelta,
            (float)$poItem['quantity'],
            $amountDelta,
            (float)$poItem['line_total']
        );
    }

    $counts[$status]++;

    if ($poItem !== null && !isset($countedPoLines[(int)$poItem['id']]) && ($item['invoiced_currency'] ?? 'TRY') == ($poItem['currency'] ?? 'TRY')) {
        $poTotal += (float)$poItem['line_total'];
        $countedPoLines[(int)$poItem['id']] = true;
    }

    $itemResults[] = [
        'id' => (int)$item['id'],
        'qty_delta' => $qtyDelta,
        'amount_delta' => $amountDelta,
        'status' => $status,
    ];
}

$finalStatus = invoiceStatus(
    $counts,
    (float)($invoice['total_amount'] ?? 0.0),
    $poTotal
);
$storedStatus = INVOICE_STATUS[$finalStatus] ?? 'unmatched';
// Audit log for match status change
error_log('three_way_match: match_status_changed invoice=' . $singleInvoiceId . ' status=' . $finalStatus);
$paymentReleased = false;

if ($dryRun) {
    echo "  #{$singleInvoiceId}: {$finalStatus} (DRY-RUN, no DB writes)\n";
} else {
    $pdo->beginTransaction();
    try {
        foreach ($itemResults as $result) {
            $updateItem->execute([
                (int)round($result['qty_delta']),
                round($result['amount_delta'], 2),
                $result['status'],
                $result['id'],
            ]);
        }

        $updateHeader->execute([$storedStatus, $singleInvoiceId]);

        if ($finalStatus === 'matched') {
            $releasePayment->execute([PAYMENT_RELEASED, $singleInvoiceId, PAYMENT_PENDING]);
            if ($releasePayment->rowCount() > 0) {
                $payStmt = $pdo->prepare(
                    'INSERT INTO payments (invoice_id, amount, amount_currency, payment_date, payment_method, reference) VALUES (?, ?, ?, NOW(), ?, ?)'
                );
                $payStmt->execute([
                    $singleInvoiceId,
                    (float)($invoice['total_amount'] ?? 0.0),
                    $invoice['total_currency'] ?? 'TRY',
                    'bank_transfer',
                    '',
                ]);
                $paymentReleased = true;
                if (function_exists('resolveNotifications')) {
                    resolveNotifications($pdo, 'invoice', $singleInvoiceId);
                }
            }

            $pdo->commit();

// Audit log for payment release
@error_log('three_way_match: payment_released');

            // Per-invoice header line, matching the --dry-run detail.
            echo "  #{$singleInvoiceId}: {$finalStatus} ({$storedStatus})\n";
        } else {
            $pdo->commit();
            echo "  #{$singleInvoiceId}: {$finalStatus} ({$storedStatus})\n";
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "  #{$singleInvoiceId}: hata, değişikler geri alındı: " . $e->getMessage() . "\n");
        exit(1);
    }

    echo "  Ödeme: " . ($paymentReleased ? 'serbest bırakıldı' : 'serbest bırakılmadı') . "\n";
}

echo "\n=== ÖZET ===\n";
echo "İşlenen fatura: " . count($items) . "\n";
echo "Kalem: matched=" . $counts['matched']
    . ", partial=" . $counts['partial']
    . ", overpayment=" . $counts['overpayment']
    . ", unmatched=" . $counts['unmatched'] . "\n";
echo "Toleranslar: miktar ≤ %" . QTY_TOLERANCE_PCT
    . ", tutar ≤ %" . AMT_TOLERANCE_PCT
    . ", fazla ödeme ≥ %" . OVERPAYMENT_PCT . "\n";
exit(0);
<?php
/** 
 * Proars CRM - Duplicate Supplier Invoice Detection
 * 
 * Taraması: Aynı tedarikçi'den aynı dönemdeki/ynı miktarda fatura tespit eder.
 * Risk: Farklı faturaları aynı şirketten aynı tutar/periyotta görmek,
 *        ödeme dolantesi veya yanlış teslim riskini artırır.
 * 
 * Kullanım:
 *   php crm/modules/purchase/workflow/duplicate_invoice_check.php
 *   php crm/modules/purchase/workflow/duplicate_invoice_check.php --dry-run
 */

error_reporting(E_ALL);
ini_set("display_errors", "1");

$cliMode = PHP_SAPI === 'cli';
$CRM_ROOT = dirname(__DIR__, 3);

if ($cliMode) {
    $localConfig = $CRM_ROOT . '/config/local.php';
    if (is_file($localConfig)) {
        require_once $localConfig;
    }
    require_once $CRM_ROOT . '/config/database.php';
    require_once $CRM_ROOT . '/includes/functions.php';
    require_once $CRM_ROOT . '/includes/audit.php';
}

$pdo = getDBConnection();

$argv = $argv ?? [];
$dryRun = in_array('--dry-run', $argv, true);
$verbose = in_array('--verbose', $argv, true);

echo "=== DUPLICATE SUPPLIER INVOICE DETECTION ===\n\n";

// Fetch invoices with supplier via purchase_orders
$stmt = $pdo->query("
    SELECT i.id, i.invoice_no, i.total_amount, i.issue_date,
           i.due_date, po.supplier_name, po.currency
    FROM invoices i
    JOIN purchase_orders po ON i.po_id = po.id
    WHERE i.po_id IS NOT NULL
    ORDER BY po.supplier_name, i.issue_date
");

$allInvoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($verbose) {
    echo "Toplam fatura: " . count($allInvoices) . "\n";
}

// Group by supplier_name
$bySupplier = [];
foreach ($allInvoices as $inv) {
    $supplier = $inv['supplier_name'];
    if (!isset($bySupplier[$supplier])) {
        $bySupplier[$supplier] = [];
    }
    $bySupplier[$supplier][] = $inv;
}

$flags = [];

foreach ($bySupplier as $supplier => $invoices) {
    if (count($invoices) < 2) {
        if ($verbose) {
            echo "  $supplier: " . count($invoices) . " fatura (tek, kontrol atlandı)\n";
        }
        continue;
    }

    // Sort by issue_date
    usort($invoices, function($a, $b) {
        return strtotime($a['issue_date']) <=> strtotime($b['issue_date']);
    });

    // Check for same-amount invoices within 30 days
    $sameAmountPairs = [];
    $sameDatePairs = [];

    for ($i = 0; $i < count($invoices); $i++) {
        for ($j = $i + 1; $j < count($invoices); $j++) {
            $invA = $invoices[$i];
            $invB = $invoices[$j];

            $amountDiff = abs((float)$invA['total_amount'] - (float)$invB['total_amount']);
            $amountSame = $amountDiff < 0.01; // Exact match threshold

            $dateDiff = abs(strtotime($invA['issue_date']) - strtotime($invB['issue_date'])) / 86400;
            $dateWithin30 = $dateDiff <= 30;

            if ($amountSame && $dateWithin30) {
                $sameAmountPairs[] = [
                    'invoice_a' => $invA['invoice_no'] . ' (' . $invA['total_amount'] . ' ' . $invA['currency'] . ', ' . $invA['issue_date'] . ')',
                    'invoice_b' => $invB['invoice_no'] . ' (' . $invB['total_amount'] . ' ' . $invB['currency'] . ', ' . $invB['issue_date'] . ')',
                    'amount' => $invA['total_amount'],
                    'currency' => $invA['currency'],
                    'date_a' => $invA['issue_date'],
                    'date_b' => $invB['issue_date'],
                    'days_between' => round($dateDiff),
                ];
            }

            if ($dateWithin30 && !$amountSame) {
                $sameDatePairs[] = [
                    'invoice_a' => $invA['invoice_no'] . ' (' . $invA['total_amount'] . ' ' . $invA['currency'] . ', ' . $invA['issue_date'] . ')',
                    'invoice_b' => $invB['invoice_no'] . ' (' . $invB['total_amount'] . ' ' . $invB['currency'] . ', ' . $invB['issue_date'] . ')',
                    'amount_a' => $invA['total_amount'],
                    'amount_b' => $invB['total_amount'],
                    'date_a' => $invA['issue_date'],
                    'date_b' => $invB['issue_date'],
                    'days_between' => round($dateDiff),
                    'amount_diff' => number_format($amountDiff, 2),
                ];
            }
        }
    }

    // Report
    $reportLine = "  [$supplier]: " . count($invoices) . " fatura";

    if (count($sameAmountPairs) > 0) {
        $reportLine .= " - AYRICA EŞ MİKTAR (same amount within 30 days): " . count($sameAmountPairs);
        foreach ($sameAmountPairs as $pair) {
            $flags[] = [
                'type' => 'duplicate_amount_date',
                'supplier' => $supplier,
                'invoice_a' => $pair['invoice_a'],
                'invoice_b' => $pair['invoice_b'],
                'amount' => $pair['amount'],
                'currency' => $pair['currency'],
                'days_between' => $pair['days_between'],
            ];
        }
    }

    if (count($sameDatePairs) > 0 && !$sameAmountPairs) {
        $reportLine .= " - AYRICA AYNİ TARİH (same date, different amount): " . count($sameDatePairs);
        foreach ($sameDatePairs as $pair) {
            $flags[] = [
                'type' => 'same_date_different_amount',
                'supplier' => $supplier,
                'invoice_a' => $pair['invoice_a'],
                'invoice_b' => $pair['invoice_b'],
                'amount_diff' => $pair['amount_diff'],
                'days_between' => $pair['days_between'],
            ];
        }
    }

    if ($verbose) {
        echo $reportLine . "\n";
    } else {
        echo $reportLine . "\n";
    }
}

// Summary
echo "\n=== ÖZET ===\n";
echo "Taramanız tamamlandı.\n";

if (count($flags) > 0) {
    echo "⚠️  UYARI: " . count($flags) . " potential duplicate/near-duplicate tespit edildi.\n";
    echo "\nDetaylar:\n";
    foreach ($flags as $flag) {
        echo "- {$flag['type']}: {$flag['supplier']}\n";
        if ($flag['type'] === 'duplicate_amount_date') {
            echo "  {$flag['invoice_a']}\n";
            echo "  {$flag['invoice_b']}\n";
            echo "  Miktar: {$flag['amount']} {$flag['currency']}\n";
            echo "  Gün arası: {$flag['days_between']} gün\n";
        } elseif ($flag['type'] === 'same_date_different_amount') {
            echo "  {$flag['invoice_a']}\n";
            echo "  {$flag['invoice_b']}\n";
            echo "  Fark: {$flag['amount_diff']}\n";
            echo "  Gün arası: {$flag['days_between']} gün\n";
        }
    }
    echo "\nÖneri: Bu faturaları manuel olarak kontrol edin. Ödemeler önce üç yönlü mutabakat (three_way_match.php) ile doğrulanmalıdır.\n";
    exit(1);
} else {
    echo "✓  Aynı miktar/ Tarih çakışması tespit edilmedi.\n";
    exit(0);
}
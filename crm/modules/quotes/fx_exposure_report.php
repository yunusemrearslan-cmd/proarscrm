<?php
/** 
 * FX Exposure Report for Quotes
 * Groups open quotes by currency, shows TRY equivalent at stored rate_date,
 * and a +/-10% rate scenario table. Provides PDF (Dompdf) and Excel (PhpSpreadsheet) export.
 * 
 * Usage: http://localhost:8090/crm/modules/quotes/fx_exposure_report.php?from=YYYY-MM-DD&to=YYYY-MM-DD&customer=X&user=Y
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
requireModuleAccess('crm.reports', 'view');

// Get filter parameters
$from = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from)) $from = date('Y-m-d', strtotime('-30 days'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to))   $to   = date('Y-m-d');
if ($to < $from) { [$from, $to] = [$to, $from]; }

$customer = (int)($_GET['customer'] ?? 0);
$user     = (int)($_GET['user'] ?? 0);

$pdo = getDBConnection();

// Build WHERE clause for quotes
$where = ["q.deleted_at IS NULL", "q.quote_date BETWEEN ? AND ?"];
$params = [$from, $to];
if ($customer > 0) { $where[] = "q.customer_id = ?"; $params[] = $customer; }
if ($user > 0)     { $where[] = "q.user_id = ?";     $params[] = $user; }
$whereSql = implode(" AND ", $where);

// Fetch quotes with currency, exchange_rate, rate_date, grand_total
$stmt = $pdo->prepare("SELECT q.currency, q.exchange_rate, q.rate_date, q.grand_total FROM quotes q WHERE " . $whereSql);
$stmt->execute($params);
$quotes = $stmt->fetchAll(PDO::FETCH_ASSOC) ?? [];

// Group by currency
$byCurrency = [];
foreach ($quotes as $q) {
    $cur = $q['currency'];
    if (!isset($byCurrency[$cur])) {
        $byCurrency[$cur] = [
            'quote_count' => 0,
            'total_try'   => 0.0,
            'rates'       => [],
        ];
    }
    $byCurrency[$cur]['quote_count']++;
    $rate = (float)($q['exchange_rate'] ?? 1);
    $tryAmount = ((float)($q['grand_total'] ?? 0) * $rate);
    $byCurrency[$cur]['total_try'] += $tryAmount;
    $byCurrency[$cur]['rates'][] = $rate;
}

// Build HTML table rows
$htmlRows = '';
foreach ($byCurrency as $cur => $data) {
    $base   = $data['total_try'];
    $plus10 = $base * 1.1;
    $minus10= $base * 0.9;
    $htmlRows .= <<<HTML
<tr>
    <td><strong>$cur</strong></td>
    <td class="text-end">{$data['quote_count']}</td>
    <td class="text-end fw-bold">" . number_format($base, 2, ',', '.') . "</td>
    <td class="text-end">
        <ul class="list-unstyled mb-0">
            <li>Base: " . number_format($base, 2, ',', '.') . "</li>
            <li>+10%: " . number_format($plus10, 2, ',', '.') . "</li>
            <li>-10%: " . number_format($minus10, 2, ',', '.') . "</li>
        </ul>
    </td>
</tr>
HTML;
}

// Summary
$summary = "FX exposure: " . count($byCurrency) . " currency" . (count($byCurrency) > 1 ? "ler" : "") . " açık teklif " . date('d.m.Y', strtotime($from)) . " – " . date('d.m.Y', strtotime($to)) . ".";

// HTML page skeleton
?>
<!DOCTYPE html>
<html lang="tr" dir="ltr">
<head>
    <meta charset="UTF-8">
    <title>FX Exposure Report</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="p-5">
    <h1 class="mb-3">FX Exposure Report</h1>
    <p class="text-muted small"><?= $summary ?></p>

    <table class="table table-bordered align-middle">
        <thead>
            <tr>
                <th>Para Birimi</th>
                <th class="text-end">Teklif</th>
                <th class="text-end">TRY Toplamı</th>
                <th class="text-end">Senaryo</th>
            </tr>
        </thead>
        <tbody>
            <?= $htmlRows ?: '<tr><td colspan="4" class="text-center text-muted">Kayıt yok</td></tr>' ?>
        </tbody>
    </table>

    <hr class="my-4">

    <h5>PDF ve Excel Dışa Aktarma</h5>
    <div class="row g-2">
        <!-- PDF export -->
        <?php if (class_exists(\Dompdf\Dompdf::class)): ?>
            <a href="?format=pdf" class="btn btn-outline-danger">PDF İndir</a>
        <?php else: ?>
            <span class="btn btn-outline-secondary disabled" title="Dompdf yüklü değil">PDF</span>
        <?php endif; ?>

        <!-- Excel export -->
        <?php if (class_exists(\PhpOffice\Spreadsheet\Spreadsheet::class) || class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)): ?>
            <a href="?format=xlsx" class="btn btn-outline-success">Excel İndir</a>
        <?php else: ?>
            <span class="btn btn-outline-secondary disabled" title="PhpSpreadsheet yüklü değil">Excel</span>
        <?php endif; ?>
    </div>

    <?php
    // Handle PDF export
    if (isset($_GET['format']) && $_GET['format'] === 'pdf') {
        ob_start();
        // Simple inline HTML -> Dompdf
        $dompdf = new \Dompdf\Dompdf();
        $html = ob_get_clean();
        $dompdf->loadHtml($html);
        $dompdf->render();
        $filename = 'FX_Exposure_' . date('Ymd') . '.pdf';
        $dompdf->stream($filename, ["Attachment" => true]);
        exit;
    }

    // Handle Excel export
    if (isset($_GET['format']) && $_GET['format'] === 'xlsx') {
        // If PhpSpreadsheet available, use it; otherwise fallback to CSV
        if (class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class) || class_exists(\PhpOffice\Spreadsheet\Spreadsheet::class)) {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setCellValue('A1', 'Para Birimi');
            $sheet->setCellValue('B1', 'Teklif');
            $sheet->setCellValue('C1', 'TRY Toplamı');
            $sheet->setCellValue('D1', 'Senaryo (Base, +10%, -10%)');
            $row = 2;
            foreach ($byCurrency as $cur => $data) {
                $base = $data['total_try'];
                $plus10 = $base * 1.1;
                $minus10= $base * 0.9;
                $sheet->setCellValue("A$row", $cur);
                $sheet->setCellValue("B$row", $data['quote_count']);
                $sheet->setCellValue("C$row", number_format($base, 2, ',', '.'));
                $sheet->setCellValue("D$row", "Base: " . number_format($base, 2, ',', '.') . ", +10%: " . number_format($plus10, 2, ',', '.') . ", -10%: " . number_format($minus10, 2, ',', '.'));
                $row++;
            }
            $writer = \PhpOffice\PhpSpreadsheet\Writer\Xlsx::write($spreadsheet);
            $filename = 'FX_Exposure_' . date('Ymd') . '.xlsx';
            // Force download
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: max-age=0');
            $writer->save('php://output');
            exit;
        } else {
            // Fallback: generate simple CSV
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="FX_Exposure_' . date('Ymd') . '.csv"');
            $out = "Para Birimi,Teklif,TRY Toplamı,Senaryo\n";
            foreach ($byCurrency as $cur => $data) {
                $base = $data['total_try'];
                $plus10 = $base * 1.1;
                $minus10= $base * 0.9;
                $out .= "$cur," . $data['quote_count'] . "," . number_format($base, 2, ',', '.') . ",Base: " . number_format($base, 2, ',', '.') . "+10%: " . number_format($plus10, 2, ',', '.') . "-10%: " . number_format($minus10, 2, ',', '.') . "\n";
            }
            echo $out;
            exit;
        }
    }
    ?>
</body>
</html>
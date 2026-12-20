<?php
/**
 * FX Exposure Report for Contracts
 * Groups open contracts by currency and shows a +/-10% amount scenario table.
 * Provides PDF (Dompdf) and Excel (PhpSpreadsheet) export.
 *
 * Usage: http://localhost:8001/crm/modules/contracts/fx_exposure_report.php?from=YYYY-MM-DD&to=YYYY-MM-DD&customer=X&user=Y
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

// Build WHERE clause for active contracts ending in the selected range
$where = ["c.status = 'active'", "c.end_date BETWEEN ? AND ?"];
$params = [$from, $to];
if ($customer > 0) { $where[] = "c.customer_id = ?"; $params[] = $customer; }
if ($user > 0)     { $where[] = "c.created_by = ?";  $params[] = $user; }
$whereSql = implode(" AND ", $where);

// Fetch contracts with currency and amount
$stmt = $pdo->prepare("SELECT c.currency, c.amount FROM contracts c WHERE " . $whereSql);
$stmt->execute($params);
$contracts = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

// Group by currency
$byCurrency = [];
foreach ($contracts as $c) {
    $cur = (string)$c['currency'];
    if (!isset($byCurrency[$cur])) {
        $byCurrency[$cur] = [
            'contract_count' => 0,
            'total'          => 0.0,
        ];
    }
    $byCurrency[$cur]['contract_count']++;
    $byCurrency[$cur]['total'] += (float)$c['amount'];
}

// Build HTML table rows
$rowsHtml = '';
foreach ($byCurrency as $cur => $data) {
    $base    = $data['total'];
    $plus10  = $base * 1.1;
    $minus10 = $base * 0.9;
    $count   = (int)$data['contract_count'];
    $rowsHtml .= '<tr>'
        . '<td><strong>' . e($cur) . '</strong></td>'
        . '<td class="text-end">' . $count . '</td>'
        . '<td class="text-end fw-bold">' . number_format($base, 2, ',', '.') . '</td>'
        . '<td class="text-end">Base: ' . number_format($base, 2, ',', '.')
        . ' · +10%: ' . number_format($plus10, 2, ',', '.')
        . ' · -10%: ' . number_format($minus10, 2, ',', '.') . '</td>'
        . '</tr>';
}

$summary = 'FX exposure: ' . count($byCurrency) . ' para birimi · '
    . date('d.m.Y', strtotime($from)) . ' – ' . date('d.m.Y', strtotime($to))
    . ' aralığında biten açık kontratlar.';

// Export handlers (before any HTML output)
if (isset($_GET['format']) && $_GET['format'] === 'xlsx') {
    if (class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A1', 'Para Birimi');
        $sheet->setCellValue('B1', 'Kontrat');
        $sheet->setCellValue('C1', 'Toplam');
        $sheet->setCellValue('D1', 'Senaryo (Base, +10%, -10%)');
        $row = 2;
        foreach ($byCurrency as $cur => $data) {
            $base = $data['total'];
            $sheet->setCellValue('A' . $row, $cur);
            $sheet->setCellValue('B' . $row, $data['contract_count']);
            $sheet->setCellValue('C' . $row, $base);
            $sheet->setCellValue('D' . $row, 'Base: ' . number_format($base, 2, ',', '.')
                . ', +10%: ' . number_format($base * 1.1, 2, ',', '.')
                . ', -10%: ' . number_format($base * 0.9, 2, ',', '.'));
            $row++;
        }
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="FX_Exposure_Contracts_' . date('Ymd') . '.xlsx"');
        header('Cache-Control: max-age=0');
        $writer->save('php://output');
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="FX_Exposure_Contracts_' . date('Ymd') . '.csv"');
    echo "Para Birimi,Kontrat,Toplam,Senaryo\n";
    foreach ($byCurrency as $cur => $data) {
        $base = $data['total'];
        echo $cur . ',' . $data['contract_count'] . ',' . number_format($base, 2, ',', '.')
            . ',Base: ' . number_format($base, 2, ',', '.')
            . ' +10%: ' . number_format($base * 1.1, 2, ',', '.')
            . ' -10%: ' . number_format($base * 0.9, 2, ',', '.') . "\n";
    }
    exit;
}

$tableHtml = '<table class="table table-bordered align-middle">'
    . '<thead><tr><th>Para Birimi</th><th class="text-end">Kontrat</th>'
    . '<th class="text-end">Toplam</th><th class="text-end">Senaryo</th></tr></thead>'
    . '<tbody>' . ($rowsHtml ?: '<tr><td colspan="4" class="text-center text-muted">Kayıt yok</td></tr>') . '</tbody></table>';

if (isset($_GET['format']) && $_GET['format'] === 'pdf') {
    if (class_exists(\Dompdf\Dompdf::class)) {
        $html = '<!DOCTYPE html><html lang="tr"><head><meta charset="UTF-8"><title>FX Exposure</title></head><body>'
            . '<h1>FX Exposure Report (Contracts)</h1><p>' . e($summary) . '</p>' . $tableHtml . '</body></html>';
        $dompdf = new \Dompdf\Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->render();
        $dompdf->stream('FX_Exposure_Contracts_' . date('Ymd') . '.pdf', ['Attachment' => true]);
        exit;
    }
    http_response_code(501);
    exit('Dompdf yüklü değil.');
}
?>
<!DOCTYPE html>
<html lang="tr" dir="ltr">
<head>
    <meta charset="UTF-8">
    <title>FX Exposure Report (Contracts)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="p-5">
    <h1 class="mb-3">FX Exposure Report (Contracts)</h1>
    <p class="text-muted small"><?= e($summary) ?></p>

    <?= $tableHtml ?>

    <hr class="my-4">

    <h5>PDF ve Excel Dışa Aktarma</h5>
    <div class="row g-2">
        <?php if (class_exists(\Dompdf\Dompdf::class)): ?>
            <a href="?format=pdf&amp;from=<?= e($from) ?>&amp;to=<?= e($to) ?>&amp;customer=<?= (int)$customer ?>&amp;user=<?= (int)$user ?>" class="btn btn-outline-danger">PDF İndir</a>
        <?php else: ?>
            <span class="btn btn-outline-secondary disabled" title="Dompdf yüklü değil">PDF</span>
        <?php endif; ?>

        <?php if (class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)): ?>
            <a href="?format=xlsx&amp;from=<?= e($from) ?>&amp;to=<?= e($to) ?>&amp;customer=<?= (int)$customer ?>&amp;user=<?= (int)$user ?>" class="btn btn-outline-success">Excel İndir</a>
        <?php else: ?>
            <a href="?format=xlsx&amp;from=<?= e($from) ?>&amp;to=<?= e($to) ?>&amp;customer=<?= (int)$customer ?>&amp;user=<?= (int)$user ?>" class="btn btn-outline-success">CSV İndir</a>
        <?php endif; ?>
    </div>
</body>
</html>

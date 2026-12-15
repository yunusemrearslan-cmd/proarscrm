<?php
/**
 * Proars CRM - Three-way matching results CSV export.
 *
 * Exports invoice lines with their PO line, ordered and invoiced values,
 * variances, and match status. Uses the shared report export helper so the
 * file has the same UTF-8 BOM and semicolon format as other CSV exports.
 */

$CRM_ROOT = dirname(__DIR__, 3);
require_once $CRM_ROOT . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();

$statusFilter = trim((string)($_GET['match_status'] ?? ''));
$allowedStatuses = ['matched', 'partial', 'unmatched', 'overpayment'];
$where = '';
$params = [];
if (in_array($statusFilter, $allowedStatuses, true)) {
    $where = ' AND ii.match_status = ?';
    $params[] = $statusFilter;
}

$stmt = $pdo->prepare("
    SELECT i.invoice_no,
           po.po_no,
           ii.product_name,
           ii.stock_code,
           ii.ordered_quantity,
           ii.invoiced_quantity,
           ii.ordered_line_total,
           ii.invoiced_line_total,
           ii.quantity_variance,
           ii.amount_variance,
           ii.match_status,
           COALESCE(ii.invoiced_currency, ii.ordered_currency, po.currency, 'TRY') AS currency
    FROM invoice_items ii
    JOIN invoices i ON i.id = ii.invoice_id
    JOIN purchase_orders po ON po.id = i.po_id
    WHERE i.po_id IS NOT NULL
    {$where}
    ORDER BY i.issue_date DESC, i.id DESC, ii.id
");
$stmt->execute($params);
$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

$rows = [];
foreach ($results as $row) {
    $item = (string)$row['product_name'];
    if (($row['stock_code'] ?? '') !== '') {
        $item .= ' (' . $row['stock_code'] . ')';
    }

    $rows[] = [
        (string)$row['invoice_no'],
        (string)$row['po_no'],
        $item,
        (string)(int)$row['ordered_quantity'],
        (string)(int)$row['invoiced_quantity'],
        number_format((float)$row['ordered_line_total'], 2, ',', ''),
        number_format((float)$row['invoiced_line_total'], 2, ',', ''),
        (string)(int)$row['quantity_variance'],
        number_format((float)$row['amount_variance'], 2, ',', ''),
        (string)($row['match_status'] ?? ''),
        (string)$row['currency'],
    ];
}

$subtitle = $statusFilter !== '' && in_array($statusFilter, $allowedStatuses, true)
    ? 'Durum: ' . $statusFilter
    : 'Tüm fatura kalemleri';

$meta = [
    'title' => 'Üç Yönlü Mutabakat',
    'subtitle' => $subtitle,
    'brand' => APP_BRAND,
    'filename' => 'Proars-Uc-Yonlu-Mutabakat_' . date('Y-m-d_His') . '.csv',
];

$sections = [[
    'title' => 'Eşleşme Sonuçları',
    'headers' => [
        'Fatura No',
        'PO No',
        'Kalem',
        'Sipariş Miktarı',
        'Fatura Miktarı',
        'Sipariş Tutarı',
        'Fatura Tutarı',
        'Miktar Farkı',
        'Tutar Farkı',
        'Eşleşme Durumu',
        'Para Birimi',
    ],
    'align' => ['l', 'l', 'l', 'r', 'r', 'r', 'r', 'r', 'r', 'l', 'l'],
    'rows' => $rows,
    'empty' => 'Eşleşme kaydı bulunamadı',
]];

streamReportExport('csv', $meta, $sections);

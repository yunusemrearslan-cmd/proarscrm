<?php
/**
 * Proars CRM - Rapor dışa aktarma (PDF / Excel-CSV)
 * Ekrandaki filtreler (from, to, customer, user) korunur.
 *   reports_export.php?format=pdf&from=...&to=...&customer=...&user=...
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();
$f = reportFilters($_GET);
$format = ($_GET['format'] ?? 'pdf') === 'csv' ? 'csv' : 'pdf';

$crm = buildCrmReportData($pdo, $f);
$itsm = buildItsmReportData($pdo, $f);
$canViewCosts = canViewCosts();

$statusLabels = reportTicketStatusLabels();
$priorityLabels = reportTicketPriorityLabels();

$sections = [];

$sections[] = [
    'title' => 'Özet göstergeler',
    'headers' => ['Gösterge', 'Değer'],
    'align' => ['l', 'r'],
    'rows' => [
        ['Teklif sayısı (aralık)', (string)(int)$crm['quoteStats']['cnt']],
        ['Onaylı teklif', (string)(int)$crm['quoteStats']['approved']],
        ['Açık çağrı (aralık)', (string)(int)$itsm['open']],
        ['SLA ihlali', (string)(int)$itsm['breached']],
        ['Çözülen çağrı', (string)(int)$itsm['resolved']],
        ['Ortalama çözüm süresi', $itsm['avg_hours'] !== null ? $itsm['avg_hours'] . ' saat' : '-'],
        ['Müşteri sayısı (portföy)', (string)(int)$crm['customerCount']],
        ['Aktif ürün (portföy)', (string)(int)$crm['productCount']],
    ],
];

$sections[] = [
    'title' => 'Çağrı detay listesi',
    'headers' => ['Çağrı No', 'Müşteri', 'Konu', 'Öncelik', 'Durum', 'Atanan Kişi', 'Açılış Tarihi', 'Çözüm Tarihi'],
    'align' => ['l', 'l', 'l', 'r', 'r', 'l', 'l', 'l'],
    'rows' => buildCallDetailData($pdo, $f)['rows'],
];

$currencyRows = [];
foreach ($crm['quoteCurrencies'] as $row) {
    $currencyRows[] = [$row['currency'], (string)(int)$row['cnt'], formatMoney((float)$row['total'], $row['currency'])];
}
$sections[] = [
    'title' => 'Teklif hacmi (para birimi bazında)',
    'headers' => ['Para birimi', 'Teklif', 'Toplam'],
    'align' => ['l', 'r', 'r'],
    'rows' => $currencyRows,
];

$monthlyRows = [];
foreach ($crm['monthlyQuotes'] as $row) {
    $rate = (int)$row['cnt'] > 0 ? round((int)$row['approved'] / (int)$row['cnt'] * 100) : 0;
    $monthlyRows[] = [
        date('m.Y', strtotime($row['ym'] . '-01')),
        (string)(int)$row['cnt'],
        (string)(int)$row['approved'],
        $rate . '%',
    ];
}
$sections[] = [
    'title' => 'Aylık teklif trendi',
    'headers' => ['Ay', 'Teklif', 'Onaylı', 'Dönüşüm'],
    'align' => ['l', 'r', 'r', 'r'],
    'rows' => $monthlyRows,
];

$topCustomerRows = [];
foreach ($crm['topCustomers'] as $row) {
    $topCustomerRows[] = [reportCustomerLabel($row), (string)(int)$row['cnt'], formatMoney((float)$row['total'], $row['currency'])];
}
$sections[] = [
    'title' => 'En yüksek teklif hacimli müşteriler',
    'headers' => ['Müşteri', 'Teklif', 'Toplam'],
    'align' => ['l', 'r', 'r'],
    'rows' => $topCustomerRows,
];

$ownerRows = [];
foreach ($crm['quoteOwners'] as $row) {
    $ownerRows[] = [$row['full_name'], (string)(int)$row['cnt'], formatMoney((float)$row['total'], $row['currency'])];
}
$sections[] = [
    'title' => 'Kullanıcı bazlı teklif',
    'headers' => ['Kullanıcı', 'Teklif', 'Toplam'],
    'align' => ['l', 'r', 'r'],
    'rows' => $ownerRows,
];

if ($canViewCosts) {
    $margin = buildMarginReportData($pdo, $f);

    $productMarginRows = [];
    foreach ($margin['products'] as $row) {
        $productLabel = $row['product_name'];
        if ($row['stock_code'] !== '') {
            $productLabel .= ' (' . $row['stock_code'] . ')';
        }
        $productMarginRows[] = [
            $productLabel,
            $row['currency'],
            number_format($row['quantity'], 2, ',', ''),
            formatMoney($row['net_revenue'], $row['currency']),
            formatMoney($row['cost'], $row['currency']),
            formatMoney($row['gross_profit'], $row['currency']),
            formatMarginPercent($row['margin_pct']),
        ];
    }
    $sections[] = [
        'title' => 'Ürün bazlı kâr marjı (onaylı teklifler)',
        'headers' => ['Ürün', 'Para Birimi', 'Miktar', 'Net Satış (KDV hariç)', 'Maliyet', 'Brüt Kâr', 'Marj'],
        'align' => ['l', 'l', 'r', 'r', 'r', 'r', 'r'],
        'rows' => $productMarginRows,
    ];

    $customerMarginRows = [];
    foreach ($margin['customers'] as $row) {
        $customerMarginRows[] = [
            reportCustomerLabel($row['customer']),
            $row['currency'],
            (string)(int)$row['quote_count'],
            formatMoney($row['net_revenue'], $row['currency']),
            formatMoney($row['cost'], $row['currency']),
            formatMoney($row['gross_profit'], $row['currency']),
            formatMarginPercent($row['margin_pct']),
        ];
    }
    $sections[] = [
        'title' => 'Müşteri bazlı kâr marjı (onaylı teklifler)',
        'headers' => ['Müşteri', 'Para Birimi', 'Teklif', 'Net Satış (KDV hariç)', 'Maliyet', 'Brüt Kâr', 'Marj'],
        'align' => ['l', 'l', 'r', 'r', 'r', 'r', 'r'],
        'rows' => $customerMarginRows,
    ];

    $sections[] = [
        'title' => 'Maliyet notu',
        'headers' => ['Not'],
        'align' => ['l'],
        'rows' => [[
            'Net satış indirim sonrası ve KDV hariçtir. Maliyet, teklif kaydedilirken quote_items.cost_price alanına alınan anlık görüntüdür; snapshot yoksa güncel products.cost_price kullanılır. Snapshot eksik satır: ' . (int)$margin['fallback_lines'] . '.',
        ]],
    ];
}

$statusRows = [];
foreach ($itsm['by_status'] as $row) {
    $statusRows[] = [$statusLabels[$row['status']] ?? $row['status'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'IT SM durum dağılımı',
    'headers' => ['Durum', 'Çağrı'],
    'align' => ['l', 'r'],
    'rows' => $statusRows,
];

$priorityRows = [];
foreach ($itsm['by_priority'] as $row) {
    $priorityRows[] = [$priorityLabels[$row['priority']] ?? $row['priority'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Açık çağrı önceliği',
    'headers' => ['Öncelik', 'Açık çağrı'],
    'align' => ['l', 'r'],
    'rows' => $priorityRows,
];

$openCustomerRows = [];
foreach ($itsm['open_by_customer'] as $row) {
    $openCustomerRows[] = [reportCustomerLabel($row), (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Müşteri bazlı açık çağrılar',
    'headers' => ['Müşteri', 'Açık çağrı'],
    'align' => ['l', 'r'],
    'rows' => $openCustomerRows,
];

$workloadRows = [];
foreach ($itsm['open_workload'] as $row) {
    $workloadRows[] = [$row['full_name'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Teknisyen yükü (açık işler)',
    'headers' => ['Kullanıcı', 'Açık çağrı'],
    'align' => ['l', 'r'],
    'rows' => $workloadRows,
];

$suffix = $f['from'] . '_' . $f['to'];
$meta = [
    'title' => 'CRM + IT SM Raporu',
    'subtitle' => reportFilterSummary($pdo, $f),
    'brand' => APP_BRAND,
    'filename' => 'Proars-Rapor_' . $suffix . ($format === 'csv' ? '.csv' : '.pdf'),
];

streamReportExport($format, $meta, $sections);

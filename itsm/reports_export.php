<?php
/**
 * Proars IT SM - Servis raporu dışa aktarma (PDF / Excel-CSV)
 * Ekrandaki filtreler (from, to, customer, user) korunur.
 *   reports_export.php?format=pdf&from=...&to=...&customer=...&user=...
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();
$f = reportFilters($_GET);
$format = ($_GET['format'] ?? 'pdf') === 'csv' ? 'csv' : 'pdf';

$itsm = buildItsmReportData($pdo, $f);

$statusLabels = reportTicketStatusLabels();
$priorityLabels = reportTicketPriorityLabels();
$channelLabels = reportTicketChannelLabels();

$sections = [];

$sections[] = [
    'title' => 'Özet göstergeler',
    'headers' => ['Gösterge', 'Değer'],
    'align' => ['l', 'r'],
    'rows' => [
        ['Çağrı sayısı (aralık)', (string)(int)$itsm['total']],
        ['Hâlâ açık', (string)(int)$itsm['open']],
        ['Çözülen', (string)(int)$itsm['resolved']],
        ['SLA uyumu', $itsm['sla_rate'] !== null ? $itsm['sla_rate'] . '%' : '-'],
        ['SLA ihlali', (string)(int)$itsm['breached']],
        ['Ortalama çözüm süresi', $itsm['avg_hours'] !== null ? $itsm['avg_hours'] . ' saat' : '-'],
        ['Ortalama ilk yanıt', $itsm['avg_response_hours'] !== null ? $itsm['avg_response_hours'] . ' saat' : '-'],
    ],
];

$statusRows = [];
foreach ($itsm['by_status'] as $row) {
    $statusRows[] = [$statusLabels[$row['status']] ?? $row['status'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Durum dağılımı',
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

$categoryRows = [];
foreach ($itsm['by_category'] as $row) {
    $categoryRows[] = [$row['name'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Kategori dağılımı',
    'headers' => ['Kategori', 'Çağrı'],
    'align' => ['l', 'r'],
    'rows' => $categoryRows,
];

$channelRows = [];
foreach ($itsm['by_channel'] as $row) {
    $channelRows[] = [$channelLabels[$row['channel']] ?? $row['channel'], (string)(int)$row['cnt']];
}
$sections[] = [
    'title' => 'Kanal dağılımı',
    'headers' => ['Kanal', 'Çağrı'],
    'align' => ['l', 'r'],
    'rows' => $channelRows,
];

$customerRows = [];
foreach ($itsm['by_customer'] as $row) {
    $customerRows[] = [reportCustomerLabel($row), (string)(int)$row['cnt'], (string)(int)$row['breached']];
}
$sections[] = [
    'title' => 'Müşteri bazlı çağrılar',
    'headers' => ['Müşteri', 'Çağrı', 'SLA ihlali'],
    'align' => ['l', 'r', 'r'],
    'rows' => $customerRows,
];

$assigneeRows = [];
foreach ($itsm['by_assignee'] as $row) {
    $assigneeRows[] = [$row['name'], (string)(int)$row['cnt'], (string)(int)$row['resolved']];
}
$sections[] = [
    'title' => 'Kullanıcı / teknisyen performansı',
    'headers' => ['Kişi', 'Çağrı', 'Çözülen'],
    'align' => ['l', 'r', 'r'],
    'rows' => $assigneeRows,
];

$monthlyRows = [];
foreach ($itsm['monthly'] as $row) {
    $monthlyRows[] = [
        date('m.Y', strtotime($row['ym'] . '-01')),
        (string)(int)$row['cnt'],
        (string)(int)$row['resolved'],
        (string)(int)$row['breached'],
    ];
}
$sections[] = [
    'title' => 'Aylık çağrı hacmi',
    'headers' => ['Ay', 'Çağrı', 'Çözülen', 'SLA ihlali'],
    'align' => ['l', 'r', 'r', 'r'],
    'rows' => $monthlyRows,
];

$sections[] = [
    'title' => 'Çağrı detay listesi',
    'headers' => ['Çağrı No', 'Müşteri', 'Konu', 'Öncelik', 'Durum', 'Atanan Kişi', 'Açılış Tarihi', 'Çözüm Tarihi'],
    'align' => ['l', 'l', 'l', 'r', 'r', 'l', 'l', 'l'],
    'rows' => buildCallDetailData($pdo, $f)['rows'],
];

$suffix = $f['from'] . '_' . $f['to'];
$meta = [
    'title' => 'Servis Raporu',
    'subtitle' => reportFilterSummary($pdo, $f),
    'brand' => APP_BRAND,
    'filename' => 'Proars-ITSM-Rapor_' . $suffix . ($format === 'csv' ? '.csv' : '.pdf'),
];

streamReportExport($format, $meta, $sections);

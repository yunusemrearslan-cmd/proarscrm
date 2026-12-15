<?php
/**
 * Proars CRM - Teklif listesi CSV dışa aktarma
 *
 * Aktif listedeki filtreleri (q, status, deleted) korur ve tüm eşleşen
 * kayıtları includes/report_export.php formatında CSV olarak indirir.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quotes.php';
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();
$filters = buildQuoteListFilters($_GET);
$showDeleted = $filters['deleted'];
$search = $filters['search'];
$statusFilter = $filters['status'];
$statusApplied = $filters['status_applied'];
$where = $filters['where'];
$params = $filters['params'];
$canSeeCost = canViewCosts();

$profitSelect = $canSeeCost ? ', COALESCE(profit.total_profit, 0) AS total_profit' : '';
$profitJoin = $canSeeCost ? getQuoteProfitJoinSql() : '';

$stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name AS user_name
                        {$profitSelect}
                        FROM quotes q
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON q.user_id = u.id
                        {$profitJoin}
                        $where
                        ORDER BY q.created_at DESC");
$stmt->execute($params);
$quotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

$headers = ['Teklif No', 'Müşteri', 'Durum', 'Teklif Tarihi', 'Geçerlilik Tarihi', 'Sorumlu', 'Para Birimi', 'Genel Toplam', 'İkinci Toplam'];
$align = ['l', 'l', 'l', 'l', 'l', 'l', 'l', 'r', 'r'];
if ($canSeeCost) {
    $headers[] = 'Kâr';
    $align[] = 'r';
}

$rows = [];
foreach ($quotes as $q) {
    $status = QUOTE_STATUSES[$q['status']]['label'] ?? (string)$q['status'];
    $dualTotal = quoteDualTotal($q);
    $row = [
        (string)$q['quote_no'],
        getCustomerDisplayName($q),
        $status,
        formatDate($q['quote_date']),
        formatDate($q['validity_date']),
        (string)($q['user_name'] ?? '-'),
        (string)$q['currency'],
        number_format((float)$q['grand_total'], 2, ',', ''),
        $dualTotal !== null ? number_format($dualTotal, 2, ',', '') : '',
    ];
    if ($canSeeCost) {
        $row[] = number_format((float)($q['total_profit'] ?? 0), 2, ',', '');
    }
    $rows[] = $row;
}

$filterParts = [];
if ($showDeleted) {
    $filterParts[] = 'Silinen teklifler';
}
if ($statusApplied) {
    $filterParts[] = 'Durum: ' . (QUOTE_STATUSES[$statusFilter]['label'] ?? $statusFilter);
}
if ($search !== '') {
    $filterParts[] = 'Arama: ' . $search;
}

$meta = [
    'title' => 'Teklif Listesi',
    'subtitle' => $filterParts ? implode(' · ', $filterParts) : 'Tüm teklifler',
    'brand' => APP_BRAND,
    'filename' => 'Proars-Teklifler_' . date('Y-m-d_His') . '.csv',
];

$sections = [[
    'title' => 'Teklifler',
    'headers' => $headers,
    'align' => $align,
    'rows' => $rows,
    'empty' => 'Teklif bulunamadı',
]];

streamReportExport('csv', $meta, $sections);

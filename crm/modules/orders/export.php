<?php
/**
 * Proars CRM - Sipariş listesi CSV dışa aktarma
 *
 * Aktif listedeki filtreleri (status, customer, quote_id, q) korur ve tüm
 * eşleşen kayıtları includes/report_export.php formatında CSV olarak indirir.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'orders.php';
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();
$filters = buildOrderListFilters($_GET);
$statusFilter = $filters['status'];
$customerFilter = $filters['customer'];
$quoteFilter = $filters['quote_id'];
$searchRaw = $filters['search_raw'];
$where = $filters['where'];
$params = $filters['params'];

$customerName = '';
if ($customerFilter > 0) {
    $customerStmt = $pdo->prepare('SELECT company_name, first_name, last_name FROM customers WHERE id = ? AND deleted_at IS NULL');
    $customerStmt->execute([$customerFilter]);
    $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
    if ($customer) {
        $customerName = getCustomerDisplayName($customer);
    }
}

$quoteNo = '';
if ($quoteFilter > 0) {
    $quoteStmt = $pdo->prepare('SELECT quote_no FROM quotes WHERE id = ?');
    $quoteStmt->execute([$quoteFilter]);
    $quoteNo = (string)$quoteStmt->fetchColumn();
}

$sql = "SELECT o.*, q.quote_no, c.company_name, c.first_name, c.last_name, c.city,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count
        FROM orders o
        LEFT JOIN quotes q ON q.id = o.quote_id
        LEFT JOIN customers c ON c.id = o.customer_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY o.order_date DESC, o.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$rows = [];
foreach ($orders as $o) {
    $rows[] = [
        (string)$o['order_no'],
        getCustomerDisplayName($o),
        (string)($o['city'] ?? ''),
        formatDate($o['order_date']),
        (string)($o['quote_no'] ?? '-'),
        orderStatusLabel($o['status']),
        (string)(int)$o['item_count'],
        number_format((float)($o['total_amount'] ?? 0), 2, ',', ''),
        (string)($o['total_currency'] ?? 'TRY'),
    ];
}

$filterParts = [];
if ($statusFilter !== '') {
    $filterParts[] = 'Durum: ' . orderStatusLabel($statusFilter);
}
if ($customerFilter > 0) {
    $filterParts[] = 'Müşteri: ' . ($customerName !== '' ? $customerName : '#' . $customerFilter);
}
if ($quoteFilter > 0) {
    $filterParts[] = 'Teklif: ' . ($quoteNo !== '' ? $quoteNo : '#' . $quoteFilter);
}
if ($searchRaw !== '') {
    $filterParts[] = 'Arama: ' . $searchRaw;
}

$meta = [
    'title' => 'Sipariş Listesi',
    'subtitle' => $filterParts ? implode(' · ', $filterParts) : 'Tüm siparişler',
    'brand' => APP_BRAND,
    'filename' => 'Proars-Siparisler_' . date('Y-m-d_His') . '.csv',
];

$sections = [[
    'title' => 'Siparişler',
    'headers' => ['Sipariş No', 'Müşteri', 'Şehir', 'Tarih', 'Teklif No', 'Durum', 'Kalem', 'Toplam', 'Para Birimi'],
    'align' => ['l', 'l', 'l', 'l', 'l', 'l', 'r', 'r', 'l'],
    'rows' => $rows,
    'empty' => 'Sipariş bulunamadı',
]];

streamReportExport('csv', $meta, $sections);

<?php
/**
 * Geçici doğrulama betiği (salt okunur; DB'ye yazmaz).
 *
 * Pano kartlarının "Tedarikçiler — ilk 10" ve "Ürünler — ilk 10" tablolarını
 * gerçek veriyle nasıl dolduracağını gösterir. dashboard_data.php'nin
 * payload'ını ve dashboard.php'deki JS biçimlendirmesini birebir taklit eder;
 * böylece tarayıcı açmadan tutarları görebilirsiniz.
 *
 * Kullanım:
 *   /c/xampp/php/php .localphp/dash_tables.php
 *   /c/xampp/php/php .localphp/dash_tables.php received TRY Arena
 */

require __DIR__ . '/../crm/config/app.php';
require __DIR__ . '/../crm/modules/purchase/dashboard_data.php';

$pdo  = getDBConnection();
$argv = array_slice($argv, 1);
$filters = purchaseDashboardFilters([
    'status'   => $argv[0] ?? '',
    'currency' => $argv[1] ?? '',
    'supplier' => $argv[2] ?? '',
]);

$live  = (int)$pdo->query('SELECT COUNT(*) FROM purchase_orders WHERE deleted_at IS NULL')->fetchColumn();
$items = (int)$pdo->query('SELECT COUNT(*) FROM purchase_order_items')->fetchColumn();
printf("Kaynak: purchase_orders (silinmemiş) = %d, purchase_order_items = %d\n", $live, $items);
printf("Filtre: durum='%s' PB='%s' tedarikçi='%s'\n\n",
    $filters['status'], $filters['currency'], $filters['supplier']);

$data = purchaseDashboardPayload($pdo, $filters['status'], $filters['currency'], $filters['supplier']);

$money = static function ($n, string $cur = ''): string {
    if ($n === null || $n === '') { return '-'; }
    $neg = $n < 0;
    $val = number_format(abs((float)$n), 2, ',', '.');
    return ($neg ? '-' : '') . $val . ($cur !== '' ? ' ' . $cur : '');
};

$savingsPct = (float)getSetting('cost_savings_target_pct', '15');
if ($savingsPct <= 0) { $savingsPct = 15; }

// --- Tedarikçiler — ilk 10 ------------------------------------------------
echo "TEDARİKÇİLER — İLK 10 (harcama, tasarruf)\n";
printf("%-28s %-4s %4s %16s %16s %16s %-20s\n", 'Tedarikçi', 'PB', 'PO', 'Harcama', 'Ortalama', 'Tasarruf %' . rtrim(rtrim(number_format($savingsPct, 2, ',', ''), '0'), ','), 'Son hareket');
echo str_repeat('-', 116), "\n";
foreach ($data['supplierRows'] as $r) {
    printf("%-28s %-4s %4d %16s %16s %16s %-20s\n",
        mb_substr((string)$r['supplier_name'], 0, 28),
        $r['currency'],
        (int)$r['order_count'],
        $money($r['total_spent'], (string)$r['currency']),
        $money($r['avg_order_value'], (string)$r['currency']),
        $money((float)$r['total_spent'] * $savingsPct / 100, (string)$r['currency']),
        substr((string)$r['last_order_date'], 0, 16));
}

// --- Ürünler — ilk 10 ----------------------------------------------------
echo "\nÜRÜNLER — İLK 10 (satın alma hacmi)\n";
printf("%-38s %-14s %8s %4s %16s\n", 'Ürün', 'Stok kodu', 'Miktar', 'PO', 'Tutar');
echo str_repeat('-', 86), "\n";
foreach ($data['productRows'] as $r) {
    printf("%-38s %-14s %8s %4d %16s\n",
        mb_substr((string)$r['product_name'], 0, 38),
        (string)$r['stock_code'],
        (string)(float)$r['total_quantity_ordered'],
        (int)$r['order_count'],
        $money($r['total_spent'], (string)$r['currency']));
}

// --- Ekrandaki hücreleri besleyen anahtarlar var mı? --------------------
$supplierKeys = ['supplier_name', 'currency', 'order_count', 'total_spent', 'avg_order_value', 'last_order_date'];
$productKeys  = ['product_name', 'stock_code', 'total_quantity_ordered', 'order_count', 'total_spent', 'currency'];
$missing = [];
foreach ($data['supplierRows'] as $i => $r) {
    foreach ($supplierKeys as $k) { if (!array_key_exists($k, $r)) { $missing[] = "supplierRows[$i].$k"; } }
}
foreach ($data['productRows'] as $i => $r) {
    foreach ($productKeys as $k) { if (!array_key_exists($k, $r)) { $missing[] = "productRows[$i].$k"; } }
}

$failures = [];
if (!$data['supplierRows']) { $failures[] = 'supplierRows boş'; }
if (!$data['productRows'])  { $failures[] = 'productRows boş'; }
if ($missing)               { $failures[] = 'eksik anahtar: ' . implode(', ', array_slice($missing, 0, 6)); }
foreach ($data['supplierRows'] as $r) {
    if ((float)$r['total_spent'] <= 0) { $failures[] = 'sıfır harcama: ' . $r['supplier_name']; }
}
foreach ($data['productRows'] as $r) {
    if ((float)$r['total_quantity_ordered'] <= 0) { $failures[] = 'sıfır miktar: ' . $r['product_name']; }
}

echo "\nSONUÇ: ", $failures ? 'BAŞARISIZ — ' . implode(' | ', $failures) : 'GEÇTİ', "\n";
exit($failures ? 1 : 0);

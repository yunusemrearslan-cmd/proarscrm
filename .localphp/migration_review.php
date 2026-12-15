<?php
/**
 * migrate_013 / migrate_014 incelemesi (salt okunur):
 *  1) 013 ve 014'teki her görünümün seçtiği kolonlar gerçek şemada var mı,
 *  2) aynı görünüm başka migration'da da tanımlı mı ve tanımlar birebir aynı mı,
 *  3) idempotency için gereken nesneler (unique key, tablo/kolon) yerinde mi.
 */
$root = dirname(__DIR__);
$pdo  = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// --- dosyalardan CREATE VIEW bloklarını çıkar -------------------------------
function viewBlocks(string $file): array
{
    $sql = file_get_contents($file);
    $out = [];
    if (preg_match_all('/CREATE\s+OR\s+REPLACE\s+VIEW\s+(\w+)\s+AS(.*?);/is', $sql, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $body = preg_replace('/^\s*--.*$/m', '', $hit[2]);   // yorumları at
            $body = preg_replace('/\s+/', ' ', $body);
            $out[$hit[1]] = trim($body);
        }
    }
    return $out;
}

$f13 = viewBlocks($root . '/crm/sql/migrate_013_purchasing_analytics.sql');
$f14 = viewBlocks($root . '/crm/sql/migrate_014_vendor_management.sql');
$f45 = viewBlocks($root . '/crm/sql/migrate_045_vw_recent_purchase_orders.sql');
$f46 = viewBlocks($root . '/crm/sql/migrate_046_vw_payment_currency.sql');
$f47 = viewBlocks($root . '/crm/sql/migrate_047_vendor_risk_payment_component.sql');

echo "=== DOSYALARDAKİ GÖRÜNÜMLER ===\n";
foreach (['013' => $f13, '014' => $f14, '045' => $f45, '046' => $f46, '047' => $f47] as $tag => $set) {
    echo "  migrate_{$tag}: " . (empty($set) ? '(yok)' : implode(', ', array_keys($set))) . "\n";
}

echo "\n=== ÇİFT TANIM KONTROLÜ ===\n";
$owners = [];
foreach (['013' => $f13, '014' => $f14, '045' => $f45, '046' => $f46, '047' => $f47] as $tag => $set) {
    foreach ($set as $name => $def) { $owners[$name][] = [$tag, $def]; }
}
$dupes = 0;
foreach ($owners as $name => $defs) {
    if (count($defs) < 2) { continue; }
    $dupes++;
    $tags = array_column($defs, 0);
    $same = count(array_unique(array_column($defs, 1))) === 1;
    printf("  %-32s %s → tanımlar %s\n", $name, implode(' + ', $tags), $same ? 'BİREBİR AYNI' : 'FARKLI (!)');
    if (!$same) {
        foreach ($defs as [$tag, $def]) { echo "      {$tag}: " . substr($def, 0, 160) . "…\n"; }
    }
}
if ($dupes === 0) { echo "  (çift tanım yok)\n"; }

// --- görünümlerin dayandığı kolonlar ---------------------------------------
function columnsOf(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

$tables = ['purchase_orders', 'purchase_order_items', 'invoices', 'invoice_items',
           'quotes', 'orders', 'customers', 'products', 'stock_settings', 'audit_log', 'settings',
           // görünümler de information_schema.COLUMNS içinde; risk görünümü bunlara dayanır
           'vw_vendor_summary', 'vw_vendor_payment_history'];
$schema = [];
foreach ($tables as $t) {
    $cols = columnsOf($pdo, $t);
    $schema[$t] = $cols;
    printf("%-24s %s\n", $t, $cols ? count($cols) . ' kolon' : 'TABLO YOK');
}

echo "\n=== GÖRÜNÜMLERİN KULLANDIĞI KOLONLAR ŞEMADA VAR MI ===\n";
// her görünüm için: hangi tablodan hangi kolonlar okunuyor (elle eşlendi)
$usage = [
    'vw_purchasing_summary' => [
        'purchase_orders' => ['status', 'id', 'grand_total', 'currency', 'customer_id', 'supplier_name', 'deleted_at'],
    ],
    'vw_quote_order_conversion' => [
        'quotes' => ['id', 'quote_date'],
        'orders' => ['id', 'quote_id', 'status'],
    ],
    'vw_quote_success_rate' => [
        'quotes' => ['status', 'id', 'currency'],
    ],
    'vw_purchasing_cost_savings' => [
        'purchase_orders' => ['supplier_name', 'currency', 'id', 'grand_total', 'updated_at', 'status', 'deleted_at'],
    ],
    'vw_purchasing_by_product' => [
        'purchase_order_items' => ['product_name', 'stock_code', 'quantity', 'line_total'],
        'purchase_orders' => ['id', 'deleted_at', 'currency'],
    ],
    'vw_monthly_purchasing_analysis' => [
        'purchase_orders' => ['order_date', 'currency', 'id', 'grand_total', 'status', 'deleted_at'],
    ],
    'vw_vendor_summary' => [
        'purchase_orders' => ['id', 'supplier_name', 'status', 'grand_total', 'updated_at', 'deleted_at'],
        'customers' => ['id', 'company_name', 'contact_person', 'phone', 'email', 'tax_no'],
    ],
    'vw_outstanding_pos' => [
        'purchase_orders' => ['id', 'po_no', 'status', 'order_date', 'expected_delivery', 'currency', 'grand_total', 'supplier_name'],
        'purchase_order_items' => ['po_id', 'line_total'],
    ],
    'vw_vendor_performance' => [
        'purchase_orders' => ['id', 'supplier_name', 'status', 'grand_total', 'order_date', 'updated_at', 'deleted_at'],
    ],
    'vw_vendor_payment_history' => [
        'purchase_orders' => ['id', 'po_no', 'status', 'order_date', 'supplier_name', 'deleted_at'],
        'purchase_order_items' => ['po_id', 'id'],
        'invoice_items' => ['po_item_id', 'invoice_id'],
        'invoices' => ['id', 'invoice_no', 'total_amount', 'total_currency', 'status', 'paid_at', 'issue_date', 'due_date'],
    ],
    'vw_vendor_risk' => [
        'vw_vendor_summary' => ['vendor_id', 'vendor_name', 'total_purchase_orders', 'total_spent', 'open_po_count'],
        'vw_vendor_payment_history' => ['vendor_name', 'payment_reminder_flag', 'invoice_id'],
    ],
    'vw_recent_purchase_orders' => [
        'purchase_orders' => ['id', 'po_no', 'supplier_name', 'status', 'order_date', 'expected_delivery', 'currency', 'grand_total', 'updated_at', 'deleted_at'],
    ],
];

$missing = 0;
foreach ($usage as $view => $tabs) {
    $bad = [];
    foreach ($tabs as $table => $cols) {
        $have = $schema[$table] ?? [];
        foreach ($cols as $c) {
            if (!in_array($c, $have, true)) { $bad[] = "{$table}.{$c}"; }
        }
    }
    if ($bad) { $missing++; echo "  [EKSİK] {$view}: " . implode(', ', $bad) . "\n"; }
    else      { echo "  [OK   ] {$view}\n"; }
}
if ($missing === 0) { echo "  → tüm görünüm kolonları gerçek şemada mevcut\n"; }

echo "\n=== IDEMPOTENCY İÇİN GEREKEN NESNELER ===\n";
$settingsIdx = $pdo->query("SHOW INDEX FROM settings")->fetchAll(PDO::FETCH_ASSOC);
$uniqueOnKey = false;
foreach ($settingsIdx as $i) {
    if ($i['Key_name'] !== 'PRIMARY' && (int)$i['Non_unique'] === 0 && $i['Column_name'] === 'setting_key') { $uniqueOnKey = true; }
}
echo '  settings.setting_key üzerinde unique index: ' . ($uniqueOnKey ? 'var (INSERT IGNORE idempotent)' : 'YOK (!)') . "\n";
foreach (['stock_settings' => 'min_stock_alert', 'audit_log' => 'new_values'] as $t => $c) {
    echo "  {$t}.{$c}: " . (in_array($c, $schema[$t], true) ? 'var' : 'YOK (!)') . "\n";
}
$hasAuditCols = !array_diff(['table_name', 'record_id', 'action', 'new_values', 'created_at'], $schema['audit_log']);
echo '  audit_log trigger kolonları: ' . ($hasAuditCols ? 'tam' : 'EKSİK') . "\n";

echo "\n=== GÖRÜNÜMLERİN KARŞILAŞTIRDIĞI ENUM DEĞERLERİ ===\n";
foreach (['orders' => 'status', 'quotes' => 'status', 'invoices' => 'status', 'purchase_orders' => 'status'] as $t => $c) {
    $row = $pdo->query("SHOW COLUMNS FROM {$t} LIKE '{$c}'")->fetch(PDO::FETCH_ASSOC);
    echo "  {$t}.{$c}: " . ($row['Type'] ?? '(kolon yok)') . "\n";
}
$quotesApproved = str_contains((string)($pdo->query("SHOW COLUMNS FROM quotes LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? ''), "'approved'");
$ordersShipped  = str_contains((string)($pdo->query("SHOW COLUMNS FROM orders LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? ''), "'shipped'");
$ordersDelivered = str_contains((string)($pdo->query("SHOW COLUMNS FROM orders LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? ''), "'delivered'");
echo '  vw_quote_success_rate \'approved\' enumda: ' . ($quotesApproved ? 'var' : 'YOK (!)') . "\n";
echo '  vw_quote_order_conversion \'shipped\': ' . ($ordersShipped ? 'var' : 'YOK (!)')
   . ', \'delivered\': ' . ($ordersDelivered ? 'var' : 'YOK (!)') . "\n";

$poStatus = (string)($pdo->query("SHOW COLUMNS FROM purchase_orders LIKE 'status'")->fetch(PDO::FETCH_ASSOC)['Type'] ?? '');
echo '  014/045 açık PO tanımı pending+confirmed; şemada ayrıca pending_approval: '
   . (str_contains($poStatus, 'pending_approval') ? 'VAR → açık kümesine girmiyor' : 'yok') . "\n";

preg_match_all('/\b(TODO|FIXME|XXX|TBD|PLACEHOLDER)\b/i',
    file_get_contents(__DIR__ . '/../crm/sql/migrate_013_purchasing_analytics.sql')
    . file_get_contents(__DIR__ . '/../crm/sql/migrate_014_vendor_management.sql'), $ph);
echo '  yer tutucu işaretçi (TODO/FIXME/TBD): ' . (empty($ph[0]) ? 'yok' : implode(', ', array_unique($ph[0]))) . "\n";

// Yer tutucu kolon: görünümlerde 1 AS x, NULL AS x gibi sahte kolon var mı?
foreach (array_merge($f13, $f14) as $name => $def) {
    if (preg_match('/(^|\s)(1|0|NULL)\s+AS\s+\w+/i', $def)) {
        echo "  [ŞÜPHE] {$name}: sabit değerli kolon\n";
    }
}

echo "\n=== CANLI GÖRÜNÜM SAYISI ===\n";
$views = $pdo->query("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
echo '  ' . count($views) . ': ' . implode(', ', $views) . "\n";

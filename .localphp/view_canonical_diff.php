<?php
/**
 * Dosyalardan sıfırdan kurulan görünümler ile canlı görünümler aynı mı?
 * Karşılaştırma MariaDB'nin kendi kanonik çıktısı üzerinden yapılır
 * (şema adı ve backtick farkı normalize edilir). Sondaki scratch DB silinir.
 */
$root = dirname(__DIR__);
$live = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm', 'root', '');
$live->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$scratchName = 'proars_viewcheck';
$live->exec("DROP DATABASE IF EXISTS {$scratchName}");
$live->exec("CREATE DATABASE {$scratchName} CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci");
foreach (['purchase_orders', 'purchase_order_items', 'invoices', 'invoice_items', 'quotes',
          'orders', 'customers', 'products', 'stock_settings', 'audit_log', 'settings'] as $t) {
    $live->exec("CREATE TABLE {$scratchName}.{$t} LIKE proars_crm.{$t}");
}
$scratch = new PDO('mysql:host=127.0.0.1;port=3307;dbname=' . $scratchName, 'root', '');
$scratch->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$files = ['migrate_013_purchasing_analytics.sql', 'migrate_014_vendor_management.sql',
          'migrate_045_vw_recent_purchase_orders.sql', 'migrate_046_vw_payment_currency.sql',
          'migrate_047_vendor_risk_payment_component.sql'];
foreach ($files as $f) {
    $sql = file_get_contents($root . '/crm/sql/' . $f);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt === '') { continue; }
        try { $scratch->exec($stmt); }
        catch (Throwable $e) { echo "  [HATA] {$f}: " . substr($e->getMessage(), 0, 120) . "\n"; }
    }
}

$canon = static function (PDO $db, string $view, string $dbName): ?string {
    $stmt = $db->prepare('SHOW CREATE VIEW ' . $view);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { return null; }
    $sql = $row['Create View'];
    $sql = str_replace(['`', $dbName . '.', 'proars_crm.'], '', $sql);
    $sql = preg_replace('/DEFINER=\S+/', 'DEFINER=X', $sql);
    return trim(preg_replace('/\s+/', ' ', $sql));
};

$views = $live->query("SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA='proars_crm' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);

echo "=== KANONİK TANIM: dosyadan kurulan ↔ canlı ===\n";
$drift = 0;
foreach ($views as $v) {
    $a = $canon($scratch, $v, $scratchName);
    $b = $canon($live, $v, 'proars_crm');
    if ($a === null) { echo "  [CANLIDA VAR, DOSYADA YOK] {$v}\n"; $drift++; continue; }
    if ($a === $b)   { echo "  [AYNI] {$v}\n"; continue; }
    $drift++;
    echo "  [FARKLI] {$v}\n";
    for ($i = 0, $n = min(strlen($a), strlen($b)); $i < $n; $i++) {
        if ($a[$i] !== $b[$i]) {
            echo '      dosya: …' . substr($a, max(0, $i - 50), 120) . "\n";
            echo '      canlı: …' . substr($b, max(0, $i - 50), 120) . "\n";
            break;
        }
    }
}
echo $drift === 0 ? "  → sapma yok\n" : "  → {$drift} sapma\n";

$live->exec("DROP DATABASE {$scratchName}");
echo "\nscratch silindi: " . (int)$live->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{$scratchName}'")->fetchColumn() . "\n";

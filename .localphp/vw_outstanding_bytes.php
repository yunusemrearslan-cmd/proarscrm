<?php
/** vw_outstanding_pos: canlı tanım ile dosyadan kurulan tanımı bayt bayt karşılaştır. */
$root = dirname(__DIR__);
$live = new PDO('mysql:host=127.0.0.1;port=3307;dbname=proars_crm', 'root', '');
$live->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db = 'proars_bytes';
$live->exec("DROP DATABASE IF EXISTS {$db}");
$live->exec("CREATE DATABASE {$db} CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci");
foreach (['purchase_orders', 'purchase_order_items', 'invoices', 'invoice_items', 'customers', 'settings', 'audit_log'] as $t) {
    $live->exec("CREATE TABLE {$db}.{$t} LIKE proars_crm.{$t}");
}
$s = new PDO('mysql:host=127.0.0.1;port=3307;dbname=' . $db, 'root', '');
$s->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$s->exec('SET NAMES utf8mb4 COLLATE utf8mb4_turkish_ci');

$sql = file_get_contents($root . '/crm/sql/migrate_014_vendor_management.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
    if ($stmt !== '') { $s->exec($stmt); }
}

$get = static function (PDO $pdo) {
    $st = $pdo->prepare('SHOW CREATE VIEW vw_outstanding_pos');
    $st->execute();
    return $st->fetch(PDO::FETCH_ASSOC)['Create View'];
};

$a = $get($live);   // canlı
$b = $get($s);      // dosyadan

$strip = static fn(string $x): string => preg_replace('/DEFINER=\S+|\s+/', ' ', str_replace(['`', 'proars_crm.', 'proars_bytes.'], '', $x));

$ca = $strip($a);
$cb = $strip($b);
echo 'canlı uzunluk : ' . strlen($ca) . "\n";
echo 'dosya uzunluk : ' . strlen($cb) . "\n";
echo 'aynı mı       : ' . var_export($ca === $cb, true) . "\n\n";

for ($i = 0, $n = min(strlen($ca), strlen($cb)); $i < $n; $i++) {
    if ($ca[$i] !== $cb[$i]) {
        printf("ilk fark: offset %d\n", $i);
        printf("  canlı  : %s\n", bin2hex(substr($ca, max(0, $i - 30), 70)));
        printf("  dosya  : %s\n", bin2hex(substr($cb, max(0, $i - 30), 70)));
        printf("  metin  : canlı=%s | dosya=%s\n",
            substr($ca, max(0, $i - 25), 55), substr($cb, max(0, $i - 25), 55));
        break;
    }
}
// charset metadata
foreach (['canlı' => $live, 'dosya' => $s] as $tag => $pdo) {
    $st = $pdo->query("SELECT CHARACTER_SET_CLIENT, COLLATION_CONNECTION FROM information_schema.VIEWS
                        WHERE TABLE_NAME='vw_outstanding_pos' AND TABLE_SCHEMA = DATABASE()");
    echo "  {$tag} metadata: " . implode(' / ', $st->fetch(PDO::FETCH_NUM)) . "\n";
}
$live->exec("DROP DATABASE {$db}");
echo "\nscratch silindi.\n";

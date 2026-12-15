<?php
/**
 * Tek çağrıda tek sayfa işler (sayfa içindeki fonksiyonlar yeniden tanımlanmasın).
 *   php .localphp/render_vendors.php tumu|arena|yuksek|orta|dusuk|bos|detail
 * Filtreler gerçek istek gibi $_GET ile verilir.
 */
$root = dirname(__DIR__);
require $root . '/crm/config/app.php';
startSecureSession();   // $_SESSION'a yazmadan önce oturum açılmalı

$case = $argv[1] ?? 'tumu';
$cases = [
    'tumu'   => ['vendors.php', []],
    'arena'  => ['vendors.php', ['supplier' => 'Arena']],
    'yuksek' => ['vendors.php', ['risk' => 'high']],
    'orta'   => ['vendors.php', ['risk' => 'medium']],
    'dusuk'  => ['vendors.php', ['risk' => 'low']],
    'bos'    => ['vendors.php', ['supplier' => 'ZZZ-YOK-BOYLE-BIR-TEDARIKCI']],
];
if ($case === 'detail') {
    $pdo = getDBConnection();
    $vendor = $pdo->query("SELECT vendor_name FROM vw_vendor_summary WHERE vendor_name <> '' ORDER BY vendor_name LIMIT 1")->fetchColumn();
    $file = 'vendors_detail.php';
    $get  = ['vendor' => (string)$vendor];
} else {
    [$file, $get] = $cases[$case] ?? $cases['tumu'];
}

$pdo = getDBConnection();
$userId = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if ($userId <= 0) { fwrite(STDERR, "Aktif kullanıcı yok.\n"); exit(2); }
$_SESSION['user_id'] = $userId;
$_SESSION['username'] = 'cli-render';

$_SERVER['SCRIPT_NAME']    = '/crm/modules/purchase/' . $file;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = '127.0.0.1';
$_SERVER['REQUEST_URI']    = '/crm/modules/purchase/' . $file . ($get ? '?' . http_build_query($get) : '');
$_GET  = $get;
$_POST = [];

$outDir = __DIR__ . '/out';
if (!is_dir($outDir)) { mkdir($outDir, 0777, true); }

ob_start();
$err = null;
try { require $root . '/crm/modules/purchase/' . $file; }
catch (Throwable $e) {
    $err = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
}
$html = ob_get_clean();
file_put_contents($outDir . '/vendors_' . $case . '.html', $html);

// Sayfa kendi çıktı tamponunu açık bırakabiliyor; rapor STDERR'e yazılır.
if ($err !== null) { fwrite(STDERR, sprintf("[%-6s] FATAL: %s\n", $case, $err)); exit(1); }

$rows  = substr_count($html, 'risk-pill risk-');
$empty = str_contains($html, 'Seçilen filtrelerde tedarikçi yok');
$stat  = preg_match('/stat-value">(\d+)<\/div>\s*<div class="stat-label">Listelenen tedarikçi/', $html, $m) ? (int)$m[1] : null;
fwrite(STDERR, sprintf("[%-6s] satır=%d  stat-card=%s  boş-durum=%s  bayt=%d\n",
    $case, $rows, var_export($stat, true), $empty ? 'evet' : 'hayır', strlen($html)));
exit(0);

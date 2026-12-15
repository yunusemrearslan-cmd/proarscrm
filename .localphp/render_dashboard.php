<?php
/**
 * crm/modules/purchase/dashboard.php sayfasını CLI'da işler (salt okunur).
 * Çıktı: .localphp/out/purchase_dashboard.html
 */
require __DIR__ . '/../crm/config/app.php';
startSecureSession();

$pdo = getDBConnection();
$userId = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if ($userId <= 0) { fwrite(STDERR, "Aktif kullanıcı yok.\n"); exit(2); }
$_SESSION['user_id'] = $userId;
$_SESSION['username'] = 'cli-render';

$_SERVER['SCRIPT_NAME'] = '/crm/modules/purchase/dashboard.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/crm/modules/purchase/dashboard.php';
$_GET = [];

ob_start();
$err = null;
try {
    require __DIR__ . '/../crm/modules/purchase/dashboard.php';
} catch (Throwable $e) {
    $err = $e->getMessage();
}
$html = ob_get_clean();

if (!is_dir(__DIR__ . '/out')) { mkdir(__DIR__ . '/out', 0777, true); }
file_put_contents(__DIR__ . '/out/purchase_dashboard.html', $html);

if ($err !== null) { fwrite(STDERR, "FATAL: {$err}\n"); exit(1); }
fwrite(STDERR, sprintf("bayt=%d  başlık=%s  kart=%d  filtre-bar=%s\n",
    strlen($html),
    str_contains($html, 'Satın Alma Analitiği') ? 'var' : 'YOK',
    substr_count($html, 'data-dash-key='),
    str_contains($html, 'dashGlobalFilters') ? 'var' : 'YOK'));

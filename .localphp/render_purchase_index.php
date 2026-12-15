<?php
/**
 * crm/modules/purchase/index.php sayfasını CLI'da işler (tarayıcı gerekmez).
 * Oturum sahte ama gerçek aktif kullanıcı ile açılır.
 * Çıktı: .localphp/out/purchase_index.html + hata günlüğü.
 */
require __DIR__ . '/../crm/config/app.php';   // database.php + functions.php

startSecureSession();

$pdo = getDBConnection();
$userId = (int)$pdo->query("SELECT id FROM users WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
if ($userId <= 0) {
    fwrite(STDERR, "Aktif kullanıcı yok, sayfa işlenemez.\n");
    exit(2);
}
$_SESSION['user_id'] = $userId;
$_SESSION['username'] = 'cli-render';

// Router'ın gördüğü yol: modül dizini 'purchase' olsun ki yetki haritası doğru çalışsın.
$_SERVER['SCRIPT_NAME'] = '/crm/modules/purchase/index.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/crm/modules/purchase/index.php';

$outDir = __DIR__ . '/out';
if (!is_dir($outDir)) { mkdir($outDir, 0777, true); }

ob_start();
$err = null;
try {
    require __DIR__ . '/../crm/modules/purchase/index.php';
} catch (Throwable $e) {
    $err = get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
}
$html = ob_get_clean();

if ($err !== null) {
    fwrite(STDERR, "FATAL: {$err}\n");
    echo "SONUÇ: BAŞARISIZ\n";
    exit(1);
}

file_put_contents($outDir . '/purchase_index.html', $html);

// Basit içerik iddiaları
$rows  = substr_count($html, 'bi-pencil');
$fat   = substr_count($html, 'Fatura yok');
$empty = str_contains($html, 'Henüz satın alma talebi yok');
$title = str_contains($html, 'Satın Alma Talepleri');

echo "çıktı bayt: " . strlen($html) . "\n";
echo "başlık: " . ($title ? 'var' : 'YOK') . "\n";
echo "düzenleme bağlantısı (satır): {$rows}\n";
echo "'Fatura yok' hücresi: {$fat}\n";
echo "boş durum metni: " . ($empty ? 'var' : 'yok') . "\n";

$ok = $title && strlen($html) > 2000 && ($rows > 0 || $empty);
echo $ok ? "SONUÇ: GEÇTİ\n" : "SONUÇ: BAŞARISIZ\n";
exit($ok ? 0 : 1);

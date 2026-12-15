<?php
/** -----------------------------------------------------------
 * Proars CRM - SMTP/IMAP Şifreleri Migration Script
 * ----------------------------------------------------------- */
require_once __DIR__ . '/crm/config/app.php';
startSecureSession();
require_once __DIR__ . '/crm/includes/auth_check.php';

echo "Proars CRM - SMTP/IMAP Şifre Şifreleme Migration\n";
echo "==================================================\n\n";

$pdo = getDBConnection();

// Mevcut plaintext şifreleri oku
$stmt = $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('smtp_password', 'imap_password')");
$existing = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "Mevcut ayarlar:\n";
foreach ($existing as $row) {
    $key = $row['setting_key'];
    $val = $row['setting_value'];
    echo "  - $key: " . (empty($val) ? '[boş]' : 'var') . " \n";
}

// Her biri için şifrele ve DB'ye kaydet
foreach ($existing as $row) {
    $key = $row['setting_key'];
    $val = $row['setting_value'];
    
    if (empty($val)) {
        echo "$key zaten boş, atlanıyor.\n";
        continue;
    }
    
    // Şifrele
    $encrypted = secretEncrypt($val);
    
    // DB'ye şifreli değer yaz
    $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?")
         ->execute([$encrypted, $key]);
    
    echo "$key şifrelenerek DB'ye kaydedildi. (ilk 12 karakter: " . substr($encrypted, 0, 12) . "...)\n";
}

// secrets.py'a da kaydetmek içinInstruction
echo "\n--- ÖNEMLİ: config/secrets.py güncelleme ---\n";
echo "Manuel olarak config/secrets.py dosyasını düzenleyin:\n";
echo "  'smtp_password' => [şifrelenmiş_değer],\n";
echo "  'imap_password' => [şifrelenmiş_değer] (varsa)\n";
echo "\nveya ortam değişkeniyle yükleyin:\n";
echo "  export SMTP_PASSWORD=[base64 encoded 32-byte key]\n";
echo "  export IMAP_PASSWORD=[base64 encoded 32-byte key]\n";
echo "\nNot: secrets.py'nin encryption_key preserved kalmalı!\n";

echo "\nMigration tamamlandı!\n";
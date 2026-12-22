<?php
/**
 * Cron job: Overdue quote reminders + Contract expiry reminders
 * 
 * Bu script sadece komut satırı (CLI) ile çalıştırılmalıdır.
 * Login akışı içinden kaldırıldı; herhangi bir oturum açma gerekmez.
 * reminder_sent_at kontrolü ile tekrarlı gönderiler önlenir.
 */

// CLI giriş noktası
if (PHP_SAPI !== 'cli') {
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

// Proars CRM bootstrap: config ve consistanslar
require_once __DIR__ . '/config/app.php';
require_once INCLUDES_PATH . 'mailer.php';
require_once __DIR__ . '/includes/functions.php';

// PDO bağlantısı
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";port=".DB_PORT.";dbname=".DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Veritabanı bağlantısı kurulamadı: " . $e->getMessage() . "\n");
}

// SMTP ayarlarını kontrol et; eksikse çık
try {
    $appSettings = getSettings();
    $smtp_host = $appSettings['smtp_host'] ?? '';
    $smtp_username = $appSettings['smtp_username'] ?? '';
    $smtp_password = mailSmtpPassword((string)($appSettings['smtp_password'] ?? ''));
} catch (\Throwable $e) {
    error_log("Cron hatırlatıcılar: Settings alınamadı: " . $e->getMessage());
    exit(1);
}

if (empty($smtp_host) || empty($smtp_username) || empty($smtp_password)) {
    error_log("Cron hatırlatıcılar: SMTP ayarları eksik, mail gönderilmez.");
    exit(0);
}

// --- 1. Geçersiz teklif hatırlatmaları ---
require_once INCLUDES_PATH . 'reminder_mailer.php';
try {
    sendOverdueQuoteReminders($pdo);
} catch (\Throwable $e) {
    error_log("Cron: Quote hatırlatma hatası: " . $e->getMessage());
}

// --- 2. Sözleşme hatırlatmaları ---
try {
    sendContractExpiryReminders($pdo);
} catch (\Throwable $e) {
    error_log("Cron: Contract hatırlatma hatası: " . $e->getMessage());
}

error_log("Cron hatırlatıcısı tamamlandı.");
exit(0);

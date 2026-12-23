<?php
/**
 * Proars CRM · Cron: teklif ve sözleşme hatırlatmaları (yalnız CLI)
 *
 * Çalıştırma: php crm/cron_reminders.php
 *
 * SMTP ayarları eksikse reminder_mailer.php hiç mail göndermez.
 * Tekrarlı gönderim reminder_sent_at sütunuyla engellenir.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/config/app.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Cron hatırlatıcılar: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

require_once INCLUDES_PATH . 'reminder_mailer.php';

try {
    sendOverdueQuoteReminders($pdo);
    sendContractExpiryReminders($pdo);
} catch (Throwable $e) {
    error_log('Cron hatırlatıcılar: ' . $e->getMessage());
    exit(1);
}

error_log('Cron hatırlatıcılar: tamamlandı.');
exit(0);

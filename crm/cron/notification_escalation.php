<?php
/**
 * Proars CRM · Cron: kritik uyarı hatırlatma
 *
 * Onaylanmamış kritik uyarıları belirtilen süreden sonra yöneticilere
 * tek bir hatırlatma e-postası olarak iletir.
 * Çalıştırma: php crm/cron/notification_escalation.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once INCLUDES_PATH . 'notifications.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Notification escalation: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

$hours = 2;
$n = escalateStaleCriticalAlerts($pdo, $hours);
error_log("Notification escalation: {$n} uyarı hatırlatıldı.");
exit(0);

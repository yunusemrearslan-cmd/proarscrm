<?php
/**
 * Proars CRM · Cron: eski okunmuş bildirimleri temizle
 *
 * Okunmuş (is_read=1) ve N günden eski uygulama içi bildirimleri siler.
 * N = CRM_NOTIFICATION_CLEANUP_DAYS (varsayılan 30).
 * Çalıştırma: php crm/cron/notification_cleanup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    error_log('Notification cleanup: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

$days = (int)(getenv('CRM_NOTIFICATION_CLEANUP_DAYS') ?: 30);
if ($days < 1) {
    $days = 30;
}

$deleted = 0;
try {
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE is_read = 1 AND created_at <= (NOW() - INTERVAL ? DAY)");
    $stmt->execute([$days]);
    $deleted = $stmt->rowCount();
} catch (Throwable $e) {
    error_log('Notification cleanup: ' . $e->getMessage());
    exit(1);
}

error_log("Notification cleanup: {$deleted} bildirim silindi (>{$days} gün, okunmuş).");
echo "notification_cleanup: deleted={$deleted} days={$days}\n";
exit(0);

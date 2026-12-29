<?php
/**
 * Proars CRM · Cron: bildirim temizliği (gece çalışır)
 *
 * Okunmuş/çözülmüş bildirimleri N günden eski olanları siler.
 * Ölü (dead) kuyruk satırlarını N günden eski olanları temizler.
 * Çalıştırma: php crm/cron/notification_cleanup.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    error_log('Notification cleanup cron: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

$notifDays = (int)(getenv('CRM_NOTIFICATION_CLEANUP_DAYS') ?: 30);
$queueDays = (int)(getenv('CRM_QUEUE_CLEANUP_DAYS') ?: 7);

$notifDeleted = 0;
$queueDeleted = 0;

try {
    // Delete read or resolved notifications older than N days.
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE (is_read = 1 OR resolved_at IS NOT NULL) AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $stmt->execute([$notifDays]);
    $notifDeleted = $stmt->rowCount();
} catch (Throwable $e) {
    error_log('Notification cleanup cron: bildirim silme hatası: ' . $e->getMessage());
}

try {
    // Purge dead queue rows older than N days.
    $stmt = $pdo->prepare("DELETE FROM notification_queue WHERE status = 'dead' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $stmt->execute([$queueDays]);
    $queueDeleted = $stmt->rowCount();
} catch (Throwable $e) {
    error_log('Notification cleanup cron: kuyruk temizleme hatası: ' . $e->getMessage());
}

error_log("Notification cleanup cron: {$notifDeleted} bildirim, {$queueDeleted} ölü kuyruk satırı silindi (notif_days={$notifDays}, queue_days={$queueDays}).");
exit(0);

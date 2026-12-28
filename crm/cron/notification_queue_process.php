<?php
/**
 * Proars CRM · Cron: bildirim kuyruğu işleme (queued/failed/deferred)
 *
 * notification_queue tablosundaki 'queued', 'failed' (retry) ve sessiz saat
 * nedeniyle ertelenmiş satırları işler, e-posta gönderir.
 * Çalıştırma: php crm/cron/notification_queue_process.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';

if (!function_exists('processNotificationQueue')) {
    require_once INCLUDES_PATH . 'notifications.php';
}

$limit = isset($argv[1]) ? max(1, (int)$argv[1]) : 50;

try {
    $stats = processNotificationQueue($limit);
    error_log('Notification queue process: processed=' . ($stats['processed'] ?? 0)
        . ' sent=' . ($stats['sent'] ?? 0)
        . ' failed=' . ($stats['failed'] ?? 0));
    echo "processed=" . ($stats['processed'] ?? 0)
        . " sent=" . ($stats['sent'] ?? 0)
        . " failed=" . ($stats['failed'] ?? 0) . "\n";
    exit(0);
} catch (Throwable $e) {
    error_log('Notification queue process error: ' . $e->getMessage());
    echo "notification_queue_process error: " . $e->getMessage() . "\n";
    exit(1);
}
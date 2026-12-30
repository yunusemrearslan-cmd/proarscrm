<?php
/**
 * Proars CRM · Cron: bildirim özeti (hourly/daily) gönderimi.
 *
 * users.digest_mode = hourly|daily olan kullanıcılar için biriken
 * bildirimleri kayıt bazında gruplayıp tek e-posta olarak gönderir.
 * Çalıştırma: php crm/cron/notification_digest.php [limit]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';

if (!function_exists('processNotificationDigests')) {
    require_once INCLUDES_PATH . 'notifications.php';
}

$limit = isset($argv[1]) ? max(1, (int)$argv[1]) : 200;

try {
    $stats = processNotificationDigests($limit);

    // Cleanup: delete sent digest rows older than configured days.
    try {
        $days = (int)(getenv('CRM_DIGEST_SENT_CLEANUP_DAYS') ?: 30);
        if ($days < 1) {
            $days = 30;
        }
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('DELETE FROM notification_digest_queue WHERE sent_at IS NOT NULL AND sent_at < DATE_SUB(NOW(), INTERVAL ? DAY)');
        $stmt->execute([$days]);
    } catch (Throwable $e) {
        error_log('Notification digest cleanup error: ' . $e->getMessage());
    }

    error_log('Notification digest: users=' . $stats['users']
        . ' sent=' . $stats['sent']
        . ' failed=' . $stats['failed']
        . ' items=' . $stats['items']);
    echo 'users=' . $stats['users']
        . ' sent=' . $stats['sent']
        . ' failed=' . $stats['failed']
        . ' items=' . $stats['items'] . "\n";
    exit(0);
} catch (Throwable $e) {
    error_log('Notification digest error: ' . $e->getMessage());
    echo "notification_digest error: " . $e->getMessage() . "\n";
    exit(1);
}

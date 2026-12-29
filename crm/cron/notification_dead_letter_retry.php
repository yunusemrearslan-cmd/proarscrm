<?php
/**
 * Proars CRM · Cron: ölü kuyruk (dead letter) otomatik yeniden deneme
 *
 * Geçici (transient) hata ile ölen kuyruk satırlarını, yaşları en az N gün
 * olduğunda yeniden kuyruğa alır.
 * Çalıştırma: php crm/cron/notification_dead_letter_retry.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/notifications.php';

if (defined('INCLUDES_PATH') && is_file(INCLUDES_PATH . 'email_phase2.php')) {
    require_once INCLUDES_PATH . 'email_phase2.php';
}

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    error_log('Dead letter retry cron: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

$maxAgeDays = (int)(getenv('CRM_DEAD_LETTER_RETRY_AGE_DAYS') ?: 1);
$retried = 0;
$skipped = 0;

try {
    $stmt = $pdo->prepare("SELECT id FROM notification_queue WHERE status = 'dead' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id ASC");
    $stmt->execute([$maxAgeDays]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $qid = (int)$row['id'];
        if (retryDeadLetter($pdo, $qid)) {
            $retried++;
        } else {
            $skipped++;
        }
    }
} catch (Throwable $e) {
    error_log('Dead letter retry cron: ' . $e->getMessage());
    exit(1);
}

error_log("Dead letter retry cron: {$retried} yeniden kuyruğa alındı, {$skipped} atlandı (max_age_days={$maxAgeDays}).");
exit(0);

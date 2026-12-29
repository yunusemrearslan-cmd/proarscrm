<?php
/**
 * Proars CRM · Cron: stale critical alert re-send (24h cooldown)
 *
 * Finds unresolved in-app notifications for critical events older than 24h
 * and re-sends them to staff, using mail_outbox as the cooldown ledger.
 * Çalıştırma: php crm/cron/notification_stale_alerts.php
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

$criticalEvents = ['sla.breached', 'security.login_failed', 'security.login_blocked', 'telephony.health_failed', 'telephony.health_reminder'];

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    error_log('stale alerts: db failed: ' . $e->getMessage());
    exit(1);
}

$placeholders = implode(',', array_fill(0, count($criticalEvents), '?'));
$stale = [];
try {
    $stmt = $pdo->prepare("SELECT event, related_type, related_id, MIN(created_at) AS first_at FROM notifications WHERE resolved_at IS NULL AND event IN ({$placeholders}) AND created_at <= (NOW() - INTERVAL 24 HOUR) AND related_type IS NOT NULL AND related_id IS NOT NULL GROUP BY event, related_type, related_id");
    $stmt->execute($criticalEvents);
    $stale = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('stale alerts: query failed: ' . $e->getMessage());
    exit(1);
}

$sent = 0;
foreach ($stale as $row) {
    $event = (string)$row['event'];
    $relType = (string)$row['related_type'];
    $relId = (int)$row['related_id'];
    // 24h cooldown via mail_outbox.
    try {
        $ctx = function_exists('notificationMeta') ? notificationMeta($event)[0] : $event;
    $cd = $pdo->prepare("SELECT COUNT(*) FROM mail_outbox WHERE context = ? AND related_type = ? AND related_id = ? AND created_at >= (NOW() - INTERVAL 24 HOUR)");
        $cd->execute([$ctx, $relType, $relId]);
        if ((int)$cd->fetchColumn() > 0) {
            continue;
        }
    } catch (Throwable $e) {
        continue;
    }
    $recipients = function_exists('crmStaffRecipients') ? crmStaffRecipients($pdo) : [];
    // No admin/manager users configured: skip silently (no escalation target).
    if (empty($recipients)) {
        continue;
    }
    try {
        notify($event, ['id' => $relId], $recipients, false, false);
        $sent++;
    } catch (Throwable $e) {
        error_log('stale alerts: send failed: ' . $e->getMessage());
    }
}

echo "stale alerts re-sent: {$sent}\n";
exit(0);

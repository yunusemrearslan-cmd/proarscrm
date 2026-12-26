<?php
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

// Collect queued notifications older than 1 hour that are not urgent
$rows = $pdo->query("SELECT * FROM notification_queue WHERE status='queued' AND created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$byRecipient = [];
foreach ($rows as $r) {
    $recipients = json_decode((string)$r['recipients_json'], true) ?: [];
    foreach ($recipients as $rcp) {
        $email = trim((string)($rcp['email'] ?? ''));
        if ($email === '') {
            continue;
        }
        $byRecipient[$email][] = $r;
    }
}

foreach ($byRecipient as $email => $items) {
    $lines = [];
    foreach ($items as $it) {
        $lines[] = '- ' . $it['event'] . ' (id ' . $it['id'] . ')';
    }
    $body = "<p>Günlük bildirim özeti:</p><ul><li>" . implode('</li><li>', array_map('htmlspecialchars', $lines)) . "</li></ul>";
    try {
        sendMailWithSettings($pdo, [
            'to' => $email,
            'subject' => 'Bildirim Özeti',
            'body' => $body,
            'context' => 'notification_digest',
        ]);
    } catch (Throwable $e) {
    }
    // Mark processed
    foreach ($items as $it) {
        try {
            $pdo->prepare("UPDATE notification_queue SET status='sent', processed_at=NOW() WHERE id=?")->execute([(int)$it['id']]);
        } catch (Throwable $e) {
        }
    }
}
echo "digest sent to " . count($byRecipient) . " recipients\n";

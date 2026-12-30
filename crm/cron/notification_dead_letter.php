<?php
/**
 * Proars CRM · Cron: ölü bildirim (dead-letter) uyarıları
 *
 * notification_queue'da 'dead' durumundaki satırları sayar; varsa yöneticilere e-posta gönderir.
 * Çalıştırma: php crm/cron/notification_dead_letter.php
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
    $pdo = getDBConnection();
} catch (Throwable $e) {
    error_log('Dead-letter cron: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

require_once INCLUDES_PATH . 'mailer.php';

$deadCount = 0;
$samples = [];
try {
    $deadCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE status = 'dead'")->fetchColumn();
    $stmt = $pdo->query("SELECT event, last_error, created_at, related_id FROM notification_queue WHERE status = 'dead' ORDER BY id DESC LIMIT 5");
    $samples = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    error_log('Dead-letter cron: ' . $e->getMessage());
    exit(1);
}

$threshold = deadLetterAlertThreshold();
if ($deadCount < $threshold) {
    error_log("Dead-letter cron: ölü bildirim sayısı ({$deadCount}) eşik altında ({$threshold}).");
    exit(0);
}

// Yöneticilere bildir.
$admins = [];
try {
    $rows = $pdo->query("SELECT id, email FROM users WHERE is_active = 1 AND role IN ('admin','manager') AND email <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $u) {
        $admins[] = ['id' => (int)$u['id'], 'email' => $u['email']];
    }
} catch (Throwable $e) {
    error_log('Dead-letter cron: admin lookup failed: ' . $e->getMessage());
}

// Cap the number of admin recipients per run to avoid alert spam.
$maxRecipients = deadLetterAlertMaxRecipients();
if (count($admins) > $maxRecipients) {
    $admins = array_slice($admins, 0, $maxRecipients);
}

if (empty($admins)) {
    error_log("Dead-letter cron: {$deadCount} ölü bildirim var ama yönetici e-postası yok.");
    exit(0);
}

$sampleHtml = '<ul>';
$sampleText = '';
foreach ($samples as $s) {
    $event = htmlspecialchars((string)($s['event'] ?? ''));
    $err = htmlspecialchars((string)($s['last_error'] ?? ''));
    $age = htmlspecialchars((string)($s['created_at'] ?? ''));
    $rel = (int)($s['related_id'] ?? 0);
    $sampleHtml .= '<li><strong>' . $event . '</strong> (related_id=' . $rel . ', created=' . $age . ')<br><small>' . $err . '</small></li>';
    $sampleText .= '- ' . (string)($s['event'] ?? '') . ' (related_id=' . $rel . ', created=' . (string)($s['created_at'] ?? '') . ')' . "\n"
        . '  ' . (string)($s['last_error'] ?? '') . "\n";
}
$sampleHtml .= '</ul>';

$subject = 'CRM: ' . $deadCount . ' ölü bildirim (dead-letter)';
$bodyHtml = '<p>' . $deadCount . ' bildirim dead-letter durumunda. Örnekler:</p>' . $sampleHtml . '<p>Lütfen notification_queue tablosunu inceleyin.</p>';
$bodyText = $deadCount . ' bildirim dead-letter durumunda. Örnekler:' . "\n\n" . $sampleText . "\n" . 'Lütfen notification_queue tablosunu inceleyin.';

$sent = 0;
foreach ($admins as $a) {
    try {
        createInAppNotification($pdo, (int)$a['id'], 'notification.dead_letter', $subject, $bodyText, 'notification_dead_letter', 1);
    } catch (Throwable $e) {
        error_log('Dead-letter cron in-app failed: ' . $e->getMessage());
    }
    try {
        $ok = sendMailWithSettings($pdo, [
            'to' => $a['email'],
            'subject' => $subject,
            'body' => $bodyHtml,
            'context' => 'notification_dead_letter',
            'related_type' => '',
            'related_id' => 0,
        ]);
        if ($ok) {
            $sent++;
        }
    } catch (Throwable $e) {
        error_log('Dead-letter cron mail failed: ' . $e->getMessage());
    }
}

error_log("Dead-letter cron: {$deadCount} ölü bildirim, {$sent} yöneticiye bildirildi.");
exit(0);

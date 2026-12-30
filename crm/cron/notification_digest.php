<?php
/**
 * Proars CRM · Cron: e-posta digest (özet) gönderimi
 *
 * mail_digest_queue tablosundaki bekleyen bildirimleri kullanıcı bazında gruplar
 * ve tek bir özet e-posta gönderir. Mod: hourly (saatlik) veya daily (günlük).
 * Çalıştırma: php crm/cron/notification_digest.php [hourly|daily]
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
    error_log('Digest cron: DB bağlantı hatası: ' . $e->getMessage());
    exit(1);
}

require_once INCLUDES_PATH . 'mailer.php';

$mode = strtolower(trim((string)($argv[1] ?? 'daily')));
if (!in_array($mode, ['hourly', 'daily'], true)) {
    $mode = 'daily';
}

// Select pending digest entries for this mode.
$stmt = $pdo->prepare("SELECT * FROM mail_digest_queue WHERE digest_mode = ? AND sent_at IS NULL ORDER BY user_id, created_at");
$stmt->execute([$mode]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

if (empty($rows)) {
    error_log("Digest cron ({$mode}): gönderilecek kayıt yok.");
    exit(0);
}

// Group by user.
$byUser = [];
foreach ($rows as $r) {
    $uid = (int)$r['user_id'];
    $byUser[$uid][] = $r;
}

$sent = 0;
foreach ($byUser as $uid => $entries) {
    $email = (string)($entries[0]['email'] ?? '');
    if (trim($email) === '') {
        continue;
    }
    // Build digest body.
    $parts = [];
    foreach ($entries as $e) {
        $parts[] = '--- ' . (string)($e['created_at'] ?? '') . ' ---' . "\n"
            . (string)($e['subject'] ?? '') . "\n"
            . (string)($e['body'] ?? '');
    }
    $bodyHtml = '<h3>Bildirim Özeti</h3><pre>' . htmlspecialchars(implode("\n\n", $parts)) . '</pre>';
    $bodyText = "Bildirim Özeti\n\n" . implode("\n\n", $parts);

    $subject = 'CRM: Bildirim Özeti (' . count($entries) . ' bildirim)';

    try {
        $ok = sendMailWithSettings($pdo, [
            'to' => $email,
            'subject' => $subject,
            'body' => $bodyHtml,
            'context' => 'digest',
            'related_type' => '',
            'related_id' => 0,
        ]);
        if ($ok) {
            $sent++;
        }
    } catch (Throwable $e) {
        error_log('Digest cron mail failed: ' . $e->getMessage());
    }

    // Mark as sent.
    $ids = array_map(static fn($r) => (int)$r['id'], $entries);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("UPDATE mail_digest_queue SET sent_at = NOW() WHERE id IN ({$placeholders})")->execute($ids);
}

error_log("Digest cron ({$mode}): " . count($byUser) . " kullanıcıya, " . count($rows) . " kayıt işlendi, {$sent} e-posta gönderildi.");
exit(0);

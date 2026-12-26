<?php
/**
 * Proars CRM - Santral sağlık uyarısı e-posta kuyruğu (CLI).
 *
 * Masaüstü bildirimi gönderilemediğinde telephony_health_check.ps1 bu betiği
 * çağırır. Aktif yönetici/manager e-postalarına (ve mail_admin_email ayarına)
 * HTML uyarıyı mail_outbox kuyruğuna ekler; gönderimi mevcut kuyruk işleyicisi
 * yapar.
 *
 * Kullanım:
 *   php crm/bin/telephony_health_alert_mail.php <failure|reminder|recovery> <base64-mesaj>
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$kind = (string)($argv[1] ?? '');
$encodedMessage = (string)($argv[2] ?? '');
$subjects = [
    'failure' => '[Proars CRM] Santral sağlık uyarısı',
    'reminder' => '[Proars CRM] Santral sağlık hatırlatması (24 saat)',
    'recovery' => '[Proars CRM] Santral sağlık kontrolü toparlandı',
];
if (!isset($subjects[$kind])) {
    fwrite(STDERR, "Geçersiz uyarı türü.\n");
    exit(1);
}

$message = '';
if ($encodedMessage !== '') {
    $decoded = base64_decode($encodedMessage, true);
    if ($decoded === false) {
        fwrite(STDERR, "Uyarı mesajı okunamadı.\n");
        exit(1);
    }
    $message = trim($decoded);
}
if ($message === '') {
    $message = $subjects[$kind];
}

try {
    $recipients = jobStatusAlertRecipients();
    if (!$recipients) {
        fwrite(STDERR, "Yönetici alıcı e-posta adresi bulunamadı.\n");
        exit(2);
    }

    $pdo = getDBConnection();
    $subject = $subjects[$kind];
    $safeSubject = htmlspecialchars($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $safeTime = htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $body = '<p><strong>' . $safeSubject . '</strong></p>'
        . '<p>Zaman: ' . $safeTime . '</p>'
        . '<p>Detay: ' . $safeMessage . '</p>'
        . '<p>Bu e-posta Proars CRM santral sağlık kontrolünden gönderilmiştir.</p>';

    $stmt = $pdo->prepare(
        "INSERT INTO mail_outbox (to_emails, subject, body, status, context, related_type, related_id, user_id, created_at)
         VALUES (?, ?, ?, 'queued', 'telephony_health', 'telephony_health', 0, 0, NOW())"
    );
    $stmt->execute([implode(', ', $recipients), $subject, $body]);
    echo "Kuyruğa eklendi: " . count($recipients) . " alıcı\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'E-posta kuyruğa eklenemedi: ' . $e->getMessage() . "\n");
    exit(1);
}

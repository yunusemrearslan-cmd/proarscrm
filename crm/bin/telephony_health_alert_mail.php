<?php
/**
 * Proars CRM - Santral sağlık uyarısı e-posta kuyruğu (CLI).
 *
 * telephony_health_check.ps1 bu betiği çağırır. Aktif yönetici/manager
 * e-postalarına (ve mail_admin_email ayarına) merkezi notify() ile HTML
 * uyarıyı gönderir.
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
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'telephony_alert_dedup.php';

$kind = (string)($argv[1] ?? '');
$encodedMessage = (string)($argv[2] ?? '');
$eventMap = [
    'failure' => 'telephony.health_failed',
    'reminder' => 'telephony.health_reminder',
    'recovery' => 'telephony.health_recovery',
];
if (!isset($eventMap[$kind])) {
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
    $message = $eventMap[$kind];
}

// Alert deduplication: skip duplicate alerts during extended outages.
$telephonyOk = ($kind === 'recovery');
$dedupResult = telephonyAlertShouldSend(!$telephonyOk);
if (!$dedupResult['send']) {
    echo "Uyarı atlandı (tekilleştirme): " . $dedupResult['message'] . "\n";
    exit(0);
}

try {
    $emails = jobStatusAlertRecipients();
    if (!$emails) {
        fwrite(STDERR, "Yönetici alıcı e-posta adresi bulunamadı.\n");
        exit(2);
    }
    $recipients = array_map(static fn($e) => ['email' => $e, 'name' => ''], $emails);
    $pdo = getDBConnection();
    $adminIds = [];
    try {
        $rows = $pdo->query("SELECT id FROM users WHERE is_active = 1 AND role IN ('admin','manager')")->fetchAll(PDO::FETCH_COLUMN);
        $adminIds = array_map('intval', $rows ?: []);
    } catch (Throwable $e) {
    }
    notify($eventMap[$kind], ['detail' => $message, 'recipient_ids' => $adminIds], $recipients);
    echo "Bildirim gönderildi: " . count($recipients) . " alıcı\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Bildirim gönderilemedi: ' . $e->getMessage() . "\n");
    exit(1);
}

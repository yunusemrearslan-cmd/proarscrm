<?php
/**
 * Proars CRM - Başarısız e-postaları yeniden gönderen CLI betiği
 *
 * Kullanım:
 *   php crm/tools/retry_failed_mail.php
 *   php crm/tools/retry_failed_mail.php --limit=100
 *
 * Windows Görev Zamanlayıcı / cron ile düzenli çalıştırılabilir.
 * SMTP ayarları düzeltildikten sonra başarısız ve atlanmış
 * mail_outbox kayıtlarını en eskiden başlayarak yeniden dener.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit;
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'mailer.php';

$limit = 50;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $match)) {
        $limit = max(1, min(500, (int)$match[1]));
    }
}

$pdo = getDBConnection();
$summary = resendFailedMailOutbox($pdo, $limit);

echo "=== MAIL OUTBOX RETRY ===\n";
echo 'Denenen: ' . $summary['attempted'] . "\n";
echo 'Gönderilen: ' . $summary['sent'] . "\n";
echo 'Başarısız: ' . $summary['failed'] . "\n";

exit($summary['failed'] > 0 ? 1 : 0);

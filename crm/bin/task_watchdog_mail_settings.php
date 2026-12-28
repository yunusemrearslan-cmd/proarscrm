<?php
/**
 * Proars CRM - Görev bekçisi SMTP yedeği için ayar okuyucu (CLI).
 *
 * settings tablosundaki gerçek mail ayarlarını ve uyarı alıcılarını JSON
 * olarak yazar. SMTP parolası mailer.php ile aynı sırayla çözülür:
 * SMTP_PASSWORD ortam değişkeni > crm/config/secrets.php > settings.smtp_password.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'mailer.php';
require_once INCLUDES_PATH . 'job_status.php';

try {
    $pdo = getDBConnection();
    $smtp = getSmtpSettings($pdo);
    $smtp['recipients'] = jobStatusAlertRecipients();
    echo json_encode($smtp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    fwrite(STDERR, 'Mail ayarlari okunamadi: ' . $e->getMessage() . "\n");
    exit(1);
}

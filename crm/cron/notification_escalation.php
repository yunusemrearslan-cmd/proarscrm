<?php
/**
 * Proars CRM · Cron: eski kritik uyarıların yöneticilere hatırlatılması (escalation)
 *
 * notifications tablosundaki okunmamış kritik uyarıları (telephony.health_failed,
 * security.login_blocked, sla.breached) belirtilen saat eşiğinin ötesinde
 * kalanları yöneticilere bir hatırlatma e-postası olarak iletir.
 * Çalıştırma: php crm/cron/notification_escalation.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once INCLUDES_PATH . 'notifications.php';

$hoursThreshold = isset($argv[1]) ? max(1, (int)$argv[1]) : 2;

try {
    $pdo = getDBConnection();
} catch (Throwable $e) {
    error_log('Escalation cron: DB bağlantı hatası: ' . $e->getMessage());
    echo "notification_escalation error: " . $e->getMessage() . "\n";
    exit(1);
}

try {
    $n = escalateStaleCriticalAlerts($pdo, $hoursThreshold);
    error_log("Escalation cron: {$n} hatırlatma gönderildi.");
    echo "reminded=" . $n . "\n";
    exit(0);
} catch (Throwable $e) {
    error_log('Escalation cron error: ' . $e->getMessage());
    echo "notification_escalation error: " . $e->getMessage() . "\n";
    exit(1);
}

<?php
/** 
 * Cron job: Email queue retry + SLA breach detection
 * 
 * Kullanım: php crm/cron/email_sla_queue.php
 * 
 * - Tekrar deneme (retry): expired mail_send_queue kayıtlarını işler,
 *   SMTP hatalarına göre transient/permanent ayırıp eksponensiyel geri çekme ile
 *   tekrar kuyruğa alınır; max 4 deneme.
 * - SLA ihlali (breach): ITSM ticket'larda resolve_due_at < NOW && NOT paused &&
 *   NOT resolved/closed/ cancelled; assignee ve yöneticiye e-polar gönderir.
 * 
 * Cron örneği (5 dakikada bir):
 *   0,5,10,15,20,25,30,35,40,45,50,55 * * * * php /path/to/crm/cron/email_sla_queue.php >> /var/log/email_sla.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

// Proars CRM bootstrap
$root = __DIR__ . '/..';
require_once $root . '/config/app.php';
require_once $root . '/includes/functions.php';

// ITSM bootstrap (sla_engine ve ilgili sabitler için) - sabitler zaten tanımlıysa sessizce geç
@require_once $root . '/../itsm/config/bootstrap.php';

// PDO bağlantısı
try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Veritabanı bağlantısı kurulamadı: " . $e->getMessage() . "\n");
}

// === 1. E-posta kuyruğu tekrar denemesi ===
// 5 dakikadan eski 'sending' kayıtları kuyruğa geri al
try {
    $pdo->exec("UPDATE mail_send_queue SET status = 'queued', send_after = NOW(), updated_at = NOW() WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
} catch (Throwable $e) {
    error_log("[email_sla_queue] Sending->queued recovery error: " . $e->getMessage());
}

// Expired 'queued' kayıtları gönder (limit 5, budgetsuz = süresiz)
try {
    require_once INCLUDES_PATH . 'email_phase2.php';
    $result = emailProcessSendQueue($pdo, 5, 0); // limit=5, no budget timeout
    $sent = $result['sent'] ?? 0;
    $failed = $result['failed'] ?? 0;
    error_log("[email_sla_queue] Email retry: sent=$sent failed=$failed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] Email retry fatal error: " . $e->getMessage());
}

// === 2. SLA uyarı ve ihlal tespiti ===
try {
    itsmMarkSlaWarnings();
    error_log("[email_sla_queue] SLA warning check completed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] SLA warning check fatal error: " . $e->getMessage());
}
try {
    itsmMarkBreaches();
    error_log("[email_sla_queue] SLA breach check completed");
} catch (Throwable $e) {
    error_log("[email_sla_queue] SLA breach check fatal error: " . $e->getMessage());
}

error_log("Cron email_sla_queue tamamlandı.\n");
exit(0);
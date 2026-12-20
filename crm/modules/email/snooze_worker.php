<?php
/**
 * Proars CRM - E-posta erteleme işçisi (CLI).
 *
 * Zamanı dolan ertelenmiş mailleri gelen kutusuna geri taşır.
 *
 * Kullanım:
 *   php crm/modules/email/snooze_worker.php
 *   php bin/run_job.php email_snooze   (zamanlanmış görev)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once INCLUDES_PATH . 'email_phase2.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$now = date('Y-m-d H:i:s');
$stmt = $pdo->prepare("UPDATE mail_messages SET folder = 'inbox', snooze_until = NULL, updated_at = NOW() WHERE snooze_until IS NOT NULL AND snooze_until <= ? AND folder <> 'trash' AND deleted_at IS NULL");
$stmt->execute([$now]);
$moved = $stmt->rowCount();

echo "Ertelenmiş mail: $moved geri taşındı." . PHP_EOL;
$exitCode = 0;
$GLOBALS['crm_job_exit_code'] = $exitCode;
exit($exitCode);

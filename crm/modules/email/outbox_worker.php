<?php
/**
 * Proars CRM - E-posta gönderim kuyruğu işçisi (CLI).
 *
 * Kullanım:
 *   php crm/modules/email/outbox_worker.php
 *   php bin/run_job.php mail_outbox        (zamanlanmış görev)
 *
 * Zamanlanmış görev her 2 dakikada bir çalışır (bkz. docs/BACKGROUND_JOBS.md).
 * Sayfa açılışındaki emailProcessSendQueueOnPageLoad çağrısı yedek yol olarak
 * kalır; kuyruk kaydı atomik olarak sahiplenildiği için iki yol aynı maili iki
 * kez göndermez. İki yol aynı kilit dosyasını kullanır.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require_once __DIR__ . '/../../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';

require_once INCLUDES_PATH . 'email_phase2.php';
$lock = emailAcquireSendQueueLock();
if ($lock === null) {
    // Kilit alınamadı: ya dosya açılamadı ya da başka bir işlem çalışıyor.
    // Ayırt etmek için dosya varlığını kontrol et.
    echo 'Mail kuyruğu başka bir işlemde; bu çalışma atlandı.' . PHP_EOL;
    exit(0);
}

$pdo = getDBConnection();
$total = ['sent' => 0, 'failed' => 0];
$batchSize = 10;
$budgetSeconds = 90.0;
$startedAt = microtime(true);
try {
    for ($i = 0; $i < 10; $i++) {
        $remaining = $budgetSeconds - (microtime(true) - $startedAt);
        if ($remaining <= 1) break;
        $res = emailProcessSendQueue($pdo, $batchSize, $remaining);
        $total['sent'] += (int)$res['sent'];
        $total['failed'] += (int)$res['failed'];
        if ((int)$res['sent'] + (int)$res['failed'] < $batchSize) break;
    }
} finally {
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

echo "Mail kuyruğu: {$total['sent']} gönderildi, {$total['failed']} başarısız." . PHP_EOL;
$exitCode = $total['failed'] > 0 ? 1 : 0;
// bin/run_job.php bu değeri okuyup görev durumunu hata olarak kaydeder.
$GLOBALS['crm_job_exit_code'] = $exitCode;
exit($exitCode);

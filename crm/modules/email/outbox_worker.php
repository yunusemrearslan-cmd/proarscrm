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
 *
 * Sinyal işleme: SIGTERM/SIGINT alındığında mevcut gönderim tamamlanır,
 * kilit serbest bırakılır ve temiz çıkış yapılır.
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
    echo 'Mail kuyruğu başka bir işlemde; bu çalışma atlandı.' . PHP_EOL;
    exit(0);
}

// Sinyal işleme: mevcut gönderim bitince temiz çıkış
$shutdownRequested = false;
$signalHandler = function (int $signal) use (&$shutdownRequested): void {
    $shutdownRequested = true;
};
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, $signalHandler);
    pcntl_signal(SIGINT, $signalHandler);
    pcntl_async_signals(true);
}

$pdo = getDBConnection();
$total = ['sent' => 0, 'failed' => 0];
$batchSize = 10;
$budgetSeconds = 90.0;
$startedAt = microtime(true);
$shutdownClean = true;
try {
    for ($i = 0; $i < 10; $i++) {
        if ($shutdownRequested) {
            echo 'Sinyal alındı; mevcut gönderim tamamlandı, temiz çıkış.' . PHP_EOL;
            break;
        }
        $remaining = $budgetSeconds - (microtime(true) - $startedAt);
        if ($remaining <= 1) break;
        $res = emailProcessSendQueue($pdo, $batchSize, $remaining);
        $total['sent'] += (int)$res['sent'];
        $total['failed'] += (int)$res['failed'];
        if ((int)$res['sent'] + (int)$res['failed'] < $batchSize) break;
    }
} catch (Throwable $e) {
    $shutdownClean = false;
    error_log('Outbox worker error: ' . $e->getMessage());
    echo 'Hata: ' . $e->getMessage() . PHP_EOL;
} finally {
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

echo "Mail kuyruğu: {$total['sent']} gönderildi, {$total['failed']} başarısız." . PHP_EOL;
$exitCode = $shutdownClean && $total['failed'] === 0 ? 0 : ($total['failed'] > 0 ? 1 : 0);
// bin/run_job.php bu değeri okuyup görev durumunu hata olarak kaydeder.
$GLOBALS['crm_job_exit_code'] = $exitCode;
exit($exitCode);

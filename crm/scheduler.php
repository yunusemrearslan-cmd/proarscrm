<?php
/**
 * Proars CRM · Zamanlanmış işler (CLI)
 *
 * Sıra: 1) IT SM SLA eskalasyonu  2) Teklif ve sözleşme hatırlatmaları
 *
 * Çalıştırma: php crm/scheduler.php
 * Günlük     : crm/logs/scheduler.log
 * Kilit      : crm/tmp/scheduler.lock (flock; çift çalışmayı engeller)
 *
 * Yedekleme bu betikte yapılmaz; günlük görev çalıştırır (bin/daily_backup.php). Bu görev veritabanı ve uygulama dosyaları arşivini birlikte yapar.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    die("Bu script sadece komut satırı (CLI) ile çalıştırılabilir.\n");
}

require_once __DIR__ . '/config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$logFile = __DIR__ . '/logs/scheduler.log';

function schedulerLog(string $message): void
{
    global $logFile;
    file_put_contents($logFile, date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL, FILE_APPEND);
}

// Tek çalışma kilidi: süreç bitince kilit kendiliğinden açılır.
$lockFile = __DIR__ . '/tmp/scheduler.lock';
$lockHandle = fopen($lockFile, 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    schedulerLog('Atlandı: başka bir scheduler çalışıyor.');
    exit(0);
}
register_shutdown_function(static function () use ($lockHandle, $lockFile): void {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
    @unlink($lockFile);
});

$startedAt = microtime(true);
$startedAtText = date('Y-m-d H:i:s');
$errors = [];
schedulerLog('=== Başladı (PID ' . getmypid() . ') ===');

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    $message = 'DB bağlantı hatası: ' . $e->getMessage();
    schedulerLog($message);
    jobStatusRecord('live_scheduler', [
        'status' => 'error',
        'started_at' => $startedAtText,
        'finished_at' => date('Y-m-d H:i:s'),
        'duration_s' => round(microtime(true) - $startedAt, 2),
        'exit_code' => 1,
        'message' => $message,
        'error' => $e->getMessage(),
        'output' => $message,
    ]);
    $GLOBALS['crm_job_exit_code'] = 1;
    exit(1);
}

// 1. SLA eskalasyonu (motor kendi bekleme süresini ve eşiklerini denetler)
try {
    require_once INCLUDES_PATH . 'sla_escalation.php';
    $summary = itsmEscalationRun($pdo, true);
    schedulerLog(sprintf(
        'SLA eskalasyonu: %d çağrı, %d bildirim, %d atlandı',
        (int)($summary['tickets'] ?? 0),
        (int)($summary['sent'] ?? 0),
        (int)($summary['skipped'] ?? 0)
    ));
} catch (Throwable $e) {
    $errors[] = 'SLA eskalasyonu: ' . $e->getMessage();
    schedulerLog('SLA eskalasyonu hatası: ' . $e->getMessage());
}

// 2. Hatırlatmalar
try {
    require_once INCLUDES_PATH . 'reminder_mailer.php';
    sendOverdueQuoteReminders($pdo);
    sendContractExpiryReminders($pdo);
    schedulerLog('Hatırlatmalar tamamlandı.');
} catch (Throwable $e) {
    $errors[] = 'Hatırlatmalar: ' . $e->getMessage();
    schedulerLog('Hatırlatma hatası: ' . $e->getMessage());
}

// 2b. Sözleşme süresi dolma ve fatura vadesi geçme bildirimleri (notify)
require_once INCLUDES_PATH . 'notifications.php';
try {
    $staffRecipients = crmStaffRecipients($pdo);
    $stmt = $pdo->query("SELECT id, contract_no, end_date, created_by FROM contracts WHERE status = 'active' AND end_date IS NOT NULL AND end_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY))");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        notify('contract.expiring', ['id' => (int)$c['id'], 'contract_no' => $c['contract_no'], 'end_date' => $c['end_date'], 'recipient_ids' => [(int)($c['created_by'] ?? 0)]], $staffRecipients);
        $pdo->prepare("UPDATE contracts SET reminder_sent_at = NOW() WHERE id = ?")->execute([(int)$c['id']]);
    }
    schedulerLog('Sözleşme süresi dolma bildirimleri tamamlandı.');
} catch (Throwable $e) {
    $errors[] = 'Sözleşme süresi dolma bildirimi: ' . $e->getMessage();
    schedulerLog('Sözleşme süresi dolma bildirimi hatası: ' . $e->getMessage());
}
try {
    $staffRecipients = crmStaffRecipients($pdo);
    $stmt = $pdo->query("SELECT id, invoice_no, due_date, total_amount, total_currency FROM invoices WHERE due_date IS NOT NULL AND due_date < CURDATE() AND payment_status != 'paid' AND status NOT IN ('cancelled','paid') AND (reminder_sent_at IS NULL OR reminder_sent_at < DATE_SUB(NOW(), INTERVAL 7 DAY))");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $inv) {
        notify('invoice.overdue', ['id' => (int)$inv['id'], 'invoice_no' => $inv['invoice_no'], 'due_date' => $inv['due_date'], 'total_amount' => $inv['total_amount'], 'total_currency' => $inv['total_currency']], $staffRecipients);
        $pdo->prepare("UPDATE invoices SET reminder_sent_at = NOW() WHERE id = ?")->execute([(int)$inv['id']]);
    }
    schedulerLog('Fatura vadesi geçme bildirimleri tamamlandı.');
} catch (Throwable $e) {
    $errors[] = 'Fatura vadesi geçme bildirimi: ' . $e->getMessage();
    schedulerLog('Fatura vadesi geçme bildirimi hatası: ' . $e->getMessage());
}

// 3. SLA ihlali bildirimleri (ITSM)
$prevErrorHandler = set_error_handler(function (int $level, string $message): bool {
    if (stripos($message, 'already defined') !== false) {
        return true;
    }
    return false;
});
require_once __DIR__ . '/../itsm/config/bootstrap.php';
restore_error_handler();
try {
    require_once __DIR__ . '/../itsm/includes/sla_engine.php';
    itsmMarkBreaches();
    schedulerLog('SLA ihlali bildirimleri tamamlandı.');
} catch (Throwable $e) {
    $errors[] = 'SLA ihlali bildirimi: ' . $e->getMessage();
    schedulerLog('SLA ihlali bildirimi hatası: ' . $e->getMessage());
}

// 4. Bildirim temizliği (gece çalışır): okunmuş/çözülmüş bildirimler + ölü kuyruk satırları
try {
    $notifDays = (int)(getenv('CRM_NOTIFICATION_CLEANUP_DAYS') ?: 30);
    $queueDays = (int)(getenv('CRM_QUEUE_CLEANUP_DAYS') ?: 7);
    $notifDeleted = 0;
    $queueDeleted = 0;
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE (is_read = 1 OR resolved_at IS NOT NULL) AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $stmt->execute([$notifDays]);
    $notifDeleted = $stmt->rowCount();
    $stmt = $pdo->prepare("DELETE FROM notification_queue WHERE status = 'dead' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $stmt->execute([$queueDays]);
    $queueDeleted = $stmt->rowCount();
    schedulerLog("Bildirim temizliği: {$notifDeleted} bildirim, {$queueDeleted} ölü kuyruk satırı silindi.");
} catch (Throwable $e) {
    $errors[] = 'Bildirim temizliği: ' . $e->getMessage();
    schedulerLog('Bildirim temizliği hatası: ' . $e->getMessage());
}

// 5. Ölü kuyruk (dead letter) otomatik yeniden deneme (gece çalışır)
try {
    $maxAgeDays = (int)(getenv('CRM_DEAD_LETTER_RETRY_AGE_DAYS') ?: 1);
    $retried = 0;
    $skipped = 0;
    $stmt = $pdo->prepare("SELECT id FROM notification_queue WHERE status = 'dead' AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id ASC");
    $stmt->execute([$maxAgeDays]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $qid = (int)$row['id'];
        if (retryDeadLetter($pdo, $qid)) {
            $retried++;
        } else {
            $skipped++;
        }
    }
    schedulerLog("Dead letter retry: {$retried} yeniden kuyruğa alındı, {$skipped} atlandı.");
} catch (Throwable $e) {
    $errors[] = 'Dead letter retry: ' . $e->getMessage();
    schedulerLog('Dead letter retry hatası: ' . $e->getMessage());
}

$finishedAt = date('Y-m-d H:i:s');
$duration = round(microtime(true) - $startedAt, 2);
if ($errors) {
    $message = 'Zamanlanmış işler hata ile bitti: ' . implode('; ', $errors);
    schedulerLog($message);
    jobStatusRecord('live_scheduler', [
        'status' => 'error',
        'started_at' => $startedAtText,
        'finished_at' => $finishedAt,
        'duration_s' => $duration,
        'exit_code' => 1,
        'message' => $message,
        'error' => implode("\n", $errors),
        'output' => $message,
    ]);
    schedulerLog('=== Bitti (' . round(microtime(true) - $startedAt, 1) . ' sn) ===');
    $GLOBALS['crm_job_exit_code'] = 1;
    exit(1);
}

jobStatusRecord('live_scheduler', [
    'status' => 'success',
    'started_at' => $startedAtText,
    'finished_at' => $finishedAt,
    'duration_s' => $duration,
    'exit_code' => 0,
    'message' => 'Zamanlanmış işler tamamlandı.',
    'error' => '',
    'output' => 'Tüm adımlar tamamlandı.',
]);
schedulerLog('=== Bitti (' . round(microtime(true) - $startedAt, 1) . ' sn) ===');
$GLOBALS['crm_job_exit_code'] = 0;
exit(0);

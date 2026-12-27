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
schedulerLog('=== Başladı (PID ' . getmypid() . ') ===');

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    schedulerLog('DB bağlantı hatası: ' . $e->getMessage());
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
    schedulerLog('SLA eskalasyonu hatası: ' . $e->getMessage());
}

// 2. Hatırlatmalar
try {
    require_once INCLUDES_PATH . 'reminder_mailer.php';
    sendOverdueQuoteReminders($pdo);
    sendContractExpiryReminders($pdo);
    schedulerLog('Hatırlatmalar tamamlandı.');
} catch (Throwable $e) {
    schedulerLog('Hatırlatma hatası: ' . $e->getMessage());
}

schedulerLog('=== Bitti (' . round(microtime(true) - $startedAt, 1) . ' sn) ===');
exit(0);

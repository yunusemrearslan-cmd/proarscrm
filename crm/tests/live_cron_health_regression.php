<?php
/**
 * Canlı cron işleri, yedek dosyaları ve gecikme uyarıları regresyon testi.
 *
 * Geçici status ve yedek dizinleri ile sahte uyarı göndericisi kullanır;
 * gerçek e-posta göndermez, gerçek status/yedek dosyalarına dokunmaz.
 *
 * Çalıştırma: php crm/tests/run_regression.php live_cron_health
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'job_status.php';

$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

function lch_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$statusDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_live_job_status_' . $suffix;
$backupDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_live_backup_' . $suffix;
$oldStatusDir = getenv('CRM_JOB_STATUS_DIR');
$oldThreshold = getenv('CRM_JOB_FAILURE_ALERT_THRESHOLD');
$oldBackupDir = getenv('PROARS_BACKUP_DIR');
$oldMaxAge = getenv('CRM_BACKUP_MAX_AGE_MINUTES');

try {
    mkdir($statusDir, 0775, true);
    mkdir($backupDir, 0775, true);
    putenv('CRM_JOB_STATUS_DIR=' . $statusDir);
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');
    putenv('PROARS_BACKUP_DIR=' . $backupDir);
    putenv('CRM_BACKUP_MAX_AGE_MINUTES');

    $dumpFile = $backupDir . DIRECTORY_SEPARATOR . 'proars_crm_2026-12-29_023001.sql';
    $archiveFile = $backupDir . DIRECTORY_SEPARATOR . 'proars_crm_files_2026-12-29_023001.zip';
    file_put_contents($dumpFile, '-- dump');
    file_put_contents($archiveFile, 'zip-data');

    // 1. Tanımlar
    $definitions = jobStatusDefinitions();
    foreach (['live_scheduler', 'live_mail_archive', 'live_reminders'] as $key) {
        lch_check("Canlı iş tanımı var: {$key}",
            isset($definitions[$key])
            && !empty($definitions[$key]['monitor_staleness'])
            && (int)($definitions[$key]['max_age_minutes'] ?? 0) > 0
            && (int)($definitions[$key]['failure_alert_threshold'] ?? 0) === 1,
            json_encode($definitions[$key] ?? null));
    }
    lch_check('Yedek dosyaları sanal iş tanımı var',
        isset($definitions['backup_files'])
        && !empty($definitions['backup_files']['virtual'])
        && !empty($definitions['backup_files']['monitor_staleness'])
        && (int)($definitions['backup_files']['max_age_minutes'] ?? 0) > 0);
    lch_check('Canlı işler ve yedek dosyaları temel iş listesinde',
        array_diff(['live_scheduler', 'live_mail_archive', 'live_reminders', 'backup_files'], jobStatusCoreKeys()) === []);
    lch_check('Gecikme izleme listesi canlı işleri ve yedek dosyalarını içerir',
        array_diff(['live_scheduler', 'live_mail_archive', 'live_reminders', 'backup_files'], jobStatusStalenessKeys()) === []);

    $alerts = [];
    $okNotifier = static function (array $record, array $recipients) use (&$alerts): array {
        $alerts[] = ['record' => $record, 'recipients' => $recipients];
        return ['ok' => true, 'error' => ''];
    };
    $errorRecord = static fn(string $msg, string $finishedAt = ''): array => [
        'status' => 'error',
        'started_at' => $finishedAt !== '' ? $finishedAt : date('Y-m-d H:i:s'),
        'finished_at' => $finishedAt !== '' ? $finishedAt : date('Y-m-d H:i:s'),
        'duration_s' => 0.8,
        'exit_code' => 1,
        'message' => 'Görev hata kodu ile bitti: 1',
        'error' => $msg,
    ];
    $successRecord = static fn(string $finishedAt, string $msg = 'Tamamlandı'): array => [
        'status' => 'success',
        'started_at' => $finishedAt,
        'finished_at' => $finishedAt,
        'duration_s' => 0.5,
        'exit_code' => 0,
        'message' => $msg,
        'error' => '',
    ];

    // 2. Canlı işler ilk hatada hemen uyarır
    jobStatusRecord('live_mail_archive', $errorRecord('Arşiv tablosu kilidi'), $okNotifier);
    $row = jobStatusRead('live_mail_archive');
    lch_check('Canlı arşiv işi ilk hatada uyarı gönderir',
        count($alerts) === 1
        && (int)$row['consecutive_failures'] === 1
        && !empty($row['alert_sent_at'])
        && ($alerts[0]['record']['job_key'] ?? '') === 'live_mail_archive'
        && str_contains((string)($alerts[0]['record']['error'] ?? ''), 'Arşiv tablosu kilidi'));
    jobStatusRecord('live_mail_archive', $successRecord(date('Y-m-d H:i:s')), $okNotifier);
    $row = jobStatusRead('live_mail_archive');
    lch_check('Canlı arşiv işi başarıda uyarı durumunu temizler',
        $row['alert_sent_at'] === null && $row['alert_error'] === '' && (int)$row['consecutive_failures'] === 0);

    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=0');
    $before = count($alerts);
    jobStatusRecord('live_reminders', $errorRecord('Hatırlatıcı bölümü hatası'), $okNotifier);
    $row = jobStatusRead('live_reminders');
    lch_check('Eşik 0 iken canlı iş hatası uyarı göndermez',
        count($alerts) === $before && (int)$row['consecutive_failures'] === 1);
    putenv('CRM_JOB_FAILURE_ALERT_THRESHOLD=3');

    // 3. Gecikmiş canlı iş uyarısı: bir kez gönderilir, düzelince temizlenir
    $now = time();
    $oldFinished = date('Y-m-d H:i:s', $now - 48 * 3600);
    $alerts = [];
    jobStatusRecord('live_scheduler', $successRecord($oldFinished), $okNotifier);
    $all = jobStatusAll($now, ['backup_dir' => $backupDir]);
    lch_check('Eski başarılı canlı iş kaydı Gecikmiş sayılır',
        jobStatusHealth($all['live_scheduler'], $now)['state'] === 'stale',
        json_encode($all['live_scheduler'], JSON_UNESCAPED_UNICODE));

    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    $row = jobStatusRead('live_scheduler');
    $schedulerAlert = null;
    foreach ($alerts as $alert) {
        if (($alert['record']['job_key'] ?? '') === 'live_scheduler') {
            $schedulerAlert = $alert;
        }
    }
    lch_check('Gecikmiş canlı iş için gecikme uyarısı gönderilir',
        $summary['alerts'] === 1
        && count($alerts) === 1
        && $schedulerAlert !== null
        && ($schedulerAlert['record']['health_label'] ?? '') === 'Gecikmiş'
        && str_contains((string)($schedulerAlert['record']['health_detail'] ?? ''), '2880 dk')
        && !empty($row['stale_alert_sent_at'])
        && $row['stale_alert_error'] === '',
        json_encode(['summary' => $summary, 'row' => $row, 'alerts' => $alerts], JSON_UNESCAPED_UNICODE));

    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    lch_check('Aynı gecikme tekrarında ikinci uyarı gönderilmez',
        $summary['alerts'] === 0 && count($alerts) === 1,
        json_encode($summary, JSON_UNESCAPED_UNICODE));

    jobStatusRecord('live_scheduler', $successRecord(date('Y-m-d H:i:s', $now)), $okNotifier);
    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    $row = jobStatusRead('live_scheduler');
    lch_check('İş zamanında çalışınca gecikme uyarı işareti temizlenir',
        $summary['alerts'] === 0 && $summary['problems'] === 0
        && $row['stale_alert_sent_at'] === null && $row['stale_alert_error'] === '',
        json_encode(['summary' => $summary, 'row' => $row], JSON_UNESCAPED_UNICODE));

    // 4. Yedek dosyası sağlığı ve gecikme uyarısı
    $health = jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir]);
    lch_check('Güncel veritabanı dökümü ve dosya arşivi sağlıklı sayılır',
        $health['state'] === 'healthy'
        && !empty($health['files']['dump']['exists'])
        && !empty($health['files']['archive']['exists'])
        && empty($health['files']['archive']['stale']),
        json_encode($health, JSON_UNESCAPED_UNICODE));

    touch($dumpFile, $now - 2 * 24 * 3600);
    touch($archiveFile, $now - 2 * 24 * 3600);
    $health = jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir]);
    lch_check('Eski yedek dosyaları Gecikmiş sayılır',
        $health['state'] === 'stale'
        && !empty($health['files']['dump']['stale'])
        && !empty($health['files']['archive']['stale'])
        && str_contains($health['detail'], 'gecikmiş'),
        json_encode($health, JSON_UNESCAPED_UNICODE));

    $all = jobStatusAll($now, ['backup_dir' => $backupDir]);
    lch_check('Yedek dosyaları sanal satırı Gecikmiş sağlık durumunu gösterir',
        jobStatusHealth($all['backup_files'], $now)['state'] === 'stale'
        && $all['backup_files']['status'] === 'error'
        && str_contains((string)$all['backup_files']['error'], 'gecikmiş'),
        json_encode($all['backup_files'], JSON_UNESCAPED_UNICODE));

    $alerts = [];
    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    $backupAlert = null;
    foreach ($alerts as $alert) {
        if (($alert['record']['job_key'] ?? '') === 'backup_files') {
            $backupAlert = $alert;
        }
    }
    $storedBackup = jobStatusRead('backup_files');
    lch_check('Gecikmiş yedek dosyaları için uyarı gönderilir',
        $summary['alerts'] === 1
        && $backupAlert !== null
        && str_contains((string)($backupAlert['record']['health_detail'] ?? ''), 'gecikmiş')
        && !empty($storedBackup['stale_alert_sent_at']),
        json_encode(['summary' => $summary, 'alerts' => $alerts, 'stored' => $storedBackup], JSON_UNESCAPED_UNICODE));

    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    lch_check('Aynı yedek gecikmesi tekrarında ikinci uyarı gönderilmez',
        $summary['alerts'] === 0, json_encode($summary, JSON_UNESCAPED_UNICODE));

    touch($dumpFile, $now);
    touch($archiveFile, $now);
    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    $storedBackup = jobStatusRead('backup_files');
    lch_check('Yedekler tazelenince gecikme uyarı işareti temizlenir',
        $summary['alerts'] === 0 && $summary['problems'] === 0
        && $storedBackup['stale_alert_sent_at'] === null
        && $storedBackup['stale_alert_error'] === '',
        json_encode(['summary' => $summary, 'stored' => $storedBackup], JSON_UNESCAPED_UNICODE));

    unlink($archiveFile);
    $health = jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir]);
    $all = jobStatusAll($now, ['backup_dir' => $backupDir]);
    lch_check('Eksik dosya arşivi eksik/gecikmiş sayılır',
        $health['state'] === 'missing'
        && empty($health['files']['archive']['exists'])
        && str_contains($health['detail'], 'Dosya arşivi bulunamadı')
        && jobStatusHealth($all['backup_files'], $now)['label'] === 'Yedek eksik',
        json_encode($health, JSON_UNESCAPED_UNICODE));

    $alerts = [];
    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    lch_check('Eksik yedek dosyası için uyarı gönderilir',
        $summary['alerts'] === 1 && count($alerts) === 1
        && ($alerts[0]['record']['job_key'] ?? '') === 'backup_files'
        && str_contains((string)($alerts[0]['record']['health_detail'] ?? ''), 'Dosya arşivi bulunamadı'),
        json_encode(['summary' => $summary, 'alerts' => $alerts], JSON_UNESCAPED_UNICODE));

    file_put_contents($archiveFile, 'zip-data-2');
    touch($archiveFile, $now);
    $summary = jobStatusRunStalenessAlerts($okNotifier, $now, ['backup_dir' => $backupDir]);
    lch_check('Yedek dosyası geri gelince eksik uyarı işareti temizlenir',
        $summary['alerts'] === 0 && $summary['problems'] === 0
        && jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir])['state'] === 'healthy',
        json_encode($summary, JSON_UNESCAPED_UNICODE));

    // 5. Yaş sınırı seçeneği ve boş dosya kontrolü
    file_put_contents($dumpFile, '');
    $health = jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir]);
    lch_check('Boş veritabanı dökümü geçersiz sayılır',
        $health['state'] === 'missing'
        && str_contains($health['detail'], 'Veritabanı dökümü bulunamadı veya boş'),
        json_encode($health, JSON_UNESCAPED_UNICODE));
    file_put_contents($dumpFile, '-- dump');
    touch($dumpFile, $now - 2 * 3600);
    $health = jobStatusBackupFilesHealth($now, ['backup_dir' => $backupDir, 'max_age_minutes' => 60]);
    lch_check('Yedek yaş sınırı seçeneği uygulanır',
        $health['state'] === 'stale' && !empty($health['files']['dump']['stale'])
        && (int)$health['max_age_minutes'] === 60,
        json_encode($health, JSON_UNESCAPED_UNICODE));

    // 6. Canlı cron betikleri durum kaydını ve hata çıkışını içerir
    $repoRoot = dirname(__DIR__, 2);
    $scriptChecks = [
        'crm/scheduler.php' => ['live_scheduler', "exit(1)"],
        'crm/cron_archive_mail_outbox.php' => ['live_mail_archive', "exit(1)"],
        'crm/cron_reminders.php' => ['live_reminders', "exit(1)"],
    ];
    foreach ($scriptChecks as $script => $needles) {
        $text = is_file($repoRoot . DIRECTORY_SEPARATOR . $script) ? (string)file_get_contents($repoRoot . DIRECTORY_SEPARATOR . $script) : '';
        lch_check("Canlı cron betiği durum kaydeder ve hata kodu döner: {$script}",
            $text !== ''
            && str_contains($text, 'jobStatusRecord(')
            && str_contains($text, $needles[0])
            && str_contains($text, $needles[1]));
    }
    $watchdogText = is_file($repoRoot . '/tools/health/task_watchdog.ps1')
        ? (string)file_get_contents($repoRoot . '/tools/health/task_watchdog.ps1') : '';
    lch_check('Görev bekçisi canlı görevleri ve iş sağlığı izleyicisini denetler',
        str_contains($watchdogText, 'Proars CRM Live Scheduler')
        && str_contains($watchdogText, 'Proars CRM Live Mail Archive')
        && str_contains($watchdogText, 'Proars CRM Live Reminders')
        && str_contains($watchdogText, 'job_health_alert.php'));
    lch_check('İş sağlığı CLI izleyicisi bulunur', is_file($repoRoot . '/crm/bin/job_health_alert.php'));
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    foreach ([
        ['CRM_JOB_STATUS_DIR', $oldStatusDir],
        ['CRM_JOB_FAILURE_ALERT_THRESHOLD', $oldThreshold],
        ['PROARS_BACKUP_DIR', $oldBackupDir],
        ['CRM_BACKUP_MAX_AGE_MINUTES', $oldMaxAge],
    ] as [$envName, $oldValue]) {
        if ($oldValue === false) {
            putenv($envName);
        } else {
            putenv($envName . '=' . $oldValue);
        }
    }
    foreach ([$statusDir, $backupDir] as $dir) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);

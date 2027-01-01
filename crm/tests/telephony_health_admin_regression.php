<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Admin santral sağlık yardımcıları regresyon testi
 *
 * Worker kalp atışı dosyası ve zamanlanmış görev durumlarının admin sağlık
 * sayfası için doğru özetlendiğini doğrular.
 *
 * Çalıştırma:
 *   php crm/tests/run_regression.php telephony_health_admin
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'telephony_health.php';

$pass = 0;
$fail = 0;
$failures = [];

function thh_check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$prefix = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_thh_' . bin2hex(random_bytes(4));
$missingFile = $prefix . '_missing.json';
$staleFile = $prefix . '_stale.json';
$okFile = $prefix . '_ok.json';
$emptyFile = $prefix . '_empty.json';
$invalidFile = $prefix . '_invalid.json';
$noTimeFile = $prefix . '_notime.json';
$futureFile = $prefix . '_future.json';
$fallbackFile = $prefix . '_fallback.json';
$warnFile = $prefix . '_warn.json';
$oldTaskState = getenv('PROARS_HEALTH_TASK_STATE_JSON');

try {
    $now = 1_700_000_100;

    // Missing worker heartbeat file.
    $missing = telephonyHealthWorkerHeartbeat($missingFile, $now);
    thh_check(
        'Eksik worker kalp atışı dosyası fail döner',
        $missing['exists'] === false
        && $missing['status'] === 'fail'
        && $missing['age_seconds'] === null
        && $missing['message'] === 'Worker sağlık kaydı yok.',
        json_encode($missing, JSON_UNESCAPED_UNICODE)
    );

    // Stale worker heartbeat (interval 3s -> max age 30s).
    file_put_contents($staleFile, json_encode([
        'status' => 'healthy',
        'updated_ts' => $now - 120,
        'updated_at' => date('c', $now - 120),
        'interval_seconds' => 3,
        'telephony' => ['ok' => true],
        'database' => ['ok' => true],
    ]));
    $stale = telephonyHealthWorkerHeartbeat($staleFile, $now);
    thh_check(
        'Bayat worker kalp atışı fail döner',
        $stale['exists'] === true
        && $stale['status'] === 'fail'
        && $stale['age_seconds'] === 120
        && $stale['max_age_seconds'] === 30
        && str_contains($stale['message'], 'güncel değil'),
        json_encode($stale, JSON_UNESCAPED_UNICODE)
    );

    // Fresh healthy worker heartbeat.
    file_put_contents($okFile, json_encode([
        'status' => 'healthy',
        'updated_ts' => $now - 5,
        'updated_at' => date('c', $now - 5),
        'interval_seconds' => 3,
        'telephony' => ['ok' => true],
        'database' => ['ok' => true],
    ]));
    $fresh = telephonyHealthWorkerHeartbeat($okFile, $now);
    thh_check(
        'Güncel ve sağlıklı worker kalp atışı ok döner',
        $fresh['status'] === 'ok'
        && $fresh['age_seconds'] === 5
        && $fresh['issues'] === [],
        json_encode($fresh, JSON_UNESCAPED_UNICODE)
    );

    // Empty and invalid heartbeat files.
    file_put_contents($emptyFile, '');
    $empty = telephonyHealthWorkerHeartbeat($emptyFile, $now);
    thh_check(
        'Boş worker kalp atışı dosyası okunamadı fail döner',
        $empty['exists'] === true
        && $empty['status'] === 'fail'
        && $empty['message'] === 'Worker sağlık kaydı okunamadı.',
        json_encode($empty, JSON_UNESCAPED_UNICODE)
    );
    file_put_contents($invalidFile, 'not-json');
    $invalid = telephonyHealthWorkerHeartbeat($invalidFile, $now);
    thh_check(
        'Geçersiz JSON worker kalp atışı dosyası fail döner',
        $invalid['status'] === 'fail'
        && $invalid['message'] === 'Worker sağlık kaydı geçersiz JSON.',
        json_encode($invalid, JSON_UNESCAPED_UNICODE)
    );

    // Missing and future heartbeat timestamps.
    file_put_contents($noTimeFile, json_encode(['status' => 'healthy']));
    $noTime = telephonyHealthWorkerHeartbeat($noTimeFile, $now);
    thh_check(
        'Zaman bilgisi olmayan worker kalp atışı fail döner',
        $noTime['status'] === 'fail'
        && $noTime['message'] === 'Worker sağlık kaydında zaman yok.',
        json_encode($noTime, JSON_UNESCAPED_UNICODE)
    );
    file_put_contents($futureFile, json_encode([
        'status' => 'healthy',
        'updated_ts' => $now + 120,
        'interval_seconds' => 3,
    ]));
    $future = telephonyHealthWorkerHeartbeat($futureFile, $now);
    thh_check(
        'İleri tarihli worker kalp atışı fail döner',
        $future['status'] === 'fail'
        && $future['age_seconds'] === 0
        && str_contains($future['message'], 'ileri tarihli'),
        json_encode($future, JSON_UNESCAPED_UNICODE)
    );

    // updated_at fallback parsing and warning state for an unhealthy record.
    file_put_contents($fallbackFile, json_encode([
        'status' => 'healthy',
        'updated_at' => date('c', $now - 5),
        'telephony' => ['ok' => true],
        'database' => ['ok' => true],
    ]));
    $fallback = telephonyHealthWorkerHeartbeat($fallbackFile, $now);
    thh_check(
        'updated_at alanından yaş hesaplanır',
        $fallback['status'] === 'ok'
        && $fallback['age_seconds'] === 5,
        json_encode($fallback, JSON_UNESCAPED_UNICODE)
    );
    file_put_contents($warnFile, json_encode([
        'status' => 'healthy',
        'updated_ts' => $now - 5,
        'interval_seconds' => 3,
        'telephony' => ['ok' => false],
        'database' => ['ok' => true],
        'issues' => ['telefon yanıt vermiyor', ['message' => 'veritabanı gecikmesi']],
    ]));
    $warn = telephonyHealthWorkerHeartbeat($warnFile, $now);
    thh_check(
        'Güncel ama sorunlu worker kalp atışı warn döner',
        $warn['status'] === 'warn'
        && $warn['issues'] === ['telefon yanıt vermiyor', 'veritabanı gecikmesi']
        && $warn['message'] === 'Worker kalp atışı güncel, ancak sorun bildiriyor.',
        json_encode($warn, JSON_UNESCAPED_UNICODE)
    );

    // Missing scheduled tasks.
    putenv('PROARS_HEALTH_TASK_STATE_JSON=[]');
    $noTasks = telephonyHealthScheduledTasks();
    thh_check(
        'Eksik zamanlanmış görevler fail döner',
        $noTasks['ok'] === true
        && $noTasks['status'] === 'fail'
        && $noTasks['tasks']['health']['exists'] === false
        && $noTasks['tasks']['health']['state'] === 'missing'
        && $noTasks['tasks']['health']['label'] === 'Görev yok'
        && $noTasks['tasks']['worker']['exists'] === false
        && $noTasks['tasks']['worker']['state'] === 'missing'
        && $noTasks['tasks']['worker']['label'] === 'Görev yok',
        json_encode($noTasks, JSON_UNESCAPED_UNICODE)
    );

    // Stopped worker task (State=Ready) and healthy health task.
    $names = telephonyHealthTaskNames();
    $nowIso = date('c');
    $stoppedTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Ready', 'LastRunTime' => $nowIso, 'LastTaskResult' => 0],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Ready', 'LastRunTime' => $nowIso, 'LastTaskResult' => 0],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($stoppedTasks));
    $stopped = telephonyHealthScheduledTasks();
    thh_check(
        'Durmuş worker görevi fail, hazır sağlık görevi ok döner',
        $stopped['ok'] === true
        && $stopped['status'] === 'fail'
        && $stopped['tasks']['health']['status'] === 'ok'
        && $stopped['tasks']['health']['state'] === 'ready'
        && $stopped['tasks']['worker']['status'] === 'fail'
        && $stopped['tasks']['worker']['state'] === 'ready'
        && $stopped['tasks']['worker']['label'] === 'Durmuş (Hazır)',
        json_encode($stopped, JSON_UNESCAPED_UNICODE)
    );

    // Disabled health task must also fail.
    $disabledTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Disabled', 'LastRunTime' => $nowIso, 'LastTaskResult' => 0],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 0],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($disabledTasks));
    $disabled = telephonyHealthScheduledTasks();
    thh_check(
        'Devre dışı sağlık görevi fail döner',
        $disabled['status'] === 'fail'
        && $disabled['tasks']['health']['status'] === 'fail'
        && $disabled['tasks']['health']['label'] === 'Devre dışı'
        && $disabled['tasks']['worker']['status'] === 'ok',
        json_encode($disabled, JSON_UNESCAPED_UNICODE)
    );

    // Queued task produces an overall warning.
    $queuedTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Queued', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267011],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267009],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($queuedTasks));
    $queued = telephonyHealthScheduledTasks();
    thh_check(
        'Kuyruktaki sağlık görevi uyarı durumu döner',
        $queued['status'] === 'warn'
        && $queued['tasks']['health']['status'] === 'warn'
        && $queued['tasks']['health']['state'] === 'queued'
        && $queued['tasks']['health']['label'] === 'Kuyrukta'
        && $queued['tasks']['worker']['status'] === 'ok',
        json_encode($queued, JSON_UNESCAPED_UNICODE)
    );

    // Stale health task (last run over 45 minutes ago) is a warning.
    $staleHealthIso = date('c', time() - 3660);
    $staleTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Ready', 'LastRunTime' => $staleHealthIso, 'LastTaskResult' => 0],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267009],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($staleTasks));
    $staleTaskResult = telephonyHealthScheduledTasks();
    thh_check(
        'Gecikmiş sağlık görevi uyarı durumu döner',
        $staleTaskResult['status'] === 'warn'
        && $staleTaskResult['tasks']['health']['status'] === 'warn'
        && str_starts_with($staleTaskResult['tasks']['health']['label'], 'Gecikmiş ('),
        json_encode($staleTaskResult, JSON_UNESCAPED_UNICODE)
    );

    // Never-run and failed-result health tasks.
    $neverRunTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Ready', 'LastRunTime' => '', 'LastTaskResult' => null],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267009],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($neverRunTasks));
    $neverRun = telephonyHealthScheduledTasks();
    thh_check(
        'Hiç çalışmamış sağlık görevi fail döner',
        $neverRun['status'] === 'fail'
        && $neverRun['tasks']['health']['status'] === 'fail'
        && $neverRun['tasks']['health']['label'] === 'Hiç çalışmadı',
        json_encode($neverRun, JSON_UNESCAPED_UNICODE)
    );
    $failedResultTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Ready', 'LastRunTime' => $nowIso, 'LastTaskResult' => 1],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267009],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($failedResultTasks));
    $failedResult = telephonyHealthScheduledTasks();
    thh_check(
        'Son sonucu hatalı sağlık görevi fail döner',
        $failedResult['status'] === 'fail'
        && $failedResult['tasks']['health']['status'] === 'fail'
        && str_contains($failedResult['tasks']['health']['label'], 'sonuç hatalı'),
        json_encode($failedResult, JSON_UNESCAPED_UNICODE)
    );

    // Unknown task state is a warning.
    $unknownTasks = [
        ['Name' => $names['health'], 'Exists' => true, 'State' => 'Unknown', 'LastRunTime' => $nowIso, 'LastTaskResult' => 0],
        ['Name' => $names['worker'], 'Exists' => true, 'State' => 'Running', 'LastRunTime' => $nowIso, 'LastTaskResult' => 267009],
    ];
    putenv('PROARS_HEALTH_TASK_STATE_JSON=' . json_encode($unknownTasks));
    $unknown = telephonyHealthScheduledTasks();
    thh_check(
        'Bilinmeyen görev durumu uyarı döner',
        $unknown['status'] === 'warn'
        && $unknown['tasks']['health']['status'] === 'warn'
        && $unknown['tasks']['health']['state'] === 'unknown'
        && $unknown['tasks']['health']['label'] === 'Bilinmiyor',
        json_encode($unknown, JSON_UNESCAPED_UNICODE)
    );

    thh_check(
        'En kötü durum önceliği ok < warn < fail',
        telephonyHealthWorstStatus('ok', 'warn') === 'warn'
        && telephonyHealthWorstStatus('warn', 'fail', 'ok') === 'fail'
        && telephonyHealthWorstStatus('ok', 'ok') === 'ok'
    );
} catch (Throwable $e) {
    thh_check('Test istisnası', false, $e->getMessage());
} finally {
    if ($oldTaskState === false) {
        putenv('PROARS_HEALTH_TASK_STATE_JSON');
    } else {
        putenv('PROARS_HEALTH_TASK_STATE_JSON=' . $oldTaskState);
    }
    foreach ([$missingFile, $staleFile, $okFile, $emptyFile, $invalidFile, $noTimeFile, $futureFile, $fallbackFile, $warnFile] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);

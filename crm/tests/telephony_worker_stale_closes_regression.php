<?php
/**
 * Proars CRM - Santral işçisi eski mock çağrı kurtarma regresyon testi
 *
 * QA veritabanını baseline dump'tan geri yükler, eski ve yeni mock çağrılar
 * eker, telephony_worker.php --once --offline çalıştırır. Yalnız eski ve hâlâ
 * ringing olan mock çağrının kapandığını doğrular:
 *  - Yeni ringing mock çağrı açık kalır.
 *  - Eski answered/held mock çağrılar kapanmaz.
 *  - Eski ringing asterisk çağrısı mock işçisi tarafından kapatılmaz.
 *
 * Test yalnız QA veritabanında çalışır.
 * Kullanım: php crm/tests/run_regression.php telephony_worker_stale_closes
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'calls.php';

$pass = 0; $fail = 0; $failures = [];
function wsc_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$worker = __DIR__ . '/../bin/telephony_worker.php';
$baseline = dirname(__DIR__) . '/sql/proars_crm_baseline.sql';
$suffix = bin2hex(random_bytes(4));
$tmpDir = getenv('CRM_TEST_TMP_DIR') ?: sys_get_temp_dir();
$lockFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.lock';
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.json';
$outFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.log';
$callIds = [];
$proc = null;

$seq = 0;
$seedCall = static function (string $provider, string $status, int $ageSeconds) use ($pdo, $suffix, &$callIds, &$seq): int {
    $seq++;
    $call = callsCreate($pdo, [
        'direction' => 'outbound',
        'provider' => $provider,
        'provider_call_id' => 'qa-wsc-' . $provider . '-' . $status . '-' . $seq . '-' . $suffix,
        'to_number' => '05320000000',
        'status' => $status,
    ], 0);
    $id = (int)($call['id'] ?? 0);
    if ($id > 0) {
        $callIds[] = $id;
        $started = date('Y-m-d H:i:s', time() - $ageSeconds);
        $pdo->prepare('UPDATE calls SET started_at = ?, answered_at = ?, updated_at = ?, created_at = ? WHERE id = ?')
            ->execute([$started, $status === 'ringing' ? null : $started, $started, $started, $id]);
    }
    return $id;
};
$recoveredCount = static function (int $callId) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM call_events WHERE call_id = ? AND event_type = 'recovered'");
    $st->execute([$callId]);
    return (int)$st->fetchColumn();
};

try {
    wsc_check('Worker ve baseline dump dosyaları bulunur', is_file($worker) && is_file($baseline));
    $mysqlBin = getenv('CRM_MYSQL_BIN') ?: (PHP_OS_FAMILY === 'Windows'
        ? 'C:/Program Files/MySQL/MySQL Server 8.0/bin/mysql.exe'
        : 'mysql');
    $adminPass = defined('MYSQL_ROOT_PASS') ? (string)MYSQL_ROOT_PASS : '';
    wsc_check('QA veritabanı yönetici erişimi tanımlı', $adminPass !== '' && is_file($mysqlBin), $mysqlBin);

    // QA veritabanını baseline dump'tan geri yükle.
    putenv('MYSQL_PWD=' . $adminPass);
    $restoreCmd = escapeshellarg($mysqlBin)
        . ' -h' . escapeshellarg(DB_HOST)
        . ' -P' . escapeshellarg((string)DB_PORT)
        . ' -u' . escapeshellarg((string)(defined('MYSQL_ROOT_USER') ? MYSQL_ROOT_USER : 'root'))
        . ' ' . escapeshellarg(DB_NAME)
        . ' < ' . escapeshellarg($baseline);
    exec($restoreCmd . ' 2>&1', $restoreOut, $restoreRc);
    wsc_check('QA veritabanı baseline dump\'tan geri yüklendi', $restoreRc === 0,
        'rc=' . $restoreRc . ' out=' . substr(implode(' | ', $restoreOut), 0, 400));
    $pdo = getDBConnection(true);

    // Eski (60 sn eşiğini aşan) ve yeni çağrıları ekle.
    $oldRingingMock = $seedCall('mock', 'ringing', 7200);
    $freshRingingMock = $seedCall('mock', 'ringing', 5);
    $oldAnsweredMock = $seedCall('mock', 'answered', 7200);
    $oldHeldMock = $seedCall('mock', 'held', 7200);
    $oldRingingAsterisk = $seedCall('asterisk', 'ringing', 7200);
    wsc_check('Test çağrıları oluşturuldu', !in_array(0, $callIds, true),
        'ids=' . implode(',', $callIds));

    $env = getenv() ?: [];
    $env['CRM_DB_NAME'] = DB_NAME;
    $cmd = [PHP_BINARY, $worker, '--once', '--offline', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2), $env);
    $started = is_resource($proc);
    if ($started) {
        fclose($pipes[0]);
        $pipes = [];
    }
    $exit = null;
    if ($started) {
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) { $exit = (int)$st['exitcode']; break; }
            usleep(50000);
        }
        if ($exit === null) { proc_terminate($proc, 9); }
        proc_close($proc);
        $proc = null;
    }
    $out = is_file($outFile) ? trim((string)@file_get_contents($outFile)) : '';
    wsc_check('Worker --once --offline çıkış 0 ile bitti', $started && $exit === 0,
        'exit=' . var_export($exit, true) . ' out=' . substr($out, 0, 600));
    wsc_check('Worker tek eski mock çağrıyı kurtardığını loglar',
        str_contains($out, 'Kurtarma: 1 yarım kalmış çağrı kapatıldı.'),
        'out=' . substr($out, 0, 600));

    $statusOf = static function (int $callId) use ($pdo): array {
        $st = $pdo->prepare('SELECT status, ended_at FROM calls WHERE id = ?');
        $st->execute([$callId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    $oldRow = $statusOf($oldRingingMock);
    wsc_check('Eski ringing mock çağrı kapatıldı',
        ($oldRow['status'] ?? '') === 'ended' && !empty($oldRow['ended_at']),
        json_encode($oldRow));
    $evSt = $pdo->prepare("SELECT message FROM call_events WHERE call_id = ? AND event_type = 'recovered' LIMIT 1");
    $evSt->execute([$oldRingingMock]);
    $recoveredMsg = (string)($evSt->fetchColumn() ?: '');
    wsc_check('Kapatılan çağrıya mock zaman aşımı kurtarma olayı yazıldı',
        str_contains($recoveredMsg, 'Mock çağrı cevaplanmadan zaman aşımına uğradı'),
        'mesaj=' . $recoveredMsg);

    wsc_check('Yeni ringing mock çağrı açık kaldı',
        ($statusOf($freshRingingMock)['status'] ?? '') === 'ringing' && $recoveredCount($freshRingingMock) === 0);
    wsc_check('Eski answered mock çağrı kapanmadı',
        ($statusOf($oldAnsweredMock)['status'] ?? '') === 'answered' && $recoveredCount($oldAnsweredMock) === 0);
    wsc_check('Eski held mock çağrı kapanmadı',
        ($statusOf($oldHeldMock)['status'] ?? '') === 'held' && $recoveredCount($oldHeldMock) === 0);
    wsc_check('Eski ringing asterisk çağrısı mock işçisiyle kapanmadı',
        ($statusOf($oldRingingAsterisk)['status'] ?? '') === 'ringing' && $recoveredCount($oldRingingAsterisk) === 0);

    $totalRecovered = 0;
    foreach ($callIds as $id) { $totalRecovered += $recoveredCount($id); }
    wsc_check('Yalnız bir çağrı için kurtarma olayı var', $totalRecovered === 1, 'adet=' . $totalRecovered);
} catch (Throwable $e) {
    wsc_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        $st = proc_get_status($proc);
        if ($st['running']) { proc_terminate($proc); }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) { usleep(50000); }
        if (proc_get_status($proc)['running']) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    try {
        foreach ($callIds as $callId) {
            $pdo->prepare('DELETE FROM call_notes WHERE call_id = ?')->execute([$callId]);
            $pdo->prepare('DELETE FROM call_events WHERE call_id = ?')->execute([$callId]);
            $pdo->prepare('DELETE FROM call_participants WHERE call_id = ?')->execute([$callId]);
            $act = $pdo->prepare('SELECT activity_id FROM calls WHERE id = ?');
            $act->execute([$callId]);
            $aid = (int)($act->fetchColumn() ?: 0);
            if ($aid > 0) { $pdo->prepare('DELETE FROM activities WHERE id = ?')->execute([$aid]); }
            $pdo->prepare('DELETE FROM calls WHERE id = ?')->execute([$callId]);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n");
    }
    foreach ([$lockFile, $healthFile, $outFile] as $file) {
        if (is_file($file)) { @unlink($file); }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

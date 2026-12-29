<?php
/**
 * Proars CRM - Santral işçisi eski mock çağrı kurtarma regresyon testi
 *
 * QA veritabanına eski ve yeni çağrılar ekler, telephony_worker.php --once --offline
 * çalıştırır. Yalnız eski ve hâlâ ringing olan mock çağrının kapandığını doğrular:
 *  - Yeni ringing mock çağrı açık kalır.
 *  - Eski answered/held mock çağrılar kapanmaz.
 *  - Eski ringing asterisk çağrısı mock işçisi tarafından kapatılmaz.
 *
 * Test yalnız QA veritabanında çalışır. QA şeması regresyon koşucusu tarafından kurulur.
 * Kullanım: php crm/tests/run_regression.php telephony_worker_stale_closes
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pass = 0; $fail = 0; $failures = [];
function wsc_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$worker = __DIR__ . '/../bin/telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$tmpDir = getenv('CRM_TEST_TMP_DIR') ?: sys_get_temp_dir();
$lockFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.lock';
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.json';
$outFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_stale_closes_' . $suffix . '.log';
$callIds = [];
$proc = null;

try {
    $seedStmt = $pdo->prepare(
        "INSERT INTO calls
            (call_no, direction, provider, provider_call_id, to_number, status,
             started_at, answered_at, created_at, updated_at)
         VALUES (?, 'outbound', ?, ?, '05320000000', ?, ?, ?, ?, ?)"
    );
    $seq = 0;
    $seedCall = static function (string $provider, string $status, int $ageSeconds) use ($pdo, $seedStmt, $suffix, &$callIds, &$seq): int {
        $seq++;
        $at = date('Y-m-d H:i:s', time() - $ageSeconds);
        $seedStmt->execute([
            'QA-WSC-' . $seq . '-' . $suffix,
            $provider,
            'qa-wsc-' . $provider . '-' . $status . '-' . $seq . '-' . $suffix,
            $status,
            $at,
            $status === 'ringing' ? null : $at,
            $at,
            $at,
        ]);
        $id = (int)$pdo->lastInsertId();
        if ($id <= 0) {
            throw new RuntimeException('Test çağrısı eklenemedi.');
        }
        $callIds[] = $id;
        return $id;
    };

    // Eski (60 sn eşiğini aşan) ve yeni çağrıları ekle.
    $oldRingingMock = $seedCall('mock', 'ringing', 7200);
    $freshRingingMock = $seedCall('mock', 'ringing', 5);
    $oldAnsweredMock = $seedCall('mock', 'answered', 7200);
    $oldHeldMock = $seedCall('mock', 'held', 7200);
    $oldRingingAsterisk = $seedCall('asterisk', 'ringing', 7200);

    $env = getenv() ?: [];
    $env['CRM_DB_NAME'] = DB_NAME;
    $cmd = [PHP_BINARY, $worker, '--once', '--offline', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2), $env);
    $started = is_resource($proc);
    $exit = null;
    if ($started) {
        fclose($pipes[0]);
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

    $stateOf = static function (int $callId) use ($pdo): array {
        $st = $pdo->prepare(
            "SELECT c.status, c.ended_at,
                    (SELECT COUNT(*) FROM call_events e WHERE e.call_id = c.id AND e.event_type = 'recovered') AS recovered_count,
                    (SELECT e.message FROM call_events e WHERE e.call_id = c.id AND e.event_type = 'recovered' LIMIT 1) AS recovered_message
             FROM calls c WHERE c.id = ?"
        );
        $st->execute([$callId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    };

    $old = $stateOf($oldRingingMock);
    wsc_check('Eski ringing mock çağrı kapandı ve kurtarma olayı yazıldı',
        ($old['status'] ?? '') === 'ended'
        && !empty($old['ended_at'])
        && (int)($old['recovered_count'] ?? 0) === 1
        && str_contains((string)($old['recovered_message'] ?? ''), 'Mock çağrı cevaplanmadan zaman aşımına uğradı'),
        json_encode($old));

    $fresh = $stateOf($freshRingingMock);
    wsc_check('Yeni ringing mock çağrı açık kaldı',
        ($fresh['status'] ?? '') === 'ringing' && (int)($fresh['recovered_count'] ?? 0) === 0,
        json_encode($fresh));

    $answered = $stateOf($oldAnsweredMock);
    $held = $stateOf($oldHeldMock);
    wsc_check('Eski answered/held mock çağrılar kapanmadı',
        ($answered['status'] ?? '') === 'answered' && (int)($answered['recovered_count'] ?? 0) === 0
        && ($held['status'] ?? '') === 'held' && (int)($held['recovered_count'] ?? 0) === 0,
        json_encode([$answered, $held]));

    $asterisk = $stateOf($oldRingingAsterisk);
    wsc_check('Eski ringing asterisk çağrısı mock işçisiyle kapanmadı',
        ($asterisk['status'] ?? '') === 'ringing' && (int)($asterisk['recovered_count'] ?? 0) === 0,
        json_encode($asterisk));
} catch (Throwable $e) {
    wsc_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        if (proc_get_status($proc)['running']) { proc_terminate($proc); }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) { usleep(50000); }
        if (proc_get_status($proc)['running']) { proc_terminate($proc, 9); }
        proc_close($proc);
    }
    try {
        foreach ($callIds as $callId) {
            $pdo->prepare('DELETE FROM call_events WHERE call_id = ?')->execute([$callId]);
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

<?php
/**
 * Proars CRM - Santral işçisi tek örnek kilidi regresyon testi
 *
 * İki gerçek worker süreci başlatır: ilk süreç özel kilit dosyasını tutar,
 * ikinci süreç kilidi alamadığı için iş yapmadan çıkar. Ağ bağlantısı kurulmaz.
 * Kullanım: php crm/tests/telephony_worker_lock_regression.php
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
function wl_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$pdo = getDBConnection();
$worker = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_telephony_worker_lock_' . $suffix . '.lock';
$firstOutFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_telephony_worker_lock_out_' . $suffix . '.log';
$callId = 0;
$firstProc = null;
$firstPipes = [];

$startWorker = static function (array $args, ?string $outFile = null) use ($worker): array {
    $cmd = array_merge([PHP_BINARY, $worker], $args);
    $descriptors = $outFile !== null
        ? [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'a'], 2 => ['file', $outFile, 'a']]
        : [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__, 2));
    if (!is_resource($proc)) {
        return [null, []];
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    if ($outFile === null) {
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            stream_set_blocking($pipes[1], false);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            stream_set_blocking($pipes[2], false);
        }
    }
    return [$proc, $pipes];
};

try {
    wl_check('Worker betiği bulunur', is_file($worker), $worker);

    // İkinci süreç kilit yoksa kurtarma yapardı; bunu gözlemlemek için kendi eski çağrımızı oluşturuyoruz.
    $call = callsCreate($pdo, [
        'direction' => 'outbound',
        'provider' => 'mock',
        'provider_call_id' => 'qa-wlock-' . $suffix,
        'to_number' => '05320000000',
        'status' => 'ringing',
    ], 0);
    $callId = (int)($call['id'] ?? 0);
    if ($callId > 0) {
        $pdo->prepare('UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), answered_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = ?')
            ->execute([$callId]);
    }
    wl_check('Kilit testi kendi geçici çağrısını oluşturdu', $callId > 0);

    // 1. gerçek süreç: kilidi alır ve bekler (DB/ağ işi yapmaz).
    [$firstProc, $firstPipes] = $startWorker(['--lock-file=' . $lockFile, '--lock-hold'], $firstOutFile);
    wl_check('İlk worker süreci başlatılabildi', is_resource($firstProc));

    $firstPid = is_resource($firstProc) ? (int)proc_get_status($firstProc)['pid'] : 0;
    $lockReady = false;
    $deadline = microtime(true) + 10.0;
    while (microtime(true) < $deadline) {
        // Kilit dosyasını başka bir süreç tutuyorsa deneme kilidi alınamaz.
        if (is_file($lockFile)) {
            $probe = @fopen($lockFile, 'c');
            if ($probe !== false) {
                if (flock($probe, LOCK_EX | LOCK_NB)) {
                    flock($probe, LOCK_UN);
                } else {
                    $lockReady = true;
                }
                fclose($probe);
                if ($lockReady) { break; }
            }
        }
        if (is_resource($firstProc) && !proc_get_status($firstProc)['running']) { break; }
        usleep(100000);
    }
    $firstOut = is_file($firstOutFile) ? trim((string)@file_get_contents($firstOutFile)) : '';
    wl_check('İlk worker süreci kilidi alıp bekliyor', is_resource($firstProc) && $lockReady && $firstPid > 0,
        'pid=' . $firstPid . ' out=' . $firstOut);

    // 2. gerçek süreç: normal tek tur worker; kilidi alamayıp iş yapmadan çıkmalı.
    [$secondProc, $secondPipes] = $startWorker(['--lock-file=' . $lockFile, '--once', '--offline']);
    wl_check('İkinci worker süreci başlatılabildi', is_resource($secondProc));

    $secondOut = '';
    $secondErr = '';
    $secondExit = null;
    if (is_resource($secondProc)) {
        $secondDeadline = microtime(true) + 15.0;
        while (microtime(true) < $secondDeadline) {
            $outChunk = is_resource($secondPipes[1] ?? null) ? stream_get_contents($secondPipes[1]) : '';
            $errChunk = is_resource($secondPipes[2] ?? null) ? stream_get_contents($secondPipes[2]) : '';
            if ($outChunk !== false) { $secondOut .= $outChunk; }
            if ($errChunk !== false) { $secondErr .= $errChunk; }
            $st = proc_get_status($secondProc);
            if (!$st['running']) {
                $secondExit = (int)$st['exitcode'];
                $outChunk = is_resource($secondPipes[1] ?? null) ? stream_get_contents($secondPipes[1]) : '';
                $errChunk = is_resource($secondPipes[2] ?? null) ? stream_get_contents($secondPipes[2]) : '';
                if ($outChunk !== false) { $secondOut .= $outChunk; }
                if ($errChunk !== false) { $secondErr .= $errChunk; }
                break;
            }
            usleep(50000);
        }
        if ($secondExit === null) {
            proc_terminate($secondProc);
        }
        foreach ($secondPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        $closed = proc_close($secondProc);
        if ($secondExit === null) { $secondExit = $closed; }
    }

    // İlk süreci durdurup kilidi bıraktıktan sonra dosya içeriği okunabilir.
    $stopFirst = static function () use (&$firstProc, &$firstPipes): void {
        if (!is_resource($firstProc)) { return; }
        proc_terminate($firstProc);
        $waitUntil = microtime(true) + 5.0;
        while (microtime(true) < $waitUntil) {
            $st = proc_get_status($firstProc);
            if (!$st['running']) { break; }
            usleep(50000);
        }
        $st = proc_get_status($firstProc);
        if ($st['running']) { proc_terminate($firstProc, 9); }
        foreach ($firstPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        $firstPipes = [];
        proc_close($firstProc);
        $firstProc = null;
    };
    $stopFirst();
    $lockContentAfter = is_file($lockFile) ? trim((string)@file_get_contents($lockFile)) : '';
    $lockHasFirstPid = preg_match('/^(\d+)\s/', $lockContentAfter, $m2) && (int)$m2[1] === $firstPid;
    $callAfter = $callId > 0 ? (callsGet($pdo, $callId) ?? []) : [];
    $recoveredEv = $callId > 0 ? (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$callId} AND event_type = 'recovered'")->fetchColumn() : -1;

    wl_check('İkinci worker süreci kilidi alamadan çıkar (çıkış 0)', $secondExit === 0,
        'exit=' . var_export($secondExit, true) . ' err=' . trim($secondErr));
    wl_check('İkinci worker süreci "zaten çalışıyor" mesajı verir', str_contains($secondOut, 'Başka bir çağrı işçisi zaten çalışıyor'),
        'out=' . trim($secondOut));
    wl_check('İkinci worker süreci başladı kaydı yazmaz (iş yapmadan çıkar)',
        !str_contains($secondOut, 'Çağrı işçisi başladı') && !str_contains($secondOut, 'Kurtarma:')
        && ($callAfter['status'] ?? '') === 'ringing' && $recoveredEv === 0,
        'out=' . trim($secondOut) . ' status=' . ($callAfter['status'] ?? '') . ' ev=' . $recoveredEv);
    wl_check('Kilit dosyası ilk sürecin PID değerini korur', $lockHasFirstPid && $firstPid > 0, 'lock=' . $lockContentAfter . ' pid=' . $firstPid);
} catch (Throwable $e) {
    wl_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($firstProc)) {
        proc_terminate($firstProc);
        $waitUntil = microtime(true) + 5.0;
        while (microtime(true) < $waitUntil) {
            $st = proc_get_status($firstProc);
            if (!$st['running']) { break; }
            usleep(50000);
        }
        $st = proc_get_status($firstProc);
        if ($st['running']) { proc_terminate($firstProc, 9); }
        foreach ($firstPipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } }
        proc_close($firstProc);
    }
    try {
        if ($callId > 0) {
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
    if (is_file($lockFile)) { @unlink($lockFile); }
    if (is_file($firstOutFile)) { @unlink($firstOutFile); }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral işçisi tek örnek kilidi regresyon testi
 *
 * Test süreci kilit dosyasını kendisi tutar; gerçek worker süreci kilidi
 * alamayınca iş yapmadan çıkar. Ağ bağlantısı kurulmaz.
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
$worker = __DIR__ . '/../bin/telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_lock_' . $suffix . '.lock';
$healthFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_lock_' . $suffix . '.json';
$outFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proars_worker_lock_' . $suffix . '.log';
$callId = 0;
$lockFp = null;
$proc = null;

try {
    wl_check('Worker betiği bulunur', is_file($worker), $worker);

    // Kilit yoksa worker bu eski çağrıyı kurtarırdı; iş yapmadığını bununla gözlemleriz.
    $call = callsCreate($pdo, [
        'direction' => 'outbound',
        'provider' => 'mock',
        'provider_call_id' => 'qa-wlock-' . $suffix,
        'to_number' => '05320000000',
        'status' => 'ringing',
    ], 0);
    $callId = (int)($call['id'] ?? 0);
    if ($callId > 0) {
        $pdo->prepare('UPDATE calls SET started_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = ?')
            ->execute([$callId]);
    }
    wl_check('Kilit testi kendi geçici çağrısını oluşturdu', $callId > 0);

    // Test süreci kilidi tutar (çalışan worker gibi davranır).
    $lockFp = @fopen($lockFile, 'c');
    $locked = is_resource($lockFp) && flock($lockFp, LOCK_EX | LOCK_NB);
    wl_check('Test süreci kilit dosyasını kilitledi', $locked);

    // Gerçek worker süreci: kilidi alamayınca iş yapmadan, çıkış 0 ile ayrılmalı.
    $cmd = [PHP_BINARY, $worker, '--lock-file=' . $lockFile, '--health-file=' . $healthFile, '--once', '--offline'];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'a'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2));
    $started = is_resource($proc);
    if ($started) {
        fclose($pipes[0]);
        $pipes = [];
    }
    wl_check('Worker süreci başlatılabildi', $started);

    $exit = null;
    if ($started) {
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exit = (int)$st['exitcode'];
                break;
            }
            usleep(50000);
        }
    }
    if (is_resource($proc)) {
        $closed = proc_close($proc);
        if ($exit === null) {
            $exit = $closed;
        }
        $proc = null;
    }
    $out = is_file($outFile) ? trim((string)@file_get_contents($outFile)) : '';
    $callAfter = $callId > 0 ? (callsGet($pdo, $callId) ?? []) : [];
    $recoveredEv = $callId > 0 ? (int)$pdo->query("SELECT COUNT(*) FROM call_events WHERE call_id = {$callId} AND event_type = 'recovered'")->fetchColumn() : -1;

    wl_check('Worker kilidi alamadan çıkar (çıkış 0)', $exit === 0,
        'exit=' . var_export($exit, true) . ' out=' . $out);
    wl_check('Worker "zaten çalışıyor" mesajı verir', str_contains($out, 'Başka bir çağrı işçisi zaten çalışıyor'), 'out=' . $out);
    wl_check('Worker iş yapmadan çıkar (başladı/kurtarma kaydı yok)',
        !str_contains($out, 'Çağrı işçisi başladı') && !str_contains($out, 'Kurtarma:')
        && ($callAfter['status'] ?? '') === 'ringing' && $recoveredEv === 0,
        'out=' . $out . ' status=' . ($callAfter['status'] ?? '') . ' ev=' . $recoveredEv);
} catch (Throwable $e) {
    wl_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
            usleep(50000);
        }
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc);
        }
        proc_close($proc);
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
        try { $pdo->exec("DELETE FROM audit_log WHERE table_name = 'calls'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM audit_log WHERE table_name = 'activities'"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        fwrite(STDERR, 'Temizlik hatası: ' . $e->getMessage() . "\n");
    }
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    if (is_file($lockFile)) { @unlink($lockFile); }
    if (is_file($healthFile)) { @unlink($healthFile); }
    if (is_file($outFile)) { @unlink($outFile); }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

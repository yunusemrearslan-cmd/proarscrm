<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Sağlık kontrolü + bağlantı izleyicisi birlikte uyarı tekilleştirme regresyon testi
 *
 * Kapsam:
 *  - Aynı AMI/ARI kesintisi (telephony_unavailable) için sağlık kontrolü ve bağlantı izleyicisi
 *    birlikte çalıştığında toplamda yalnızca tek uyarı (e-posta) gönderilir.
 *  - Sağlık kontrolü telephony-only hatada uyarıyı bağlantı izleyicisine bırakır.
 *
 * PowerShell çağrıları geçici dosyalar ve sahte worker/e-posta betiğiyle yapılır.
 * Kullanım: php crm/tests/telephony_combined_alert_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0; $fail = 0; $failures = [];
function tca_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function tca_run(array $cmd, array $env, string $outFile, float $timeout = 30.0): array {
    @unlink($outFile);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2), $env);
    if (!is_resource($proc)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $exit = null;
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $exit = (int)$st['exitcode'];
            break;
        }
        usleep(50000);
    }
    if ($exit === null) {
        proc_terminate($proc, 9);
        $exit = 124;
    }
    proc_close($proc);
    return [$exit, is_file($outFile) ? (string)@file_get_contents($outFile) : ''];
}

function tca_mails(string $file): array {
    if (!is_file($file)) {
        return [];
    }
    $rows = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

$repoRoot = dirname(__DIR__, 2);
$healthScript = $repoRoot . '/tools/health/telephony_health_check.ps1';
$watchScript = $repoRoot . '/tools/health/telephony_connection_watch.ps1';
$suffix = bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir();

$healthLog = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_health.log';
$healthAlert = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_health.alert';
$healthState = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_health.state';
$healthHeartbeat = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_health.heartbeat';
$connLog = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_conn.log';
$connAlert = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_conn.alert';
$connState = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_conn.state.json';
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_worker_health.json';
$mailFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_mails.jsonl';
$fakeMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_mailer_' . $suffix . '.php';
$fakeWorker = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_worker_' . $suffix . '.php';
$healthOut = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_health.out';
$connOut = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tca_' . $suffix . '_conn.out';

file_put_contents($fakeMailer, "<?php\nfile_put_contents(" . var_export($mailFile, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND); exit(0);\n");
file_put_contents($fakeWorker, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"AMI/ARI: hata\\n\";\n"
    . "echo \"Uyarı: AMI/ARI kesinti uyarisi\\n\";\n"
    . "echo \"Kod: telephony_unavailable\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");

// Worker health JSON read by connection watch: telephony not ok.
file_put_contents($healthFile, json_encode([
    'status' => 'warning',
    'pid' => getmypid(),
    'interval_seconds' => 3,
    'database' => ['ok' => true],
    'telephony' => ['ok' => false, 'mode' => 'asterisk', 'error' => 'AMI baglantisi kurulamadi'],
    'issues' => [['code' => 'telephony', 'message' => 'AMI baglantisi kurulamadi']],
    'updated_at' => date('c'),
    'updated_ts' => time(),
]));

// Connection watch state: failing long enough to alert, not yet alerted.
file_put_contents($connState, json_encode(['failing' => true, 'failing_since' => date('c', time() - 75), 'alerted' => false]));

$isWindows = PHP_OS_FAMILY === 'Windows';
if (!$isWindows) {
    echo "[SKIP] PowerShell testleri yalnız Windows'ta çalışır.\n";
    echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
    exit($fail > 0 ? 1 : 0);
}

$envHealth = getenv() ?: [];
$envHealth['PROARS_PHP_EXE'] = PHP_BINARY;
$envHealth['PROARS_TELEPHONY_WORKER'] = $fakeWorker;
$envHealth['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
$envHealth['PROARS_TELEPHONY_HEALTH_LOG'] = $healthLog;
$envHealth['PROARS_TELEPHONY_HEALTH_ALERT'] = $healthAlert;
$envHealth['PROARS_TELEPHONY_HEALTH_STATE'] = $healthState;
$envHealth['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $healthHeartbeat;
$envHealth['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
$envHealth['PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC'] = '30';
$envHealth['PROARS_TELEPHONY_HEALTH_TIMEOUT_MAX_SEC'] = '30';

$envConn = getenv() ?: [];
$envConn['PROARS_PHP_EXE'] = PHP_BINARY;
$envConn['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
$envConn['PROARS_TELEPHONY_WORKER_HEALTH_FILE'] = $healthFile;
$envConn['PROARS_TELEPHONY_CONNECTION_LOG'] = $connLog;
$envConn['PROARS_TELEPHONY_CONNECTION_ALERT'] = $connAlert;
$envConn['PROARS_TELEPHONY_CONNECTION_STATE'] = $connState;
$envConn['PROARS_TELEPHONY_CONNECTION_THRESHOLD_SEC'] = '60';
$envConn['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
$envConn['PROARS_TELEPHONY_CONNECTION_NO_MSG'] = '1';

try {
    // 1) Sağlık kontrolü: telephony_unavailable → uyarı göndermez (bağlantı izleyicisine bırakır).
    $psHealth = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $healthScript];
    [$exitH, $outH] = tca_run($psHealth, $envHealth, $healthOut);
    tca_check('Sağlık kontrolü telephony-only hatada uyarı göndermez (çıkış 1)', $exitH === 1, 'exit=' . $exitH . ' out=' . $outH);
    tca_check('Sağlık kontrolü logunda bağlantı izleyicisine bırakma mesajı var', str_contains($outH, 'baglanti izleyicisi tarafindan gonderilir'), 'out=' . $outH);
    $mailsAfterHealth = tca_mails($mailFile);
    tca_check('Sağlık kontrolü sonrası e-posta sayısı 0', count($mailsAfterHealth) === 0, 'mails=' . json_encode($mailsAfterHealth));

    // 2) Bağlantı izleyicisi: aynı kesinti için uyarı gönderir.
    $psConn = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $watchScript];
    [$exitC, $outC] = tca_run($psConn, $envConn, $connOut);
    tca_check('Bağlantı izleyicisi uyarı verir (çıkış 1)', $exitC === 1, 'exit=' . $exitC . ' out=' . $outC);
    $mailsAfterConn = tca_mails($mailFile);
    tca_check('Bağlantı izleyicisi sonrası toplam e-posta sayısı 1', count($mailsAfterConn) === 1, 'mails=' . json_encode($mailsAfterConn));
    if (count($mailsAfterConn) === 1) {
        tca_check('Gönderilen uyarı failure türünde', ($mailsAfterConn[0]['kind'] ?? '') === 'failure', 'mail=' . json_encode($mailsAfterConn[0]));
    }
} catch (Throwable $e) {
    tca_check('Test istisnası', false, $e->getMessage());
} finally {
    foreach ([$healthLog, $healthAlert, $healthState, $healthHeartbeat, $connLog, $connAlert, $connState, $healthFile, $mailFile, $fakeMailer, $fakeWorker, $healthOut, $connOut] as $file) {
        if (is_file($file)) { @unlink($file); }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

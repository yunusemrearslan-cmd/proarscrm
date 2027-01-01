<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral sağlık durum ve uyarı dosyaları eşzamanlılık testi
 *
 * Kapsam:
 *  - Aynı anda başlayan iki sağlık kontrolü tek uyarı üretir; durum dosyası bozulmaz.
 *  - Aynı anda başlayan iki bağlantı izleyicisi tek uyarı üretir; durum dosyası bozulmaz.
 *  - Atomik yazma geçici dosya bırakmaz; kilit dosyası ikinci çalışmayı bekletir.
 *
 * Yalnız Windows'ta PowerShell ile çalışır. Geçici dosyalar ve sahte e-posta betiği kullanır.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0;
$fail = 0;
$failures = [];
function tsi_check(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function tsi_read_json(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = (string)@file_get_contents($file);
    $data = json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', $raw), true);
    return is_array($data) ? $data : [];
}

function tsi_mail_rows(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $rows = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $data = json_decode($line, true);
        if (is_array($data)) {
            $rows[] = $data;
        }
    }
    return $rows;
}

function tsi_remove_files(array $files): void
{
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

function tsi_start(array $cmd, array $env, string $outFile, string $cwd)
{
    @unlink($outFile);
    $proc = proc_open(
        $cmd,
        [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']],
        $pipes,
        $cwd,
        $env
    );
    if (!is_resource($proc)) {
        return null;
    }
    fclose($pipes[0]);
    return $proc;
}

function tsi_wait($proc, float $timeout = 20.0): int
{
    if (!is_resource($proc)) {
        return 127;
    }
    $deadline = microtime(true) + $timeout;
    $exit = null;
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
    return $exit;
}

$healthScript = dirname(__DIR__, 2) . '/tools/health/telephony_health_check.ps1';
$watchScript = dirname(__DIR__, 2) . '/tools/health/telephony_connection_watch.ps1';
$cwd = dirname(__DIR__, 2);
tsi_check('Sağlık ve bağlantı izleme betikleri bulunur', is_file($healthScript) && is_file($watchScript));

if (PHP_OS_FAMILY !== 'Windows') {
    echo "[SKIP] PowerShell eşzamanlılık testleri yalnız Windows'ta çalışır.\n";
    echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
    exit($fail > 0 ? 1 : 0);
}

$suffix = bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir();
$prefix = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tsi_' . $suffix;
$fakeMailer = $prefix . '_mailer.php';
$fakeSlowWorker = $prefix . '_worker.php';
$mailCapture = $prefix . '_mails.jsonl';
$out1 = $prefix . '_out1.log';
$out2 = $prefix . '_out2.log';
$psCmdHealth = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $healthScript];
$psCmdWatch = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $watchScript];
$healthLog = $prefix . '_health.log';
$healthAlert = $prefix . '_health.alert';
$healthState = $prefix . '_health.state.json';
$heartbeat = $prefix . '_heartbeat.json';
$connLog = $prefix . '_conn.log';
$connAlert = $prefix . '_conn.alert';
$connState = $prefix . '_conn.state.json';
$connHealthFile = $prefix . '_conn_health.json';

try {
    file_put_contents($fakeMailer, "<?php\n"
        . "usleep(500000);\n"
        . "file_put_contents(" . var_export($mailCapture, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND | LOCK_EX);\n"
        . "exit(0);\n");
    file_put_contents($fakeSlowWorker, "<?php\n"
        . "usleep(1500000);\n"
        . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
        . "echo \"Uyarı: Kilit test uyarisi\\n\";\n"
        . "echo \"Kod: lock_empty\\n\";\n"
        . "echo \"Sonuç: sorun var\\n\";\n"
        . "exit(1);\n");

    // 1) İki sağlık kontrolü aynı anda: tek uyarı, bozuk olmayan durum.
    $envHealth = getenv() ?: [];
    $envHealth['PROARS_PHP_EXE'] = PHP_BINARY;
    $envHealth['PROARS_TELEPHONY_WORKER'] = $fakeSlowWorker;
    $envHealth['PROARS_TELEPHONY_HEALTH_LOG'] = $healthLog;
    $envHealth['PROARS_TELEPHONY_HEALTH_ALERT'] = $healthAlert;
    $envHealth['PROARS_TELEPHONY_HEALTH_STATE'] = $healthState;
    $envHealth['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $heartbeat;
    $envHealth['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
    $envHealth['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;

    $p1 = tsi_start($psCmdHealth, $envHealth, $out1, $cwd);
    $p2 = tsi_start($psCmdHealth, $envHealth, $out2, $cwd);
    $e1 = tsi_wait($p1, 30.0);
    $e2 = tsi_wait($p2, 30.0);
    $healthMails = tsi_mail_rows($mailCapture);
    $healthStateData = tsi_read_json($healthState);
    $healthAlertText = is_file($healthAlert) ? (string)@file_get_contents($healthAlert) : '';
    $healthLogText = is_file($healthLog) ? (string)@file_get_contents($healthLog) : '';
    $healthTmpLeft = glob($prefix . '_health.*tmp*') ?: [];
    tsi_check('Aynı anda çalışan iki sağlık kontrolü tek uyarı gönderir',
        $e1 === 1 && $e2 === 1 && count($healthMails) === 1
        && ($healthMails[0]['kind'] ?? '') === 'failure'
        && str_contains((string)($healthMails[0]['message'] ?? ''), 'Kilit test uyarisi'),
        'exit1=' . var_export($e1, true) . ' exit2=' . var_export($e2, true)
        . ' mails=' . json_encode($healthMails, JSON_UNESCAPED_UNICODE)
        . ' out1=' . (is_file($out1) ? (string)file_get_contents($out1) : '')
        . ' out2=' . (is_file($out2) ? (string)file_get_contents($out2) : ''));
    tsi_check('Eşzamanlı sağlık kontrolü sonrası durum dosyası geçerli JSON ve doğru imza',
        ($healthStateData['failing'] ?? null) === true
        && ($healthStateData['signature'] ?? '') === 'lock_empty'
        && !str_contains((string)@file_get_contents($healthState), "\x00"),
        'state=' . (is_file($healthState) ? (string)file_get_contents($healthState) : ''));
    tsi_check('Eşzamanlı sağlık kontrolü uyarı dosyasını bozmaz ve geçici dosya bırakmaz',
        str_contains($healthAlertText, 'Kilit test uyarisi') && $healthTmpLeft === [],
        'alert=' . $healthAlertText . ' tmp=' . json_encode($healthTmpLeft));
    tsi_check('İkinci sağlık kontrolü aynı hatada tekrar uyarı göndermez',
        substr_count($healthLogText, '[FAIL]') === 1
        && (str_contains($healthLogText, 'Ayni hata suruyor') || str_contains($healthLogText, 'calisma atlandi')),
        'log=' . $healthLogText);

    // 2) İki bağlantı izleyicisi aynı anda: tek uyarı, bozuk olmayan durum.
    tsi_remove_files([$mailCapture, $connLog, $connAlert, $connState, $connHealthFile, $out1, $out2]);
    file_put_contents($connHealthFile, json_encode([
        'status' => 'warning', 'pid' => getmypid(), 'interval_seconds' => 3, 'database' => ['ok' => true],
        'telephony' => ['ok' => false, 'mode' => 'asterisk', 'error' => 'AMI kapali'],
        'issues' => [['code' => 'telephony', 'message' => 'AMI kapali']],
        'updated_at' => date('c'), 'updated_ts' => time(),
    ]));
    file_put_contents($connState, json_encode([
        'failing' => true,
        'failing_since' => date('c', time() - 120),
        'alerted' => false,
        'last_check' => '',
        'last_alert' => '',
    ]));
    $envWatch = getenv() ?: [];
    $envWatch['PROARS_PHP_EXE'] = PHP_BINARY;
    $envWatch['PROARS_TELEPHONY_WORKER_HEALTH_FILE'] = $connHealthFile;
    $envWatch['PROARS_TELEPHONY_CONNECTION_LOG'] = $connLog;
    $envWatch['PROARS_TELEPHONY_CONNECTION_ALERT'] = $connAlert;
    $envWatch['PROARS_TELEPHONY_CONNECTION_STATE'] = $connState;
    $envWatch['PROARS_TELEPHONY_CONNECTION_THRESHOLD_SEC'] = '60';
    $envWatch['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
    $envWatch['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;

    $p3 = tsi_start($psCmdWatch, $envWatch, $out1, $cwd);
    $p4 = tsi_start($psCmdWatch, $envWatch, $out2, $cwd);
    $e3 = tsi_wait($p3, 30.0);
    $e4 = tsi_wait($p4, 30.0);
    $watchMails = tsi_mail_rows($mailCapture);
    $watchStateData = tsi_read_json($connState);
    $watchAlertText = is_file($connAlert) ? (string)@file_get_contents($connAlert) : '';
    $watchLogText = is_file($connLog) ? (string)@file_get_contents($connLog) : '';
    $watchTmpLeft = glob($prefix . '_conn.*tmp*') ?: [];
    tsi_check('Aynı anda çalışan iki bağlantı izleyicisi tek uyarı gönderir',
        $e3 === 1 && $e4 === 1 && count($watchMails) === 1
        && ($watchMails[0]['kind'] ?? '') === 'failure'
        && str_contains((string)($watchMails[0]['message'] ?? ''), 'AMI kapali'),
        'exit1=' . var_export($e3, true) . ' exit2=' . var_export($e4, true)
        . ' mails=' . json_encode($watchMails, JSON_UNESCAPED_UNICODE)
        . ' out1=' . (is_file($out1) ? (string)file_get_contents($out1) : '')
        . ' out2=' . (is_file($out2) ? (string)file_get_contents($out2) : ''));
    tsi_check('Eşzamanlı bağlantı izleme sonrası durum dosyası geçerli JSON ve alerted',
        ($watchStateData['failing'] ?? null) === true
        && ($watchStateData['alerted'] ?? null) === true
        && !empty($watchStateData['last_alert'])
        && !str_contains((string)@file_get_contents($connState), "\x00"),
        'state=' . (is_file($connState) ? (string)file_get_contents($connState) : ''));
    tsi_check('Eşzamanlı bağlantı izleme uyarı dosyasını bozmaz ve geçici dosya bırakmaz',
        str_contains($watchAlertText, 'AMI kapali') && $watchTmpLeft === [],
        'alert=' . $watchAlertText . ' tmp=' . json_encode($watchTmpLeft));
    tsi_check('İkinci bağlantı izleme aynı hatada tekrar uyarı göndermez',
        substr_count($watchLogText, '[FAIL]') === 1
        && (str_contains($watchLogText, 'uyari tekrarlanmadi') || str_contains($watchLogText, 'calisma atlandi')),
        'log=' . $watchLogText);

    // 3) Kaynak betiklerde kilit ve atomik yazma yardımcıları kullanılır.
    $healthSrc = (string)@file_get_contents($healthScript);
    $watchSrc = (string)@file_get_contents($watchScript);
    $logSrc = (string)@file_get_contents(dirname(__DIR__, 2) . '/tools/common/log.ps1');
    tsi_check('Sağlık ve bağlantı betikleri kilit ve atomik yazıcıyı kullanır',
        str_contains($healthSrc, 'Enter-FileLock') && str_contains($healthSrc, 'Write-AtomicTextFile')
        && str_contains($watchSrc, 'Enter-FileLock') && str_contains($watchSrc, 'Write-AtomicTextFile')
        && !str_contains($healthSrc, 'Set-Content -LiteralPath $stateFile')
        && !str_contains($watchSrc, 'Set-Content -LiteralPath $stateFile')
        && str_contains($logSrc, 'function Write-AtomicTextFile')
        && str_contains($logSrc, 'function Enter-FileLock'));
} catch (Throwable $e) {
    tsi_check('Test istisnası', false, $e->getMessage());
} finally {
    tsi_remove_files([
        $fakeMailer, $fakeSlowWorker, $mailCapture, $out1, $out2,
        $healthLog, $healthAlert, $healthState, $healthState . '.lock', $heartbeat, $heartbeat . '.lock',
        $connLog, $connAlert, $connState, $connState . '.lock', $connHealthFile,
    ]);
    foreach (glob($prefix . '*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

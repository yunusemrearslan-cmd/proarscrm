<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral bağlantı hatası izleyici regresyon testi
 *
 * Kapsam:
 *  - Sağlık kaydındaki telephony.ok=false hatası 60 sn dolmadan uyarı üretmez
 *  - Hata 60 sn'den uzun sürünce uyarı dosyası, FAIL log ve e-posta kuyruğu oluşur
 *  - Aynı hata sürerken uyarı tekrarlanmaz
 *  - Hata düzelince TOPARLANDI bildirimi verilir ve uyarı dosyası silinir
 *  - Kayıtta failing_since yoksa izleyici ilk gördüğü zamanı durum dosyasında tutar
 *  - telephony.ok alanı yoksa issues içindeki telephony kodu da hata sayılır
 *
 * PowerShell çağrıları geçici dosyalar ve sahte e-posta betiğiyle yapılır.
 * Kullanım: php crm/tests/telephony_connection_watch_regression.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

$pass = 0; $fail = 0; $failures = [];
function tcw_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function tcw_run(array $cmd, array $env, string $outFile, float $timeout = 30.0): array {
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

function tcw_mails(string $file): array {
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

$script = dirname(__DIR__, 2) . '/tools/health/telephony_connection_watch.ps1';
$installer = dirname(__DIR__, 2) . '/tools/health/install_telephony_connection_watch_task.ps1';
$suffix = bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir();
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.json';
$logFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.log';
$alertFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.alert';
$stateFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.state.json';
$outFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.out';
$mailFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_' . $suffix . '.mails.jsonl';
$fakeMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_tcw_mailer_' . $suffix . '.php';

file_put_contents($fakeMailer, "<?php\nfile_put_contents(" . var_export($mailFile, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND); exit(0);\n");

$writeHealth = static function (bool $ok, string $error = 'AMI baglantisi kurulamadi') use ($healthFile): void {
    $tele = ['ok' => $ok, 'mode' => 'asterisk', 'error' => $ok ? null : $error];
    file_put_contents($healthFile, json_encode([
        'status' => $ok ? 'healthy' : 'warning',
        'pid' => getmypid(),
        'interval_seconds' => 3,
        'database' => ['ok' => true],
        'telephony' => $tele,
        'issues' => $ok ? [] : [['code' => 'telephony', 'message' => $error]],
        'updated_at' => date('c'),
        'updated_ts' => time(),
    ]));
};

tcw_check('Bağlantı izleme betiği ve görev kurulumu bulunur', is_file($script) && is_file($installer));
$isWindows = PHP_OS_FAMILY === 'Windows';
if (!$isWindows) {
    echo "[SKIP] PowerShell izleyici testleri yalnız Windows'ta çalışır.\n";
    echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
    exit($fail > 0 ? 1 : 0);
}

$envBase = getenv() ?: [];
$envBase['PROARS_TELEPHONY_WORKER_HEALTH_FILE'] = $healthFile;
$envBase['PROARS_TELEPHONY_CONNECTION_LOG'] = $logFile;
$envBase['PROARS_TELEPHONY_CONNECTION_ALERT'] = $alertFile;
$envBase['PROARS_TELEPHONY_CONNECTION_STATE'] = $stateFile;
$envBase['PROARS_TELEPHONY_CONNECTION_THRESHOLD_SEC'] = '60';
$envBase['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
$envBase['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
$envBase['PROARS_PHP_EXE'] = PHP_BINARY;
$psCmd = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script];

try {
    // 1) 60 sn altı hata: uyarı yok, çıkış 0.
    $writeHealth(false, 'AMI baglantisi kurulamadi (10 sn)');
    [$exit1] = tcw_run($psCmd, $envBase, $outFile);
    $log1 = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    tcw_check('60 saniyeden kısa süren bağlantı hatası uyarı üretmez',
        $exit1 === 0 && !is_file($alertFile) && tcw_mails($mailFile) === []
        && str_contains($log1, 'henuz uyari yok'),
        'exit=' . var_export($exit1, true) . ' log=' . $log1 . ' alert=' . var_export(is_file($alertFile), true));

    // 2) 60 sn üstü hata: uyarı dosyası, FAIL log ve e-posta.
    file_put_contents($stateFile, json_encode(['failing' => true, 'failing_since' => date('c', time() - 75), 'alerted' => false]));
    $writeHealth(false, 'AMI baglantisi kurulamadi');
    [$exit2] = tcw_run($psCmd, $envBase, $outFile);
    $log2 = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    $alert2 = is_file($alertFile) ? (string)@file_get_contents($alertFile) : '';
    $mails2 = tcw_mails($mailFile);
    tcw_check('60 saniyeden uzun süren bağlantı hatası uyarı verir',
        $exit2 === 1 && preg_match('/\b(?:7[5-9]|[89]\d) sn\'dir/', $alert2) === 1 && str_contains($log2, '[FAIL]')
        && count($mails2) === 1 && ($mails2[0]['kind'] ?? '') === 'failure'
        && preg_match('/\b(?:7[5-9]|[89]\d) sn\'dir/', (string)($mails2[0]['message'] ?? '')) === 1,
        'exit=' . var_export($exit2, true) . ' log=' . $log2 . ' alert=' . $alert2 . ' mails=' . json_encode($mails2));

    // 3) Aynı hata kodu sürerken görüntü metni değişse bile tekrar uyarmaz.
    usleep(1100000);
    $writeHealth(false, 'AMI baglantisi kurulamadi (3006 ms)');
    [$exit3] = tcw_run($psCmd, $envBase, $outFile);
    $log3 = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    $state3 = is_file($stateFile) ? json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($stateFile)), true) : null;
    tcw_check('Aynı bağlantı hatası sürerken görüntü metni değişse bile uyarı tekrarlanmaz',
        $exit3 === 1 && count(tcw_mails($mailFile)) === 1
        && substr_count($log3, '[FAIL]') === 1
        && str_contains($log3, 'uyari tekrarlanmadi')
        && is_array($state3) && !empty($state3['alerted']),
        'exit=' . var_export($exit3, true) . ' log=' . $log3 . ' state=' . json_encode($state3));

    // 4) Hata düzelince toparlanma bildirimi ve uyarı dosyası silinir.
    $writeHealth(true);
    [$exit4] = tcw_run($psCmd, $envBase, $outFile);
    $log4 = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    $mails4 = tcw_mails($mailFile);
    $lastMail4 = $mails4 ? end($mails4) : [];
    tcw_check('Bağlantı hatası düzelince toparlanma bildirimi verilir',
        $exit4 === 0 && !is_file($alertFile) && str_contains($log4, 'duzeldi')
        && count($mails4) === 2 && ($lastMail4['kind'] ?? '') === 'recovery',
        'exit=' . var_export($exit4, true) . ' log=' . $log4 . ' mails=' . json_encode($mails4));

    // 5) Kayıtta failing_since yoksa ilk gözlem zamanı state'e yazılır ve eşik sonra uygulanır.
    foreach ([$logFile, $alertFile, $stateFile, $mailFile] as $file) { if (is_file($file)) { @unlink($file); } }
    $writeHealth(false, 'Gecici baglanti hatasi');
    [$exit5a] = tcw_run($psCmd, $envBase, $outFile);
    $state5 = is_file($stateFile) ? json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($stateFile)), true) : null;
    tcw_check('Kayıtta başlangıç zamanı yokken ilk gözlem durum dosyasına yazılır',
        $exit5a === 0 && is_array($state5) && !empty($state5['failing'])
        && !empty($state5['failing_since']) && tcw_mails($mailFile) === [],
        'exit=' . var_export($exit5a, true) . ' state=' . json_encode($state5));
    if (is_array($state5)) {
        $state5['failing_since'] = date('c', time() - 65);
        file_put_contents($stateFile, json_encode($state5));
    }
    [$exit5b] = tcw_run($psCmd, $envBase, $outFile);
    $state5b = is_file($stateFile) ? json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($stateFile)), true) : null;
    tcw_check('Durum dosyasındaki başlangıç zamanı 60 saniyeyi aşınca uyarı verir',
        $exit5b === 1 && is_file($alertFile) && count(tcw_mails($mailFile)) === 1
        && is_array($state5b) && !empty($state5b['alerted']),
        'exit=' . var_export($exit5b, true) . ' alert=' . var_export(is_file($alertFile), true) . ' mails=' . json_encode(tcw_mails($mailFile)));

    // 6) telephony.ok alanı yoksa issues içindeki telephony kodu da hata sayılır.
    foreach ([$logFile, $alertFile, $stateFile, $mailFile] as $file) { if (is_file($file)) { @unlink($file); } }
    file_put_contents($stateFile, json_encode(['failing' => true, 'failing_since' => date('c', time() - 65), 'alerted' => false]));
    file_put_contents($healthFile, json_encode([
        'status' => 'warning', 'pid' => getmypid(), 'interval_seconds' => 3, 'database' => ['ok' => true],
        'telephony' => ['mode' => 'asterisk', 'error' => null],
        'issues' => [['code' => 'telephony', 'message' => 'ARI websocket kapali']],
        'updated_at' => date('c'), 'updated_ts' => time(),
    ]));
    [$exit6] = tcw_run($psCmd, $envBase, $outFile);
    $mails6 = tcw_mails($mailFile);
    tcw_check('telephony.ok yokken issues içindeki telephony hatası uyarı verir',
        $exit6 === 1 && is_file($alertFile) && count($mails6) === 1
        && ($mails6[0]['kind'] ?? '') === 'failure'
        && str_contains((string)($mails6[0]['message'] ?? ''), 'ARI websocket kapali'),
        'exit=' . var_export($exit6, true) . ' mails=' . json_encode($mails6));

    // 7) Masaüstü bildirimi başarısızken e-posta yedeği gönderilir ve uyarı loglanır.
    foreach ([$logFile, $alertFile, $stateFile, $mailFile] as $file) { if (is_file($file)) { @unlink($file); } }
    file_put_contents($healthFile, json_encode([
        'status' => 'warning', 'pid' => getmypid(), 'interval_seconds' => 3, 'database' => ['ok' => true],
        'telephony' => ['ok' => false, 'mode' => 'asterisk', 'error' => 'AMI kapali'],
        'issues' => [['code' => 'telephony', 'message' => 'AMI kapali']],
        'updated_at' => date('c'), 'updated_ts' => time(),
    ]));
    file_put_contents($stateFile, json_encode(['failing' => true, 'failing_since' => date('c', time() - 70), 'alerted' => false]));
    $envDesktopFail = $envBase;
    $envDesktopFail['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '0';
    $envDesktopFail['PROARS_TELEPHONY_CONNECTION_NO_MSG'] = '0';
    $envDesktopFail['PROARS_TELEPHONY_CONNECTION_MSG_EXE'] = $tmpDir . DIRECTORY_SEPARATOR . 'proars_missing_msg_' . $suffix . '.exe';
    [$exit8] = tcw_run($psCmd, $envDesktopFail, $outFile);
    $log8 = is_file($logFile) ? (string)@file_get_contents($logFile) : '';
    tcw_check('Masaüstü bildirimi başarısızken bağlantı izleyicisi e-posta yedeğini kullanır',
        $exit8 === 1 && count(tcw_mails($mailFile)) === 1
        && str_contains($log8, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi'),
        'exit=' . var_export($exit8, true) . ' log=' . $log8 . ' mails=' . json_encode(tcw_mails($mailFile)));
} catch (Throwable $e) {
    tcw_check('Test istisnası', false, $e->getMessage());
} finally {
    foreach ([$healthFile, $logFile, $alertFile, $stateFile, $outFile, $mailFile, $fakeMailer] as $file) {
        if (is_file($file)) { @unlink($file); }
    }
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

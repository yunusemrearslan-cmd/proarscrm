<?php
/**
 * Proars CRM - Santral sağlık kontrolü çıktı sözleşmesi ve uyarı kanalı regresyon testi
 *
 * Kapsam:
 *  - Worker --health-check çıktı satırları (başlık, Zaman, Kilit, Veritabanı, AMI/ARI, Sonuç)
 *  - Sorun satırlarının "Uyarı: " ile başlaması
 *  - tools/health/telephony_health_check.ps1 betiğinin bu satırları ayrı ayrı uyarıya çevirmesi
 *  - "Uyarı:" satırı olmayan hatalı çıktıda yedek mesaj üretmesi
 *  - Aynı hatanın tekrarında masaüstü uyarısının tekrarlanmaması ve toparlanma bildirimi
 *  - Sağlıklı durumda uyarı dosyasının silinmesi
 *
 * PowerShell çağrıları geçici log/uyarı/durum dosyaları ve sahte worker betikleriyle yapılır;
 * masaüstü bildirimi kapatılır. Test yalnız QA veritabanında çalışır.
 *
 * Kullanım: php crm/tests/run_regression.php telephony_health_contract
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}
require_once __DIR__ . '/../config/app.php';

$pdo = getDBConnection();
$pass = 0; $fail = 0; $failures = [];
function hcc_check(string $name, bool $cond, string $detail = ''): void {
    global $pass, $fail, $failures;
    if ($cond) { $pass++; echo "[PASS] {$name}\n"; }
    else { $fail++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

function hcc_read_state(string $file): array {
    if (!is_file($file)) {
        return [];
    }
    $raw = (string)@file_get_contents($file);
    $data = json_decode((string)preg_replace('/^\xEF\xBB\xBF/', '', $raw), true);
    return is_array($data) ? $data : [];
}

function hcc_remove_files(array $files): void {
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

function hcc_run(array $cmd, array $env, string $outFile, float $timeout = 30.0): array {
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

$worker = __DIR__ . '/../bin/telephony_worker.php';
$psScript = dirname(__DIR__, 2) . '/tools/health/telephony_health_check.ps1';
$suffix = bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir();
$lockFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.lock';
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.json';
$outFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.log';
$psLog = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.pslog';
$psAlert = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.alert';
$psState = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.state';
$psOut = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.psout';
$fakeMulti = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_multi_' . $suffix . '.php';
$fakePlain = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_plain_' . $suffix . '.php';
$fakeOk = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_ok_' . $suffix . '.php';
$fakeAmi = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_ami_' . $suffix . '.php';
$fakeLockDb = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_lockdb_' . $suffix . '.php';
$fakeTimedA = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_timed_a_' . $suffix . '.php';
$fakeTimedB = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_timed_b_' . $suffix . '.php';
$fakeSleep = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_sleep_' . $suffix . '.php';
$fakeMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_mailer_' . $suffix . '.php';
$mailCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_mail_' . $suffix . '.jsonl';
$fakeMsg = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_msg_' . $suffix . '.ps1';
$msgCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_msg_' . $suffix . '.json';
$missingMsg = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_missing_msg_' . $suffix . '.exe';
$mailerScript = __DIR__ . '/../bin/telephony_health_alert_mail.php';
$alertUserUsername = 'qa_telephony_alert_' . $suffix;
$alertUserEmail = $alertUserUsername . '@example.invalid';
$createdAlertUserId = null;
$lockFp = null;

file_put_contents($fakeMulti, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"Zaman: 2026-01-01T00:00:00+00:00\\n\";\n"
    . "echo \"Kilit: sorunlu\\n\";\n"
    . "echo \"Veritabanı: hata\\n\";\n"
    . "echo \"AMI/ARI: hata\\n\";\n"
    . "echo \"Uyarı: Kilit test uyarisi\\n\";\n"
    . "echo \"Uyarı: Veritabani test uyarisi\\n\";\n"
    . "echo \"Uyarı: AMI/ARI test uyarisi\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
file_put_contents($fakePlain, "<?php\n echo \"beklenmeyen cikti\\n\"; exit(1);\n");
file_put_contents($fakeOk, "<?php\n echo \"Çağrı İşçisi Sağlık Kontrolü\\nSonuç: sağlıklı\\n\"; exit(0);\n");
file_put_contents($fakeAmi, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"AMI/ARI: hata\\n\";\n"
    . "echo \"Uyarı: AMI/ARI kesinti uyarisi\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
file_put_contents($fakeLockDb, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"Kilit: sorunlu\\n\";\n"
    . "echo \"Veritabanı: hata\\n\";\n"
    . "echo \"Uyarı: Kilit boş uyarisi\\n\";\n"
    . "echo \"Uyarı: Veritabani kesinti uyarisi\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
$timedBody = static function (string $ms, int $age): string {
    return "<?php\n"
        . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
        . "echo \"AMI/ARI: hata\\n\";\n"
        . "echo \"Uyarı: AMI/ARI erişimi başarısız: AMI: AMI bağlantısı kurulamadı (127.0.0.1:1). · ARI: ARI bağlantı hatası: Connection timed out after {$ms} milliseconds\\n\";\n"
        . "echo \"Uyarı: Sağlık kaydı güncel değil ({$age} sn).\\n\";\n"
        . "echo \"Sonuç: sorun var\\n\";\n"
        . "exit(1);\n";
};
file_put_contents($fakeTimedA, $timedBody('3006', 11));
file_put_contents($fakeTimedB, $timedBody('3099', 12));
file_put_contents($fakeSleep, "<?php\nsleep(20);\necho \"Uyarı: AMI/ARI test uyarisi\\n\";\nexit(1);\n");
file_put_contents($fakeMailer, "<?php\nfile_put_contents(" . var_export($mailCapture, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND); exit(0);\n");
file_put_contents($fakeMsg, "Set-Content -LiteralPath " . var_export($msgCapture, true) . " -Value (ConvertTo-Json -InputObject @(\$args) -Compress) -Encoding UTF8\nexit 1\n");

$isWindows = PHP_OS_FAMILY === 'Windows';

try {
    hcc_check('Worker ve sağlık betiği bulunur', is_file($worker) && is_file($psScript));
    hcc_check('E-posta kuyruk betiği bulunur', is_file($mailerScript));

    // 0) Masaüstü uyarısı başarısızken e-posta kuyruk betiği mail_outbox'a yazar.
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Telephony Alert', 'admin', 1)")
        ->execute([$alertUserUsername, $alertUserEmail, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
    $createdAlertUserId = (int)$pdo->lastInsertId();
    $mailDetail = 'QA santral kesintisi ' . $suffix;
    [$mailExit, $mailOut] = hcc_run([PHP_BINARY, $mailerScript, 'failure', base64_encode($mailDetail)], getenv() ?: [], $outFile);
    $mailStmt = $pdo->prepare("SELECT id, to_emails, subject, body, status, context FROM mail_outbox WHERE context = 'telephony_health' AND LOCATE(?, to_emails) > 0 ORDER BY id DESC LIMIT 1");
    $mailStmt->execute([$alertUserEmail]);
    $queuedMail = $mailStmt->fetch(PDO::FETCH_ASSOC);
    hcc_check('Masaüstü uyarısı başarısızken e-posta kuyruğa eklenir',
        $mailExit === 0 && is_array($queuedMail)
        && $queuedMail['status'] === 'queued'
        && str_contains((string)$queuedMail['to_emails'], $alertUserEmail)
        && str_contains((string)$queuedMail['subject'], 'sağlık uyarısı')
        && str_contains((string)$queuedMail['body'], htmlspecialchars($mailDetail, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        'exit=' . var_export($mailExit, true) . ' out=' . $mailOut . ' row=' . json_encode($queuedMail));

    // 1) Worker --health-check çıktı sözleşmesi: sağlıklı durum.
    $fa = ['--health-check', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $lockFp = @fopen($lockFile, 'c');
    $locked = is_resource($lockFp) && flock($lockFp, LOCK_EX | LOCK_NB);
    if ($locked) {
        ftruncate($lockFp, 0);
        fwrite($lockFp, (string)getmypid() . ' ' . date('c'));
        fflush($lockFp);
    }
    hcc_check('Test süreci kilit dosyasını kilitledi', $locked);
    file_put_contents($healthFile, json_encode([
        'status' => 'healthy', 'pid' => getmypid(), 'interval_seconds' => 3, 'issues' => [],
        'updated_at' => date('c'), 'updated_ts' => time(),
    ]));
    [$exit, $out] = hcc_run(array_merge([PHP_BINARY, $worker], $fa), getenv() ?: [], $outFile);
    $outNorm = str_replace(["\r\n", "\r"], "\n", $out);
    hcc_check('Worker sağlıklı çıktı sözleşmesini taşır',
        $exit === 0
        && preg_match('/^Çağrı İşçisi Sağlık Kontrolü$/mu', $outNorm) === 1
        && preg_match('/^Zaman: \S+$/mu', $outNorm) === 1
        && preg_match('/^Kilit: çalışıyor \(PID: \d+\)$/mu', $outNorm) === 1
        && preg_match('/^Veritabanı: sağlıklı$/mu', $outNorm) === 1
        && preg_match('/^AMI\/ARI: mock \(kontrol atlandı\)$/mu', $outNorm) === 1
        && preg_match('/^Sonuç: sağlıklı$/mu', $outNorm) === 1
        && !str_contains($outNorm, 'Uyarı:'),
        'exit=' . var_export($exit, true) . ' out=' . $out);

    // 2) Worker sorun çıktısı: her sorun satırı "Uyarı: " ile başlar.
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        $lockFp = null;
    }
    [$exit, $out] = hcc_run(array_merge([PHP_BINARY, $worker], $fa), getenv() ?: [], $outFile);
    $outNorm = str_replace(["\r\n", "\r"], "\n", $out);
    $warningLines = preg_grep('/^\s*Uyarı: /m', preg_split('/\n/', $outNorm) ?: []);
    hcc_check('Worker sorun satırlarını "Uyarı: " ön ekiyle yazar',
        $exit === 1 && count($warningLines) >= 1
        && str_contains($outNorm, 'Uyarı: Çağrı işçisi çalışmıyor (kilit boş).')
        && preg_match('/^Sonuç: sorun var$/m', $outNorm) === 1,
        'exit=' . var_export($exit, true) . ' out=' . $out);

    if ($isWindows) {
        $envBase = getenv() ?: [];
        $envBase['PROARS_PHP_EXE'] = PHP_BINARY;
        $envBase['PROARS_TELEPHONY_HEALTH_LOG'] = $psLog;
        $envBase['PROARS_TELEPHONY_HEALTH_ALERT'] = $psAlert;
        $envBase['PROARS_TELEPHONY_HEALTH_STATE'] = $psState;
        $envBase['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
        $psCmd = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $psScript];

        // 3) Uyarı satırları ayrı ayrı iletilir; ilk hatada uyarı dosyası ve FAIL log yazılır.
        $env = $envBase;
        $env['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        [$psExit, $psText] = hcc_run($psCmd, $env, $psOut);
        $alertText = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        $logText = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertDetail = 'exit=' . var_export($psExit, true) . ' alert=' . $alertText . ' log=' . $logText . ' out=' . $psText;
        hcc_check('Sağlık betiği uyarı varken çıkış kodu 1 döner ve FAIL log yazar',
            $psExit === 1 && str_contains($logText, '[FAIL]') && str_contains($logText, 'Kilit test uyarisi'),
            $alertDetail);
        hcc_check('Kilit uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'Kilit test uyarisi'), $alertDetail);
        hcc_check('Veritabanı uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'Veritabani test uyarisi'), $alertDetail);
        hcc_check('AMI/ARI uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'AMI/ARI test uyarisi'), $alertDetail);

        // 4) Aynı hata tekrarında masaüstü uyarısı tekrarlanmaz; FAIL logu bir kez kalır.
        usleep(1100000);
        [$psExit2, $psText2] = hcc_run($psCmd, $env, $psOut);
        $logText2 = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $stateData = hcc_read_state($psState);
        hcc_check('Aynı hata tekrarında masaüstü uyarısı tekrarlanmaz',
            $psExit2 === 1
            && substr_count($logText2, '[FAIL]') === 1
            && substr_count($logText2, 'Ayni hata suruyor') === 1
            && is_array($stateData) && !empty($stateData['failing']),
            'exit=' . var_export($psExit2, true) . ' log=' . $logText2 . ' state=' . json_encode($stateData) . ' out=' . $psText2);

        // 5) Sorun sürerken hata değişirse yeni uyarı gönderilir.
        $envPlain = $envBase;
        $envPlain['PROARS_TELEPHONY_WORKER'] = $fakePlain;
        [$psExitPlain] = hcc_run($psCmd, $envPlain, $psOut);
        $logText3 = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertPlain = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('Uyarı satırı olmayan hatalı çıktı yedek mesajla bildirilir',
            $psExitPlain === 1
            && str_contains($alertPlain, 'health-check kod 1 : beklenmeyen cikti')
            && substr_count($logText3, '[FAIL]') === 2,
            'exit=' . var_export($psExitPlain, true) . ' alert=' . $alertPlain . ' log=' . $logText3);

        // 6) Sorun düzelince toparlanma bildirimi yazılır ve uyarı dosyası silinir.
        $envOk = $envBase;
        $envOk['PROARS_TELEPHONY_WORKER'] = $fakeOk;
        [$psExitOk] = hcc_run($psCmd, $envOk, $psOut);
        $logText4 = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $stateOk = hcc_read_state($psState);
        hcc_check('Sorun düzelince toparlanma bildirimi yazılır ve uyarı dosyası silinir',
            $psExitOk === 0
            && !is_file($psAlert)
            && str_contains($logText4, '[OK]')
            && str_contains($logText4, 'Toparlanma bildirimi')
            && is_array($stateOk) && empty($stateOk['failing']),
            'exit=' . var_export($psExitOk, true) . ' alert_var=' . var_export(is_file($psAlert), true) . ' log=' . $logText4 . ' state=' . json_encode($stateOk));
        // 7) Süregelen AMI/ARI kesintisi tekrar uyarmaz; hata değişince ve toparlanma sonrası yeni hata uyarır.
        hcc_remove_files([$psLog, $psAlert, $psState]);
        $envAmi = $envBase;
        $envAmi['PROARS_TELEPHONY_WORKER'] = $fakeAmi;
        [$amiExit1] = hcc_run($psCmd, $envAmi, $psOut);
        usleep(1100000);
        [$amiExit2] = hcc_run($psCmd, $envAmi, $psOut);
        $logAmi = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertAmi = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('Süregelen AMI/ARI kesintisi ilk uyarıdan sonra masaüstü uyarısını tekrarlamaz',
            $amiExit1 === 1 && $amiExit2 === 1
            && str_contains($alertAmi, 'AMI/ARI kesinti uyarisi')
            && substr_count($logAmi, '[FAIL]') === 1
            && substr_count($logAmi, 'Ayni hata suruyor') === 1
            && substr_count($logAmi, 'Masaustu bildirimi kapali') === 1,
            'exit1=' . var_export($amiExit1, true) . ' exit2=' . var_export($amiExit2, true) . ' log=' . $logAmi . ' alert=' . $alertAmi);

        $envLockDb = $envBase;
        $envLockDb['PROARS_TELEPHONY_WORKER'] = $fakeLockDb;
        [$lockExit] = hcc_run($psCmd, $envLockDb, $psOut);
        $logLock = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertLock = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('AMI/ARI kesintisi sürerken kilit ve veritabanı hatası hemen yeni uyarı verir',
            $lockExit === 1
            && str_contains($alertLock, 'Kilit boş uyarisi')
            && str_contains($alertLock, 'Veritabani kesinti uyarisi')
            && substr_count($logLock, '[FAIL]') === 2
            && substr_count($logLock, 'Masaustu bildirimi kapali') === 2,
            'exit=' . var_export($lockExit, true) . ' log=' . $logLock . ' alert=' . $alertLock);

        [$afterExit] = hcc_run($psCmd, $envOk, $psOut);
        $logAfter = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        hcc_check('AMI/ARI kesintisi sonrası toparlanma bildirimi verilir',
            $afterExit === 0 && !is_file($psAlert)
            && str_contains($logAfter, 'Toparlanma bildirimi'),
            'exit=' . var_export($afterExit, true) . ' log=' . $logAfter);

        // 8) Sağlıklı kontrolden sonra yeni hata masaüstü uyarısını yeniden gönderir.
        usleep(1100000);
        [$againExit] = hcc_run($psCmd, $envAmi, $psOut);
        $logAgain = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertAgain = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('Sağlıklı kontrolden sonra yeni hata masaüstü uyarısını yeniden gönderir',
            $againExit === 1
            && str_contains($alertAgain, 'AMI/ARI kesinti uyarisi')
            && substr_count($logAgain, '[FAIL]') === 3
            && substr_count($logAgain, 'Masaustu bildirimi kapali') === 3,
            'exit=' . var_export($againExit, true) . ' log=' . $logAgain . ' alert=' . $alertAgain);

        // 9) 24 saatten uzun süren aynı hata masaüstü hatırlatması gönderir; hemen sonraki kontrolde tekrarlanmaz.
        hcc_remove_files([$psLog, $psAlert, $psState]);
        [$firstLongExit] = hcc_run($psCmd, $envAmi, $psOut);
        $stateLong = hcc_read_state($psState);
        $setOldAlert = is_array($stateLong) && !empty($stateLong['failing']);
        if ($setOldAlert) {
            $stateLong['last_alert'] = date('c', time() - 25 * 3600);
            file_put_contents($psState, json_encode($stateLong));
        }
        [$remindExit] = hcc_run($psCmd, $envAmi, $psOut);
        $logRemind = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertRemind = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        $stateAfterRemind = hcc_read_state($psState);
        $lastAlertTs = is_array($stateAfterRemind) && !empty($stateAfterRemind['last_alert']) ? strtotime((string)$stateAfterRemind['last_alert']) : 0;
        hcc_check('24 saatten uzun süren aynı hata masaüstü hatırlatması gönderir',
            $setOldAlert && $firstLongExit === 1 && $remindExit === 1
            && str_contains($logRemind, 'Uzun sureli hata hatirlatmasi (24 saat)')
            && substr_count($logRemind, '[FAIL]') === 2
            && str_contains($alertRemind, 'AMI/ARI kesinti uyarisi')
            && $lastAlertTs >= time() - 60,
            'first=' . var_export($firstLongExit, true) . ' remind=' . var_export($remindExit, true) . ' log=' . $logRemind . ' state=' . json_encode($stateAfterRemind));
        usleep(1100000);
        [$afterRemindExit] = hcc_run($psCmd, $envAmi, $psOut);
        $logAfterRemind = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        hcc_check('Hatırlatmadan hemen sonra aynı hata tekrar uyarmaz',
            $afterRemindExit === 1
            && substr_count($logAfterRemind, '[FAIL]') === 2
            && substr_count($logAfterRemind, 'Ayni hata suruyor') === 1
            && substr_count($logAfterRemind, 'Masaustu bildirimi kapali') === 1,
            'exit=' . var_export($afterRemindExit, true) . ' log=' . $logAfterRemind);

        // 10) Değişken süreler uyarı imzasını değiştirmez; aynı kesinti tekrar uyarmaz.
        hcc_remove_files([$psLog, $psAlert, $psState]);
        $envTimedA = $envBase;
        $envTimedA['PROARS_TELEPHONY_WORKER'] = $fakeTimedA;
        $envTimedB = $envBase;
        $envTimedB['PROARS_TELEPHONY_WORKER'] = $fakeTimedB;
        [$timedExit1] = hcc_run($psCmd, $envTimedA, $psOut);
        usleep(1100000);
        [$timedExit2] = hcc_run($psCmd, $envTimedB, $psOut);
        $logTimed = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertTimed = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        $stateTimed = hcc_read_state($psState);
        $timedSignature = is_array($stateTimed) ? (string)($stateTimed['signature'] ?? '') : '';
        hcc_check('Değişken süreler uyarı imzasını değiştirmez ve aynı kesinti tekrar uyarmaz',
            $timedExit1 === 1 && $timedExit2 === 1
            && str_contains($alertTimed, '3099 milliseconds')
            && substr_count($logTimed, '[FAIL]') === 1
            && substr_count($logTimed, 'Ayni hata suruyor') === 1
            && substr_count($logTimed, 'Masaustu bildirimi kapali') === 1
            && $timedSignature !== ''
            && !str_contains($timedSignature, '3006')
            && !str_contains($timedSignature, '3099')
            && !str_contains($timedSignature, '11 sn')
            && !str_contains($timedSignature, '12 sn')
            && str_contains($timedSignature, '<sure>'),
            'exit1=' . var_export($timedExit1, true) . ' exit2=' . var_export($timedExit2, true)
            . ' log=' . $logTimed . ' alert=' . $alertTimed . ' signature=' . $timedSignature);

        // 11) Masaüstü uyarısı başarısız olunca e-posta yedeği çağrılır.
        hcc_remove_files([$psLog, $psAlert, $psState, $mailCapture]);
        $envMail = $envBase;
        $envMail['PROARS_TELEPHONY_WORKER'] = $fakeAmi;
        $envMail['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '0';
        $envMail['PROARS_TELEPHONY_HEALTH_FORCE_DESKTOP_FAIL'] = '1';
        $envMail['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
        [$mailFallbackExit, $mailFallbackOut] = hcc_run($psCmd, $envMail, $psOut);
        $logMailFallback = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $capturedRaw = is_file($mailCapture) ? trim((string)@file_get_contents($mailCapture)) : '';
        $capturedLine = $capturedRaw !== '' ? explode("\n", $capturedRaw)[0] : '';
        $captured = json_decode($capturedLine, true);
        hcc_check('Masaüstü uyarısı başarısızken e-posta yedeği çağrılır',
            $mailFallbackExit === 1
            && str_contains($logMailFallback, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && is_array($captured)
            && ($captured['kind'] ?? '') === 'failure'
            && str_contains((string)($captured['message'] ?? ''), 'AMI/ARI kesinti uyarisi'),
            'exit=' . var_export($mailFallbackExit, true) . ' log=' . $logMailFallback . ' capture=' . $capturedRaw . ' out=' . $mailFallbackOut);

        // 12) Gerçek masaüstü hatası: eksik msg.exe uyarı loglar ve uyarı dosyasını korur.
        hcc_remove_files([$psLog, $psAlert, $psState, $mailCapture, $msgCapture]);
        $envMissingMsg = $envBase;
        $envMissingMsg['PROARS_TELEPHONY_WORKER'] = $fakeAmi;
        $envMissingMsg['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '0';
        $envMissingMsg['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
        $envMissingMsg['PROARS_TELEPHONY_HEALTH_MSG_EXE'] = $missingMsg;
        unset($envMissingMsg['PROARS_TELEPHONY_HEALTH_FORCE_DESKTOP_FAIL']);
        [$missingMsgExit, $missingMsgOut] = hcc_run($psCmd, $envMissingMsg, $psOut);
        $logMissingMsg = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertMissingMsg = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('Eksik msg.exe uyarı loglar ve uyarı dosyasını korur',
            $missingMsgExit === 1
            && str_contains($logMissingMsg, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && is_file($psAlert)
            && str_contains($alertMissingMsg, 'AMI/ARI kesinti uyarisi'),
            'exit=' . var_export($missingMsgExit, true) . ' log=' . $logMissingMsg . ' alert=' . $alertMissingMsg . ' out=' . $missingMsgOut);

        // 13) Başarısız msg.exe: argüman tek satır olur, satır sonları komutu bozmaz.
        hcc_remove_files([$psLog, $psAlert, $psState, $mailCapture, $msgCapture]);
        $envFailMsg = $envMissingMsg;
        $envFailMsg['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $envFailMsg['PROARS_TELEPHONY_HEALTH_MSG_EXE'] = $fakeMsg;
        [$failMsgExit, $failMsgOut] = hcc_run($psCmd, $envFailMsg, $psOut);
        $logFailMsg = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertFailMsg = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        $msgArgs = hcc_read_state($msgCapture);
        $msgLine = is_array($msgArgs) ? (string)($msgArgs[2] ?? '') : '';
        hcc_check('Başarısız msg.exe uyarı loglar ve uyarı dosyasını korur',
            $failMsgExit === 1
            && str_contains($logFailMsg, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && is_file($psAlert)
            && str_contains($alertFailMsg, 'Kilit test uyarisi'),
            'exit=' . var_export($failMsgExit, true) . ' log=' . $logFailMsg . ' alert=' . $alertFailMsg . ' out=' . $failMsgOut);
        hcc_check('Worker satır sonları msg.exe argümanını bozmaz',
            is_array($msgArgs) && count($msgArgs) === 3
            && ($msgArgs[0] ?? '') === '*'
            && ($msgArgs[1] ?? '') === '/TIME:300'
            && str_contains($msgLine, 'Kilit test uyarisi')
            && str_contains($msgLine, 'Veritabani test uyarisi')
            && str_contains($msgLine, 'AMI/ARI test uyarisi')
            && !str_contains($msgLine, "\r")
            && !str_contains($msgLine, "\n"),
            'capture=' . json_encode($msgArgs));

        // 14) Takılan worker sağlık kontrolü zaman aşımına uğrar ve uyarı yazar.
        hcc_remove_files([$psLog, $psAlert, $psState]);
        $envSleep = $envBase;
        $envSleep['PROARS_TELEPHONY_WORKER'] = $fakeSleep;
        $envSleep['PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC'] = '1';
        $sleepStarted = microtime(true);
        [$sleepExit, $sleepOut] = hcc_run($psCmd, $envSleep, $psOut, 15.0);
        $sleepElapsed = microtime(true) - $sleepStarted;
        $logSleep = is_file($psLog) ? (string)@file_get_contents($psLog) : '';
        $alertSleep = is_file($psAlert) ? (string)@file_get_contents($psAlert) : '';
        hcc_check('Takılan sağlık kontrolü zaman aşımına uğrar ve uyarı yazar',
            $sleepExit === 1
            && $sleepElapsed < 10.0
            && str_contains($logSleep, 'zaman asimi')
            && is_file($psAlert)
            && str_contains($alertSleep, 'zaman asimi'),
            'exit=' . var_export($sleepExit, true) . ' elapsed=' . round($sleepElapsed, 2)
            . ' log=' . $logSleep . ' alert=' . $alertSleep . ' out=' . $sleepOut);
    } else {
        echo "[SKIP] PowerShell uyarı kanalı testleri yalnız Windows'ta çalışır.\n";
    }
} catch (Throwable $e) {
    hcc_check('Test istisnası', false, $e->getMessage());
} finally {
    if (is_resource($lockFp)) {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
    if ($createdAlertUserId !== null) {
        try {
            $pdo->prepare("DELETE FROM mail_outbox WHERE context = 'telephony_health' AND LOCATE(?, to_emails) > 0")->execute([$alertUserEmail]);
            $pdo->prepare('DELETE FROM audit_log WHERE user_id = ? OR (table_name = ? AND record_id = ?)')->execute([$createdAlertUserId, 'users', $createdAlertUserId]);
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$alertUserUsername]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$createdAlertUserId]);
        } catch (Throwable $ignored) {
        }
    }
    hcc_remove_files([$lockFile, $healthFile, $outFile, $psLog, $psAlert, $psState, $psOut, $fakeMulti, $fakePlain, $fakeOk, $fakeAmi, $fakeLockDb, $fakeTimedA, $fakeTimedB, $fakeSleep, $fakeMailer, $mailCapture, $fakeMsg, $msgCapture]);
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);

<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Santral sağlık kontrolü çıktı sözleşmesi ve uyarı kanalı regresyon testi
 *
 * Kapsam:
 *  - Worker --health-check çıktı satırları (başlık, Zaman, Kilit, Veritabanı, AMI/ARI, Sonuç)
 *  - Sorun satırlarının "Uyarı: " ile başlaması
 *  - tools/health/telephony_health_check.ps1 betiğinin bu satırları ayrı ayrı uyarıya çevirmesi
 *  - "Uyarı:" satırı olmayan hatalı çıktıda yedek mesaj üretmesi
 *  - Aynı hatanın tekrarında masaüstü uyarısının tekrarlanmaması ve toparlanma bildirimi
 *  - Sağlıklı durumda uyarı dosyasının silinmesi
 *  - Kuyruktaki telephony_health outbox satırının SLA cron'u ile mailer'a ulaşması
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
require_once __DIR__ . '/../includes/cli_timeout.php';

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

function hcc_last_mail(string $file): array {
    if (!is_file($file)) {
        return [];
    }
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $last = end($lines);
    $data = is_string($last) ? json_decode($last, true) : null;
    return is_array($data) ? $data : [];
}

function hcc_mail_count(string $file): int {
    if (!is_file($file)) {
        return 0;
    }
    return count(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
}

function hcc_run(array $cmd, array $env, string $outFile, float $timeout = 30.0): array {
    @unlink($outFile);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $outFile, 'a']], $pipes, dirname(__DIR__, 2), $env);
    if (!is_resource($proc)) {
        return [127, ''];
    }
    fclose($pipes[0]);
    $exit = null;
    $deadline = microtime(true) + cliLoadAwareTimeout($timeout, 3.0, 'PROARS_HCC_LOAD_FACTOR');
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

function hcc_run_many(array $jobs): array {
    $running = [];
    foreach ($jobs as $key => $job) {
        @unlink($job['out']);
        $proc = proc_open($job['cmd'], [0 => ['pipe', 'r'], 1 => ['file', $job['out'], 'w'], 2 => ['file', $job['out'], 'a']], $pipes, dirname(__DIR__, 2), $job['env']);
        if (!is_resource($proc)) {
            $running[$key] = null;
            continue;
        }
        fclose($pipes[0]);
        $running[$key] = $proc;
    }
    $results = [];
    $timeout = cliLoadAwareTimeout(30.0, 3.0, 'PROARS_HCC_LOAD_FACTOR');
    $deadline = microtime(true) + $timeout;
    // Poll all processes together so a single hung job cannot extend the wait for others.
    $pending = $running;
    while ($pending !== [] && microtime(true) < $deadline) {
        foreach (array_keys($pending) as $key) {
            $proc = $pending[$key];
            if ($proc === null) {
                $results[$key] = [127, ''];
                unset($pending[$key]);
                continue;
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exit = (int)$st['exitcode'];
                proc_close($proc);
                $out = $jobs[$key]['out'];
                $results[$key] = [$exit, is_file($out) ? (string)@file_get_contents($out) : ''];
                unset($pending[$key]);
            }
        }
        if ($pending !== []) {
            usleep(50000);
        }
    }
    // Terminate any process that exceeded the shared deadline.
    foreach ($pending as $key => $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc, 9);
            proc_close($proc);
        }
        $out = $jobs[$key]['out'];
        $results[$key] = [124, is_file($out) ? (string)@file_get_contents($out) : ''];
    }
    // Fill gaps for jobs that never produced a result.
    foreach (array_keys($jobs) as $key) {
        if (!isset($results[$key])) {
            $results[$key] = [127, ''];
        }
    }
    return $results;
}

$worker = __DIR__ . '/../bin/telephony_worker.php';
$psScript = dirname(__DIR__, 2) . '/tools/health/telephony_health_check.ps1';
$repoRootForTest = dirname(__DIR__, 2);
$watchdogScript = $repoRootForTest . '/tools/health/task_watchdog.ps1';
$expectedHealthScript = $repoRootForTest . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'health' . DIRECTORY_SEPARATOR . 'telephony_health_check.ps1';
$expectedConnectionWatchScript = $repoRootForTest . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'health' . DIRECTORY_SEPARATOR . 'telephony_connection_watch.ps1';
$expectedWorkerScript = $repoRootForTest . DIRECTORY_SEPARATOR . 'crm' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'telephony_worker.php';
$suffix = bin2hex(random_bytes(4));
$tmpDir = sys_get_temp_dir();
$lockFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.lock';
$healthFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.json';
$outFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.log';
$psLog = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.pslog';
$psAlert = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.alert';
$psState = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.state';
$heartbeatFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.heartbeat.json';
$psOut = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_' . $suffix . '.psout';
$watchLog = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_watch_' . $suffix . '.log';
$watchAlert = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_watch_' . $suffix . '.alert';
$watchTasksFile = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_watch_' . $suffix . '.json';
$watchOut = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_watch_' . $suffix . '.out';
$fakeMulti = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_multi_' . $suffix . '.php';
$fakePlain = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_plain_' . $suffix . '.php';
$fakeOk = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_ok_' . $suffix . '.php';
$fakeAmi = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_ami_' . $suffix . '.php';
$fakeLockDb = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_lockdb_' . $suffix . '.php';
$fakeTimedA = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_timed_a_' . $suffix . '.php';
$fakeTimedB = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_timed_b_' . $suffix . '.php';
$fakeSleep = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_sleep_' . $suffix . '.php';
$fakeSlowOk = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_slow_ok_' . $suffix . '.php';
$fakeMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_mailer_' . $suffix . '.php';
$mailCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_mail_' . $suffix . '.jsonl';
$fakeSmtp = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_smtp_' . $suffix . '.php';
$smtpCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_smtp_' . $suffix . '.txt';
$watchMailSettingsScript = dirname(__DIR__) . '/bin/task_watchdog_mail_settings.php';
$fakeMsg = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_msg_' . $suffix . '.ps1';
$msgCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_msg_' . $suffix . '.json';
$missingMsg = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_missing_msg_' . $suffix . '.exe';
$fakeJobHealth = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fake_job_health_' . $suffix . '.php';
$queueStub = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_queue_stub_' . $suffix . '.php';
$queueCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_queue_capture_' . $suffix . '.jsonl';
$mailerScript = __DIR__ . '/../bin/telephony_health_alert_mail.php';
$alertUserUsername = 'qa_telephony_alert_' . $suffix;
$alertUserEmail = $alertUserUsername . '@example.invalid';
$createdAlertUserId = null;
$parallelWatchFiles = [];
$lockFp = null;
$cronStatusFile = $repoRootForTest . '/crm/cron/cron_status.json';
$cronStatusBefore = is_file($cronStatusFile) ? (string)file_get_contents($cronStatusFile) : null;

file_put_contents($fakeMulti, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"Zaman: 2026-01-01T00:00:00+00:00\\n\";\n"
    . "echo \"Kilit: sorunlu\\n\";\n"
    . "echo \"Veritabanı: hata\\n\";\n"
    . "echo \"AMI/ARI: hata\\n\";\n"
    . "echo \"Uyarı: Kilit test uyarisi\\n\";\n"
    . "echo \"Kod: lock_empty\\n\";\n"
    . "echo \"Uyarı: Veritabani test uyarisi\\n\";\n"
    . "echo \"Kod: db_unavailable\\n\";\n"
    . "echo \"Uyarı: AMI/ARI test uyarisi\\n\";\n"
    . "echo \"Kod: telephony_unavailable\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
file_put_contents($fakePlain, "<?php\n echo \"beklenmeyen cikti\\n\"; exit(1);\n");
file_put_contents($fakeOk, "<?php\n echo \"Çağrı İşçisi Sağlık Kontrolü\\nSonuç: sağlıklı\\n\"; exit(0);\n");
file_put_contents($fakeAmi, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"AMI/ARI: hata\\n\";\n"
    . "echo \"Uyarı: AMI/ARI kesinti uyarisi\\n\";\n"
    . "echo \"Kod: telephony_unavailable\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
file_put_contents($fakeLockDb, "<?php\n"
    . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
    . "echo \"Kilit: sorunlu\\n\";\n"
    . "echo \"Veritabanı: hata\\n\";\n"
    . "echo \"Uyarı: Kilit boş uyarisi\\n\";\n"
    . "echo \"Kod: lock_empty\\n\";\n"
    . "echo \"Uyarı: Veritabani kesinti uyarisi\\n\";\n"
    . "echo \"Kod: db_unavailable\\n\";\n"
    . "echo \"Sonuç: sorun var\\n\";\n"
    . "exit(1);\n");
$timedBody = static function (string $ms, int $age): string {
    return "<?php\n"
        . "echo \"Çağrı İşçisi Sağlık Kontrolü\\n\";\n"
        . "echo \"AMI/ARI: hata\\n\";\n"
        . "echo \"Uyarı: AMI/ARI erişimi başarısız: AMI: AMI bağlantısı kurulamadı (127.0.0.1:1). · ARI: ARI bağlantı hatası: Connection timed out after {$ms} milliseconds\\n\";\n"
        . "echo \"Kod: telephony_unavailable\\n\";\n"
        . "echo \"Uyarı: Sağlık kaydı güncel değil ({$age} sn).\\n\";\n"
        . "echo \"Kod: health_record_stale\\n\";\n"
        . "echo \"Sonuç: sorun var\\n\";\n"
        . "exit(1);\n";
};
file_put_contents($fakeTimedA, $timedBody('3006', 11));
file_put_contents($fakeTimedB, $timedBody('3099', 12));
file_put_contents($fakeSleep, "<?php\nsleep(3);\necho \"Uyarı: AMI/ARI test uyarisi\\n\";\nexit(1);\n");
file_put_contents($fakeSlowOk, "<?php\nusleep(1200000);\necho \"Çağrı İşçisi Sağlık Kontrolü\\nSonuç: sağlıklı\\n\";\nexit(0);\n");
file_put_contents($fakeMailer, "<?php\n\$capture = getenv('PROARS_TEST_MAIL_CAPTURE') ?: " . var_export($mailCapture, true) . ";\nfile_put_contents(\$capture, json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND); exit(0);\n");
file_put_contents($fakeJobHealth, "<?php\necho \"Kontrol edilen is: 4\\nGonderilen uyari: 0\\n\";\nexit(0);\n");
file_put_contents($fakeMsg, "Set-Content -LiteralPath " . var_export($msgCapture, true) . " -Value (ConvertTo-Json -InputObject @(\$args) -Compress) -Encoding UTF8\nexit 1\n");
file_put_contents($queueStub, <<<'PHP'
<?php
function sendMailWithSettings(PDO $db, array $opts): bool
{
    $capture = getenv('PROARS_TEST_MAIL_CAPTURE');
    if (is_string($capture) && $capture !== '') {
        file_put_contents($capture, json_encode($opts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    }
    return true;
}
function mailResolveDefaultAccountId(PDO $db, ?int $userId = null): int { return 0; }
PHP
);

$isWindows = PHP_OS_FAMILY === 'Windows';

try {
    hcc_check('Worker ve sağlık betiği bulunur', is_file($worker) && is_file($psScript));
    $psScriptText = is_file($psScript) ? (string)@file_get_contents($psScript) : '';
    $watchdogScriptText = is_file($watchdogScript) ? (string)@file_get_contents($watchdogScript) : '';
    hcc_check('Sağlık betiği makineye özel Windows yolu içermez',
        $psScriptText !== ''
        && !str_contains($psScriptText, 'C:\\Users\\yunemar')
        && !str_contains($psScriptText, 'C:\\xampp')
        && !str_contains($psScriptText, 'C:\\tools')
        && str_contains($psScriptText, 'PROARS_LOG_DIR')
        && str_contains($psScriptText, 'PROARS_PHP_EXE'),
        'Sağlık betiği sabit yol veya yapılandırma değişkeni kontrolü başarısız');
    hcc_check('Görev bekçisi betiği makineye özel Windows yolu içermez',
        $watchdogScriptText !== ''
        && !str_contains($watchdogScriptText, 'C:\\Users\\yunemar')
        && !str_contains($watchdogScriptText, 'C:\\xampp')
        && !str_contains($watchdogScriptText, 'C:\\tools')
        && str_contains($watchdogScriptText, 'PROARS_LOG_DIR')
        && str_contains($watchdogScriptText, 'PROARS_PHP_EXE'),
        'Görev bekçisi sabit yol veya yapılandırma değişkeni kontrolü başarısız');
    hcc_check('E-posta kuyruk betiği bulunur', is_file($mailerScript));
    hcc_check('Görev bekçisi offsite konum kontrolu yapmaz (installer yok)',
        !str_contains($watchdogScriptText, "Proars CRM Ikinci Yedek Konum Kontrolu"),
        'watchdog still references offsite task');
    hcc_check('Görev bekçisi eksik off-PC yolu için sorun kaydeder',
        str_contains($watchdogScriptText, "off-PC konum tanimli degil")
        && str_contains($watchdogScriptText, "$offsiteText -match 'WARN'"),
        'watchdog missing WARN check');
    hcc_check('Görev bekçisi C: sürücüsündeki off-PC yolu için sorun kaydeder',
        str_contains($watchdogScriptText, "off-PC konum kontrolu basarisiz")
        && str_contains($watchdogScriptText, "$LASTEXITCODE -ne 0"),
        'watchdog missing exit code check');
    hcc_check('Yük çarpanı CPU ve boş belleğe göre hesaplanır',
        abs(cliLoadFactorFromMetrics(0.0, 50.0) - 1.0) < 0.0001
        && abs(cliLoadFactorFromMetrics(50.0, 50.0) - 1.5) < 0.0001
        && cliLoadFactorFromMetrics(100.0, 5.0) > 2.0
        && cliLoadFactorFromMetrics(100.0, 0.0) <= 3.0,
        'factor değerleri beklenen aralıkta değil');
    $previousHccFactor = getenv('PROARS_HCC_LOAD_FACTOR');
    putenv('PROARS_HCC_LOAD_FACTOR=1');
    [$shortTimeoutExit] = hcc_run([PHP_BINARY, '-r', 'usleep(900000);'], getenv() ?: [], $outFile, 0.5);
    putenv('PROARS_HCC_LOAD_FACTOR=3');
    [$scaledTimeoutExit] = hcc_run([PHP_BINARY, '-r', 'usleep(900000);'], getenv() ?: [], $outFile, 0.5);
    if ($previousHccFactor === false) { putenv('PROARS_HCC_LOAD_FACTOR'); }
    else { putenv('PROARS_HCC_LOAD_FACTOR=' . $previousHccFactor); }
    hcc_check('Sözleşme test koşucusu yük altında zaman aşımını uzatır',
        $shortTimeoutExit === 124 && $scaledTimeoutExit === 0,
        'short_exit=' . var_export($shortTimeoutExit, true) . ' scaled_exit=' . var_export($scaledTimeoutExit, true));
    hcc_check('Görev bekçisi SMTP yedeği proje mail ayarlarını kullanır',
        is_file($watchMailSettingsScript)
        && str_contains($watchdogScriptText, 'task_watchdog_mail_settings.php')
        && str_contains($watchdogScriptText, '$env:smtp_host')
        && str_contains($watchdogScriptText, '$env:smtp_port')
        && str_contains($watchdogScriptText, '$env:smtp_username')
        && str_contains($watchdogScriptText, '$env:smtp_password')
        && str_contains($watchdogScriptText, '$env:smtp_encryption')
        && str_contains($watchdogScriptText, '$env:mail_from_email')
        && str_contains($watchdogScriptText, '$env:mail_from_name')
        && str_contains($watchdogScriptText, '$env:mail_admin_email')
        && !str_contains($watchdogScriptText, '$env:ALERT_TO')
        && !str_contains($watchdogScriptText, '$env:MAIL_FROM')
        && !str_contains($watchdogScriptText, '$env:SMTP_USER'),
        'Görev bekçisi eski SMTP ortam değişkenlerini veya eksik ayar adlarını kullanıyor');

    // 0) Masaüstü uyarısı başarısızken e-posta bildirim betiği mail_outbox'a yazar.
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active) VALUES (?, ?, ?, 'QA Telephony Alert', 'admin', 1)")
        ->execute([$alertUserUsername, $alertUserEmail, password_hash('Qa!' . $suffix, PASSWORD_DEFAULT)]);
    $createdAlertUserId = (int)$pdo->lastInsertId();
    $mailDetail = 'QA santral kesintisi ' . $suffix;
    [$mailExit, $mailOut] = hcc_run([PHP_BINARY, $mailerScript, 'failure', base64_encode($mailDetail)], getenv() ?: [], $outFile);
    $mailStmt = $pdo->prepare("SELECT id, to_emails, subject, body, status, context FROM mail_outbox WHERE context = 'telephony_health' AND LOCATE(?, to_emails) > 0 ORDER BY id DESC LIMIT 1");
    $mailStmt->execute([$alertUserEmail]);
    $queuedMail = $mailStmt->fetch(PDO::FETCH_ASSOC);
    hcc_check('Masaüstü uyarısı başarısızken e-posta bildirimi gönderilir',
        $mailExit === 0 && is_array($queuedMail)
        && str_contains((string)$queuedMail['to_emails'], $alertUserEmail)
        && str_contains((string)$queuedMail['subject'], 'sağlık')
        && str_contains((string)$queuedMail['body'], htmlspecialchars($mailDetail, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        'exit=' . var_export($mailExit, true) . ' out=' . $mailOut . ' row=' . json_encode($queuedMail));

    // 0b) Kuyruktaki telephony_health outbox satırı SLA cron'u ile mailer'a doğru bağlam ve alıcıyla verilir.
    $queuedSubject = 'QA santral kuyruk ' . $suffix;
    $queuedBody = '<p>QA santral kuyruk govdesi ' . $suffix . '</p>';
    $pdo->prepare("INSERT INTO mail_outbox (to_emails, subject, body, status, context, created_at) VALUES (?, ?, ?, 'queued', 'telephony_health', NOW())")
        ->execute([$alertUserEmail, $queuedSubject, $queuedBody]);
    $queuedOutboxId = (int)$pdo->lastInsertId();
    $cronEnv = getenv() ?: [];
    $cronEnv['PROARS_TEST_MAIL_CAPTURE'] = $queueCapture;
    $slaQueueCron = $repoRootForTest . '/crm/cron/email_sla_queue.php';
    [$cronExit, $cronOut] = hcc_run([PHP_BINARY, '-d', 'auto_prepend_file=' . $queueStub, $slaQueueCron], $cronEnv, $outFile);
    $capturedOpts = null;
    if (is_file($queueCapture)) {
        foreach (file($queueCapture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $opts = json_decode($line, true);
            if (is_array($opts) && (int)($opts['resend_outbox_id'] ?? 0) === $queuedOutboxId) {
                $capturedOpts = $opts;
                break;
            }
        }
    }
    hcc_check('Kuyruktaki telephony_health e-postasi SLA cron tarafndan mailer\'a dogru baglam ve alcyla verilir',
        $cronExit === 0
        && is_array($capturedOpts)
        && ($capturedOpts['context'] ?? '') === 'telephony_health'
        && ($capturedOpts['to'] ?? '') === $alertUserEmail
        && ($capturedOpts['subject'] ?? '') === $queuedSubject
        && ($capturedOpts['body'] ?? '') === $queuedBody,
        'exit=' . var_export($cronExit, true) . ' opts=' . json_encode($capturedOpts, JSON_UNESCAPED_UNICODE) . ' out=' . $cronOut);

    // 1) Worker --health-check çıktı sözleşmesi: sağlıklı durum.
    $fa = ['--health-check', '--lock-file=' . $lockFile, '--health-file=' . $healthFile];
    $workerEnv = getenv() ?: [];
    $workerEnv['CRM_HEALTH_CHECK_DB_NAME'] = (string)(getenv('CRM_DB_NAME') ?: DB_NAME);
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
    [$exit, $out] = hcc_run(array_merge([PHP_BINARY, $worker], $fa), $workerEnv, $outFile);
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
    [$exit, $out] = hcc_run(array_merge([PHP_BINARY, $worker], $fa), $workerEnv, $outFile);
    $outNorm = str_replace(["\r\n", "\r"], "\n", $out);
    $warningLines = preg_grep('/^\s*Uyarı: /m', preg_split('/\n/', $outNorm) ?: []);
    hcc_check('Worker sorun satırlarını "Uyarı: " ön ekiyle yazar',
        $exit === 1 && count($warningLines) >= 1
        && str_contains($outNorm, 'Uyarı: Çağrı işçisi çalışmıyor (kilit boş).')
        && preg_match('/^Kod: lock_empty$/m', $outNorm) === 1
        && preg_match('/^Sonuç: sorun var$/m', $outNorm) === 1,
        'exit=' . var_export($exit, true) . ' out=' . $out);

    if ($isWindows) {
        $envBase = getenv() ?: [];
        $envBase['PROARS_PHP_EXE'] = PHP_BINARY;
        $envBase['PROARS_TELEPHONY_HEALTH_LOG'] = $psLog;
        $envBase['PROARS_TELEPHONY_HEALTH_ALERT'] = $psAlert;
        $envBase['PROARS_TELEPHONY_HEALTH_STATE'] = $psState;
        $envBase['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $heartbeatFile;
        $envBase['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
        $envBase['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
        $envBase['PROARS_TELEPHONY_HEALTH_LOAD_FACTOR'] = '1';
        $psCmd = ['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $psScript];

        // 3-9) Independent stateful health-check chains run concurrently on separate files.
        $chainBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_chain_' . $suffix;
        $makeChain = static function (string $key, string $worker) use ($chainBase, $envBase): array {
            $files = [
                'log' => $chainBase . '_' . $key . '.log',
                'alert' => $chainBase . '_' . $key . '.alert',
                'state' => $chainBase . '_' . $key . '.state',
                'heartbeat' => $chainBase . '_' . $key . '.heartbeat',
                'out' => $chainBase . '_' . $key . '.out',
                'mail' => $chainBase . '_' . $key . '.mail.jsonl',
            ];
            $env = $envBase;
            $env['PROARS_TELEPHONY_WORKER'] = $worker;
            $env['PROARS_TELEPHONY_HEALTH_LOG'] = $files['log'];
            $env['PROARS_TELEPHONY_HEALTH_ALERT'] = $files['alert'];
            $env['PROARS_TELEPHONY_HEALTH_STATE'] = $files['state'];
            $env['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $files['heartbeat'];
            $env['PROARS_TEST_MAIL_CAPTURE'] = $files['mail'];
            return ['files' => $files, 'env' => $env];
        };
        $chainA = $makeChain('a', $fakeMulti);
        $chainB1 = $makeChain('b1', $fakeAmi);
        $chainB2 = $makeChain('b2', $fakeAmi);
        $chainB3 = $makeChain('b3', $fakeAmi);
        // Register all chain files for cleanup.
        foreach ([$chainA, $chainB1, $chainB2, $chainB3] as $c) {
            array_push($parallelWatchFiles, ...array_values($c['files']));
        }
        $chainDefs = [
            'a' => ['chain' => $chainA, 'workers' => [$fakeMulti, $fakeMulti, $fakePlain, $fakeOk]],
            'b1' => ['chain' => $chainB1, 'workers' => [$fakeAmi, $fakeAmi, $fakeLockDb, $fakeOk, $fakeAmi]],
            'b2' => ['chain' => $chainB2, 'workers' => [$fakeAmi, $fakeOk]],
            'b3' => ['chain' => $chainB3, 'workers' => [$fakeAmi, $fakeAmi]],
        ];
        $chainSnaps = [];
        $setOldAlert = false;
        $oldAlert = '';
        for ($round = 0; $round < 5; $round++) {
            $jobs = [];
            foreach ($chainDefs as $chainKey => $def) {
                if (!isset($def['workers'][$round])) {
                    continue;
                }
                $env = $def['chain']['env'];
                $env['PROARS_TELEPHONY_WORKER'] = $def['workers'][$round];
                $jobs[$chainKey . '_' . $round] = [
                    'cmd' => $psCmd,
                    'env' => $env,
                    'out' => $def['chain']['files']['out'],
                ];
            }
            $results = hcc_run_many($jobs);
            foreach ($chainDefs as $chainKey => $def) {
                $jobKey = $chainKey . '_' . $round;
                if (!isset($jobs[$jobKey])) {
                    continue;
                }
                $files = $def['chain']['files'];
                $chainSnaps[$chainKey][$round] = [
                    'exit' => $results[$jobKey][0],
                    'out' => $results[$jobKey][1],
                    'log' => is_file($files['log']) ? (string)@file_get_contents($files['log']) : '',
                    'alertExists' => is_file($files['alert']),
                    'alert' => is_file($files['alert']) ? (string)@file_get_contents($files['alert']) : '',
                    'state' => hcc_read_state($files['state']),
                    'heartbeatExists' => is_file($files['heartbeat']),
                    'heartbeat' => hcc_read_state($files['heartbeat']),
                    'mail' => hcc_last_mail($files['mail']),
                    'mailCount' => hcc_mail_count($files['mail']),
                ];
            }
            if ($round === 0) {
                $stateLong = $chainSnaps['b3'][0]['state'];
                $setOldAlert = !empty($stateLong['failing']);
                $oldAlert = date('c', time() - 25 * 3600);
                if ($setOldAlert) {
                    $stateLong['last_alert'] = $oldAlert;
                    file_put_contents($chainB3['files']['state'], json_encode($stateLong));
                }
            }
        }

        // 3) Uyarı satırları ayrı ayrı iletilir; ilk hatada uyarı dosyası ve FAIL log yazılır.
        $a0 = $chainSnaps['a'][0];
        $alertText = $a0['alert'];
        $logText = $a0['log'];
        $alertDetail = 'exit=' . var_export($a0['exit'], true) . ' alert=' . $alertText . ' log=' . $logText . ' out=' . $a0['out'];
        hcc_check('Sağlık betiği uyarı varken çıkış kodu 1 döner ve FAIL log yazar',
            $a0['exit'] === 1 && str_contains($logText, '[FAIL]') && str_contains($logText, 'Kilit test uyarisi'),
            $alertDetail);
        hcc_check('Kilit uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'Kilit test uyarisi'), $alertDetail);
        hcc_check('Veritabanı uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'Veritabani test uyarisi'), $alertDetail);
        hcc_check('AMI/ARI uyarısı uyarı dosyasına ulaşır',
            str_contains($alertText, 'AMI/ARI test uyarisi'), $alertDetail);
        $heartbeatData = $a0['heartbeat'];
        hcc_check('Sağlık betiği başarısız kontrolde kalp atışı yazar',
            $a0['heartbeatExists']
            && ($heartbeatData['status'] ?? '') === 'failed'
            && (int)($heartbeatData['exit_code'] ?? -1) === 1
            && (int)($heartbeatData['last_run_ts'] ?? 0) > 0,
            'heartbeat=' . json_encode($heartbeatData));
        $firstMail = $a0['mail'];
        hcc_check('Masaüstü kapalıyken de e-posta uyarısı kuyruğa eklenir',
            ($firstMail['kind'] ?? '') === 'failure'
            && str_contains((string)($firstMail['message'] ?? ''), 'Kilit test uyarisi'),
            json_encode($firstMail));

        // 4) Aynı hata tekrarında masaüstü uyarısı tekrarlanmaz; FAIL logu bir kez kalır.
        $a1 = $chainSnaps['a'][1];
        $stateData = $a1['state'];
        hcc_check('Aynı hata tekrarında masaüstü ve e-posta uyarısı tekrarlanmaz',
            $a1['exit'] === 1
            && substr_count($a1['log'], '[FAIL]') === 1
            && substr_count($a1['log'], 'Ayni hata suruyor') === 1
            && $a1['mailCount'] === 1
            && is_array($stateData) && !empty($stateData['failing']),
            'exit=' . var_export($a1['exit'], true) . ' log=' . $a1['log'] . ' state=' . json_encode($stateData) . ' out=' . $a1['out']);
        $multiSignature = is_array($stateData) ? (string)($stateData['signature'] ?? '') : '';
        hcc_check('Hata imzası yapılandırılmış hata kodlarından kurulur',
            $multiSignature === 'db_unavailable|lock_empty|telephony_unavailable'
            && !str_contains($multiSignature, 'uyarisi')
            && !str_contains($multiSignature, 'Kilit test'),
            'signature=' . $multiSignature);

        // 5) Sorun sürerken hata değişirse yeni uyarı gönderilir.
        $a2 = $chainSnaps['a'][2];
        $statePlain = $a2['state'];
        hcc_check('Uyarı satırı olmayan hatalı çıktı yedek mesajla bildirilir',
            $a2['exit'] === 1
            && str_contains($a2['alert'], 'health-check kod 1 : beklenmeyen cikti')
            && ($statePlain['signature'] ?? '') === 'health_unclassified'
            && substr_count($a2['log'], '[FAIL]') === 2,
            'exit=' . var_export($a2['exit'], true) . ' alert=' . $a2['alert'] . ' log=' . $a2['log']);

        // 6) Sorun düzelince toparlanma bildirimi yazılır ve uyarı dosyası silinir.
        $a3 = $chainSnaps['a'][3];
        $stateOk = $a3['state'];
        hcc_check('Sorun düzelince toparlanma bildirimi yazılır ve uyarı dosyası silinir',
            $a3['exit'] === 0
            && !$a3['alertExists']
            && str_contains($a3['log'], '[OK]')
            && str_contains($a3['log'], 'Toparlanma bildirimi')
            && is_array($stateOk) && empty($stateOk['failing']),
            'exit=' . var_export($a3['exit'], true) . ' alert_var=' . var_export($a3['alertExists'], true) . ' log=' . $a3['log'] . ' state=' . json_encode($stateOk));
        $recoveryMail = $a3['mail'];
        hcc_check('Toparlanma e-postası masaüstü kapalıyken de kuyruğa eklenir',
            ($recoveryMail['kind'] ?? '') === 'recovery',
            json_encode($recoveryMail));

        // 7) AMI/ARI bağlantı kesintisi yalnızca bağlantı izleyicisi tarafından uyarılır; sağlık kontrolü ikinci uyarı göndermez.
        $b10 = $chainSnaps['b1'][0];
        $b11 = $chainSnaps['b1'][1];
        $amiExit1 = $b10['exit'];
        $amiExit2 = $b11['exit'];
        $logAmi = $b11['log'];
        $alertAmi = $b11['alert'];
        hcc_check('AMI/ARI bağlantı kesintisi sağlık kontrolünden ikinci uyarı göndermez',
            $amiExit1 === 1 && $amiExit2 === 1
            && str_contains($alertAmi, 'AMI/ARI kesinti uyarisi')
            && substr_count($logAmi, '[FAIL]') === 1
            && substr_count($logAmi, 'Ayni hata suruyor') === 1
            && str_contains($logAmi, 'uyari baglanti izleyicisi tarafindan gonderilir')
            && substr_count($logAmi, 'Masaustu bildirimi kapali') === 0
            && $b11['mail'] === [],
            'exit1=' . var_export($amiExit1, true) . ' exit2=' . var_export($amiExit2, true) . ' log=' . $logAmi . ' alert=' . $alertAmi . ' mail=' . json_encode($b11['mail']));

        $b12 = $chainSnaps['b1'][2];
        $logLock = $b12['log'];
        $alertLock = $b12['alert'];
        hcc_check('AMI/ARI kesintisi sürerken kilit ve veritabanı hatası hemen yeni uyarı verir',
            $b12['exit'] === 1
            && str_contains($alertLock, 'Kilit boş uyarisi')
            && str_contains($alertLock, 'Veritabani kesinti uyarisi')
            && substr_count($logLock, '[FAIL]') === 2
            && substr_count($logLock, 'Masaustu bildirimi kapali') === 1,
            'exit=' . var_export($b12['exit'], true) . ' log=' . $logLock . ' alert=' . $alertLock);

        $b13 = $chainSnaps['b1'][3];
        $logAfter = $b13['log'];
        hcc_check('AMI/ARI kesintisi sonrası toparlanma bildirimi verilir',
            $b13['exit'] === 0 && !$b13['alertExists']
            && str_contains($logAfter, 'Toparlanma bildirimi'),
            'exit=' . var_export($b13['exit'], true) . ' log=' . $logAfter);

        // 8) Sağlıklı kontrolden sonra yeni hata masaüstü uyarısını yeniden gönderir.
        $b14 = $chainSnaps['b1'][4];
        $logAgain = $b14['log'];
        $alertAgain = $b14['alert'];
        hcc_check('Sağlıklı kontrolden sonra yeni AMI/ARI hatası sağlık kontrolünden uyarı göndermez',
            $b14['exit'] === 1
            && str_contains($alertAgain, 'AMI/ARI kesinti uyarisi')
            && substr_count($logAgain, '[FAIL]') === 3
            && str_contains($logAgain, 'uyari baglanti izleyicisi tarafindan gonderilir')
            && substr_count($logAgain, 'Masaustu bildirimi kapali') === 2,
            'exit=' . var_export($b14['exit'], true) . ' log=' . $logAgain . ' alert=' . $alertAgain);

        // 8b) Yalnızca AMI/ARI bağlantı hatası düzelince sağlık kontrolü toparlanma bildirimi göndermez.
        $b20 = $chainSnaps['b2'][0];
        $b21 = $chainSnaps['b2'][1];
        $pureAmiExit = $b20['exit'];
        $pureOkExit = $b21['exit'];
        $logPureOk = $b21['log'];
        hcc_check('AMI/ARI bağlantı hatası düzelince sağlık kontrolü toparlanma bildirimi göndermez',
            $pureAmiExit === 1 && $pureOkExit === 0
            && !$b21['alertExists']
            && str_contains($logPureOk, 'toparlanma bildirimi baglanti izleyicisi tarafindan gonderilir')
            && $b21['mail'] === [],
            'ami=' . var_export($pureAmiExit, true) . ' ok=' . var_export($pureOkExit, true) . ' log=' . $logPureOk . ' mail=' . json_encode($b21['mail']));

        // 9) 24 saatten uzun süren AMI/ARI bağlantı kesintisi sağlık kontrolünden hatırlatma göndermez.
        $b30 = $chainSnaps['b3'][0];
        $b31 = $chainSnaps['b3'][1];
        $firstLongExit = $b30['exit'];
        $remindExit = $b31['exit'];
        $logRemind = $b31['log'];
        $alertRemind = $b31['alert'];
        $stateAfterRemind = $b31['state'];
        $newAlert = is_array($stateAfterRemind) ? (string)($stateAfterRemind['last_alert'] ?? '') : '';
        hcc_check('24 saatten uzun süren AMI/ARI kesintisi sağlık kontrolünden hatırlatma göndermez',
            $setOldAlert && $firstLongExit === 1 && $remindExit === 1
            && !str_contains($logRemind, 'Uzun sureli hata hatirlatmasi')
            && str_contains($logRemind, 'uyari baglanti izleyicisi tarafindan gonderilir')
            && substr_count($logRemind, '[FAIL]') === 1
            && str_contains($alertRemind, 'AMI/ARI kesinti uyarisi')
            && $newAlert === $oldAlert
            && $b31['mail'] === [],
            'first=' . var_export($firstLongExit, true) . ' remind=' . var_export($remindExit, true) . ' log=' . $logRemind . ' state=' . json_encode($stateAfterRemind) . ' mail=' . json_encode($b31['mail']));

        // 10-13b) Independent health-check scenarios run together on separate temp files.
        $healthBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_health_' . $suffix;
        $healthPaths = [];
        $healthEnv = static function (string $key, array $base) use (&$healthPaths, &$parallelWatchFiles, $healthBase): array {
            $files = [
                'log' => $healthBase . '_' . $key . '.log',
                'alert' => $healthBase . '_' . $key . '.alert',
                'state' => $healthBase . '_' . $key . '.state',
                'heartbeat' => $healthBase . '_' . $key . '.heartbeat',
                'out' => $healthBase . '_' . $key . '.out',
                'mail' => $healthBase . '_' . $key . '.mail.jsonl',
            ];
            $healthPaths[$key] = $files;
            foreach ($files as $path) {
                $parallelWatchFiles[] = $path;
            }
            $env = $base;
            $env['PROARS_TELEPHONY_HEALTH_LOG'] = $files['log'];
            $env['PROARS_TELEPHONY_HEALTH_ALERT'] = $files['alert'];
            $env['PROARS_TELEPHONY_HEALTH_STATE'] = $files['state'];
            $env['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $files['heartbeat'];
            $env['PROARS_TEST_MAIL_CAPTURE'] = $files['mail'];
            return $env;
        };
        $healthLog = static function (string $key) use (&$healthPaths): string {
            $path = $healthPaths[$key]['log'] ?? '';
            return $path !== '' && is_file($path) ? (string)@file_get_contents($path) : '';
        };
        $healthAlert = static function (string $key) use (&$healthPaths): string {
            $path = $healthPaths[$key]['alert'] ?? '';
            return $path !== '' && is_file($path) ? (string)@file_get_contents($path) : '';
        };
        $healthState = static function (string $key) use (&$healthPaths): array {
            return hcc_read_state($healthPaths[$key]['state'] ?? '');
        };

        $envDesktopFail = $envBase;
        $envDesktopFail['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $envDesktopFail['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '0';
        $envDesktopFail['PROARS_TELEPHONY_HEALTH_MSG_EXE'] = $missingMsg;
        $envDesktopFail['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
        $envFailMsg = $envDesktopFail;
        $envFailMsg['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $envFailMsg['PROARS_TELEPHONY_HEALTH_MSG_EXE'] = $fakeMsg;
        $envSleep = $envBase;
        $envSleep['PROARS_TELEPHONY_WORKER'] = $fakeSleep;
        $envSleep['PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC'] = '1';
        $envSlowLoad = $envBase;
        $envSlowLoad['PROARS_TELEPHONY_WORKER'] = $fakeSlowOk;
        $envSlowLoad['PROARS_TELEPHONY_HEALTH_TIMEOUT_SEC'] = '1';
        $envTimed = $healthEnv('timed', $envBase);
        $envDesktop = $healthEnv('desktop', $envDesktopFail);
        $envFailMsg = $healthEnv('failmsg', $envFailMsg);
        $envSleepCase = $healthEnv('sleep', $envSleep);
        $envSlow = $healthEnv('slow', $envSlowLoad);
        @unlink($msgCapture);

        $healthRound1 = hcc_run_many([
            'timed_a' => ['cmd' => $psCmd, 'env' => array_merge($envTimed, ['PROARS_TELEPHONY_WORKER' => $fakeTimedA]), 'out' => $healthPaths['timed']['out']],
            'desktop' => ['cmd' => $psCmd, 'env' => $envDesktop, 'out' => $healthPaths['desktop']['out']],
            'failmsg' => ['cmd' => $psCmd, 'env' => $envFailMsg, 'out' => $healthPaths['failmsg']['out']],
            'sleep' => ['cmd' => $psCmd, 'env' => $envSleepCase, 'out' => $healthPaths['sleep']['out']],
            'slow_timeout' => ['cmd' => $psCmd, 'env' => $envSlow, 'out' => $healthPaths['slow']['out']],
        ]);
        $alertSlowTimeout = $healthAlert('slow');
        $healthRound2 = hcc_run_many([
            'timed_b' => ['cmd' => $psCmd, 'env' => array_merge($envTimed, ['PROARS_TELEPHONY_WORKER' => $fakeTimedB]), 'out' => $healthPaths['timed']['out']],
            'slow_scaled' => ['cmd' => $psCmd, 'env' => array_merge($envSlow, ['PROARS_TELEPHONY_HEALTH_LOAD_FACTOR' => '3']), 'out' => $healthPaths['slow']['out']],
        ]);

        // 10) Değişken süreler uyarı imzasını değiştirmez; aynı kesinti tekrar uyarmaz.
        [$timedExit1] = $healthRound1['timed_a'];
        [$timedExit2] = $healthRound2['timed_b'];
        $logTimed = $healthLog('timed');
        $alertTimed = $healthAlert('timed');
        $stateTimed = $healthState('timed');
        $timedSignature = (string)($stateTimed['signature'] ?? '');
        hcc_check('Değişken süreler uyarı imzasını değiştirmez ve aynı kesinti tekrar uyarmaz',
            $timedExit1 === 1 && $timedExit2 === 1
            && str_contains($alertTimed, '3099 milliseconds')
            && substr_count($logTimed, '[FAIL]') === 1
            && substr_count($logTimed, 'Ayni hata suruyor') === 1
            && substr_count($logTimed, 'Masaustu bildirimi kapali') === 1
            && $timedSignature === 'health_record_stale|telephony_unavailable'
            && !str_contains($timedSignature, '3006')
            && !str_contains($timedSignature, '3099')
            && !str_contains($timedSignature, '11 sn')
            && !str_contains($timedSignature, '12 sn')
            && !str_contains($timedSignature, '<sure>'),
            'exit1=' . var_export($timedExit1, true) . ' exit2=' . var_export($timedExit2, true)
            . ' log=' . $logTimed . ' alert=' . $alertTimed . ' signature=' . $timedSignature);

        // 11) Masaüstü uyarısı başarısız olunca e-posta yedeği çağrılır; log ve uyarı dosyası korunur.
        [$desktopFailExit, $desktopFailOut] = $healthRound1['desktop'];
        $logDesktopFail = $healthLog('desktop');
        $alertDesktopFail = $healthAlert('desktop');
        $mailFallback = hcc_last_mail($healthPaths['desktop']['mail']);
        hcc_check('Masaüstü uyarısı başarısızken e-posta yedeği çağrılır',
            $desktopFailExit === 1
            && str_contains($logDesktopFail, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && ($mailFallback['kind'] ?? '') === 'failure'
            && str_contains((string)($mailFallback['message'] ?? ''), 'AMI/ARI test uyarisi'),
            'exit=' . var_export($desktopFailExit, true) . ' log=' . $logDesktopFail
            . ' capture=' . json_encode($mailFallback, JSON_UNESCAPED_UNICODE) . ' out=' . $desktopFailOut);
        hcc_check('Eksik msg.exe uyarı loglar ve uyarı dosyasını korur',
            is_file($healthPaths['desktop']['alert'])
            && str_contains($logDesktopFail, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && str_contains($alertDesktopFail, 'AMI/ARI test uyarisi'),
            'log=' . $logDesktopFail . ' alert=' . $alertDesktopFail);

        // 12) Başarısız msg.exe: argüman tek satır olur, satır sonları komutu bozmaz.
        [$failMsgExit, $failMsgOut] = $healthRound1['failmsg'];
        $logFailMsg = $healthLog('failmsg');
        $alertFailMsg = $healthAlert('failmsg');
        $msgArgs = hcc_read_state($msgCapture);
        $msgLine = is_array($msgArgs) ? (string)($msgArgs[2] ?? '') : '';
        hcc_check('Başarısız msg.exe uyarı loglar ve uyarı dosyasını korur',
            $failMsgExit === 1
            && str_contains($logFailMsg, 'Masaustu bildirimi gonderilemedi; e-posta kuyruguna eklendi')
            && is_file($healthPaths['failmsg']['alert'])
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

        // 13) Takılan worker sağlık kontrolü zaman aşımına uğrar ve uyarı yazar.
        [$sleepExit, $sleepOut] = $healthRound1['sleep'];
        $logSleep = $healthLog('sleep');
        $alertSleep = $healthAlert('sleep');
        hcc_check('Takılan sağlık kontrolü zaman aşımına uğrar ve uyarı yazar',
            $sleepExit === 1
            && str_contains($logSleep, 'zaman asimi')
            && is_file($healthPaths['sleep']['alert'])
            && str_contains($alertSleep, 'zaman asimi'),
            'exit=' . var_export($sleepExit, true)
            . ' log=' . $logSleep . ' alert=' . $alertSleep . ' out=' . $sleepOut);

        // 13b) Yük çarpanı sağlık kontrolü zaman aşımını uzatır; yavaş ama sağlıklı kontrol başarısız sayılmaz.
        [$slowTimeoutExit] = $healthRound1['slow_timeout'];
        [$slowScaledExit] = $healthRound2['slow_scaled'];
        hcc_check('Yük çarpanı sağlık kontrolü zaman aşımını uzatır',
            $slowTimeoutExit === 1 && str_contains($alertSlowTimeout, 'zaman asimi')
            && $slowScaledExit === 0 && !is_file($healthPaths['slow']['alert']),
            'timeout_exit=' . var_export($slowTimeoutExit, true) . ' timeout_alert=' . $alertSlowTimeout
            . ' scaled_exit=' . var_export($slowScaledExit, true) . ' out=' . $healthPaths['slow']['out']);

        // 14) Görev bekçisi: eksik, durmuş/devre dışı veya sağlıksız santral görevlerinde e-posta uyarısı.
        hcc_check('Görev bekçisi betiği bulunur', is_file($watchdogScript));
        $watchEnvBase = getenv() ?: [];
        $watchEnvBase['PROARS_PHP_EXE'] = PHP_BINARY;
        $watchEnvBase['PROARS_OFFSITE_DIR'] = 'D:\backup';
        $watchEnvBase['PROARS_TELEPHONY_ALERT_MAILER'] = $fakeMailer;
        $watchEnvBase['PROARS_WATCHDOG_LOG'] = $watchLog;
        $watchEnvBase['PROARS_WATCHDOG_ALERT'] = $watchAlert;
        $watchEnvBase['PROARS_WATCHDOG_TASKS_FILE'] = $watchTasksFile;
        $watchEnvBase['PROARS_WATCHDOG_NO_MSG'] = '1';
        $watchEnvBase['PROARS_JOB_HEALTH_SCRIPT'] = $fakeJobHealth;
        $watchEnvBase['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $heartbeatFile;
        $writeHeartbeat = static function (int $ts = 0) use ($heartbeatFile): void {
            $at = $ts > 0 ? $ts : time();
            file_put_contents($heartbeatFile, json_encode([
                'last_run' => date('c', $at),
                'last_run_ts' => $at,
                'status' => 'healthy',
                'exit_code' => 0,
            ]));
        };
        $writeHeartbeat();
        $watchCmd = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $watchdogScript];
        $makeTasks = static function (array $overrides) use ($expectedHealthScript, $expectedConnectionWatchScript, $expectedWorkerScript) {
            $now = date('c');
            $base = [
                'Proars CRM Gunluk Yedek' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Live Scheduler' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Live Mail Archive' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Live Reminders' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Saglik Kontrolu' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Haftalik Geri Yukleme Testi' => ['State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0],
                'Proars CRM Santral Saglik Kontrolu' => [
                    'State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0,
                    'Actions' => [['Execute' => 'powershell.exe', 'Arguments' => '-NoProfile -ExecutionPolicy Bypass -File "' . $expectedHealthScript . '"']],
                ],
                'Proars CRM Santral Baglanti Izleme' => [
                    'State' => 'Ready', 'LastRunTime' => $now, 'LastTaskResult' => 0,
                    'Actions' => [['Execute' => 'powershell.exe', 'Arguments' => '-NoProfile -ExecutionPolicy Bypass -File "' . $expectedConnectionWatchScript . '"']],
                ],
                'Proars CRM Telephony Worker' => [
                    'State' => 'Running', 'LastRunTime' => $now, 'LastTaskResult' => 267009,
                    'Actions' => [['Execute' => 'C:\\Windows\\System32\\cmd.exe', 'Arguments' => '/c ""C:\\xampp\\php\\php.exe" "' . $expectedWorkerScript . '" --interval=3"', 'WorkingDirectory' => 'C:\\xampp\\htdocs\\crm']],
                ],
            ];
            $rows = [];
            foreach ($base as $name => $row) {
                if (array_key_exists($name, $overrides) && $overrides[$name] === null) { continue; }
                $row = array_merge($row, $overrides[$name] ?? []);
                $rows[] = ['name' => $name] + $row;
            }
            return json_encode($rows);
        };

        $watchCaseBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_case_' . $suffix;
        $watchJobs = [];
        $watchPaths = [];
        $addWatchJob = static function (string $key, string $tasksJson, int $heartbeatAge = 0) use (&$watchJobs, &$watchPaths, &$parallelWatchFiles, $watchCaseBase, $watchCmd, $watchEnvBase): void {
            $files = [
                'log' => $watchCaseBase . '_' . $key . '.log',
                'alert' => $watchCaseBase . '_' . $key . '.alert',
                'out' => $watchCaseBase . '_' . $key . '.out',
                'tasks' => $watchCaseBase . '_' . $key . '.json',
                'mail' => $watchCaseBase . '_' . $key . '.mail.jsonl',
                'heartbeat' => $watchCaseBase . '_' . $key . '.heartbeat.json',
            ];
            foreach ($files as $path) {
                $parallelWatchFiles[] = $path;
            }
            file_put_contents($files['tasks'], $tasksJson);
            $at = $heartbeatAge > 0 ? time() - $heartbeatAge : time();
            file_put_contents($files['heartbeat'], json_encode([
                'last_run' => date('c', $at),
                'last_run_ts' => $at,
                'status' => 'healthy',
                'exit_code' => 0,
            ]));
            $env = $watchEnvBase;
            $env['PROARS_WATCHDOG_LOG'] = $files['log'];
            $env['PROARS_WATCHDOG_ALERT'] = $files['alert'];
            $env['PROARS_WATCHDOG_TASKS_FILE'] = $files['tasks'];
            $env['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $files['heartbeat'];
            $env['PROARS_TEST_MAIL_CAPTURE'] = $files['mail'];
            $watchJobs[$key] = ['cmd' => $watchCmd, 'env' => $env, 'out' => $files['out']];
            $watchPaths[$key] = $files;
        };

        $wrongHealthAction = [['Execute' => 'powershell.exe', 'Arguments' => '-File "C:\\old\\telephony_health_check.ps1"']];
        $wrongWorkerAction = [['Execute' => 'C:\\Windows\\System32\\cmd.exe', 'Arguments' => '/c ""C:\\xampp\\php\\php.exe" "C:\\old\\telephony_worker.php" --interval=3"']];
        $addWatchJob('missing', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => null,
            'Proars CRM Santral Baglanti Izleme' => null,
            'Proars CRM Telephony Worker' => null,
        ]));
        $addWatchJob('stopped', $makeTasks([
            'Proars CRM Telephony Worker' => ['State' => 'Ready'],
        ]));
        $addWatchJob('disabled', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['State' => 'Disabled'],
        ]));
        $addWatchJob('unhealthy', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['LastTaskResult' => 1],
        ]));
        $addWatchJob('wrong_health', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['Actions' => $wrongHealthAction],
        ]));
        $addWatchJob('stale', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['LastRunTime' => date('c', time() - 7200)],
        ]));
        $addWatchJob('missed', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['NextRunTime' => date('c', time() - 3600)],
        ]));
        $addWatchJob('heartbeat', $makeTasks([]), 7200);
        $addWatchJob('stopped_health', $makeTasks([
            'Proars CRM Santral Saglik Kontrolu' => ['State' => 'Unknown'],
        ]));
        $addWatchJob('stopped_connection', $makeTasks([
            'Proars CRM Santral Baglanti Izleme' => ['State' => 'Unknown'],
        ]));
        $addWatchJob('connection_alert', $makeTasks([
            'Proars CRM Santral Baglanti Izleme' => ['LastTaskResult' => 1],
        ]));
        $addWatchJob('wrong_worker', $makeTasks([
            'Proars CRM Telephony Worker' => ['Actions' => $wrongWorkerAction],
        ]));
        $addWatchJob('ok', $makeTasks([]));
        $addWatchJob('live_fail', $makeTasks([
            'Proars CRM Live Mail Archive' => ['LastTaskResult' => 1],
        ]));

        $watchResults = hcc_run_many($watchJobs);
        $watchLogOf = static function (string $key) use ($watchPaths): string {
            $path = $watchPaths[$key]['log'] ?? '';
            return $path !== '' && is_file($path) ? (string)@file_get_contents($path) : '';
        };

        [$watchMissingExit] = $watchResults['missing'];
        $watchLogMissing = $watchLogOf('missing');
        $watchMailMissing = hcc_last_mail($watchPaths['missing']['mail']);
        hcc_check('Görev bekçisi eksik santral görevlerini e-posta ile bildirir',
            $watchMissingExit === 1
            && str_contains($watchLogMissing, 'gorev yok: Proars CRM Santral Saglik Kontrolu')
            && str_contains($watchLogMissing, 'gorev yok: Proars CRM Santral Baglanti Izleme')
            && str_contains($watchLogMissing, 'gorev yok: Proars CRM Telephony Worker')
            && ($watchMailMissing['kind'] ?? '') === 'failure'
            && str_contains((string)($watchMailMissing['message'] ?? ''), 'Proars CRM Telephony Worker'),
            'exit=' . var_export($watchMissingExit, true) . ' log=' . $watchLogMissing . ' mail=' . json_encode($watchMailMissing));

        [$watchStoppedExit] = $watchResults['stopped'];
        $watchLogStopped = $watchLogOf('stopped');
        hcc_check('Görev bekçisi durmuş santral işçisi görevini bildirir',
            $watchStoppedExit === 1
            && str_contains($watchLogStopped, 'Proars CRM Telephony Worker: calismiyor'),
            'exit=' . var_export($watchStoppedExit, true) . ' log=' . $watchLogStopped);

        [$watchDisabledExit] = $watchResults['disabled'];
        $watchLogDisabled = $watchLogOf('disabled');
        hcc_check('Görev bekçisi devre dışı santral sağlık görevini bildirir',
            $watchDisabledExit === 1
            && str_contains($watchLogDisabled, 'Proars CRM Santral Saglik Kontrolu: gorev devre disi'),
            'exit=' . var_export($watchDisabledExit, true) . ' log=' . $watchLogDisabled);

        [$watchUnhealthyExit] = $watchResults['unhealthy'];
        $watchLogUnhealthy = $watchLogOf('unhealthy');
        hcc_check('Görev bekçisi sağlıksız santral sağlık görevini bildirir',
            $watchUnhealthyExit === 1
            && str_contains($watchLogUnhealthy, 'Proars CRM Santral Saglik Kontrolu: sonuc 1'),
            'exit=' . var_export($watchUnhealthyExit, true) . ' log=' . $watchLogUnhealthy);

        [$watchWrongHealthExit] = $watchResults['wrong_health'];
        $watchLogWrongHealth = $watchLogOf('wrong_health');
        hcc_check('Görev bekçisi sağlık görevinin yanlış betiğini bildirir',
            $watchWrongHealthExit === 1
            && str_contains($watchLogWrongHealth, 'Proars CRM Santral Saglik Kontrolu: beklenen betik degil')
            && str_contains($watchLogWrongHealth, 'tools\\health\\telephony_health_check.ps1'),
            'exit=' . var_export($watchWrongHealthExit, true) . ' log=' . $watchLogWrongHealth);

        [$watchStaleExit] = $watchResults['stale'];
        $watchLogStale = $watchLogOf('stale');
        hcc_check('Görev bekçisi kaçırılmış santral sağlık kontrolünü bildirir',
            $watchStaleExit === 1
            && str_contains($watchLogStale, 'Proars CRM Santral Saglik Kontrolu: son calisma')
            && str_contains($watchLogStale, 'dk once (sinir 45 dk)'),
            'exit=' . var_export($watchStaleExit, true) . ' log=' . $watchLogStale);

        [$watchMissedExit] = $watchResults['missed'];
        $watchLogMissed = $watchLogOf('missed');
        hcc_check('Görev bekçisi zamanı geçen sağlık çalışmasını kaçırılmış sayar',
            $watchMissedExit === 1
            && str_contains($watchLogMissed, 'Proars CRM Santral Saglik Kontrolu: zamanlanmis calisma kacirildi'),
            'exit=' . var_export($watchMissedExit, true) . ' log=' . $watchLogMissed);

        [$watchHeartbeatExit] = $watchResults['heartbeat'];
        $watchLogHeartbeat = $watchLogOf('heartbeat');
        hcc_check('Görev bekçisi eski sağlık kalp atışını bildirir',
            $watchHeartbeatExit === 1
            && str_contains($watchLogHeartbeat, 'Proars CRM Santral Saglik Kontrolu: saglik kalp atisi gecikmis'),
            'exit=' . var_export($watchHeartbeatExit, true) . ' log=' . $watchLogHeartbeat);

        [$watchStoppedHealthExit] = $watchResults['stopped_health'];
        $watchLogStoppedHealth = $watchLogOf('stopped_health');
        hcc_check('Görev bekçisi durmuş santral sağlık görevini bildirir',
            $watchStoppedHealthExit === 1
            && str_contains($watchLogStoppedHealth, 'Proars CRM Santral Saglik Kontrolu: gorev durdu'),
            'exit=' . var_export($watchStoppedHealthExit, true) . ' log=' . $watchLogStoppedHealth);

        [$watchStoppedConnectionExit] = $watchResults['stopped_connection'];
        $watchLogStoppedConnection = $watchLogOf('stopped_connection');
        hcc_check('Görev bekçisi durmuş bağlantı izleme görevini bildirir',
            $watchStoppedConnectionExit === 1
            && str_contains($watchLogStoppedConnection, 'Proars CRM Santral Baglanti Izleme: gorev durdu'),
            'exit=' . var_export($watchStoppedConnectionExit, true) . ' log=' . $watchLogStoppedConnection);

        [$watchConnectionAlertExit] = $watchResults['connection_alert'];
        $watchLogConnectionAlert = $watchLogOf('connection_alert');
        hcc_check('Görev bekçisi bağlantı izleme görevinin aktif uyarı sonucunu tekrar bildirmez',
            $watchConnectionAlertExit === 0
            && str_contains($watchLogConnectionAlert, '[OK]')
            && !str_contains($watchLogConnectionAlert, '[FAIL]')
            && !str_contains($watchLogConnectionAlert, 'sonuc 1'),
            'exit=' . var_export($watchConnectionAlertExit, true) . ' log=' . $watchLogConnectionAlert);

        [$watchWrongWorkerExit] = $watchResults['wrong_worker'];
        $watchLogWrongWorker = $watchLogOf('wrong_worker');
        hcc_check('Görev bekçisi santral işçisi görevinin yanlış betiğini bildirir',
            $watchWrongWorkerExit === 1
            && str_contains($watchLogWrongWorker, 'Proars CRM Telephony Worker: beklenen betik degil')
            && str_contains($watchLogWrongWorker, 'crm\\bin\\telephony_worker.php'),
            'exit=' . var_export($watchWrongWorkerExit, true) . ' log=' . $watchLogWrongWorker);

        [$watchOkExit] = $watchResults['ok'];
        $watchLogOk = $watchLogOf('ok');
        hcc_check('Görev bekçisi sağlıklı görevlerde temiz çıkar',
            $watchOkExit === 0
            && str_contains($watchLogOk, '[OK]')
            && !str_contains($watchLogOk, 'offsite gorevi'),
            'exit=' . var_export($watchOkExit, true) . ' log=' . $watchLogOk);

        [$watchLiveFailExit] = $watchResults['live_fail'];
        $watchLogLiveFail = $watchLogOf('live_fail');
        hcc_check('Görev bekçisi başarısız canlı arşiv görevini bildirir',
            $watchLiveFailExit === 1
            && str_contains($watchLogLiveFail, 'Proars CRM Live Mail Archive: sonuc 1'),
            'exit=' . var_export($watchLiveFailExit, true) . ' log=' . $watchLogLiveFail);

        // 15) Kuyruk başarısız olunca proje SMTP ayarlarıyla doğrudan yedek e-posta gönderilir.
        $smtpSettingsBefore = [];
        $smtpSettingKeys = ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption', 'mail_from_email', 'mail_from_name', 'mail_admin_email'];
        foreach ($smtpSettingKeys as $key) {
            $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            $smtpSettingsBefore[$key] = $val === false ? null : (string)$val;
        }
        $upsertSetting = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'mail') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $smtpPort = random_int(20000, 45000);
        $smtpAdmin = 'watchdog-alert-' . $suffix . '@example.test';
        $smtpBody = <<<'PHP'
<?php
[$script, $port, $capture] = $argv;
$server = @stream_socket_server('tcp://127.0.0.1:' . (int)$port, $errno, $errstr);
if (!$server) { fwrite(STDERR, $errstr . "\n"); exit(1); }
echo "READY\n"; flush();
$deadline = microtime(true) + 20;
while (microtime(true) < $deadline) {
    $conn = @stream_socket_accept($server, 1);
    if (!$conn) { continue; }
    stream_set_timeout($conn, 5);
    fwrite($conn, "220 fake-smtp ready\r\n");
    $inData = false; $body = '';
    while (($line = fgets($conn, 8192)) !== false) {
        if ($inData) {
            if (rtrim($line, "\r\n") === '.') {
                $inData = false;
                file_put_contents($capture, $body . "\n", FILE_APPEND | LOCK_EX);
                fwrite($conn, "250 OK\r\n");
            } else { $body .= $line; }
            continue;
        }
        $cmd = strtoupper(trim($line));
        if (str_starts_with($cmd, 'EHLO') || str_starts_with($cmd, 'HELO')) { fwrite($conn, "250-fake-smtp\r\n250 OK\r\n"); }
        elseif (str_starts_with($cmd, 'MAIL FROM')) { fwrite($conn, "250 OK\r\n"); }
        elseif (str_starts_with($cmd, 'RCPT TO')) { fwrite($conn, "250 OK\r\n"); }
        elseif (str_starts_with($cmd, 'DATA')) { $inData = true; $body = ''; fwrite($conn, "354 End data\r\n"); }
        elseif (str_starts_with($cmd, 'QUIT')) { fwrite($conn, "221 Bye\r\n"); break; }
        else { fwrite($conn, "250 OK\r\n"); }
    }
    fclose($conn);
}
PHP;
        file_put_contents($fakeSmtp, $smtpBody);
        $smtpProc = null;
        $smtpPipes = [];
        try {
            hcc_remove_files([$smtpCapture, $watchLog, $watchAlert, $watchOut]);
            $upsertSetting->execute(['smtp_host', '127.0.0.1']);
            $upsertSetting->execute(['smtp_port', (string)$smtpPort]);
            $upsertSetting->execute(['smtp_username', '']);
            $upsertSetting->execute(['smtp_password', '']);
            $upsertSetting->execute(['smtp_encryption', 'none']);
            $upsertSetting->execute(['mail_from_email', 'watchdog@example.test']);
            $upsertSetting->execute(['mail_from_name', 'Proars Test']);
            $upsertSetting->execute(['mail_admin_email', $smtpAdmin]);
            $smtpProc = proc_open([PHP_BINARY, $fakeSmtp, (string)$smtpPort, $smtpCapture],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $smtpPipes, dirname(__DIR__, 2));
            $smtpReady = is_resource($smtpProc) ? trim((string)@fgets($smtpPipes[1])) : '';
            $watchEnvFallback = $watchEnvBase;
            $watchEnvFallback['PROARS_TELEPHONY_ALERT_MAILER'] = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_missing_mailer_' . $suffix . '.php';
            $watchEnvFallback['SMTP_PASSWORD'] = 'unused-test-password';
            foreach (['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption', 'mail_from_email', 'mail_from_name', 'mail_admin_email'] as $envKey) {
                $watchEnvFallback[$envKey] = '';
            }
            $writeHeartbeat();
            file_put_contents($watchTasksFile, $makeTasks([
                'Proars CRM Santral Saglik Kontrolu' => null,
                'Proars CRM Telephony Worker' => null,
            ]));
            [$watchFallbackExit, $watchFallbackOut] = hcc_run($watchCmd, $watchEnvFallback, $watchOut, 40.0);
            $watchLogFallback = is_file($watchLog) ? (string)@file_get_contents($watchLog) : '';
            $smtpCaptured = is_file($smtpCapture) ? (string)@file_get_contents($smtpCapture) : '';
            hcc_check('Görev bekçisi kuyruk hatasında SMTP yedeğiyle uyarı gönderir',
                $smtpReady === 'READY'
                && $watchFallbackExit === 1
                && str_contains($watchLogFallback, 'e-posta SMTP yedegi ile gonderildi')
                && !str_contains($watchLogFallback, 'e-posta uyarisi gonderilemedi')
                && str_contains($smtpCaptured, 'Subject: Proars CRM gorev uyarisi')
                && str_contains($smtpCaptured, $smtpAdmin)
                && str_contains($smtpCaptured, 'Proars CRM Telephony Worker'),
                'ready=' . $smtpReady . ' exit=' . var_export($watchFallbackExit, true)
                . ' log=' . $watchLogFallback . ' smtp=' . $smtpCaptured . ' out=' . $watchFallbackOut);

            // 16) Eski ortam değişkeni yedeği proje ayar adlarıyla, DB ayarlarına ihtiyaç duymadan çalışır.
            hcc_remove_files([$smtpCapture, $watchLog, $watchAlert, $watchOut]);
            $upsertSetting->execute(['smtp_host', '127.0.0.1']);
            $upsertSetting->execute(['smtp_port', '1']);
            $watchEnvLegacy = $watchEnvBase;
            $watchEnvLegacy['PROARS_TELEPHONY_ALERT_MAILER'] = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_missing_mailer_' . $suffix . '.php';
            $watchEnvLegacy['smtp_host'] = '127.0.0.1';
            $watchEnvLegacy['smtp_port'] = (string)$smtpPort;
            $watchEnvLegacy['smtp_username'] = '';
            $watchEnvLegacy['smtp_password'] = 'legacy-test-password';
            $watchEnvLegacy['smtp_encryption'] = 'none';
            $watchEnvLegacy['mail_from_email'] = 'watchdog@example.test';
            $watchEnvLegacy['mail_from_name'] = 'Proars Test';
            $watchEnvLegacy['mail_admin_email'] = $smtpAdmin;
            [$watchLegacyExit, $watchLegacyOut] = hcc_run($watchCmd, $watchEnvLegacy, $watchOut, 40.0);
            $watchLogLegacy = is_file($watchLog) ? (string)@file_get_contents($watchLog) : '';
            $smtpCapturedLegacy = is_file($smtpCapture) ? (string)@file_get_contents($smtpCapture) : '';
            hcc_check('Görev bekçisi eski SMTP yedeğini proje ayar adlarıyla gönderir',
                $watchLegacyExit === 1
                && str_contains($watchLogLegacy, 'e-posta SMTP yedegi ile gonderildi')
                && str_contains($smtpCapturedLegacy, 'Subject: Proars CRM gorev uyarisi')
                && str_contains($smtpCapturedLegacy, $smtpAdmin)
                && str_contains($smtpCapturedLegacy, 'Proars CRM Telephony Worker'),
                'exit=' . var_export($watchLegacyExit, true) . ' log=' . $watchLogLegacy
                . ' smtp=' . $smtpCapturedLegacy . ' out=' . $watchLegacyOut);
        } finally {
            foreach ($smtpSettingsBefore as $key => $val) {
                if ($val === null) {
                    $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
                } else {
                    $upsertSetting->execute([$key, $val]);
                }
            }
            if (is_resource($smtpProc)) {
                foreach ($smtpPipes as $pipe) { if (is_resource($pipe)) { @fclose($pipe); } }
                proc_terminate($smtpProc);
                proc_close($smtpProc);
            }
        }
        // 17) Posta gonderilemediginde hata uyarisi gonderilmemis sayilir ve sonraki calismada yeniden denenir.
        $failOnceMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fail_once_mailer_' . $suffix . '.php';
        $failMarker = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_fail_once_marker_' . $suffix;
        $retryMailCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_retry_mail_' . $suffix . '.jsonl';
        @unlink($failMarker);
        @unlink($retryMailCapture);
        file_put_contents($failOnceMailer, "<?php\n"
            . "\$m = " . var_export($failMarker, true) . ";\n"
            . "if (!is_file(\$m)) { file_put_contents(\$m, '1'); exit(1); }\n"
            . "file_put_contents(" . var_export($retryMailCapture, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND);\n"
            . "exit(0);\n");
        $retryBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_retry_' . $suffix;
        $retryLog = $retryBase . '.log';
        $retryAlert = $retryBase . '.alert';
        $retryState = $retryBase . '.state';
        $retryHeartbeat = $retryBase . '.heartbeat';
        $retryOut = $retryBase . '.out';
        $parallelWatchFiles = array_merge($parallelWatchFiles, [$failOnceMailer, $failMarker, $retryMailCapture, $retryLog, $retryAlert, $retryState, $retryHeartbeat, $retryOut]);
        $retryEnv = $envBase;
        $retryEnv['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $retryEnv['PROARS_TELEPHONY_HEALTH_LOG'] = $retryLog;
        $retryEnv['PROARS_TELEPHONY_HEALTH_ALERT'] = $retryAlert;
        $retryEnv['PROARS_TELEPHONY_HEALTH_STATE'] = $retryState;
        $retryEnv['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $retryHeartbeat;
        $retryEnv['PROARS_TELEPHONY_ALERT_MAILER'] = $failOnceMailer;
        [$r1Exit, $r1Out] = hcc_run($psCmd, $retryEnv, $retryOut, 40.0);
        $state1 = hcc_read_state($retryState);
        $r1Log = is_file($retryLog) ? (string)@file_get_contents($retryLog) : '';
        $r1Mails = is_file($retryMailCapture) ? trim((string)@file_get_contents($retryMailCapture)) : '';
        hcc_check('Posta gonderilemediginde hata uyarisi gonderilmemis sayilir',
            $r1Exit === 1
            && !empty($state1['failing'])
            && ($state1['signature'] ?? '') !== ''
            && ($state1['last_alert'] ?? '') === ''
            && $r1Mails === '',
            'exit=' . var_export($r1Exit, true) . ' state=' . json_encode($state1) . ' log=' . $r1Log);

        [$r2Exit, $r2Out] = hcc_run($psCmd, $retryEnv, $retryOut, 40.0);
        $state2 = hcc_read_state($retryState);
        $r2Mails = is_file($retryMailCapture) ? trim((string)@file_get_contents($retryMailCapture)) : '';
        $r2First = $r2Mails !== '' ? json_decode((string)strtok($r2Mails, "\n"), true) : null;
        hcc_check('Posta duzelince ayni hata icin uyari yeniden gonderilir',
            $r2Exit === 1
            && is_array($r2First)
            && ($r2First['kind'] ?? '') === 'failure'
            && str_contains((string)($r2First['message'] ?? ''), 'Kilit test uyarisi')
            && ($state2['last_alert'] ?? '') !== '',
            'exit=' . var_export($r2Exit, true) . ' state=' . json_encode($state2) . ' mails=' . $r2Mails);

        // 18) Uctan uca: saglik hatasi -> mail_outbox (queued) -> SLA cron -> mailer.
        $e2eMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_e2e_mailer_' . $suffix . '.php';
        file_put_contents($e2eMailer, "<?php\n"
            . "\$pdo = new PDO('mysql:host=' . (getenv('CRM_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('CRM_DB_PORT') ?: '3307') . ';dbname=' . (getenv('CRM_DB_NAME') ?: 'proars_crm_qa'), getenv('CRM_DB_USER') ?: 'proars_app', getenv('CRM_DB_PASS') ?: 'proars_app');\n"
            . "\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n"
            . "\$to = " . var_export($alertUserEmail, true) . ";\n"
            . "\$pdo->prepare(\"INSERT INTO mail_outbox (to_emails, subject, body, status, context, created_at) VALUES (?, ?, ?, 'queued', 'telephony_health', NOW())\")\n"
            . "    ->execute([\$to, 'Telefon sistemi saglik kontrolu basarisiz', '<p>Telefon sistemi saglik kontrolu basarisiz oldu.</p>']);\n"
            . "exit(0);\n");
        $e2eBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_e2e_' . $suffix;
        $e2eLog = $e2eBase . '.log';
        $e2eAlert = $e2eBase . '.alert';
        $e2eState = $e2eBase . '.state';
        $e2eHeartbeat = $e2eBase . '.heartbeat';
        $e2eOut = $e2eBase . '.out';
        $e2eCapture = $e2eBase . '.mail.jsonl';
        $parallelWatchFiles = array_merge($parallelWatchFiles, [$e2eMailer, $e2eLog, $e2eAlert, $e2eState, $e2eHeartbeat, $e2eOut, $e2eCapture]);
        @unlink($e2eCapture);
        $e2eEnv = $envBase;
        $e2eEnv['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $e2eEnv['PROARS_TELEPHONY_HEALTH_LOG'] = $e2eLog;
        $e2eEnv['PROARS_TELEPHONY_HEALTH_ALERT'] = $e2eAlert;
        $e2eEnv['PROARS_TELEPHONY_HEALTH_STATE'] = $e2eState;
        $e2eEnv['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $e2eHeartbeat;
        $e2eEnv['PROARS_TELEPHONY_HEALTH_NO_MSG'] = '1';
        $e2eEnv['PROARS_TELEPHONY_ALERT_MAILER'] = $e2eMailer;
        [$e2eExit, $e2eOutText] = hcc_run($psCmd, $e2eEnv, $e2eOut, 40.0);
        $e2eStateData = hcc_read_state($e2eState);
        $stmt = $pdo->prepare("SELECT id, to_emails, subject, body, status, context FROM mail_outbox WHERE context = 'telephony_health' AND LOCATE(?, to_emails) > 0 ORDER BY id DESC LIMIT 1");
        $stmt->execute([$alertUserEmail]);
        $e2eOutboxRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $e2eOutboxId = is_array($e2eOutboxRow) ? (int)$e2eOutboxRow['id'] : 0;
        hcc_check('Uctan uca: saglik hatasi mail_outbox kuyruguna duser',
            $e2eExit === 1
            && !empty($e2eStateData['failing'])
            && is_array($e2eOutboxRow)
            && ($e2eOutboxRow['status'] ?? '') === 'queued'
            && str_contains((string)($e2eOutboxRow['to_emails'] ?? ''), $alertUserEmail),
            'exit=' . var_export($e2eExit, true) . ' state=' . json_encode($e2eStateData)
            . ' row=' . json_encode($e2eOutboxRow) . ' out=' . $e2eOutText);

        $e2eCronEnv = getenv() ?: [];
        $e2eCronEnv['PROARS_TEST_MAIL_CAPTURE'] = $e2eCapture;
        $slaQueueCron = $repoRootForTest . '/crm/cron/email_sla_queue.php';
        [$e2eCronExit, $e2eCronOut] = hcc_run([PHP_BINARY, '-d', 'auto_prepend_file=' . $queueStub, $slaQueueCron], $e2eCronEnv, $e2eOut, 40.0);
        $e2eCaptured = null;
        if (is_file($e2eCapture)) {
            foreach (file($e2eCapture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $opts = json_decode($line, true);
                if (is_array($opts) && (int)($opts['resend_outbox_id'] ?? 0) === $e2eOutboxId && $e2eOutboxId > 0) {
                    $e2eCaptured = $opts;
                    break;
                }
            }
        }
        hcc_check('Uctan uca: SLA cron kuyruktaki saglik e-postasini mailer\'a iletir',
            $e2eCronExit === 0
            && is_array($e2eCaptured)
            && ($e2eCaptured['context'] ?? '') === 'telephony_health'
            && ($e2eCaptured['to'] ?? '') === $alertUserEmail
            && str_contains((string)($e2eCaptured['subject'] ?? ''), 'saglik')
            && ($e2eCaptured['body'] ?? '') === (string)($e2eOutboxRow['body'] ?? ''),
            'cron_exit=' . var_export($e2eCronExit, true)
            . ' captured=' . json_encode($e2eCaptured, JSON_UNESCAPED_UNICODE)
            . ' out=' . $e2eCronOut);

        // 19) Hatirlatma yolunda posta gonderilemezse 24 saatlik baskilama uygulanmaz; sonraki kontrolde yeniden denenir.
        $remindMailer = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_remind_fail_mailer_' . $suffix . '.php';
        $remindMarker = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_remind_fail_marker_' . $suffix;
        $remindMailCapture = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_remind_fail_mail_' . $suffix . '.jsonl';
        @unlink($remindMarker);
        @unlink($remindMailCapture);
        file_put_contents($remindMailer, "<?php\n"
            . "\$m = " . var_export($remindMarker, true) . ";\n"
            . "if (!is_file(\$m)) { file_put_contents(\$m, '1'); exit(1); }\n"
            . "file_put_contents(" . var_export($remindMailCapture, true) . ", json_encode(['kind' => \$argv[1] ?? '', 'message' => base64_decode((string)(\$argv[2] ?? ''), true) ?: ''], JSON_UNESCAPED_UNICODE) . \"\\n\", FILE_APPEND);\n"
            . "exit(0);\n");
        $remindBase = $tmpDir . DIRECTORY_SEPARATOR . 'proars_hcc_remind_fail_' . $suffix;
        $remindLog = $remindBase . '.log';
        $remindAlert = $remindBase . '.alert';
        $remindState = $remindBase . '.state';
        $remindHeartbeat = $remindBase . '.heartbeat';
        $remindOut = $remindBase . '.out';
        $parallelWatchFiles = array_merge($parallelWatchFiles, [$remindMailer, $remindMarker, $remindMailCapture, $remindLog, $remindAlert, $remindState, $remindHeartbeat, $remindOut]);
        $remindEnv = $envBase;
        $remindEnv['PROARS_TELEPHONY_WORKER'] = $fakeMulti;
        $remindEnv['PROARS_TELEPHONY_HEALTH_LOG'] = $remindLog;
        $remindEnv['PROARS_TELEPHONY_HEALTH_ALERT'] = $remindAlert;
        $remindEnv['PROARS_TELEPHONY_HEALTH_STATE'] = $remindState;
        $remindEnv['PROARS_TELEPHONY_HEALTH_HEARTBEAT'] = $remindHeartbeat;
        $remindEnv['PROARS_TELEPHONY_ALERT_MAILER'] = $remindMailer;
        // Seed state with an old last_alert (25h ago) so the reminder path is taken.
        $oldTs = date('c', time() - 25 * 3600);
        file_put_contents($remindState, json_encode([
            'failing' => true,
            'signature' => 'db_unavailable|lock_empty|telephony_unavailable',
            'last_alert' => $oldTs,
        ]));
        [$rm1Exit, $rm1Out] = hcc_run($psCmd, $remindEnv, $remindOut, 40.0);
        $rm1State = hcc_read_state($remindState);
        $rm1Mails = is_file($remindMailCapture) ? trim((string)@file_get_contents($remindMailCapture)) : '';
        hcc_check('Hatirlatmada posta gonderilemezse 24 saatlik baskilama uygulanmaz',
            $rm1Exit === 1
            && !empty($rm1State['failing'])
            && ($rm1State['last_alert'] ?? '') === '',
            'exit=' . var_export($rm1Exit, true) . ' state=' . json_encode($rm1State) . ' mails=' . $rm1Mails);

        // Second run: mailer succeeds, alert retried.
        [$rm2Exit, $rm2Out] = hcc_run($psCmd, $remindEnv, $remindOut, 40.0);
        $rm2State = hcc_read_state($remindState);
        $rm2Mails = is_file($remindMailCapture) ? trim((string)@file_get_contents($remindMailCapture)) : '';
        $rm2First = $rm2Mails !== '' ? json_decode((string)strtok($rm2Mails, "\n"), true) : null;
        hcc_check('Hatirlatmada posta duzelince uyari yeniden gonderilir',
            $rm2Exit === 1
            && !empty($rm2State['failing'])
            && ($rm2State['last_alert'] ?? '') !== ''
            && is_array($rm2First)
            && ($rm2First['kind'] ?? '') === 'reminder',
            'exit=' . var_export($rm2Exit, true) . ' state=' . json_encode($rm2State) . ' mails=' . $rm2Mails);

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
            $pdo->prepare("DELETE FROM mail_outbox WHERE context = 'telephony_health'")->execute();
            $pdo->prepare("DELETE FROM notification_queue WHERE event LIKE 'telephony.health%'")->execute();
            $pdo->prepare("DELETE FROM notifications WHERE event LIKE 'telephony.health%'")->execute();
            $pdo->prepare('DELETE FROM audit_log WHERE user_id = ? OR (table_name = ? AND record_id = ?)')->execute([$createdAlertUserId, 'users', $createdAlertUserId]);
            $pdo->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$alertUserUsername]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$createdAlertUserId]);
        } catch (Throwable $ignored) {
        }
    }
    if ($cronStatusBefore !== null) {
        file_put_contents($cronStatusFile, $cronStatusBefore);
    } elseif (is_file($cronStatusFile)) {
        @unlink($cronStatusFile);
    }
    hcc_remove_files(array_merge([$lockFile, $healthFile, $outFile, $psLog, $psAlert, $psState, $heartbeatFile, $psOut, $watchLog, $watchAlert, $watchTasksFile, $watchOut, $fakeMulti, $fakePlain, $fakeOk, $fakeAmi, $fakeLockDb, $fakeTimedA, $fakeTimedB, $fakeSleep, $fakeSlowOk, $fakeMailer, $mailCapture, $fakeSmtp, $smtpCapture, $fakeMsg, $msgCapture, $fakeJobHealth, $queueStub, $queueCapture], $parallelWatchFiles));
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
if ($fail > 0) {
    echo 'Başarısız: ' . implode(', ', $failures) . "\n";
    exit(1);
}
exit(0);


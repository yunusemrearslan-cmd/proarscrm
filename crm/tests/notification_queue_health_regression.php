<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));

// Seed a manager with email so cron can find admins in stuck case
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute(["qa_qh_{$suffix}", "qa_qh_{$suffix}@example.invalid", "QaQh{$suffix}", "QA QH {$suffix}"]);
$managerId = (int)$pdo->lastInsertId();

$cronPath = __DIR__ . '/../cron/notification_queue_health.php';

// Clean any leftover stuck rows from prior runs for a deterministic baseline.
try { $pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')"); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_queue_health'"); } catch (Throwable $e) {}

// Fake SMTP server will bind port 0 and report the chosen port via ready file.
$smtpReadyFile = sys_get_temp_dir() . '/qa_qh_smtp_' . $suffix . '.ready';
@unlink($smtpReadyFile);

// Save and set SMTP settings to point at the fake server.
$savedSettings = [];
foreach (['smtp_host', 'smtp_port', 'smtp_encryption', 'mail_from_email'] as $k) {
    $v = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = " . $pdo->quote($k) . " LIMIT 1")->fetchColumn();
    $savedSettings[$k] = $v === false ? null : (string)$v;
}
$upsert = $pdo->prepare("INSERT INTO settings (setting_key, setting_value, setting_group) VALUES (?, ?, 'mail') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$upsert->execute(['smtp_host', '127.0.0.1']);
$upsert->execute(['smtp_encryption', '']);
$upsert->execute(['mail_from_email', 'qa@example.test']);

$smtpProc = null;
$smtpPipes = [];
try {
    // ---- Scenario A: Stuck queue ----
    $pdo->prepare("INSERT INTO notification_queue (event, related_id, status, created_at) VALUES ('test.event', 9999, 'queued', DATE_SUB(NOW(), INTERVAL 30 MINUTE))")->execute();
    for ($i = 0; $i <= 105; $i++) {
        try {
            $pdo->prepare("INSERT INTO notification_queue (event, related_id, status, created_at) VALUES ('test.event.$i', $i, 'queued', NOW())")->execute();
        } catch (Throwable $e) {
            // ignore individual failures
        }
    }
    $pdo->prepare("INSERT INTO notification_queue (event, related_id, status, created_at) VALUES ('test.process', 8888, 'processing', DATE_SUB(NOW(), INTERVAL 20 MINUTE))")->execute();

    $beforeAlerts = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();

    $mailLogPath = __DIR__ . '/../logs/mail.log';
    $stuckLogOffset = is_file($mailLogPath) ? (int)filesize($mailLogPath) : 0;

    // Start fake SMTP server.
    $pyBin = null;
    foreach (['python3', 'python'] as $cand) {
        if (function_exists('exec')) {
            @exec(escapeshellarg($cand) . ' --version 2>&1', $o, $rc);
            if ($rc === 0) { $pyBin = $cand; break; }
        }
    }
    if ($pyBin === null) {
        $pyBin = 'python';
    }
    $smtpProc = proc_open($pyBin . ' ' . escapeshellarg(__DIR__ . '/fake_smtp_server.py') . ' ' . escapeshellarg($smtpReadyFile),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $smtpPipes);
    // Wait for ready file with chosen port.
    $smtpPort = 0;
    for ($i = 0; $i < 50; $i++) {
        if (is_file($smtpReadyFile)) {
            $val = trim((string)@file_get_contents($smtpReadyFile));
            if ($val !== '' && ctype_digit($val)) { $smtpPort = (int)$val; break; }
        }
        usleep(100000);
    }
    if ($smtpPort <= 0) {
        echo "FAIL: fake SMTP server did not report port\n";
        exit(1);
    }
    $upsert->execute(['smtp_port', (string)$smtpPort]);

    $env = getenv();
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
    } else {
        $rc = 127;
    }
    check('stuck case: cron exits 0', $rc === 0, "rc={$rc}");

    // Stop fake SMTP server after the cron run.
    if (is_resource($smtpProc)) {
        foreach ($smtpPipes as $pipe) { if (is_resource($pipe)) { @fclose($pipe); } }
        proc_terminate($smtpProc);
        proc_close($smtpProc);
        $smtpProc = null;
    }

    $afterAlerts = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();
    check('stuck case: alert email sent to admins', $afterAlerts > $beforeAlerts, "before={$beforeAlerts} after={$afterAlerts}");

    // Verify the alert email was actually sent (not just logged as failed).
    $lastStatus = $pdo->query("SELECT status FROM mail_outbox WHERE context = 'notification_queue_health' ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('stuck case: alert email status is sent', $lastStatus === 'sent', "status=" . ($lastStatus ?: 'null'));

    // Verify mail.log contains 'sıkıştı' in new lines (offset captured before run).
    $newStuckLog = '';
    if (is_file($mailLogPath)) {
        $fh = fopen($mailLogPath, 'r');
        if ($fh) {
            fseek($fh, $stuckLogOffset);
            $newStuckLog = stream_get_contents($fh);
            fclose($fh);
        }
    }
    check('stuck case: mail.log logs sıkıştı', str_contains($newStuckLog, 'sıkıştı'), 'log=' . trim($newStuckLog));

    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'test.%'"); } catch (Throwable $e) {}

    // ---- Scenario B: Healthy queue ----
    // Ensure no leftover stuck rows.
    try { $pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')"); } catch (Throwable $e) {}
    $beforeHealthy = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();
    $healthyLogOffset = is_file($mailLogPath) ? (int)filesize($mailLogPath) : 0;
    $proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
    } else {
        $rc = 127;
    }
    check('healthy case: cron exits 0', $rc === 0, "rc={$rc}");

    $afterHealthy = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();
    check('healthy case: no alert email sent', $afterHealthy === $beforeHealthy, "before={$beforeHealthy} after={$afterHealthy}");

    // Verify mail.log contains 'sağlıklı' in new lines (offset captured before run).
    $newHealthyLog = '';
    if (is_file($mailLogPath)) {
        $fh = fopen($mailLogPath, 'r');
        if ($fh) {
            fseek($fh, $healthyLogOffset);
            $newHealthyLog = stream_get_contents($fh);
            fclose($fh);
        }
    }
    check('healthy case: mail.log logs sağlıklı', str_contains($newHealthyLog, 'sağlıklı'), 'log=' . trim($newHealthyLog));
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    if (is_resource($smtpProc)) {
        foreach ($smtpPipes as $pipe) { if (is_resource($pipe)) { @fclose($pipe); } }
        proc_terminate($smtpProc);
        proc_close($smtpProc);
    }
    @unlink($smtpReadyFile);
    try {
        try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'test.%'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$managerId); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'notification_queue_health'"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        // ignore
    }
    // Restore SMTP settings.
    foreach ($savedSettings as $k => $v) {
        if ($v === null) {
            $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$k]);
        } else {
            $upsert->execute([$k, $v]);
        }
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

<?php
declare(strict_types=1);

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
$pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')");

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

    $afterAlerts = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();
    check('stuck case: alert email sent to admins', $afterAlerts > $beforeAlerts, "before={$beforeAlerts} after={$afterAlerts}");

    $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'test.%'");

    // ---- Scenario B: Healthy queue ----
    // Ensure no leftover stuck rows.
    $pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')");
    $beforeHealthy = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'notification_queue_health'")->fetchColumn();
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
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    try {
        $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'test.%'");
        $pdo->exec("DELETE FROM notification_queue WHERE status IN ('queued','processing','failed')");
        $pdo->exec("DELETE FROM users WHERE id = " . (int)$managerId);
    } catch (Throwable $e) {
        // ignore
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

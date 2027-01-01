<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Bildirim kuyruğu işleme regresyon testi
 *
 * notification_queue_process cron'unun kuyruktaki satırları işlediğini,
 * doğru processed/sent/failed sayılarını döndürdüğünü ve ertelenmiş
 * (next_attempt_at gelecekte) satırları atladığını doğrular.
 *
 * Çalıştırma: php crm/tests/notification_queue_process_regression.php
 */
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

$cronPath = __DIR__ . '/../cron/notification_queue_process.php';

try {
    // Clean leftover rows from prior runs.
    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_qp_%'"); } catch (Throwable $e) {}

    $suffix = bin2hex(random_bytes(4));

    // Enqueue one queued row (immediate) and one deferred row (future).
    $recipients = [['email' => "qa_qp_{$suffix}@example.invalid", 'name' => 'QA QP']];
    $queuedId = enqueueNotification("qa_qp_{$suffix}", ['id' => 1], $recipients, null, 999999);
    check('enqueue returns positive id', $queuedId > 0, "id={$queuedId}");

    $deferredId = enqueueNotification("qa_qp_{$suffix}_deferred", ['id' => 2], $recipients, date('Y-m-d H:i:s', strtotime('+1 hour')), 999998);
    check('deferred enqueue returns positive id', $deferredId > 0, "id={$deferredId}");

    // Run the cron with limit 50.
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $env = getenv();
    $proc = proc_open([PHP_BINARY, $cronPath], $descriptors, $pipes, null, $env);
    if (is_resource($proc)) {
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
    } else {
        $rc = 127;
        $stdout = '';
        $stderr = '';
    }

    check('cron exits 0', $rc === 0, "rc={$rc} stderr={$stderr}");

    // Parse output: "processed=X sent=Y failed=Z"
    $processed = 0;
    $sent = 0;
    $failedCount = 0;
    if (preg_match('/processed=(\d+)/', $stdout, $m)) {
        $processed = (int)$m[1];
    }
    if (preg_match('/sent=(\d+)/', $stdout, $m)) {
        $sent = (int)$m[1];
    }
    if (preg_match('/failed=(\d+)/', $stdout, $m)) {
        $failedCount = (int)$m[1];
    }

    check('processed count is 1', $processed === 1, "processed={$processed}");
    check('sent count is 0 (no SMTP)', $sent === 0, "sent={$sent}");
    check('failed count is 1', $failedCount === 1, "failed={$failedCount}");

    // Verify the immediate row status changed (failed or dead, not sent).
    $rowStatus = $pdo->query("SELECT status FROM notification_queue WHERE id = {$queuedId}")->fetchColumn();
    check('queued row status changed from queued', $rowStatus !== 'queued' && $rowStatus !== 'processing', "status={$rowStatus}");

    // Verify the deferred row was NOT processed (still queued).
    $deferredStatus = $pdo->query("SELECT status FROM notification_queue WHERE id = {$deferredId}")->fetchColumn();
    check('deferred row not processed (still queued)', $deferredStatus === 'queued', "status={$deferredStatus}");
} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    try {
        try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_qp_%'"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        // ignore
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);
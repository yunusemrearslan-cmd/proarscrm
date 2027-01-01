<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** regression test: attachment restore from queue with data and path references
 * Verifies that processNotificationQueue() correctly handles both attachment types:
 * - data attachments (base64-encoded via _data_b64 -> data)
 * - path attachments (file references via _path, temp file cleaned up after processing)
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

function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n";
    }
}

// Clean leftover rows from prior runs
try {
    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_attach_%'"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE event LIKE 'qa_attach_%'"); } catch (Throwable $e) {}
} catch (Throwable $e) {
    error_log('[attach-restore] cleanup error: ' . $e->getMessage());
}

$suffix = bin2hex(random_bytes(3));

// Create a temporary file for path attachment test - this file will be cleaned up
$tmpFile = sys_get_temp_dir() . '/qa_attach_test_' . $suffix . '.txt';
$tmpContent = 'QA temp attachment content for ' . $suffix;
file_put_contents($tmpFile, $tmpContent);
$tmpPath = realpath($tmpFile) ?: $tmpFile;

// Build data with both attachment types
$data = [
    'id' => 888,
    'subject' => 'Test attachment restore',
    'body' => 'Test body',
    'attachments' => [
        // data attachment (raw bytes, will be base64-encoded as _data_b64)
        [
            'filename' => 'data_attachment.txt',
            'content_type' => 'text/plain',
            'data' => 'This is raw data for attachment test ' . $suffix,
        ],
        // path attachment (file reference, will be stored as _path)
        [
            'filename' => 'path_attachment.txt',
            'content_type' => 'text/plain',
            'path' => $tmpPath,  // reference to temp file that will be cleaned up
        ],
    ],
];

$recipients = [['email' => 'qa_attach_test@example.invalid', 'name' => 'QA Attach Test']];

// Enqueue notification with both attachment types
try {
    $queuedId = enqueueNotification('qa_attach_' . $suffix, $data, $recipients, null, 999999);
    check('enqueue returns positive id', $queuedId > 0, 'id=' . $queuedId);
} catch (Throwable $e) {
    check('enqueue succeeds', false, $e->getMessage());
    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_attach_%'"); } catch (Throwable $e2) {}
    echo "\nSonuc: 0 gecti, 1 basarisiz.\n";
    exit(1);
}

// Verify data_json has the encoded attachments after enqueue
try {
    $row = $pdo->query("SELECT data_json FROM notification_queue WHERE id = {$queuedId}")->fetchColumn();
    if ($row) {
        $queueData = json_decode($row, true);
        if ($queueData && isset($queueData['attachments'])) {
            $hasDataRef = false;
            $hasPathRef = false;
            foreach ($queueData['attachments'] as $att) {
                if (is_array($att) && isset($att['_data_b64'])) {
                    $hasDataRef = true;
                }
                if (is_array($att) && isset($att['_path'])) {
                    $hasPathRef = true;
                }
            }
            check('data attachment encoded as _data_b64', $hasDataRef, 'at least one _data_b64 found');
            check('path attachment encoded as _path', $hasPathRef, 'at least one _path found');
        } else {
            check('queue data has attachments', false, 'no attachments in queue data');
        }
    } else {
        check('row exists after enqueue', false, 'no row found');
    }
} catch (Throwable $e) {
    check('verify encoded attachments', false, $e->getMessage());
}

// Run the cron to process the queue
$cronPath = __DIR__ . '/../cron/notification_queue_process.php';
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

check('cron exits 0', $rc === 0, 'rc=' . $rc . ' stderr=' . $stderr);

// Parse output
if (preg_match('/processed=(\d+)/', $stdout, $m)) {
    $processed = (int)$m[1];
} else {
    $processed = 0;
}
if (preg_match('/sent=(\d+)/', $stdout, $m)) {
    $sent = (int)$m[1];
} else {
    $sent = 0;
}
if (preg_match('/failed=(\d+)/', $stdout, $m)) {
    $failedCount = (int)$m[1];
} else {
    $failedCount = 0;
}

check('processed count is 1', $processed === 1, 'processed=' . $processed);
check('sent count is 0 (SMTP skipped in CLI)', $sent === 0, 'sent=' . $sent);
check('failed count is 1', $failedCount === 1, 'failed=' . $failedCount);

// Verify the row status changed from queued
$rowStatus = $pdo->query("SELECT status FROM notification_queue WHERE id = {$queuedId}")->fetchColumn();
check('queued row status changed', $rowStatus !== 'queued' && $rowStatus !== 'processing', 'status=' . $rowStatus);

// Verify temp file was deleted by cleanup in processNotificationQueue
check('temp path file deleted after processing', !file_exists($tmpPath), 'temp file ' . $tmpPath . ' should be removed');

// Verify the file is truly gone
$stillExists = file_exists($tmpPath);
if ($stillExists) {
    // Check if it's a different path or same
    $checkPath = $tmpPath . '.bak';
    if (file_exists($checkPath)) {
        @unlink($checkPath);
    }
}

// Report results
try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_attach_%'"); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  Hata: {$f}\n";
    }
    exit(1);
}
exit(0);
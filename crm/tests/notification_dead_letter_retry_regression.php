<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** regression test for retryDeadLetter() - transient vs permanent errors */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

if (!function_exists('emailIsTransientSmtpError')) {
    require_once INCLUDES_PATH . 'email_phase2.php';
}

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
        echo "[FAIL] {$name}\n";
    }
}

try {
    // Clean leftover rows from prior runs.
    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_dlr_%'"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'retry-test-%'"); } catch (Throwable $e) {}

    $suffix = bin2hex(random_bytes(3));

    // --- Test 1: Transient error (timeout) should be retried ---
    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, last_error, attempts, max_attempts)
        VALUES ('qa_dlr_test', '{\"id\":1}', '[{\"email\":\"qa-dlr-test@example.invalid\",\"name\":\"QA\"}]', 'dead', 'SMTP timeout exceeded', 0, 3)");
    $id1 = (int)$pdo->lastInsertId();

    $result = retryDeadLetter($pdo, $id1);
    check('retryDeadLetter: transient error returns true', $result === true, "result={$result}");

    // Verify the row status changed to 'queued' and attempts incremented
    $row = $pdo->query("SELECT status, attempts, last_error FROM notification_queue WHERE id = {$id1}")->fetch();
    check('transient: status changed to queued', $row['status'] === 'queued', "status={$row['status']}");
    check('transient: attempts not incremented (processNotificationQueue handles that)', $row['attempts'] === 0, "attempts={$row['attempts']}");
    check('transient: last_error cleared', $row['last_error'] === null, "last_error={$row['last_error']}");

    // --- Test 2: Permanent error (550 user unknown) should NOT be retried ---
    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, last_error, attempts, max_attempts)
        VALUES ('qa_dlr_test', '{\"id\":2}', '[{\"email\":\"qa-dlr-perm@example.invalid\",\"name\":\"QA\"}]', 'dead', '550 user unknown', 0, 3)");
    $id2 = (int)$pdo->lastInsertId();

    $result = retryDeadLetter($pdo, $id2);
    check('retryDeadLetter: permanent error returns false', $result === false, "result={$result}");

    // Row should remain in 'dead' status with attempts unchanged
    $row = $pdo->query("SELECT status, attempts, last_error FROM notification_queue WHERE id = {$id2}")->fetch();
    check('permanent: status remains dead', $row['status'] === 'dead', "status={$row['status']}");
    check('permanent: attempts unchanged', $row['attempts'] === 0, "attempts={$row['attempts']}");

    // --- Test 3: Max attempts exceeded should prevent retry ---
    $pdo->exec("INSERT INTO notification_queue (event, data_json, recipients_json, status, last_error, attempts, max_attempts)
        VALUES ('qa_dlr_test', '{\"id\":3}', '[{\"email\":\"qa-dlr-max@example.invalid\",\"name\":\"QA\"}]', 'dead', 'timeout', 3, 3)");
    $id3 = (int)$pdo->lastInsertId();

    $result = retryDeadLetter($pdo, $id3);
    check('retryDeadLetter: max attempts exceeded returns false', $result === false, "result={$result}");

    $row = $pdo->query("SELECT status, attempts FROM notification_queue WHERE id = {$id3}")->fetch();
    check('max attempts: status remains dead', $row['status'] === 'dead', "status={$row['status']}");
    check('max attempts: attempts unchanged', $row['attempts'] === 3, "attempts={$row['attempts']}");

    // --- Test 4: retryDeadLetter returns false for non-existent queue ID ---
    $result = retryDeadLetter($pdo, 999999);
    check('retryDeadLetter: non-existent ID returns false', $result === false, "result={$result}");

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    try {
        try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_dlr_%'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'retry-test-%'"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        // ignore cleanup errors
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);
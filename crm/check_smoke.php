<?php
/**
 * Proars CRM CLI smoke checks.
 *
 * Covers:
 *   1. Activity save database effects: create, complete, reopen.
 *   2. Purchase order creation + goods receipt: runs check_receive_handler.php.
 *
 * Activity rows are written inside a transaction and rolled back. The receive
 * check rolls back its own rows. No email is sent and no login/CSRF path is
 * tested.
 *
 * Run: php crm/check_smoke.php
 * Exit code: 0 = all checks passed, 1 = one or more checks failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This check must run from the CLI.\n");
}

require_once __DIR__ . '/../config/database.php';

$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    printf("%-5s %-42s %s\n", $ok ? 'PASS' : 'FAIL', $label, $detail);
}

echo "=== Activity save ===\n";

$activityPassed = 0;
$activityFailed = 0;
$suffix = date('YmdHis') . '-' . bin2hex(random_bytes(2));
$activityNo = 'SMOKE-ACT-' . $suffix;
$activityTitle = 'Smoke activity ' . $suffix;
$activityId = 0;

$pdo->beginTransaction();
try {
    $user = $pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetch();
    if (!$user) {
        throw new RuntimeException('No user found for the temporary activity.');
    }

    $pdo->prepare(
        "INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id,
             user_id, due_date, reminder_date, status, completed_at, notes, billable, rate,
             created_at, updated_at)
         VALUES (?, 'call', ?, 'Smoke test', 'manual', NULL,
                 ?, CURDATE(), NULL, 'pending', NULL, '', 0, 0, NOW(), NOW())"
    )->execute([$activityNo, $activityTitle, (int)$user['id']]);
    $activityId = (int)$pdo->lastInsertId();

    $stmt = $pdo->prepare('SELECT activity_no, title, status, completed_at FROM activities WHERE id = ?');
    $stmt->execute([$activityId]);
    $activity = $stmt->fetch();
    check(
        '1. Activity created',
        $activity
            && $activity['activity_no'] === $activityNo
            && $activity['title'] === $activityTitle
            && $activity['status'] === 'pending'
            && $activity['completed_at'] === null,
        'id=' . $activityId . ' status=' . ($activity['status'] ?? 'missing')
    );

    $pdo->prepare(
        "UPDATE activities
            SET status = 'completed', completed_at = NOW(), updated_at = CURRENT_TIMESTAMP
          WHERE id = ?"
    )->execute([$activityId]);

    $stmt = $pdo->prepare('SELECT status, completed_at FROM activities WHERE id = ?');
    $stmt->execute([$activityId]);
    $completed = $stmt->fetch();
    check(
        '2. Completion stamps completed_at',
        $completed && $completed['status'] === 'completed' && $completed['completed_at'] !== null,
        'status=' . ($completed['status'] ?? 'missing')
            . ' completed_at=' . ($completed['completed_at'] ?? 'null')
    );

    $pdo->prepare(
        "UPDATE activities
            SET status = 'pending', completed_at = NULL, updated_at = CURRENT_TIMESTAMP
          WHERE id = ?"
    )->execute([$activityId]);

    $stmt = $pdo->prepare('SELECT status, completed_at FROM activities WHERE id = ?');
    $stmt->execute([$activityId]);
    $reopened = $stmt->fetch();
    check(
        '3. Reopen clears completed_at',
        $reopened && $reopened['status'] === 'pending' && $reopened['completed_at'] === null,
        'status=' . ($reopened['status'] ?? 'missing')
            . ' completed_at=' . ($reopened['completed_at'] ?? 'null')
    );

    $activityPassed = $passed;
    $activityFailed = $failed;
} catch (Throwable $e) {
    check('Activity save flow', false, $e->getMessage());
    $activityPassed = $passed;
    $activityFailed = $failed;
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "Cleanup: temporary activity rolled back\n";
}

printf("Activity: %d passed, %d failed\n\n", $activityPassed, $activityFailed);

echo "=== Purchase + receive ===\n";

$receivePassed = 0;
$receiveFailed = 1;
$receiveExit = 1;

$command = [PHP_BINARY, __DIR__ . '/check_receive_handler.php'];
$proc = proc_open($command, [
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
], $pipes);

if (is_resource($proc)) {
    $receiveOut = stream_get_contents($pipes[1]);
    $receiveErr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $receiveExit = proc_close($proc);

    echo $receiveOut;
    if (trim($receiveErr) !== '') {
        echo $receiveErr;
    }

    if (preg_match('/Result:\s+(\d+) passed,\s+(\d+) failed/', $receiveOut, $m)) {
        $receivePassed = (int)$m[1];
        $receiveFailed = (int)$m[2];
    }
} else {
    echo "FAIL  Could not start check_receive_flow.php\n";
}

echo "\n=== Smoke result ===\n";
$totalPassed = $activityPassed + $receivePassed;
$totalFailed = $activityFailed + $receiveFailed;
printf(
    "Activity: %d passed, %d failed | Purchase/receive: %d passed, %d failed | Total: %d passed, %d failed\n",
    $activityPassed,
    $activityFailed,
    $receivePassed,
    $receiveFailed,
    $totalPassed,
    $totalFailed
);

exit(($totalFailed === 0 && $receiveExit === 0) ? 0 : 1);

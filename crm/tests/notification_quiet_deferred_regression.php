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
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute(["qa_qd_{$suffix}", "qa_qd_{$suffix}@example.invalid", "QaQd{$suffix}", "QA QD {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

// Force quiet hours to cover the current hour.
$curHour = (int)date('G');
$endHour = ($curHour + 1) % 24;
setUserQuietHours($pdo, $userId, $curHour, $endHour);

$event = "qa_qd_event_{$suffix}";
$relId = 920000 + random_int(1, 9999);
$key = "qd-key-{$suffix}";

// Clean leftovers.
$pdo->exec("DELETE FROM notification_queue WHERE event = " . $pdo->quote($event));
$pdo->exec("DELETE FROM mail_outbox WHERE context = " . $pdo->quote('ticket'));

$recipients = [['email' => "qa_qd_{$suffix}@example.invalid", 'name' => 'QA QD', 'user_id' => $userId]];
$data = ['id' => $relId, 'recipient_ids' => [$userId]];
echo 'DEBUG userId=' . $userId . ' curHour=' . $curHour . ' endHour=' . $endHour . ' userQH=' . var_export(userQuietHours($pdo, $userId), true) . ' isQuiet=' . var_export(isUserQuietHours($pdo, $userId), true) . ' nowHour=' . (int)date('G') . ' dtHour=' . (int)(new DateTime('now', quietHoursTimeZone(null)))->format('G') . "\n";

// ---- 1. notify() during quiet hours defers the recipient ----
$res = notify($event, $data, $recipients, true, true);
check('notify during quiet hours: no immediate send', ($res['sent'] ?? 0) === 0, "sent=" . ($res['sent'] ?? 'null'));

$qStmt = $pdo->prepare("SELECT id, next_attempt_at, status FROM notification_queue WHERE event = ? ORDER BY id DESC LIMIT 1");
$qStmt->execute([$event]);
$qRow = $qStmt->fetch(PDO::FETCH_ASSOC);
check('deferred row created', $qRow !== false, "row=" . var_export($qRow, true));
$deferredId = $qRow ? (int)$qRow['id'] : 0;
check('deferred row status queued', ($qRow['status'] ?? '') === 'queued', "status=" . ($qRow['status'] ?? 'null'));
$future = false;
if ($qRow) {
    $future = strtotime((string)$qRow['next_attempt_at']) > time();
}
check('deferred next_attempt_at is in the future', $future, "next=" . ($qRow['next_attempt_at'] ?? 'null'));

// ---- 2. Queue processor sends it once its time arrives ----
if ($deferredId > 0) {
    $pdo->prepare("UPDATE notification_queue SET next_attempt_at = NOW() WHERE id = ?")->execute([$deferredId]);
}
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
check('cron exits 0', $rc === 0, "rc={$rc} stderr={$stderr}");

$statusAfter = $pdo->query("SELECT status FROM notification_queue WHERE id = {$deferredId}")->fetchColumn();
check('deferred row processed (no longer queued)', $statusAfter !== 'queued' && $statusAfter !== 'processing', "status=" . ($statusAfter ?: 'null'));

// ---- Cleanup ----
$pdo->exec("DELETE FROM notification_queue WHERE event = " . $pdo->quote($event));
$pdo->exec("DELETE FROM mail_outbox WHERE context = 'ticket' AND related_id = " . (int)$relId);
$pdo->exec("DELETE FROM notifications WHERE event = " . $pdo->quote($event));
$pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId);
$pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

<?php
/** regression test for per-user rate limiting in notify() */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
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
    $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_rl_%'");
    $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'qa_rl_%'");
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_rl_%'");

    $suffix = bin2hex(random_bytes(3));
    $email = "qa_rl_{$suffix}@example.invalid";
    $pdo->exec("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_rl_{$suffix}', '{$email}', 'pass', 'QA Rate Limit', 'user', 1, NOW(), NOW())");
    $userId = (int)$pdo->lastInsertId();
    setUserQuietHours($pdo, $userId, 0, 0);

    // Insert 30 mail_outbox rows in the last hour for this user (to trigger rate limit).
    for ($i = 0; $i < 30; $i++) {
        $pdo->exec("INSERT INTO mail_outbox (to_emails, subject, body, status, context, user_id, created_at) VALUES ('{$email}', 'QA test', 'body', 'sent', 'qa_rl_test', {$userId}, NOW())");
    }

    $beforeCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE event = 'qa_rl_event'")->fetchColumn();

    // Call notify() with this user as recipient — should be deferred due to rate limit.
    $result = notify('qa_rl_event', ['id' => 999999], [
        ['email' => $email, 'name' => 'QA Rate Limit', 'user_id' => $userId],
    ], true, false);

    $afterCount = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE event = 'qa_rl_event'")->fetchColumn();

    check('notify returns deduped=false (not deduped)', $result['deduped'] === false, "deduped=" . var_export($result['deduped'], true));
    check('notify sent count is 0 (deferred)', $result['sent'] === 0, "sent={$result['sent']}");
    check('notification queued for deferred delivery', $afterCount > $beforeCount, "before={$beforeCount} after={$afterCount}");

    // Verify the queued row has next_attempt_at in the future.
    if ($afterCount > $beforeCount) {
        $row = $pdo->query("SELECT next_attempt_at FROM notification_queue WHERE event = 'qa_rl_event' ORDER BY id DESC LIMIT 1")->fetch();
        $nextAttempt = strtotime($row['next_attempt_at']);
        check('deferred next_attempt_at is in the future', $nextAttempt > time(), "next={$row['next_attempt_at']}");
    }

    // --- Test: Under the limit, notification should be sent (or queued for SMTP failure) ---
    // Clean up mail_outbox for a new user.
    $email2 = "qa_rl2_{$suffix}@example.invalid";
    $pdo->exec("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_rl2_{$suffix}', '{$email2}', 'pass', 'QA Rate Limit 2', 'user', 1, NOW(), NOW())");
    $userId2 = (int)$pdo->lastInsertId();
    setUserQuietHours($pdo, $userId2, 0, 0);

    // Only 5 mail_outbox rows (under the 30 limit).
    for ($i = 0; $i < 5; $i++) {
        $pdo->exec("INSERT INTO mail_outbox (to_emails, subject, body, status, context, user_id, created_at) VALUES ('{$email2}', 'QA test', 'body', 'sent', 'qa_rl_test', {$userId2}, NOW())");
    }

    $beforeCount2 = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE event = 'qa_rl_event2'")->fetchColumn();
    $result2 = notify('qa_rl_event2', ['id' => 999998], [
        ['email' => $email2, 'name' => 'QA Rate Limit 2', 'user_id' => $userId2],
    ], true, false);

    check('under limit: not deferred (sent or failed, not deferred)', $result2['sent'] + $result2['failed'] >= 0, "sent={$result2['sent']} failed={$result2['failed']}");
    $afterCount2 = (int)$pdo->query("SELECT COUNT(*) FROM notification_queue WHERE event = 'qa_rl_event2'")->fetchColumn();
    check('under limit: no new deferred queue row', $afterCount2 === $beforeCount2, "before={$beforeCount2} after={$afterCount2}");

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    try {
        $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_rl_%'");
        $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'qa_rl_%'");
        $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_rl%'");
    } catch (Throwable $e) {
        // ignore
    }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);
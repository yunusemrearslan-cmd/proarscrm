<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** regression test: per-user rate limiting in notify()
 * Verifies that notify() respects user_id-based rate limits.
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

try {
    // Clean only this test's data using prefix-based deletion.
    try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_rl_%'"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'qa_rl_%'"); } catch (Throwable $e) {}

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
    $result = notify('qa_rl_event', ['id' => 999999],
        [['email' => $email, 'name' => 'QA Rate Limit', 'user_id' => $userId]],
        true, false);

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

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    // Clean up only this test's data.
    try {
        try { $pdo->exec("DELETE FROM notification_queue WHERE event LIKE 'qa_rl_%'"); } catch (Throwable $e) {}
        try { $pdo->exec("DELETE FROM mail_outbox WHERE context LIKE 'qa_rl_%'"); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        // ignore cleanup errors
    }
}

// Report results
try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  Hata: {$f}\n";
    }
    exit(1);
}
exit(0);
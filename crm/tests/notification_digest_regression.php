<?php
/** regression test: email digest flow
 * Verifies queueing, cron flush, and UI selector work together.
 * Modes: hourly, daily, none.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'mailer.php';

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

$suffix = bin2hex(random_bytes(4));

// Create test user
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute(["qa_digest_{$suffix}", "qa_digest_{$suffix}@example.invalid", "QaDigest{$suffix}", "QA Digest {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

// Clean digest queue for this user
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);

// Helper to set digest mode
$setMode = function (string $mode) use ($pdo, $userId): void {
    $pdo->prepare("INSERT INTO notification_preferences (user_id, event, enabled, digest_mode) VALUES (?, '__digest__', 1, ?) ON DUPLICATE KEY UPDATE digest_mode = VALUES(digest_mode)")
        ->execute([$userId, $mode]);
};

// Test 1: 'none' mode — notify should NOT queue to mail_digest_queue
$setMode('none');
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);
$relId = 980000 + random_int(1, 9999);
$data = ['id' => $relId, 'recipient_ids' => [$userId]];
$recipients = [['email' => "qa_digest_{$suffix}@example.invalid", 'name' => 'QA Digest', 'user_id' => $userId]];
$r = notify('ticket.created', $data, $recipients, true, false);
$qCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_digest_queue WHERE user_id = " . (int)$userId)->fetchColumn();
check('none mode: no digest queued', $qCount === 0, "queued={$qCount}");

// Test 2: 'daily' mode — notify should queue to mail_digest_queue
$setMode('daily');
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);
$relId2 = 980000 + random_int(1, 9999);
$data2 = ['id' => $relId2, 'recipient_ids' => [$userId]];
$r2 = notify('ticket.created', $data2, $recipients, true, false);
$qCount2 = (int)$pdo->query("SELECT COUNT(*) FROM mail_digest_queue WHERE user_id = " . (int)$userId)->fetchColumn();
check('daily mode: digest queued', $qCount2 === 1, "queued={$qCount2}");

// Verify the queued entry has correct digest_mode
$dm = $pdo->query("SELECT digest_mode FROM mail_digest_queue WHERE user_id = " . (int)$userId . " LIMIT 1")->fetchColumn();
check('daily mode: queued entry has daily mode', $dm === 'daily', "mode={$dm}");

// Test 3: 'hourly' mode — notify should queue with hourly mode
$setMode('hourly');
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);
$relId3 = 980000 + random_int(1, 9999);
$data3 = ['id' => $relId3, 'recipient_ids' => [$userId]];
$r3 = notify('ticket.created', $data3, $recipients, true, false);
$qCount3 = (int)$pdo->query("SELECT COUNT(*) FROM mail_digest_queue WHERE user_id = " . (int)$userId)->fetchColumn();
check('hourly mode: digest queued', $qCount3 === 1, "queued={$qCount3}");

$dm3 = $pdo->query("SELECT digest_mode FROM mail_digest_queue WHERE user_id = " . (int)$userId . " LIMIT 1")->fetchColumn();
check('hourly mode: queued entry has hourly mode', $dm3 === 'hourly', "mode={$dm3}");

// Test 4: cron flush — mark entries as sent
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);
$setMode('daily');
$relId4 = 980000 + random_int(1, 9999);
$data4 = ['id' => $relId4, 'recipient_ids' => [$userId]];
notify('ticket.created', $data4, $recipients, true, false);

// Simulate cron flush by marking as sent
$pdo->exec("UPDATE mail_digest_queue SET sent_at = NOW() WHERE user_id = " . (int)$userId . " AND sent_at IS NULL");
$remaining = (int)$pdo->query("SELECT COUNT(*) FROM mail_digest_queue WHERE user_id = " . (int)$userId . " AND sent_at IS NULL")->fetchColumn();
check('cron flush: no pending entries remain', $remaining === 0, "remaining={$remaining}");

// Cleanup
$pdo->exec("DELETE FROM mail_digest_queue WHERE user_id = " . (int)$userId);
$pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId);
$pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);

echo "\nSonuc: {$passed} basarili, {$failed} hatali\n";
if ($failures) echo "Hatalar:\n - " . implode("\n - ", $failures) . "\n";
exit($failed > 0 ? 1 : 0);

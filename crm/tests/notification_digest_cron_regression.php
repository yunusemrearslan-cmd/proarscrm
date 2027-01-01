<?php
/**
 * Proars CRM - notification_digest cron regresyon testi
 *
 * Verifies that queued digest items are sent (mail_outbox row)
 * and marked sent, via processNotificationDigests() directly.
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

$suffix = bin2hex(random_bytes(4));
$username = "qa_dg_cron_{$suffix}";
$email = "{$username}@example.invalid";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$username, $email, "QaDgCron{$suffix}", "QA Digest Cron {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);
setUserDigestMode($pdo, $userId, 'hourly');

$relId = 970000 + random_int(1, 9999);
$recipients = [['email' => $email, 'name' => 'QA Digest Cron', 'user_id' => $userId]];
notify('ticket.created', ['id' => $relId, 'recipient_ids' => [$userId]], $recipients, true, true);

$pendingBefore = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
check('cron test: one pending digest item', $pendingBefore === 1, "pending={$pendingBefore}");

// Run digest processing directly (test mode writes to mail_outbox).
putenv('CRM_NOTIFICATION_TEST_MODE=1');
$stats = processNotificationDigests(200);
check('cron processing ran', is_array($stats), 'stats=' . json_encode($stats));

// Verify the item is marked sent.
$pendingAfter = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$userId} AND sent_at IS NULL")->fetchColumn();
check('cron test: pending digest item sent', $pendingAfter === 0, "pending={$pendingAfter}");

// Verify a digest email row was stored (test mode writes to mail_outbox).
$mailCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($email))->fetchColumn();
check('cron test: digest email stored', $mailCount >= 1, "mail_count={$mailCount}");

// Cleanup.
try {
    try { $pdo->exec("DELETE FROM notification_digest_queue WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($email)); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}
} catch (Throwable $e) {
}

// Batch-limit/cooldown case:
// one hourly user is in cooldown and has more pending rows than the batch limit,
// another user has one pending row. The second user must still get a digest.
$suffix2 = bin2hex(random_bytes(4));
$cooldownEmail = "qa_dg_cool_{$suffix2}@example.invalid";
$otherEmail = "qa_dg_other_{$suffix2}@example.invalid";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute(["qa_dg_cool_{$suffix2}", $cooldownEmail, "QaDgCool{$suffix2}", "QA Digest Cooldown {$suffix2}"]);
$cooldownUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute(["qa_dg_other_{$suffix2}", $otherEmail, "QaDgOther{$suffix2}", "QA Digest Other {$suffix2}"]);
$otherUserId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $cooldownUserId, 0, 0);
setUserQuietHours($pdo, $otherUserId, 0, 0);
setUserDigestMode($pdo, $cooldownUserId, 'hourly');
setUserDigestMode($pdo, $otherUserId, 'hourly');

// Cooldown marker: a digest was sent just now for this user.
$pdo->prepare("INSERT INTO notification_digest_queue (user_id, email, recipient_name, event, data_json, context, related_type, related_id, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())")
    ->execute([$cooldownUserId, $cooldownEmail, 'QA Digest Cooldown', 'ticket.created', json_encode(['id' => 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), null, 'ticket', 1]);

for ($i = 0; $i < 3; $i++) {
    enqueueDigestItem($pdo, $cooldownUserId, $cooldownEmail, 'QA Digest Cooldown', 'ticket.created', ['id' => 100 + $i], '', 'ticket', 100 + $i);
}
enqueueDigestItem($pdo, $otherUserId, $otherEmail, 'QA Digest Other', 'ticket.created', ['id' => 200], '', 'ticket', 200);

$cooldownPendingBefore = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$cooldownUserId} AND sent_at IS NULL")->fetchColumn();
$otherPendingBefore = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$otherUserId} AND sent_at IS NULL")->fetchColumn();
check('cooldown case: cooldown user has > batch limit pending', $cooldownPendingBefore === 3, "pending={$cooldownPendingBefore}");
check('cooldown case: other user has one pending', $otherPendingBefore === 1, "pending={$otherPendingBefore}");

$batchStats = processNotificationDigests(2);
check('cooldown case: batch processed at least one user', (int)($batchStats['users'] ?? 0) >= 1, 'users=' . (int)($batchStats['users'] ?? -1));

$cooldownPendingAfter = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$cooldownUserId} AND sent_at IS NULL")->fetchColumn();
$otherPendingAfter = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$otherUserId} AND sent_at IS NULL")->fetchColumn();
$otherMailCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($otherEmail))->fetchColumn();
$cooldownMailCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($cooldownEmail))->fetchColumn();

check('cooldown case: cooldown items stay pending', $cooldownPendingAfter === 3, "pending={$cooldownPendingAfter}");
check('cooldown case: cooldown user gets no digest mail', $cooldownMailCount === 0, "mail_count={$cooldownMailCount}");
check('cooldown case: other user pending item sent', $otherPendingAfter === 0, "pending={$otherPendingAfter}");
check('cooldown case: other user receives digest mail', $otherMailCount >= 1, "mail_count={$otherMailCount}");

try {
    try { $pdo->exec("DELETE FROM notification_digest_queue WHERE user_id IN (" . (int)$cooldownUserId . "," . (int)$otherUserId . ")"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'digest' AND to_emails IN (" . $pdo->quote($cooldownEmail) . "," . $pdo->quote($otherEmail) . ")"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id IN (" . (int)$cooldownUserId . "," . (int)$otherUserId . ")"); } catch (Throwable $e) {}
} catch (Throwable $e) {
}

// Inactive-user and empty-email paths: pending rows must be drained (marked sent), no mail.
$suffix3 = bin2hex(random_bytes(4));
$inactiveEmail = "qa_dg_inactive_{$suffix3}@example.invalid";
$emptyEmailUser = "qa_dg_empty_{$suffix3}";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 0, NOW(), NOW())")
    ->execute(["qa_dg_inactive_{$suffix3}", $inactiveEmail, "QaDgInactive{$suffix3}", "QA Digest Inactive {$suffix3}"]);
$inactiveUserId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, '', ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$emptyEmailUser, "QaDgEmpty{$suffix3}", "QA Digest Empty {$suffix3}"]);
$emptyUserId = (int)$pdo->lastInsertId();
setUserDigestMode($pdo, $inactiveUserId, 'hourly');
setUserDigestMode($pdo, $emptyUserId, 'hourly');
enqueueDigestItem($pdo, $inactiveUserId, $inactiveEmail, 'QA Digest Inactive', 'ticket.created', ['id' => 300], '', 'ticket', 300);
enqueueDigestItem($pdo, $emptyUserId, '', 'QA Digest Empty', 'ticket.created', ['id' => 301], '', 'ticket', 301);

processNotificationDigests(50);

$inactivePending = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$inactiveUserId} AND sent_at IS NULL")->fetchColumn();
$emptyPending = (int)$pdo->query("SELECT COUNT(*) FROM notification_digest_queue WHERE user_id = {$emptyUserId} AND sent_at IS NULL")->fetchColumn();
$inactiveMail = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND to_emails = " . $pdo->quote($inactiveEmail))->fetchColumn();
$emptyMail = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE context = 'digest' AND user_id = " . (int)$emptyUserId)->fetchColumn();
check('inactive user: pending digest drained', $inactivePending === 0, "pending={$inactivePending}");
check('inactive user: no digest mail sent', $inactiveMail === 0, "mail_count={$inactiveMail}");
check('empty email: pending digest drained', $emptyPending === 0, "pending={$emptyPending}");
check('empty email: no digest mail sent', $emptyMail === 0, "mail_count={$emptyMail}");

try {
    try { $pdo->exec("DELETE FROM notification_digest_queue WHERE user_id IN (" . (int)$inactiveUserId . "," . (int)$emptyUserId . ")"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM mail_outbox WHERE context = 'digest' AND (to_emails = " . $pdo->quote($inactiveEmail) . " OR user_id = " . (int)$emptyUserId . ")"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id IN (" . (int)$inactiveUserId . "," . (int)$emptyUserId . ")"); } catch (Throwable $e) {}
} catch (Throwable $e) {
}

echo "\nSonuç: {$passed} geçti, {$failed} başarısız.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);

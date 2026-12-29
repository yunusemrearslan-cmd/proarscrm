<?php
/** regression test: email grouping for the same ticket record */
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
    ->execute(["qa_eg_{$suffix}", "qa_eg_{$suffix}@example.invalid", "QaEg{$suffix}", "QA Eg {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);

$relId = 970000 + random_int(1, 9999);

$pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId);
$pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId);

$recipients = [['email' => "qa_eg_{$suffix}@example.invalid", 'name' => 'QA Eg', 'user_id' => $userId]];
$data = ['id' => $relId, 'recipient_ids' => [$userId]];

// First event sends an email (creates mail_outbox row).
$r1 = notify('ticket.created', $data, $recipients, true, true);
check('First notify: not deduped', ($r1['deduped'] ?? true) === false);

// Second event appends to the same mail_outbox row.
$r2 = notify('ticket.updated', $data, $recipients, true, true);
check('Second notify: deduped', ($r2['deduped'] ?? false) === true);

// Only one mail_outbox row for the record.
$mailCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('email: single mail_outbox row', $mailCount === 1, "count={$mailCount}");

// Body contains both events (change log).
$body = (string)$pdo->query("SELECT body FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId . " LIMIT 1")->fetchColumn();
check('email: body has first event', strpos($body, 'ticket.created') !== false || strpos($body, 'Yeni bir bilet') !== false, "body={$body}");
check('email: body has second event', strpos($body, 'ticket.updated') !== false, "body={$body}");
check('email: change log separator present', strpos($body, '---') !== false, "body={$body}");

// Cleanup.
$pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId);
$pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId);
$pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

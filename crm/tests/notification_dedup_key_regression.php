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
    ->execute(["qa_dk_{$suffix}", "qa_dk_{$suffix}@example.invalid", "QaDk{$suffix}", "QA DK {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$relId = 910000 + random_int(1, 9999);
$key = 'dk-test-' . $suffix;

// Clean any leftover rows.
$pdo->exec("DELETE FROM mail_outbox WHERE dedup_key = " . $pdo->quote($key));
$pdo->exec("DELETE FROM notifications WHERE dedup_key = " . $pdo->quote($key));
$pdo->exec("DELETE FROM notification_queue WHERE dedup_key = " . $pdo->quote($key));

$recipients = [['email' => "qa_dk_{$suffix}@example.invalid", 'name' => 'QA DK', 'user_id' => $userId]];
$data = ['id' => $relId, 'dedup_key' => $key, 'recipient_ids' => [$userId]];

// ---- 1. First call sends ----
$res1 = notify('ticket.created', $data, $recipients, true, true, $key);
check('First call: not deduped', ($res1['deduped'] ?? true) === false, "deduped=" . var_export($res1['deduped'] ?? null, true));

// ---- 2. Second call with same key is deduped ----
$res2 = notify('ticket.created', $data, $recipients, true, true, $key);
check('Second call: deduped', ($res2['deduped'] ?? false) === true, "deduped=" . var_export($res2['deduped'] ?? null, true));

// ---- 3. Only one mail_outbox row for the key ----
$moCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE dedup_key = " . $pdo->quote($key))->fetchColumn();
check('mail_outbox: single row', $moCount === 1, "count={$moCount}");

// ---- 4. Only one in-app notification for the user/key ----
$inAppCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . (int)$userId . " AND dedup_key = " . $pdo->quote($key))->fetchColumn();
check('notifications: single row', $inAppCount === 1, "count={$inAppCount}");

// ---- 5. Different key is not deduped ----
$key2 = 'dk-test2-' . $suffix;
$data2 = ['id' => $relId + 1, 'dedup_key' => $key2, 'recipient_ids' => [$userId]];
$res3 = notify('ticket.created', $data2, $recipients, true, true, $key2);
check('Different key: not deduped', ($res3['deduped'] ?? true) === false, "deduped=" . var_export($res3['deduped'] ?? null, true));

// ---- Cleanup ----
$pdo->exec("DELETE FROM notifications WHERE dedup_key IN (" . $pdo->quote($key) . "," . $pdo->quote($key2) . ")");
$pdo->exec("DELETE FROM mail_outbox WHERE dedup_key IN (" . $pdo->quote($key) . "," . $pdo->quote($key2) . ")");
$pdo->exec("DELETE FROM notification_queue WHERE dedup_key IN (" . $pdo->quote($key) . "," . $pdo->quote($key2) . ")");
$pdo->exec("DELETE FROM users WHERE id = " . (int)$userId);

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

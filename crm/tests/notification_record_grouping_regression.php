<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** regression test: record-level grouping of in-app notifications */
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
    ->execute(["qa_rg_{$suffix}", "qa_rg_{$suffix}@example.invalid", "QaRg{$suffix}", "QA Rg {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);

$relId = 950000 + random_int(1, 9999);

// Clean leftovers.
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}

$recipients = [['email' => "qa_rg_{$suffix}@example.invalid", 'name' => 'QA Rg', 'user_id' => $userId]];
$data = ['id' => $relId, 'recipient_ids' => [$userId]];

// First event creates the in-app notification.
$r1 = notify('ticket.created', $data, $recipients, true, true);
check('First notify: not deduped', ($r1['deduped'] ?? true) === false, "deduped=" . var_export($r1['deduped'] ?? null, true));

// Second, different event for the same record merges into the same row.
$r2 = notify('ticket.updated', $data, $recipients, true, true);
check('Second notify: deduped', ($r2['deduped'] ?? false) === true, "deduped=" . var_export($r2['deduped'] ?? null, true));

// Only one in-app notification row for the record.
$inAppCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('in-app: single row', $inAppCount === 1, "count={$inAppCount}");

// Merged body contains both events.
$body = (string)$pdo->query("SELECT body FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('in-app: body has first event', strpos($body, 'Yeni bir bilet') !== false, "body={$body}");
check('in-app: body has second event', strpos($body, 'ticket.updated') !== false, "body={$body}");

// Cleanup.
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_queue WHERE related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

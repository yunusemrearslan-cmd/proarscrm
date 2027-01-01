<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** regression test: multiple in-app alerts for the same ticket collapse into one unread notification */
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
    ->execute(["qa_ig_{$suffix}", "qa_ig_{$suffix}@example.invalid", "QaIg{$suffix}", "QA Ig {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);

$relId = 960000 + random_int(1, 9999);

// Clean leftovers.
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}

$recipients = [['email' => "qa_ig_{$suffix}@example.invalid", 'name' => 'QA Ig', 'user_id' => $userId]];
$data = ['id' => $relId, 'recipient_ids' => [$userId]];

// Three alerts for the same ticket record.
notify('ticket.created', $data, $recipients, true, true);
notify('ticket.updated', $data, $recipients, true, true);
notify('ticket.commented', $data, $recipients, true, true);

// Only one unread in-app notification for the record.
$unreadCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId . " AND is_read = 0")->fetchColumn();
check('in-app: single unread row', $unreadCount === 1, "unread={$unreadCount}");

$totalCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('in-app: total rows collapsed', $totalCount === 1, "total={$totalCount}");

$body = (string)$pdo->query("SELECT body FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('in-app: body has first event', strpos($body, 'ticket.created') !== false || strpos($body, 'Yeni bir bilet') !== false, "body={$body}");
check('in-app: body has second event', strpos($body, 'ticket.updated') !== false, "body={$body}");
check('in-app: body has third event', strpos($body, 'ticket.commented') !== false, "body={$body}");

// Cleanup.
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_queue WHERE related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

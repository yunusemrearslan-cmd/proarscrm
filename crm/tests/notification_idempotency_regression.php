<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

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
    ->execute(["qa_id_{$suffix}", "qa_id_{$suffix}@example.invalid", "QaId{$suffix}", "QA Id {$suffix}"]);
$userId = (int)$pdo->lastInsertId();
setUserQuietHours($pdo, $userId, 0, 0);

$relId = 940000 + random_int(1, 9999);
$event = "ticket.created";

// Clean leftovers for this related_id.
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}

$recipients = [['email' => "qa_id_{$suffix}@example.invalid", 'name' => 'QA Id', 'user_id' => $userId]];
$data = ['id' => $relId, 'recipient_ids' => [$userId]];

// First call sends.
$res1 = notify($event, $data, $recipients, true, true);
check('First call: not deduped', ($res1['deduped'] ?? true) === false, "deduped=" . var_export($res1['deduped'] ?? null, true));

// Second call with same event+related_id is deduped.
$res2 = notify($event, $data, $recipients, true, true);
check('Second call: deduped', ($res2['deduped'] ?? false) === true, "deduped=" . var_export($res2['deduped'] ?? null, true));

// Only one mail_outbox row.
$moCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('mail_outbox: single row', $moCount === 1, "count={$moCount}");

// Only one in-app notification for the user.
$inAppCount = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = " . (int)$userId . " AND related_type = 'ticket' AND related_id = " . (int)$relId)->fetchColumn();
check('notifications: single row', $inAppCount === 1, "count={$inAppCount}");

// Cleanup.
try { $pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM mail_outbox WHERE related_type = 'ticket' AND related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_queue WHERE related_id = " . (int)$relId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

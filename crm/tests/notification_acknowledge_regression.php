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
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute(["qa_ack_{$suffix}", "qa_ack_{$suffix}@example.invalid", "QaAck{$suffix}", "QA Ack {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

// Insert a notification.
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id) VALUES (?, 'ticket.created', 'Test', 'Body', 'ticket', 12345)")
    ->execute([$userId]);
$notifId = (int)$pdo->lastInsertId();

// acknowledged_at initially null.
$ack = $pdo->prepare("SELECT acknowledged_at FROM notifications WHERE id = ?")->execute([$notifId]);
$ackVal = $pdo->query("SELECT acknowledged_at FROM notifications WHERE id = {$notifId}")->fetchColumn();
check('acknowledged_at initially null', $ackVal === null, "val=" . var_export($ackVal, true));

// Acknowledge.
acknowledgeNotification($pdo, $notifId, $userId);
$ackVal2 = $pdo->query("SELECT acknowledged_at FROM notifications WHERE id = {$notifId}")->fetchColumn();
check('acknowledged_at set after acknowledge', $ackVal2 !== null, "val=" . var_export($ackVal2, true));

// Idempotent: second call keeps same timestamp.
acknowledgeNotification($pdo, $notifId, $userId);
$ackVal3 = $pdo->query("SELECT acknowledged_at FROM notifications WHERE id = {$notifId}")->fetchColumn();
check('acknowledge is idempotent', $ackVal3 === $ackVal2, "before={$ackVal2} after={$ackVal3}");

// Cleanup.
try { $pdo->exec("DELETE FROM notifications WHERE id = " . (int)$notifId); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

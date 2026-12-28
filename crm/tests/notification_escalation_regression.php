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

// --- Migration columns exist ---
$cols = $pdo->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
check('notifications has resolved_at column', in_array('resolved_at', $cols, true));
check('notifications has escalated_at column', in_array('escalated_at', $cols, true));

$prefCols = $pdo->query("SHOW COLUMNS FROM notification_preferences")->fetchAll(PDO::FETCH_COLUMN);
check('notification_preferences has quiet_hours_start', in_array('quiet_hours_start', $prefCols, true));
check('notification_preferences has quiet_hours_end', in_array('quiet_hours_end', $prefCols, true));

// --- resolveNotifications ---
$relType = 'ticket';
$relId = 900099;
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 0)")
    ->execute([$relType, $relId]);
$notifId = (int)$pdo->lastInsertId();

resolveNotifications($pdo, $relType, $relId);

$row = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$row->execute([$notifId]);
$r = $row->fetch(PDO::FETCH_ASSOC);
check('resolveNotifications sets is_read=1', (int)($r['is_read'] ?? 0) === 1, "is_read=" . ($r['is_read'] ?? 'null'));
check('resolveNotifications sets resolved_at', !empty($r['resolved_at']), "resolved_at=" . ($r['resolved_at'] ?? 'null'));

$pdo->exec("DELETE FROM notifications WHERE id = " . (int)$notifId);

// --- escalateStaleCriticalAlerts ---
$suffix = bin2hex(random_bytes(4));
$username = "qa_esc_{$suffix}";
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'manager', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash('QaEsc123!', PASSWORD_DEFAULT), "QA Esc {$suffix}"]);
$managerId = (int)$pdo->lastInsertId();

$oldId = 0;
try {
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, created_at) VALUES (?, 'telephony.health_failed', 'Telefon saglik kontrolu basarisiz', 'detay', 'telephony', 0, 0, NOW() - INTERVAL 3 HOUR)")
        ->execute([$managerId]);
    $oldId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    echo "[FAIL] insert old notification — " . $e->getMessage() . "\n";
    $failed++;
}

$beforeEsc = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event = 'escalation.telephony.health_failed'")->fetchColumn();

$escalated = 0;
try {
    $escalated = escalateStaleCriticalAlerts($pdo, 1);
} catch (Throwable $e) {
    echo "[FAIL] escalate call — " . $e->getMessage() . "\n";
    $failed++;
}

$afterEsc = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event = 'escalation.telephony.health_failed'")->fetchColumn();

check('escalateStaleCriticalAlerts returns >= 1', $escalated >= 1, "returned={$escalated}");
check('manager receives escalated in-app notification', $afterEsc > $beforeEsc, "before={$beforeEsc} after={$afterEsc}");

// escalated_at set on original
$escRow = $pdo->prepare("SELECT escalated_at FROM notifications WHERE id = ?");
$escRow->execute([$oldId]);
$escData = $escRow->fetch(PDO::FETCH_ASSOC);
check('escalate sets escalated_at on original', !empty($escData['escalated_at']), "escalated_at=" . ($escData['escalated_at'] ?? 'null'));

$pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$managerId);
$pdo->exec("DELETE FROM notifications WHERE id = " . (int)$oldId);
$pdo->exec("DELETE FROM users WHERE id = " . (int)$managerId);

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

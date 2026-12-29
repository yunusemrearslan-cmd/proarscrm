<?php
/** regression test: notification escalation / resolve notifications
 * Verifies that resolveNotifications() correctly sets is_read and resolved_at.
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

// Clean only test data from prior runs - targeted deletion, not broad DELETE FROM all.
$pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id = 900099");
$pdo->exec("DELETE FROM users WHERE username LIKE 'qa_esc_%'");

// --- Migration columns exist ---
$cols = $pdo->query("SHOW COLUMNS FROM notifications")->fetchAll(PDO::FETCH_COLUMN);
check('notifications has resolved_at column', in_array('resolved_at', $cols, true));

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

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  Hata: {$f}\n";
    }
    exit(1);
}
exit(0);
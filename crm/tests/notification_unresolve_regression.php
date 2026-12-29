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

$relType = 'ticket';
$relId = 900000 + random_int(1, 9999);

// Seed resolved notifications.
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, resolved_at) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 1, NOW())")
    ->execute([$relType, $relId]);
$notifId = (int)$pdo->lastInsertId();

// Unresolve should flip back to unread and clear resolved_at.
unresolveNotifications($pdo, $relType, $relId);
$row = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$row->execute([$notifId]);
$r = $row->fetch(PDO::FETCH_ASSOC);
check('Unresolve: is_read=0', (int)($r['is_read'] ?? 1) === 0, "is_read=" . ($r['is_read'] ?? 'null'));
check('Unresolve: resolved_at null', empty($r['resolved_at']), "resolved_at=" . ($r['resolved_at'] ?? 'null'));

// ---- Multiple notifications for same ticket all flipped ----
$ids = [];
for ($i = 0; $i < 3; $i++) {
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, resolved_at) VALUES (1, 'ticket.updated', 't', 'b', ?, ?, 1, NOW())")
        ->execute([$relType, $relId]);
    $ids[] = (int)$pdo->lastInsertId();
}
unresolveNotifications($pdo, $relType, $relId);
$allUnread = true;
foreach ($ids as $nid) {
    $st = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
    $st->execute([$nid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ((int)($r['is_read'] ?? 1) !== 0 || !empty($r['resolved_at'])) {
        $allUnread = false;
        break;
    }
}
check('Multiple notifications: all flipped to unread', $allUnread, "count=" . count($ids));

// ---- Already unread stays unread (no-op) ----
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, resolved_at) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 0, NULL)")
    ->execute([$relType, $relId]);
$unreadId = (int)$pdo->lastInsertId();
unresolveNotifications($pdo, $relType, $relId);
$st = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$st->execute([$unreadId]);
$ur = $st->fetch(PDO::FETCH_ASSOC);
check('Already unread: stays unread, resolved_at null', (int)($ur['is_read'] ?? 1) === 0 && empty($ur['resolved_at']));

// Idempotent: second call does nothing (already unresolved).
unresolveNotifications($pdo, $relType, $relId);
$row->execute([$notifId]);
$r2 = $row->fetch(PDO::FETCH_ASSOC);
check('Unresolve idempotent: stays unread', (int)($r2['is_read'] ?? 1) === 0);

// Other ticket not affected.
$otherRelId = $relId + 1;
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, resolved_at) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 1, NOW())")
    ->execute([$relType, $otherRelId]);
$otherId = (int)$pdo->lastInsertId();
unresolveNotifications($pdo, $relType, $relId);
$stmt = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$stmt->execute([$otherId]);
$or = $stmt->fetch(PDO::FETCH_ASSOC);
check('Other ticket not affected', (int)($or['is_read'] ?? 0) === 1 && !empty($or['resolved_at']));

// Invalid input.
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read, resolved_at) VALUES (1, 'ticket.created', 't', 'b', 'ticket', ?, 1, NOW())")
    ->execute([$relId + 2]);
$guardId = (int)$pdo->lastInsertId();
unresolveNotifications($pdo, '', $relId + 2);
unresolveNotifications($pdo, 'ticket', 0);
$st = $pdo->prepare("SELECT is_read FROM notifications WHERE id = ?");
$st->execute([$guardId]);
check('Invalid input: unchanged', (int)$st->fetchColumn() === 1);

// Cleanup.
$pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id IN (" . (int)$relId . "," . (int)$otherRelId . "," . (int)($relId + 2) . ")");

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

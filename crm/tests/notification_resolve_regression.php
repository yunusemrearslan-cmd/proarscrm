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
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : "");
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$relType = 'ticket';
$relId = 900000 + random_int(1, 9999);

// ---- 1. Single notification gets resolved ----
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 0)")
    ->execute([$relType, $relId]);
$notifId = (int)$pdo->lastInsertId();

resolveNotifications($pdo, $relType, $relId);

$row = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$row->execute([$notifId]);
$r = $row->fetch(PDO::FETCH_ASSOC);
check('Single notification: is_read=1', (int)($r['is_read'] ?? 0) === 1, "is_read=" . ($r['is_read'] ?? 'null'));
check('Single notification: resolved_at set', !empty($r['resolved_at']), "resolved_at=" . ($r['resolved_at'] ?? 'null'));

// ---- 2. Multiple notifications for same ticket all resolved ----
$ids = [];
for ($i = 0; $i < 3; $i++) {
    $pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.updated', 't', 'b', ?, ?, 0)")
        ->execute([$relType, $relId]);
    $ids[] = (int)$pdo->lastInsertId();
}

resolveNotifications($pdo, $relType, $relId);

$allResolved = true;
foreach ($ids as $nid) {
    $stmt = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
    $stmt->execute([$nid]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if ((int)($r['is_read'] ?? 0) !== 1 || empty($r['resolved_at'])) {
        $allResolved = false;
        break;
    }
}
check('Multiple notifications: all resolved', $allResolved, "count=" . count($ids));

// ---- 3. Already resolved notifications stay resolved (idempotent) ----
$firstResolvedAt = null;
$stmt = $pdo->prepare("SELECT resolved_at FROM notifications WHERE id = ?");
$stmt->execute([$notifId]);
$firstResolvedAt = $stmt->fetchColumn();

resolveNotifications($pdo, $relType, $relId);

$stmt->execute([$notifId]);
$secondResolvedAt = $stmt->fetchColumn();
check('Idempotent: resolved_at unchanged on second call', $firstResolvedAt === $secondResolvedAt, "first={$firstResolvedAt} second={$secondResolvedAt}");

// ---- 4. Notifications for different ticket not affected ----
$otherRelId = $relId + 1;
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', ?, ?, 0)")
    ->execute([$relType, $otherRelId]);
$otherNotifId = (int)$pdo->lastInsertId();

resolveNotifications($pdo, $relType, $relId);

$stmt = $pdo->prepare("SELECT is_read, resolved_at FROM notifications WHERE id = ?");
$stmt->execute([$otherNotifId]);
$r = $stmt->fetch(PDO::FETCH_ASSOC);
check('Other ticket notification not affected', (int)($r['is_read'] ?? 0) === 0 && empty($r['resolved_at']), "is_read=" . ($r['is_read'] ?? 'null'));

// ---- 5. Invalid input: empty type or zero id does nothing ----
$pdo->prepare("INSERT INTO notifications (user_id, event, title, body, related_type, related_id, is_read) VALUES (1, 'ticket.created', 't', 'b', 'ticket', ?, 0)")
    ->execute([$relId + 2]);
$guardNotifId = (int)$pdo->lastInsertId();

resolveNotifications($pdo, '', $relId + 2);
resolveNotifications($pdo, 'ticket', 0);

$stmt = $pdo->prepare("SELECT is_read FROM notifications WHERE id = ?");
$stmt->execute([$guardNotifId]);
check('Invalid input: notification unchanged', (int)$stmt->fetchColumn() === 0, "is_read=" . $stmt->fetchColumn());

// ---- Cleanup ----
$pdo->exec("DELETE FROM notifications WHERE related_type = 'ticket' AND related_id IN (" . (int)$relId . "," . (int)$otherRelId . "," . (int)($relId + 2) . ")");

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

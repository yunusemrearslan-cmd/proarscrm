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

$pdo->exec("DELETE FROM notifications WHERE user_id = " . (int)$managerId);
$pdo->exec("DELETE FROM notifications WHERE id = " . (int)$oldId);
$pdo->exec("DELETE FROM users WHERE id = " . (int)$managerId);

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

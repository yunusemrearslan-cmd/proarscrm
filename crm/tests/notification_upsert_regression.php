<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Notification upsert regresyon testi
 *
 * Calling createInAppNotification twice with the same
 * (user_id, related_type, related_id) must collapse into one row.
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
    ->execute(["qa_upsert_{$suffix}", "qa_upsert_{$suffix}@example.invalid", "QaUp{$suffix}", "QA Upsert"]);
$userId = (int)$pdo->lastInsertId();

$relId = 950000 + random_int(1, 9999);

// Clean any prior rows for this record.
try { $pdo->exec("DELETE FROM notifications WHERE user_id = {$userId} AND related_type = 'ticket' AND related_id = {$relId}"); } catch (Throwable $e) {}

createInAppNotification($pdo, $userId, 'qa.upsert_test', 'QA Upsert First', 'first body', 'ticket', $relId);
createInAppNotification($pdo, $userId, 'qa.upsert_test', 'QA Upsert Second', 'second body', 'ticket', $relId);

$count = (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = {$userId} AND related_type = 'ticket' AND related_id = {$relId}")->fetchColumn();
check('Ayni kayit icin tek satir', $count === 1, "count={$count}");

// Cleanup.
try { $pdo->exec("DELETE FROM notifications WHERE user_id = {$userId} AND related_type = 'ticket' AND related_id = {$relId}"); } catch (Throwable $e) {}
try { $pdo->exec("DELETE FROM users WHERE id = {$userId}"); } catch (Throwable $e) {}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
exit(0);

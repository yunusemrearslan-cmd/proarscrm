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

// Create a user.
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute(["qa_qh_{$suffix}", "qa_qh_{$suffix}@example.test", password_hash('QaQh123!', PASSWORD_DEFAULT), "QA QH {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

try {
    // No prefs -> null (falls back to global).
    $r = userQuietHours($pdo, $userId);
    check('No prefs returns null', $r === null, "got=" . var_export($r, true));

    // Set quiet hours.
    setUserQuietHours($pdo, $userId, 22, 7);
    $r = userQuietHours($pdo, $userId);
    check('Set returns range', is_array($r) && $r[0] === 22 && $r[1] === 7, "got=" . var_export($r, true));

    // isUserQuietHours uses current hour; just ensure no crash and returns bool.
    $b = isUserQuietHours($pdo, $userId);
    check('isUserQuietHours returns bool', is_bool($b), "got=" . var_export($b, true));

    // End hour computed directly from userQuietHours.
    $range = userQuietHours($pdo, $userId);
    $end = $range[1] ?? null;
    check('End hour correct', $end === 7, "got={$end}");

    // Fallback for unknown user.
    $range2 = userQuietHours($pdo, 0);
    $end2 = $range2[1] ?? quietHoursRange()[1];
    check('Fallback end hour is int', is_int($end2));

    // Invalid user id setUser does nothing (no crash).
    setUserQuietHours($pdo, 0, 1, 2);
    check('setUserQuietHours invalid user no crash', true);

    // Update (upsert) works.
    setUserQuietHours($pdo, $userId, 23, 6);
    $r2 = userQuietHours($pdo, $userId);
    check('Upsert updates range', is_array($r2) && $r2[0] === 23 && $r2[1] === 6, "got=" . var_export($r2, true));
} finally {
    try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = " . (int)$userId); } catch (Throwable $e) { }
    try { $pdo->exec("DELETE FROM users WHERE id = " . (int)$userId); } catch (Throwable $e) { }
}

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
exit($failed > 0 ? 1 : 0);

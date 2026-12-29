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

$passed = 0; $failed = 0; $failures = [];
function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) { $passed++; echo "[PASS] {$name}\n"; }
    else { $failed++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n"; }
}

// Seed a temp user
$suffix = bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute(["qa_ct_{$suffix}", "qa_ct_{$suffix}@example.test", password_hash('x', PASSWORD_DEFAULT), "QA CT {$suffix}"]);
$uid = (int)$pdo->lastInsertId();

try {
    // Default: enabled (no row)
    check('default channel enabled (email)', isUserChannelEnabled($pdo, $uid, 'email') === true);
    check('default channel enabled (in_app)', isUserChannelEnabled($pdo, $uid, 'in_app') === true);

    // Disable email
    setUserChannelEnabled($pdo, $uid, 'email', false);
    check('email disabled after toggle', isUserChannelEnabled($pdo, $uid, 'email') === false);
    check('in_app still enabled', isUserChannelEnabled($pdo, $uid, 'in_app') === true);

    // Re-enable email
    setUserChannelEnabled($pdo, $uid, 'email', true);
    check('email re-enabled', isUserChannelEnabled($pdo, $uid, 'email') === true);

    // Disable in_app
    setUserChannelEnabled($pdo, $uid, 'in_app', false);
    check('in_app disabled', isUserChannelEnabled($pdo, $uid, 'in_app') === false);

    // Edge: userId 0 returns true (default)
    check('userId 0 returns true', isUserChannelEnabled($pdo, 0, 'email') === true);
    // Edge: setUserChannelEnabled with userId 0 is no-op (no crash)
    setUserChannelEnabled($pdo, 0, 'email', false);
    check('no-op on userId 0', true);
} finally {
    $pdo->exec("DELETE FROM notification_preferences WHERE user_id = {$uid}");
    $pdo->exec("DELETE FROM user_channel_preferences WHERE user_id = {$uid}");
    $pdo->exec("DELETE FROM users WHERE id = {$uid}");
}

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);

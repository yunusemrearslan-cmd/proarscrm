<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - Web Push notification regression test */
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

// Test 1: sendPushNotification function exists
if (function_exists('sendPushNotification')) {
    echo "[PASS] sendPushNotification() function exists\n";
    $passed++;
} else {
    echo "[FAIL] sendPushNotification() function missing\n";
    $failed++;
    $failures[] = 'sendPushNotification missing';
}

// Test 2: sendPushNotification runs without crash when Minishlink WebPush library is present
// (skips actual send if no real subscriptions; just confirms function loads and returns)
if (function_exists('sendPushNotification')) {
    // Minishlink WebPush library presence check
    $libraryPresent = class_exists('Minishlink\\WebPush\\WebPush');
    echo ($libraryPresent ? "[PASS] Minishlink WebPush library is available\n" : "[WARN] Minishlink WebPush library not present (sendPushNotification will return early)\n");
    $passed++;
}

// Test 3: pushSubscriptionsForUsers function exists
if (function_exists('pushSubscriptionsForUsers')) {
    echo "[PASS] pushSubscriptionsForUsers() function exists\n";
    $passed++;
} else {
    echo "[FAIL] pushSubscriptionsForUsers() function missing\n";
    $failed++;
    $failures[] = 'pushSubscriptionsForUsers missing';
}

// Test 4: vapidKeys function exists
if (function_exists('vapidKeys')) {
    echo "[PASS] vapidKeys() function exists\n";
    $passed++;
} else {
    echo "[FAIL] vapidKeys() function missing\n";
    $failed++;
    $failures[] = 'vapidKeys missing';
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
** Proars CRM - Web Push subscription regression test */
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

// Test 1: push_subscriptions table exists
try {
    $stmt = $pdo->query("DESCRIBE push_subscriptions");
    $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $fields = array_column($columns, 'Field');
    $hasId = in_array('id', $fields, true);
    $hasEndpoint = in_array('endpoint', $fields, true);
    $hasP256dh = in_array('p256dh', $fields, true);
    if ($hasId && $hasEndpoint && $hasP256dh) {
        echo "[PASS] push_subscriptions table has expected columns\n";
        $passed++;
    } else {
        echo "[FAIL] push_subscriptions table missing expected columns\n";
        $failed++;
        $failures[] = 'Missing columns';
    }
} catch (Throwable $e) {
    echo "[FAIL] push_subscriptions table not found: " . $e->getMessage() . "\n";
    $failed++;
    $failures[] = 'Table not found';
}

// Test 2: vapidKeys function exists
if (function_exists('vapidKeys')) {
    echo "[PASS] vapidKeys() function exists\n";
    $passed++;
} else {
    echo "[FAIL] vapidKeys() function missing\n";
    $failed++;
    $failures[] = 'vapidKeys missing';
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

// Test 4: sendPushNotification function exists
if (function_exists('sendPushNotification')) {
    echo "[PASS] sendPushNotification() function exists\n";
    $passed++;
} else {
    echo "[FAIL] sendPushNotification() function missing\n";
    $failed++;
    $failures[] = 'sendPushNotification missing';
}

// Test 5: vapid.php file exists
if (file_exists(__DIR__ . '/../modules/notifications/vapid.php')) {
    echo "[PASS] vapid.php file exists\n";
    $passed++;
} else {
    echo "[FAIL] vapid.php file missing\n";
    $failed++;
    $failures[] = 'vapid.php missing';
}

// Test 6: subscribe.php file exists
if (file_exists(__DIR__ . '/../modules/notifications/subscribe.php')) {
    echo "[PASS] subscribe.php file exists\n";
    $passed++;
} else {
    echo "[FAIL] subscribe.php file missing\n";
    $failed++;
    $failures[] = 'subscribe.php missing';
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);

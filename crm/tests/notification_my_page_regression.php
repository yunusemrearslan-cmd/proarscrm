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
require_once __DIR__ . '/qa_http_helper.php';
require_once INCLUDES_PATH . 'notifications.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$passed = 0; $failed = 0; $failures = [];
function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) { $passed++; echo "[PASS] {$name}\n"; }
    else { $failed++; $failures[] = $name . ($detail !== '' ? " — {$detail}" : ''); echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : "") . "\n"; }
}

// Seed a regular user
$suffix = bin2hex(random_bytes(4));
$username = "qa_my_{$suffix}";
$password = 'QaMy123';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA My {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

register_shutdown_function(static function () use ($pdo, $userId): void {
    try { $pdo->exec("DELETE FROM audit_log WHERE user_id = " . (int)$userId); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM audit_log WHERE record_id = " . (int)$userId . " AND table_name = 'users'"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id = {$userId}"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE id = {$userId}"); } catch (Throwable $e) {}
});

$client = new QaHttpClient($baseUrl, true);
try {
    $client->login($username, $password);
} catch (Throwable $e) {
    echo "Login failed: " . $e->getMessage() . "\n";
    exit(1);
}

// my.php should redirect to notification_preferences.php?user_id=<self>
$res = $client->request('GET', 'modules/notifications/my.php', [], false);
echo "my.php GET: status={$res['status']} location={$res['location']}\n";
$redirectsToPrefs = (strpos($res['location'], 'notification_preferences.php') !== false)
    && (strpos($res['location'], 'user_id=' . $userId) !== false);
check('my.php redirects to preferences for self', $redirectsToPrefs, "location={$res['location']}");

// Following redirect should load the preferences page (200)
$res2 = $client->request('GET', 'modules/notifications/my.php', [], true);
check('preferences page loads after redirect', $res2['status'] === 200, "status={$res2['status']}");

echo "\nPassed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);

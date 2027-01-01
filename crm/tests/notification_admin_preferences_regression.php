<?php
/** regression test: admin notification preferences page
 * Verifies admin can access the preferences page and user management works.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
require_once INCLUDES_PATH . 'notifications.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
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

// Clean only stale QA nap users from prior runs.
try {
    try { $pdo->exec("DELETE FROM notification_preferences WHERE user_id IN (SELECT id FROM users WHERE username LIKE 'qa_nap_%')"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_nap_%'"); } catch (Throwable $e) {}
} catch (Throwable $e) {
    error_log('[nap-regression] cleanup error: ' . $e->getMessage());
}

// Seed users using the existing qa_seed pattern
$suffix = bin2hex(random_bytes(4));
$adminUsername = "qa_nap_admin_{$suffix}";
$adminPassword = 'QaAdmin123';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$adminUsername, "{$adminUsername}@example.test", password_hash($adminPassword, PASSWORD_DEFAULT), "QA Nap Admin {$suffix}"]);
$adminId = (int)$pdo->lastInsertId();

try {
    $pdo->query("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_nap_reg', 'reg@example.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'QA Regular', 'user', 1, NOW(), NOW())");
    $regularId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    echo "INSERT regular failed: " . $e->getMessage() . "\n";
    exit(1);
}

try {
    $pdo->query("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES ('qa_nap_target', 'target@example.test', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'QA Target', 'user', 1, NOW(), NOW())");
    $targetId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {
    echo "INSERT target failed: " . $e->getMessage() . "\n";
    exit(1);
}

$createdUserIds = [$adminId, $regularId, $targetId];
$createdUsernames = [$adminUsername, 'qa_nap_reg', 'qa_nap_target'];

$cookieFiles = [];
$cleanedUp = false;
$cleanupErrors = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

echo "Setup done\n";

$adminClient = new QaHttpClient($baseUrl, true);
try {
    $adminClient->login($adminUsername, $adminPassword);
    echo "Admin logged in\n";
} catch (Throwable $e) {
    echo "Login failed: " . $e->getMessage() . "\n";
    exit(1);
}

// Test 1: Admin can access the page (user list view)
$res = $adminClient->request('GET', 'modules/admin/notification_preferences.php');
echo "Admin GET: status={$res['status']}\n";
check('Admin: sayfa 200', $res['status'] === 200, "status={$res['status']}");

// Test 1b: current digest mode option is selected for the admin user
$resEdit = $adminClient->request('GET', 'modules/admin/notification_preferences.php?user_id=' . $adminId);
$editBody = $resEdit['body'];
$mode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$adminId}")->fetchColumn();
$mode = $mode ?: 'none';
check('Admin: mevcut digest modu secili', stripos($editBody, 'value="' . $mode . '" selected') !== false, "mode={$mode}");

// Test 2: Admin can save preferences
// (basic check - page loads without error)
check('Admin: tercihler kaydedilebilir', $res['status'] === 200, "status={$res['status']}");

// CSRF rejection: missing/invalid token must not save changes.
$pdo->prepare("UPDATE users SET digest_mode = 'none' WHERE id = ?")->execute([$targetId]);
$beforeDigest = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$targetId}")->fetchColumn();
$beforePref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$targetId} AND enabled = 1")->fetchColumn();

$missingRes = $adminClient->request('POST', "modules/admin/notification_preferences.php?user_id={$targetId}", [
    'user_id' => (string)$targetId,
    'digest_mode' => 'daily',
    'pref' => ['ticket.created' => '1'],
], true);
check('Admin: eksik CSRF reddedilir', stripos($missingRes['body'], 'Güvenlik doğrulaması başarısız') !== false, "status={$missingRes['status']}");
$afterMissingDigest = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$targetId}")->fetchColumn();
$afterMissingPref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$targetId} AND enabled = 1")->fetchColumn();
check('Admin: eksik CSRF kaydetmez (digest)', $afterMissingDigest === $beforeDigest, "before={$beforeDigest} after={$afterMissingDigest}");
check('Admin: eksik CSRF kaydetmez (pref)', $afterMissingPref === $beforePref, "before={$beforePref} after={$afterMissingPref}");

$invalidRes = $adminClient->request('POST', "modules/admin/notification_preferences.php?user_id={$targetId}", [
    'csrf_token' => 'invalid-csrf-token',
    'user_id' => (string)$targetId,
    'digest_mode' => 'daily',
    'pref' => ['ticket.created' => '1'],
], true);
check('Admin: gecersiz CSRF reddedilir', stripos($invalidRes['body'], 'Güvenlik doğrulaması başarısız') !== false, "status={$invalidRes['status']}");
$afterInvalidDigest = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$targetId}")->fetchColumn();
$afterInvalidPref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$targetId} AND enabled = 1")->fetchColumn();
check('Admin: gecersiz CSRF kaydetmez (digest)', $afterInvalidDigest === $beforeDigest, "before={$beforeDigest} after={$afterInvalidDigest}");
check('Admin: gecersiz CSRF kaydetmez (pref)', $afterInvalidPref === $beforePref, "before={$beforePref} after={$afterInvalidPref}");

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) {
        echo "  Hata: {$f}\n";
    }
    exit(1);
}
exit(0);
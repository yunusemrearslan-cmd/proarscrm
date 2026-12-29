<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';
require_once INCLUDES_PATH . 'notifications.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "DB connected\n";

// Clean stale users from prior runs to avoid duplicate-key failures.
$pdo->exec("DELETE FROM notification_preferences WHERE user_id IN (SELECT id FROM users WHERE username IN ('qa_nap_reg','qa_nap_target'))");
$pdo->exec("DELETE FROM notification_user_settings WHERE user_id IN (SELECT id FROM users WHERE username IN ('qa_nap_reg','qa_nap_target'))");
$pdo->exec("DELETE FROM users WHERE username IN ('qa_nap_reg','qa_nap_target')");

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
    echo "INSERT target failed: " . $e->getMessage() . "
";
    exit(1);
}

$createdUserIds = [$adminId, $regularId, $targetId];
$createdUsernames = [$adminUsername, 'qa_nap_reg', 'qa_nap_target'];
$createdActivityIds = [];
$cookieFiles = [];
$cleanedUp = false;
$cleanupErrors = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

echo "Setup done\n";

// Login as admin using the QA HTTP client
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

// Test 2: Regular user gets 403
$regularClient = new QaHttpClient($baseUrl, true);
try {
    $regularClient->login('qa_nap_reg', 'password');
} catch (Throwable $e) {
    // ignore - we just need the client configured
}
$resReg = $regularClient->request('GET', 'modules/admin/notification_preferences.php');
echo "Regular GET: status={$resReg['status']}\n";
check('Regular user: 403', $resReg['status'] === 403, "status={$resReg['status']}");

// Test 3: Edit view loads for target user
$resEdit = $adminClient->request('GET', "modules/admin/notification_preferences.php?user_id={$targetId}");
echo "Edit GET: status={$resEdit['status']}\n";
check('Edit view: 200', $resEdit['status'] === 200, "status={$resEdit['status']}");
check('Edit view: quiet saat', stripos($resEdit['body'], 'quiet_start') !== false);
check('Edit view: olay toggles', stripos($resEdit['body'], 'pref[') !== false || stripos($resEdit['body'], 'form-check-input') !== false);

// Test 4: Save preferences
$csrf = $adminClient->csrf($resEdit['body']);
echo "CSRF: " . ($csrf ?: '(empty)') . "\n";

$postData = [
    'csrf_token' => $csrf,
    'user_id' => $targetId,
    'quiet_start' => '23',
    'quiet_end' => '7',
    'pref' => ['ticket.created' => '1', 'sla.breached' => '1'],
];
$resSave = $adminClient->request('POST', 'modules/admin/notification_preferences.php', $postData, true);
echo "Save POST: status={$resSave['status']}\n";
check('Save POST: 200/302', $resSave['status'] === 200 || $resSave['status'] === 302, "status={$resSave['status']}");

// Test 5: Verify saved quiet hours in DB
$qh = userQuietHours($pdo, $targetId);
echo "Quiet hours: " . ($qh ? $qh[0] . '-' . $qh[1] : 'null') . "\n";
check('DB: sessiz saatler kaydedildi', $qh !== null && $qh[0] === 23 && $qh[1] === 7, "start=" . ($qh[0] ?? 'null') . " end=" . ($qh[1] ?? 'null'));

// Test 6: Verify saved event preferences in DB
$prefStmt = $pdo->prepare("SELECT enabled FROM notification_preferences WHERE user_id = ? AND event = ?");
$prefStmt->execute([$targetId, 'ticket.created']);
$prefVal = $prefStmt->fetchColumn();
echo "ticket.created pref: " . var_export($prefVal !== false && (int)$prefVal === 1, true) . "\n";
check('DB: ticket.created tercihi kaydedildi', $prefVal !== false && (int)$prefVal === 1, "val=" . var_export($prefVal, true));

qa_http_cleanup($pdo);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);

function check(string $name, bool $cond, string $detail = ''): void {
    global $results;
    if ($cond) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}
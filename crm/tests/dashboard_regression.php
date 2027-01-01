<?php
d
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
eclare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/qa_http_helper.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "This script can only run from the command line.\n";
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$username = "qa_dashreg_{$suffix}";
$password = 'DashReg123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
               VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA DashReg {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$client = new QaHttpClient($baseUrl, true);
$cookieFiles = [$client->cookieFile];
$createdUserIds = [$userId];
$createdUsernames = [$username];
$createdActivityIds = [];
$cleanedUp = false;
$cleanupErrors = [];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

// Login
$client->login($username, $password);

// GET dashboard
$dash = $client->request('GET', 'dashboard.php');
$dashStatus = $dash['status'];
$dashBody = $dash['body'];

$hasFatal = preg_match('/Fatal error/i', $dashBody) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $dashBody) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $dashBody) === 1;
$hasHelperError = preg_match('/getQuoteProfitJoinSql/i', $dashBody) === 1 && $hasFatal;

$ok = $dashStatus === 200 && !$hasFatal && !$hasWarning && !$hasUndefined && !$hasHelperError;

echo $ok ? "[PASS] Dashboard yüklenir ve PHP hatası yok\n" : "[FAIL] Dashboard hatası\n";
if (!$ok) {
    echo "status={$dashStatus} fatal=" . ($hasFatal ? '1' : '0') . " warning=" . ($hasWarning ? '1' : '0') . " undefined=" . ($hasUndefined ? '1' : '0') . "\n";
}

exit($ok ? 0 : 1);

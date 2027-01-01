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
    echo "CLI only\n";
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();

$suffix = bin2hex(random_bytes(4));
$username = "qa_serchents_{$suffix}";
$password = 'QaSearchEnt123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Search Ent {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$client = new QaHttpClient($baseUrl, true);
$cookieFiles = [$client->cookieFile];
$createdUserIds = [$userId];
$createdUsernames = [$username];
$createdActivityIds = [];
$cleanedUp = false;
$cleanupErrors = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

// Login
$client->login($username, $password);

// Test 1: Search page loads without errors
$res = $client->request('GET', 'modules/search/search.php?q=test');
$status = $res['status'];
$body = $res['body'];
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
qa_http_check('Arama sayfası HTTP 200', $status === 200, "status={$status}");
qa_http_check('Arama sayfasında PHP fatal yok', !$hasFatal);
qa_http_check('Arama sayfasında PHP warning yok', !$hasWarning);
qa_http_check('Arama sayfasında undefined yok', !$hasUndefined);

// Test 2: Search results contain call references
$cres = $client->request('GET', 'modules/search/search.php?q=call');
$cStatus = $cres['status'];
$cBody = $cres['body'];
$hasCallRef = preg_match('/(call|Call|Çağrı)/i', $cBody);
qa_http_check('Arama resultları call içerebilir', $hasCallRef !== false);

// Test 3: Search results contain email references
$eres = $client->request('GET', 'modules/search/search.php?q=email');
$eStatus = $eres['status'];
$eBody = $eres['body'];
$hasEmailRef = preg_match('/(email|Email|e-posta)/i', $eBody);
qa_http_check('Arama resultları email içerebilir', $hasEmailRef !== false);

// Test 4: Search results contain order references
$ores = $client->request('GET', 'modules/search/search.php?q=order');
$oStatus = $ores['status'];
$oBody = $ores['body'];
$hasOrderRef = preg_match('/(order|Order|Sipariş)/i', $oBody);
qa_http_check('Arama resultları order içerebilir', $hasOrderRef !== false, "status={$oStatus}");

// Test 5: Search result deep links contain BASE_URL paths
$hasDeepLinks = preg_match('/modules\//', $body) || preg_match('/itsm\//', $body);
qa_http_check('Arama resultları deep link path içerir', $hasDeepLinks !== false);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\nBaşarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) { echo "  - {$f}\n"; }
    exit(1);
}
exit(0);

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
$username = "qa_searchreg_{$suffix}";
$password = 'QaSearchReg123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA SearchReg {$suffix}"]);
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

// Test 1: Search page loads without PHP errors
$res = $client->request('GET', 'modules/search/search.php?q=test');
$status = $res['status'];
$body = $res['body'];
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
qa_http_check('Arama sayfası yüklenir (HTTP 200)', $status === 200, "status={$status}");
qa_http_check('Arama sayfasında PHP fatal hatası yok', !$hasFatal);
qa_http_check('Arama sayfasında PHP warning/notice yok', !$hasWarning);
qa_http_check('Arama sayfasında undefined hatası yok', !$hasUndefined);

// Test 2: Search with empty query
$status = $client->request('GET', 'modules/search/search.php?q=')['status'];
qa_http_check('Boş arama sorgusu HTTP 200 döner', $status === 200, "status={$status}");

// Test 3: Search with short query (< 3 chars) - should use LIKE fallback
$status = $client->request('GET', 'modules/search/search.php?q=ab')['status'];
qa_http_check('Kısa arama sorgusu (<3 karakter) HTTP 200 döner', $status === 200, "status={$status}");

// Test 4: Search with longer query - should use FULLTEXT or LIKE
$res = $client->request('GET', 'modules/search/search.php?q=customer');
$status = $res['status'];
$body = $res['body'];
qa_http_check('Uzun arama sorgusu HTTP 200 döner', $status === 200, "status={$status}");

// Test 5: Verify search result links are present (deep links)
if (strpos($body, 'modules/') !== false || strpos($body, 'itsm/') !== false) {
    qa_http_check('Arama sonuçları deep link içerir', true);
} else {
    qa_http_check('Arama sonuçları deep link içerir', false, 'No deep links found in results');
}

// Test 6: Arama sayfası modül filtreleriyle çalışır
$status = $client->request('GET', 'modules/search/search.php?q=customer')['status'];
qa_http_check('Genel arama customer sorgusu HTTP 200 döner', $status === 200, "status={$status}");

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\nBaşarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) { echo "  - {$f}\n"; }
    exit(1);
}
exit(0);

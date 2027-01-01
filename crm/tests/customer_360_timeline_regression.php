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

// Find a customer with some data
$stmt = $pdo->query("SELECT c.id, c.company_name FROM customers c WHERE EXISTS (SELECT 1 FROM quotes q WHERE q.customer_id = c.id) OR EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = c.id) LIMIT 1");
$customerId = (int)($stmt->fetchColumn() ?: 0);
if ($customerId <= 0) {
    $customerId = (int)$pdo->query("SELECT id FROM customers LIMIT 1")->fetchColumn();
}

// Login
$suffix = bin2hex(random_bytes(4));
$username = "qa_360timeline_{$suffix}";
$password = 'Qa360Timeline123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA 360 Timeline {$suffix}"]);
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

// Test 1: 360 page loads
$res = $client->request('GET', "modules/customers/360.php?id={$customerId}");
$status = $res['status'];
$body = $res['body'];
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
qa_http_check('360 sayfası HTTP 200', $status === 200, "status={$status}");
qa_http_check('360 sayfasında PHP fatal yok', !$hasFatal);
qa_http_check('360 sayfasında PHP warning yok', !$hasWarning);
qa_http_check('360 sayfasında undefined yok', !$hasUndefined);

// Test 2: Each entity type filter tab exists and has expected content
$filterTypes = [
    '' => 'Tümü',
    'ticket' => 'Ticket', 
    'call' => 'Çağrı',
    'email' => 'E-posta',
    'quote' => 'Teklif',
    'order' => 'Sipariş',
    'invoice' => 'Fatura',
    'service_form' => 'Servis Formu',
    'activity' => 'Aktivite',
];

foreach ($filterTypes as $typeKey => $typeLabel) {
    $urlParams = $typeKey !== '' ? '&type=' . urlencode($typeKey) : '';
    $fres = $client->request('GET', "modules/customers/360.php?id={$customerId}{$urlParams}");
    $fstatus = $fres['status'];
    $fbody = $fres['body'];
    $typeHasFatal = preg_match('/Fatal error/i', $fbody) === 1;
    qa_http_check("360 tip filtresi '{$typeKey}' render edilir", $fstatus === 200 && !$typeHasFatal, "status={$fstatus}");
}

// Test 3: Verify timeline renders with data from at least some entity types
// Check that the page contains timeline markers (bi icons from 360.php)
$hasTimelineIcons = preg_match('/bi-(file-earmark-text|bi-cart|bi-receipt|bi-headset|bi-envelope|bi-wrench-adjustable|bi-check2-square|bi-telephone)/', $body, $match);
qa_http_check('360 zaman çizelgesinde en az bir icon türü var', $hasTimelineIcons > 0);
// Test 4: Check for status badges in timeline
$hasStatusBadges = preg_match('/badge bg-/', $body);
qa_http_check('360 zaman çizelgesinde status badges var', $hasStatusBadges > 0);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\nBaşarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) { echo "  - {$f}\n"; }
    exit(1);
}
exit(0);

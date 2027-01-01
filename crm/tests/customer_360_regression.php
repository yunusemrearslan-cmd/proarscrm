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

// Find a customer with related data
$stmt = $pdo->query("SELECT c.id FROM customers c WHERE EXISTS (SELECT 1 FROM quotes q WHERE q.customer_id = c.id) OR EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = c.id) LIMIT 1");
$customerId = (int)($stmt->fetchColumn() ?: 0);
if ($customerId <= 0) {
    // Fall back to any customer
    $customerId = (int)$pdo->query("SELECT id FROM customers LIMIT 1")->fetchColumn();
}

$suffix = bin2hex(random_bytes(4));
$username = "qa_360reg_{$suffix}";
$password = 'Qa360Reg123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA 360Reg {$suffix}"]);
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

// Test 1: 360 page loads without PHP errors
$res = $client->request('GET', "modules/customers/360.php?id={$customerId}");
$status = $res['status'];
$body = $res['body'];
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
qa_http_check('360 sayfası yüklenir (HTTP 200)', $status === 200, "status={$status}");
qa_http_check('360 sayfasında PHP fatal hatası yok', !$hasFatal);
qa_http_check('360 sayfasında PHP warning/notice yok', !$hasWarning);
qa_http_check('360 sayfasında undefined hatası yok', !$hasUndefined);

// Test 2: Deep links resolve (check that view.php pages return 200 for linked entities)
// Find a quote for this customer
$qStmt = $pdo->prepare("SELECT id FROM quotes WHERE customer_id = ? AND deleted_at IS NULL LIMIT 1");
$qStmt->execute([$customerId]);
$qid = (int)($qStmt->fetchColumn() ?: 0);
if ($qid > 0) {
    $vs = $client->request('GET', "modules/quotes/view.php?id={$qid}")['status'];
    qa_http_check('Teklif deep link çözümlenir (quotes/view)', $vs === 200, "status={$vs}");
}

// Find an order
$oStmt = $pdo->prepare("SELECT id FROM orders WHERE customer_id = ? LIMIT 1");
$oStmt->execute([$customerId]);
$oid = (int)($oStmt->fetchColumn() ?: 0);
if ($oid > 0) {
    $vs = $client->request('GET', "modules/orders/form.php?id={$oid}")['status'];
    qa_http_check('Sipariş deep link çözümlenir (orders/form)', $vs === 200, "status={$vs}");
}

// Find an invoice
$iStmt = $pdo->prepare("SELECT id FROM invoices WHERE customer_id = ? LIMIT 1");
$iStmt->execute([$customerId]);
$iid = (int)($iStmt->fetchColumn() ?: 0);
if ($iid > 0) {
    $vs = $client->request('GET', "modules/invoices/view.php?id={$iid}")['status'];
    qa_http_check('Fatura deep link çözümlenir (invoices/view)', $vs === 200, "status={$vs}");
}

// Find a call
$cStmt = $pdo->prepare("SELECT id FROM calls WHERE customer_id = ? AND deleted_at IS NULL LIMIT 1");
$cStmt->execute([$customerId]);
$cid = (int)($cStmt->fetchColumn() ?: 0);
if ($cid > 0) {
    $vs = $client->request('GET', "modules/calls/detail.php?id={$cid}")['status'];
    qa_http_check('Çağrı deep link çözümlenir (calls/view)', $vs === 200, "status={$vs}");
}

// Find an activity
$aStmt = $pdo->prepare("SELECT id FROM activities WHERE customer_id = ? AND (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00') LIMIT 1");
$aStmt->execute([$customerId]);
$aid = (int)($aStmt->fetchColumn() ?: 0);
if ($aid > 0) {
    $vs = $client->request('GET', "modules/activities/detail.php?id={$aid}")['status'];
    qa_http_check('Aktivite deep link çözümlenir (activities/view)', $vs === 200, "status={$vs}");
}

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\nBaşarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) { echo "  - {$f}\n"; }
    exit(1);
}
exit(0);

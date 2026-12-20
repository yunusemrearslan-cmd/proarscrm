<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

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

$cookieFile = tempnam(sys_get_temp_dir(), '360timeline_');
if ($cookieFile === false) {
    fwrite(STDERR, "HATA: çerez dosyası oluşturulamadı.\n");
    exit(2);
}

function req360(string $url, ?array $post, string $cookieFile): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, $body];
}

function checkTimeline(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$pass = 0;
$fail = 0;
$failures = [];

// Login
list($loginStatus, $loginHtml) = req360($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
$csrfToken = $csrfMatch[1] ?? '';
req360($baseUrl . 'index.php', [
    'username' => $username,
    'password' => $password,
    'csrf_token' => $csrfToken,
], $cookieFile);

// Test 1: 360 page loads
list($status, $body) = req360($baseUrl . "modules/customers/360.php?id={$customerId}", null, $cookieFile);
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
checkTimeline('360 sayfası HTTP 200', $status === 200, "status={$status}");
checkTimeline('360 sayfasında PHP fatal yok', !$hasFatal);
checkTimeline('360 sayfasında PHP warning yok', !$hasWarning);
checkTimeline('360 sayfasında undefined yok', !$hasUndefined);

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
    list($fstatus, $fbody) = req360($baseUrl . "modules/customers/360.php?id={$customerId}{$urlParams}", null, $cookieFile);
    $typeHasFatal = preg_match('/Fatal error/i', $fbody) === 1;
    checkTimeline("360 tip filtresi '{$typeKey}' render edilir", $fstatus === 200 && !$typeHasFatal, "status={$fstatus}");
}

// Test 3: Verify timeline renders with data from at least some entity types
// Check that the page contains timeline markers (bi icons from 360.php)
$hasTimelineIcons = preg_match('/bi-(file-earmark-text|bi-cart|bi-receipt|bi-headset|bi-envelope|bi-wrench-adjustable|bi-check2-square|bi-telephone)/', $body, $match);
checkTimeline('360 zaman çizelgesinde en az bir icon türü var', $hasTimelineIcons > 0);
// Test 4: Check for status badges in timeline
$hasStatusBadges = preg_match('/badge bg-/', $body);
checkTimeline('360 zaman çizelgesinde status badges var', $hasStatusBadges > 0);
// Cleanup
$pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$username]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
@unlink($cookieFile);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$pass}\nBaşarısız: {$fail}\n";
if ($fail > 0) {
    foreach ($failures as $f) { echo "  - {$f}\n"; }
    exit(1);
}
exit(0);

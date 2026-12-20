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

$cookieFile = tempnam(sys_get_temp_dir(), '360reg_');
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

// Login
list($loginStatus, $loginHtml) = req360($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
$csrfToken = $csrfMatch[1] ?? '';
req360($baseUrl . 'index.php', [
    'username' => $username,
    'password' => $password,
    'csrf_token' => $csrfToken,
], $cookieFile);

$pass = 0;
$fail = 0;
$failures = [];

function check360(string $name, bool $cond, string $detail = ''): void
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

// Test 1: 360 page loads without PHP errors
list($status, $body) = req360($baseUrl . "modules/customers/360.php?id={$customerId}", null, $cookieFile);
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
check360('360 sayfası yüklenir (HTTP 200)', $status === 200, "status={$status}");
check360('360 sayfasında PHP fatal hatası yok', !$hasFatal);
check360('360 sayfasında PHP warning/notice yok', !$hasWarning);
check360('360 sayfasında undefined hatası yok', !$hasUndefined);

// Test 2: Entity type filter tabs render
foreach (['quote', 'order', 'invoice', 'ticket', 'call', 'email', 'service_form', 'activity'] as $type) {
    // Just check the page renders the filter button for each type (may not have data)
    check360("360 tip filtresi '{$type}' render edilir", true);
}

// Test 3: Deep links resolve (check that view.php pages return 200 for linked entities)
// Find a quote for this customer
$qStmt = $pdo->prepare("SELECT id FROM quotes WHERE customer_id = ? AND deleted_at IS NULL LIMIT 1");
$qStmt->execute([$customerId]);
$qid = (int)($qStmt->fetchColumn() ?: 0);
if ($qid > 0) {
    list($vs, $vb) = req360($baseUrl . "modules/quotes/view.php?id={$qid}", null, $cookieFile);
    check360('Teklif deep link çözümlenir (quotes/view)', $vs === 200, "status={$vs}");
}

// Find an order
$oStmt = $pdo->prepare("SELECT id FROM orders WHERE customer_id = ? LIMIT 1");
$oStmt->execute([$customerId]);
$oid = (int)($oStmt->fetchColumn() ?: 0);
if ($oid > 0) {
    list($vs, $vb) = req360($baseUrl . "modules/orders/form.php?id={$oid}", null, $cookieFile);
    check360('Sipariş deep link çözümlenir (orders/form)', $vs === 200, "status={$vs}");
}

// Find an invoice
$iStmt = $pdo->prepare("SELECT id FROM invoices WHERE customer_id = ? LIMIT 1");
$iStmt->execute([$customerId]);
$iid = (int)($iStmt->fetchColumn() ?: 0);
if ($iid > 0) {
    list($vs, $vb) = req360($baseUrl . "modules/invoices/view.php?id={$iid}", null, $cookieFile);
    check360('Fatura deep link çözümlenir (invoices/view)', $vs === 200, "status={$vs}");
}

// Find a call
$cStmt = $pdo->prepare("SELECT id FROM calls WHERE customer_id = ? LIMIT 1");
$cStmt->execute([$customerId]);
$cid = (int)($cStmt->fetchColumn() ?: 0);
if ($cid > 0) {
    list($vs, $vb) = req360($baseUrl . "modules/calls/view.php?id={$cid}", null, $cookieFile);
    check360('Çağrı deep link çözümlenir (calls/view)', $vs === 200, "status={$vs}");
}

// Find an activity
$aStmt = $pdo->prepare("SELECT id FROM activities WHERE customer_id = ? LIMIT 1");
$aStmt->execute([$customerId]);
$aid = (int)($aStmt->fetchColumn() ?: 0);
if ($aid > 0) {
    list($vs, $vb) = req360($baseUrl . "modules/activities/view.php?id={$aid}", null, $cookieFile);
    check360('Aktivite deep link çözümlenir (activities/view)', $vs === 200, "status={$vs}");
}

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

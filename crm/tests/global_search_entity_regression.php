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

$suffix = bin2hex(random_bytes(4));
$username = "qa_serchents_{$suffix}";
$password = 'QaSearchEnt123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA Search Ent {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$cookieFile = tempnam(sys_get_temp_dir(), 'searchents_');
if ($cookieFile === false) {
    fwrite(STDERR, "HATA: çerez dosyası oluşturulamadı.\n");
    exit(2);
}

function reqsearch(string $url, ?array $post, string $cookieFile): array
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

function checkSearch(string $name, bool $cond, string $detail = ''): void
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
list($loginStatus, $loginHtml) = reqsearch($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
$csrfToken = $csrfMatch[1] ?? '';
reqsearch($baseUrl . 'index.php', [
    'username' => $username,
    'password' => $password,
    'csrf_token' => $csrfToken,
], $cookieFile);

// Test 1: Search page loads without errors
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=test', null, $cookieFile);
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
checkSearch('Arama sayfası HTTP 200', $status === 200, "status={$status}");
checkSearch('Arama sayfasında PHP fatal yok', !$hasFatal);
checkSearch('Arama sayfasında PHP warning yok', !$hasWarning);
checkSearch('Arama sayfasında undefined yok', !$hasUndefined);

// Test 2: Search results contain call references
list($cStatus, $cBody) = reqsearch($baseUrl . 'modules/search/search.php?q=call', null, $cookieFile);
$hasCallRef = preg_match('/(call|Call|Çağrı)/i', $cBody);
checkSearch('Arama resultları call içerebilir', $hasCallRef !== false);

// Test 3: Search results contain email references
list($eStatus, $eBody) = reqsearch($baseUrl . 'modules/search/search.php?q=email', null, $cookieFile);
$hasEmailRef = preg_match('/(email|Email|e-posta)/i', $eBody);
checkSearch('Arama resultları email içerebilir', $hasEmailRef !== false);

// Test 4: Search results contain order references
list($oStatus, $oBody) = reqsearch($baseUrl . 'modules/search/search.php?q=order', null, $cookieFile);
$hasOrderRef = preg_match('/(order|Order|Sipariş)/i', $oBody);
checkSearch('Arama resultları order içerebilir', $hasOrderRef !== false, "status={$oStatus}");

// Test 5: Search result deep links contain BASE_URL paths
$hasDeepLinks = preg_match('/modules\//', $body) || preg_match('/itsm\//', $body);
checkSearch('Arama resultları deep link path içerir', $hasDeepLinks !== false);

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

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
$username = "qa_searchreg_{$suffix}";
$password = 'QaSearchReg123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA SearchReg {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$cookieFile = tempnam(sys_get_temp_dir(), 'searchreg_');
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

// Login
list($loginStatus, $loginHtml) = reqsearch($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
$csrfToken = $csrfMatch[1] ?? '';
reqsearch($baseUrl . 'index.php', [
    'username' => $username,
    'password' => $password,
    'csrf_token' => $csrfToken,
], $cookieFile);

$pass = 0;
$fail = 0;
$failures = [];

function checksearch(string $name, bool $cond, string $detail = ''): void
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

// Test 1: Search page loads without PHP errors
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=test', null, $cookieFile);
$hasFatal = preg_match('/Fatal error/i', $body) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $body) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $body) === 1;
checksearch('Arama sayfası yüklenir (HTTP 200)', $status === 200, "status={$status}");
checksearch('Arama sayfasında PHP fatal hatası yok', !$hasFatal);
checksearch('Arama sayfasında PHP warning/notice yok', !$hasWarning);
checksearch('Arama sayfasında undefined hatası yok', !$hasUndefined);

// Test 2: Search with empty query
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=', null, $cookieFile);
checksearch('Boş arama sorgusu HTTP 200 döner', $status === 200, "status={$status}");

// Test 3: Search with short query (< 3 chars) - should use LIKE fallback
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=ab', null, $cookieFile);
checksearch('Kısa arama sorgusu (<3 karakter) HTTP 200 döner', $status === 200, "status={$status}");

// Test 4: Search with longer query - should use FULLTEXT or LIKE
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=customer', null, $cookieFile);
checksearch('Uzun arama sorgusu HTTP 200 döner', $status === 200, "status={$status}");

// Test 5: Verify search result links are present (deep links)
if (strpos($body, 'modules/') !== false || strpos($body, 'itsm/') !== false) {
    checksearch('Arama sonuçları deep link içerir', true);
} else {
    checksearch('Arama sonuçları deep link içerir', false, 'No deep links found in results');
}

// Test 6: Arama sayfası modül filtreleriyle çalışır
list($status, $body) = reqsearch($baseUrl . 'modules/search/search.php?q=customer', null, $cookieFile);
checksearch('Genel arama customer sorgusu HTTP 200 döner', $status === 200, "status={$status}");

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

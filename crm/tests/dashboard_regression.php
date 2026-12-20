<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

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

$cookieFile = tempnam(sys_get_temp_dir(), 'dashreg_');
if ($cookieFile === false) {
    fwrite(STDERR, "HATA: çerez dosyası oluşturulamadı.\n");
    exit(2);
}

function dashreg_request(string $url, ?array $post, string $cookieFile): array
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, $body];
}

// GET login page for CSRF token
list($loginStatus, $loginHtml) = dashreg_request($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $loginHtml, $csrfMatch);
$csrfToken = $csrfMatch[1] ?? '';

// POST login
dashreg_request($baseUrl . 'index.php', [
    'username' => $username,
    'password' => $password,
    'csrf_token' => $csrfToken,
], $cookieFile);

// GET dashboard
list($dashStatus, $dashBody) = dashreg_request($baseUrl . 'dashboard.php', null, $cookieFile);

$hasFatal = preg_match('/Fatal error/i', $dashBody) === 1;
$hasWarning = preg_match('/(Warning|Notice|Deprecated):/i', $dashBody) === 1;
$hasUndefined = preg_match('/Undefined (function|variable|constant)/i', $dashBody) === 1;
$hasHelperError = preg_match('/getQuoteProfitJoinSql/i', $dashBody) === 1 && $hasFatal;

$ok = $dashStatus === 200 && !$hasFatal && !$hasWarning && !$hasUndefined && !$hasHelperError;

echo $ok ? "[PASS] Dashboard yüklenir ve PHP hatası yok\n" : "[FAIL] Dashboard hatası\n";
if (!$ok) {
    echo "status={$dashStatus} fatal=" . ($hasFatal ? '1' : '0') . " warning=" . ($hasWarning ? '1' : '0') . " undefined=" . ($hasUndefined ? '1' : '0') . "\n";
}

// cleanup
$pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$username]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
@unlink($cookieFile);

exit($ok ? 0 : 1);

<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'portal_rbac.php';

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

$username = "qa_permrb_{$suffix}";
$password = 'PermRb123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
               VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA PermRb {$suffix}"]);
$adminId = (int)$pdo->lastInsertId();

$originalMatrix = portalRolePermissionMatrix($pdo);
$freshMatrix = static function (PDO $pdo): array {
    unset($GLOBALS['__portal_role_permission_cache']);
    return portalRolePermissionMatrix($pdo);
};

$cookieFile = tempnam(sys_get_temp_dir(), 'permrb_');
function permrb_request(string $url, ?array $post, string $cookieFile): array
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

// login
list($ls, $lh) = permrb_request($baseUrl . 'index.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $lh, $m);
$csrf = $m[1] ?? '';
permrb_request($baseUrl . 'index.php', ['username' => $username, 'password' => $password, 'csrf_token' => $csrf], $cookieFile);

// roles page
list($rs, $rh) = permrb_request($baseUrl . 'modules/settings/portal_roles.php', null, $cookieFile);
preg_match('/name="csrf_token" value="([^"]+)"/', $rh, $m);
$csrf = $m[1] ?? '';

$modified = $originalMatrix;
$modified['viewer']['tickets']['create'] = empty($modified['viewer']['tickets']['create']);
if ($modified === $originalMatrix) {
    $modified['viewer']['tickets']['view'] = empty($modified['viewer']['tickets']['view']);
}

// rename history table to force log failure
$pdo->exec("RENAME TABLE portal_rbac_history TO portal_rbac_history_backup");

list($ss, $sb) = permrb_request($baseUrl . 'modules/settings/portal_roles.php', [
    'csrf_token' => $csrf,
    'action' => 'save',
    'perm' => $modified,
], $cookieFile);

$matrixAfter = $freshMatrix($pdo);

// restore table
$pdo->exec("RENAME TABLE portal_rbac_history_backup TO portal_rbac_history");

$passed = 0; $failed = 0; $failures = [];
function permrb_check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($cond) { $passed++; echo "[PASS] {$name}\n"; }
    else { $failed++; $failures[] = $name; echo "[FAIL] {$name}" . ($detail ? " — {$detail}" : '') . "\n"; }
}

permrb_check('Geçmiş kaydı yazılamadığında yetki matrisi geri alınır',
    $matrixAfter === $originalMatrix,
    'matrix changed despite log failure');

// cleanup
$pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$username]);
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$adminId]);
@unlink($cookieFile);

echo "\n=== İZİN MATRİSİ ROLLBACK REGRESYON ÖZETİ ===\n";
echo "Geçen: {$passed}\nBaşarısız: {$failed}\nToplam: " . ($passed + $failed) . "\n";
exit($failed > 0 ? 1 : 0);

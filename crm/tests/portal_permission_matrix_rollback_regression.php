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
require_once INCLUDES_PATH . 'portal_rbac.php';
require_once __DIR__ . '/qa_http_helper.php';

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

$client = new QaHttpClient($baseUrl, true);
$cookieFiles = [$client->cookieFile];
$createdUserIds = [$adminId];
$createdUsernames = [$username];
$createdActivityIds = [];
$cleanedUp = false;
$cleanupErrors = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

// login
$client->login($username, $password);

// roles page
$rh = $client->request('GET', 'modules/settings/portal_roles.php')['body'];
$csrf = $client->csrf($rh);
$matrixVersion = preg_match('/name="matrix_version"\s+value="([^"]+)"/', $rh, $mv) === 1 ? html_entity_decode($mv[1], ENT_QUOTES) : '';

$modified = $originalMatrix;
$modified['viewer']['tickets']['create'] = empty($modified['viewer']['tickets']['create']);
if ($modified === $originalMatrix) {
    $modified['viewer']['tickets']['view'] = empty($modified['viewer']['tickets']['view']);
}

// rename history table to force log failure
$pdo->exec("RENAME TABLE portal_rbac_history TO portal_rbac_history_backup");

try {
    $client->request('POST', 'modules/settings/portal_roles.php', [
        'csrf_token' => $csrf,
        'action' => 'save',
        'matrix_version' => $matrixVersion,
        'perm' => $modified,
    ]);

    $matrixAfter = $freshMatrix($pdo);

    // restore table
    $pdo->exec("RENAME TABLE portal_rbac_history_backup TO portal_rbac_history");

    qa_http_check('Geçmiş kaydı yazılamadığında yetki matrisi geri alınır',
        $matrixAfter === $originalMatrix,
        'matrix changed despite log failure');
} finally {
    try {
        $pdo->exec("RENAME TABLE portal_rbac_history_backup TO portal_rbac_history");
    } catch (Throwable $e) {
        // Already restored.
    }
}

echo "\n=== İZİN MATRİSİ ROLLBACK REGRESYON ÖZETİ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\nToplam: " . ($results['pass'] + $results['fail']) . "\n";
exit($results['fail'] > 0 ? 1 : 0);

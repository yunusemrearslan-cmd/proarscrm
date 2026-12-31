<?php
/**
 * Proars CRM - digest mode tercihi regresyon testi
 *
 * Admin ve self-service kullanici icin digest mode secici
 * kayit ve yukleme dogrulamasi yapar.
 */
declare(strict_types=1);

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

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed, $failures;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$suffix = bin2hex(random_bytes(4));
$adminUsername = "qa_dgp_admin_{$suffix}";
$selfUsername = "qa_dgp_self_{$suffix}";
$adminPassword = 'QaAdmin123';
$selfPassword = 'QaSelf123';

$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$adminUsername, "{$adminUsername}@example.test", password_hash($adminPassword, PASSWORD_DEFAULT), "QA Dgp Admin {$suffix}"]);
$adminId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
    ->execute([$selfUsername, "{$selfUsername}@example.test", password_hash($selfPassword, PASSWORD_DEFAULT), "QA Dgp Self {$suffix}"]);
$selfId = (int)$pdo->lastInsertId();

$createdUserIds = [$adminId, $selfId];
$cookieFiles = [];
$cleanedUp = false;

register_shutdown_function(static function () use ($pdo, $createdUserIds, $cookieFiles): void {
    foreach ($cookieFiles as $f) {
        if (is_file($f)) { @unlink($f); }
    }
    if (!empty($createdUserIds)) {
        try {
            $in = implode(',', array_fill(0, count($createdUserIds), '?'));
            $pdo->prepare("DELETE FROM notification_preferences WHERE user_id IN ($in)")->execute($createdUserIds);
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($createdUserIds);
        } catch (Throwable $e) {
            // ignore
        }
    }
});

// Admin flow
$adminClient = new QaHttpClient($baseUrl, true);
$adminClient->login($adminUsername, $adminPassword);

$res = $adminClient->request('GET', "modules/admin/notification_preferences.php?user_id={$adminId}");
check('Admin: sayfa 200', $res['status'] === 200, "status={$res['status']}");
check('Admin: digest_mode secici var', stripos($res['body'], 'name="digest_mode"') !== false);
check('Admin: secici iceriyor', stripos($res['body'], 'Anında') !== false && stripos($res['body'], 'Saatlik özet') !== false && stripos($res['body'], 'Günlük özet') !== false);
$csrf = $adminClient->csrf($res['body']);
check('Admin: csrf alindi', $csrf !== '', "csrf='{$csrf}'");

// Save daily for admin
$postData = ['user_id' => (string)$adminId, 'digest_mode' => 'daily', 'csrf_token' => $csrf];
$res2 = $adminClient->request('POST', "modules/admin/notification_preferences.php?user_id={$adminId}", $postData, true);
check('Admin: kayit basarili', $res2['status'] === 200 || $res2['status'] === 302, "status={$res2['status']}");

$dbMode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$adminId}")->fetchColumn();
check('Admin: DB daily', $dbMode === 'daily', "mode={$dbMode}");

$res3 = $adminClient->request('GET', "modules/admin/notification_preferences.php?user_id={$adminId}");
check('Admin: sayfa daily secili', stripos($res3['body'], '<option value="daily" selected') !== false, 'daily selected missing');

// Self flow
$selfClient = new QaHttpClient($baseUrl, true);
$selfClient->login($selfUsername, $selfPassword);
$res4 = $selfClient->request('GET', 'modules/notifications/preferences.php');
check('Self: sayfa 200', $res4['status'] === 200, "status={$res4['status']}");
check('Self: digest_mode secici var', stripos($res4['body'], 'name="digest_mode"') !== false);
$csrf2 = $selfClient->csrf($res4['body']);
check('Self: csrf alindi', $csrf2 !== '', "csrf='{$csrf2}'");

$postData2 = ['digest_mode' => 'hourly', 'csrf_token' => $csrf2];
$res5 = $selfClient->request('POST', 'modules/notifications/preferences.php', $postData2, true);
check('Self: kayit basarili', $res5['status'] === 200 || $res5['status'] === 302, "status={$res5['status']}");

$dbMode2 = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$selfId}")->fetchColumn();
check('Self: DB hourly', $dbMode2 === 'hourly', "mode={$dbMode2}");

$res6 = $selfClient->request('GET', 'modules/notifications/preferences.php');
check('Self: sayfa hourly secili', stripos($res6['body'], '<option value="hourly" selected') !== false, 'hourly selected missing');

echo "\nSonuc: {$passed} gecti, {$failed} basarisiz.\n";
if ($failed > 0) {
    foreach ($failures as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);

<?php
/**
 * Proars CRM - Bildirim tercihleri sayfası regresyon testi
 *
 * Tercihler sayfası yüklenir, olay toggles ve sessiz saatler formu çalışır.
 *
 * Çalıştırma: php crm/tests/notification_preferences_regression.php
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

$suffix = bin2hex(random_bytes(4));
$username = "qa_notifpref_{$suffix}";
$password = 'QaNotifPref123!';
$pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW(), NOW())")
    ->execute([$username, "{$username}@example.test", password_hash($password, PASSWORD_DEFAULT), "QA NotifPref {$suffix}"]);
$userId = (int)$pdo->lastInsertId();

$client = new QaHttpClient($baseUrl, true);
$createdUserIds = [$userId];
$createdUsernames = [$username];
$createdActivityIds = [];
$cookieFiles = [$client->cookieFile];
$cleanedUp = false;
$cleanupErrors = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

$client->login($username, $password);

// Test 1: preferences page loads
$res = $client->request('GET', 'modules/notifications/preferences.php');
qa_http_check('Tercihler sayfası yüklenir (HTTP 200)', $res['status'] === 200, "status={$res['status']}");
qa_http_check('Tercihler sayfasında PHP fatal yok', stripos($res['body'], 'Fatal error') === false);
$mode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$userId}")->fetchColumn();
$mode = $mode ?: 'none';
qa_http_check('Mevcut digest modu seçili', stripos($res['body'], 'value="' . $mode . '" selected') !== false, "mode={$mode}");

// Test 2: page contains event toggles
qa_http_check('Sayfa olay toggle içerir', stripos($res['body'], 'pref[') !== false || stripos($res['body'], 'form-check-input') !== false);

// Test 3: page contains quiet hours selects
qa_http_check('Sayfa sessiz saat seçimi içerir', stripos($res['body'], 'quiet_start') !== false);

// Test 4: save preferences (POST with one toggle off)
$csrf = $client->csrf($res['body']);
$postData = ['csrf_token' => $csrf, 'quiet_start' => '22', 'quiet_end' => '8'];
// disable one event
$postData['pref'] = ['ticket.created' => '1'];
$res2 = $client->request('POST', 'modules/notifications/preferences.php', $postData, true);
qa_http_check('Tercih kaydetme başarılı (redirect veya 200)', $res2['status'] === 200 || $res2['status'] === 302, "status={$res2['status']}");

// Test 5: saved page shows success or saved param
$res3 = $client->request('GET', 'modules/notifications/preferences.php?saved=1');
qa_http_check('Kaydedildi mesajı görünür', stripos($res3['body'], 'kaydedildi') !== false || stripos($res3['body'], 'success') !== false);

// CSRF rejection: missing/invalid token must not save changes.
$beforeMode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$userId}")->fetchColumn();
$beforeMode = $beforeMode ?: 'none';
$beforePref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$userId} AND enabled = 1")->fetchColumn();

$resMissingCsrf = $client->request('POST', 'modules/notifications/preferences.php', [
    'quiet_start' => '1',
    'quiet_end' => '2',
    'digest_mode' => 'daily',
    'pref' => ['ticket.created' => '1'],
], true);
qa_http_check('Eksik CSRF reddedilir', stripos($resMissingCsrf['body'], 'Güvenlik doğrulaması başarısız') !== false, "status={$resMissingCsrf['status']}");
$afterMissingMode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$userId}")->fetchColumn();
$afterMissingMode = $afterMissingMode ?: 'none';
$afterMissingPref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$userId} AND enabled = 1")->fetchColumn();
qa_http_check('Eksik CSRF kaydetmez (digest)', $afterMissingMode === $beforeMode, "before={$beforeMode} after={$afterMissingMode}");
qa_http_check('Eksik CSRF kaydetmez (pref)', $afterMissingPref === $beforePref, "before={$beforePref} after={$afterMissingPref}");

$resInvalidCsrf = $client->request('POST', 'modules/notifications/preferences.php', [
    'csrf_token' => 'invalid-csrf-token',
    'quiet_start' => '1',
    'quiet_end' => '2',
    'digest_mode' => 'daily',
    'pref' => ['ticket.created' => '1'],
], true);
qa_http_check('Geçersiz CSRF reddedilir', stripos($resInvalidCsrf['body'], 'Güvenlik doğrulaması başarısız') !== false, "status={$resInvalidCsrf['status']}");
$afterInvalidMode = (string)$pdo->query("SELECT digest_mode FROM users WHERE id = {$userId}")->fetchColumn();
$afterInvalidMode = $afterInvalidMode ?: 'none';
$afterInvalidPref = (int)$pdo->query("SELECT COUNT(*) FROM notification_preferences WHERE user_id = {$userId} AND enabled = 1")->fetchColumn();
qa_http_check('Geçersiz CSRF kaydetmez (digest)', $afterInvalidMode === $beforeMode, "before={$beforeMode} after={$afterInvalidMode}");
qa_http_check('Geçersiz CSRF kaydetmez (pref)', $afterInvalidPref === $beforePref, "before={$beforePref} after={$afterInvalidPref}");

// Cleanup
qa_http_cleanup($pdo);

echo "\n=== SONUÇ ===\n";
echo "Geçen: {$results['pass']}\n";
echo "Başarısız: {$results['fail']}\n";
if ($results['fail'] > 0) {
    foreach ($results['failures'] as $f) echo "  - {$f}\n";
    exit(1);
}
exit(0);

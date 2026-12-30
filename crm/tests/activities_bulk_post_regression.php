<?php
/**
 * Proars CRM - Aktivite toplu POST uç noktası doğrulama regresyon testi
 *
 * Kapsam:
 *  - view rolü toplu POST isteğinde 403 alır, aktivite değişmez.
 *  - Eksik veya geçersiz CSRF jetonu 302 ile reddedilir, aktivite değişmez.
 *  - Geçersiz bulk_status değeri 302 ile reddedilir, aktivite değişmez.
 *  - GET isteği 405 Method not allowed döner.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/activities_bulk_post_regression.php
 *   php crm/tests/run_regression.php activities_bulk_post
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/qa_bootstrap.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$cleanupErrors = [];

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

if (!qa_http_probe($baseUrl . 'index.php')) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    $makeUser = static function (string $label, string $access) use ($pdo, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_act_bulk_post_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'user', 1, NOW(), NOW())")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Aktivite Toplu POST {$label}"]);
        $userId = (int)$pdo->lastInsertId();
        $createdUserIds[] = $userId;
        $createdUsernames[] = $username;
        $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)')
            ->execute([$userId, 'crm.activities', $access]);
        return ['id' => $userId, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (string $title, int $ownerId) use ($pdo, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-BULK-POST-' . strtoupper($suffix);
        $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, CURDATE(), 'pending', NOW(), NOW())")
            ->execute([$activityNo, $title, $ownerId]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $manageUser = $makeUser('manage', 'manage');
    $viewUser = $makeUser('view', 'view');
    $activityId = $insertActivity("QA Toplu POST {$suffix}", (int)$manageUser['id']);

    $activityState = static function () use ($pdo, $activityId): array {
        $stmt = $pdo->prepare('SELECT status, deleted_at FROM activities WHERE id = ? LIMIT 1');
        $stmt->execute([$activityId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $isStillPending = static function () use ($activityState): bool {
        $row = $activityState();
        return ($row['status'] ?? '') === 'pending' && empty($row['deleted_at']);
    };
    $redirectPath = static function (array $response): string {
        return (string)(parse_url((string)($response['location'] ?? ''), PHP_URL_PATH) ?: '');
    };

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    // view rolü: geçerli jetonla bile toplu yazma yapamaz.
    $viewForm = $httpView->request('GET', 'change_password.php');
    $viewCsrf = $httpView->csrf($viewForm['body']);
    $viewPost = $httpView->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $viewCsrf,
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'completed',
        'ids' => [$activityId],
    ]);
    qa_http_check('view kullanıcı toplu POST isteğinde 403 alır ve aktivite değişmez',
        $viewForm['status'] === 200
        && $viewCsrf !== ''
        && $viewPost['status'] === 403
        && str_contains($viewPost['body'], 'Yetkisiz Erişim')
        && $isStillPending(),
        'form=' . $viewForm['status'] . ' durum=' . $viewPost['status']);

    $manageCsrf = static function () use ($httpManage): string {
        $page = $httpManage->request('GET', 'modules/activities/index.php');
        return $httpManage->csrf($page['body']);
    };

    // Eksik CSRF jetonu.
    $noCsrf = $httpManage->request('POST', 'modules/activities/save.php', [
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'completed',
        'ids' => [$activityId],
    ]);
    qa_http_check('Eksik CSRF jetonuyla toplu POST reddedilir ve aktivite değişmez',
        $noCsrf['status'] === 302
        && str_ends_with($redirectPath($noCsrf), '/modules/activities/index.php')
        && $isStillPending(),
        'durum=' . $noCsrf['status'] . ' konum=' . ($noCsrf['location'] ?? ''));

    // Geçersiz CSRF jetonu.
    $invalidCsrf = $httpManage->request('POST', 'modules/activities/save.php', [
        'csrf_token' => 'invalid-' . $suffix,
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'completed',
        'ids' => [$activityId],
    ]);
    qa_http_check('Geçersiz CSRF jetonuyla toplu POST reddedilir ve aktivite değişmez',
        $invalidCsrf['status'] === 302
        && str_ends_with($redirectPath($invalidCsrf), '/modules/activities/index.php')
        && $isStillPending(),
        'durum=' . $invalidCsrf['status'] . ' konum=' . ($invalidCsrf['location'] ?? ''));

    // Bilinmeyen toplu durum değeri.
    $invalidStatus = $httpManage->request('POST', 'modules/activities/save.php', [
        'csrf_token' => $manageCsrf(),
        'module' => 'activities',
        'action' => 'bulk',
        'bulk_status' => 'invalid_status',
        'ids' => [$activityId],
    ]);
    qa_http_check('Geçersiz bulk_status değeri reddedilir ve aktivite değişmez',
        $invalidStatus['status'] === 302
        && str_ends_with($redirectPath($invalidStatus), '/modules/activities/index.php')
        && $isStillPending(),
        'durum=' . $invalidStatus['status'] . ' konum=' . ($invalidStatus['location'] ?? ''));

    // GET yazma ucuna kabul edilmez.
    $getPost = $httpManage->request('GET', 'modules/activities/save.php');
    qa_http_check('Toplu kaydetme uç noktası GET isteğini 405 ile reddeder',
        $getPost['status'] === 405 && str_contains($getPost['body'], 'Method not allowed'),
        'durum=' . $getPost['status']);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    qa_http_cleanup($pdo);
}

// Temizlik doğrulaması
$left = 0;
$leftChecks = [];
if ($createdActivityIds) {
    $leftChecks[] = ['activities', 'id IN (' . qa_http_in_list($createdActivityIds) . ')', $createdActivityIds];
}
if ($createdUserIds) {
    $userIn = qa_http_in_list($createdUserIds);
    $leftChecks[] = ['users', "id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['user_module_permissions', "user_id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['audit_log', "user_id IN ($userIn)", $createdUserIds];
}
foreach ($leftChecks as [$table, $where, $params]) {
    $left += qa_http_count($pdo, "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
}
$cookieLeft = count(array_filter($cookieFiles, 'is_file'));
qa_http_check('Geçici QA verileri, çerezler ve temizlik hatası kalmadı',
    $left === 0 && $cookieLeft === 0 && $cleanupErrors === [],
    'kalan kayıt=' . $left . ' çerez=' . $cookieLeft . ' hata=' . implode('; ', array_slice($cleanupErrors, 0, 3)));

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);

<?php
/**
 * Proars CRM - Aktivite toplu işlem arayüzü HTTP regresyon testi
 *
 * Kapsam:
 *  - manage kullanıcı aktiviteler listesinde save.php ile uyumlu toplu işlem formunu görür.
 *  - manage kullanıcı tümünü seç kutusunu ve satır seçim kutularını görür.
 *  - view kullanıcı toplu işlem formunu ve seçim kutularını görmez.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/activities_bulk_ui_regression.php
 *   php crm/tests/run_regression.php activities_bulk_ui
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
        $username = "qa_act_bulk_ui_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
            VALUES (?, ?, ?, ?, 'user', 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Aktivite Toplu UI {$label}"]);
        $userId = (int)$pdo->lastInsertId();
        $createdUserIds[] = $userId;
        $createdUsernames[] = $username;
        $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)')
            ->execute([$userId, 'crm.activities', $access]);
        return ['id' => $userId, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (string $title, int $ownerId, int $slot) use ($pdo, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-UI-' . strtoupper($suffix) . '-' . $slot;
        $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, '1900-01-01', 'pending', NOW(), NOW())")
            ->execute([$activityNo, $title, $ownerId]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $manageUser = $makeUser('manage', 'manage');
    $viewUser = $makeUser('view', 'view');
    $title1 = "QA Toplu UI Bir {$suffix}";
    $title2 = "QA Toplu UI Iki {$suffix}";
    $id1 = $insertActivity($title1, (int)$manageUser['id'], 1);
    $id2 = $insertActivity($title2, (int)$manageUser['id'], 2);

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    $page = $httpManage->request('GET', 'modules/activities/index.php');
    $body = $page['body'];

    $formTag = '';
    $formBody = '';
    if (preg_match('/<form\b[^>]*id="activitiesBulkForm"[^>]*>(.*?)<\/form>/is', $body, $match)) {
        $formTag = explode('>', $match[0], 2)[0] . '>';
        $formBody = $match[1];
    }
    $statusOptions = [];
    if (preg_match('/<select\b[^>]*name="bulk_status"[^>]*>(.*?)<\/select>/is', $formBody, $selectMatch)) {
        preg_match_all('/<option\b[^>]*value="([^"]*)"/i', $selectMatch[1], $optionMatches);
        $statusOptions = $optionMatches[1];
        sort($statusOptions);
    }
    // save.php accepts module=activities, action=bulk, a CSRF token, ids[], and
    // bulk_status in pending|completed|cancelled.
    qa_http_check('manage kullanıcı listesinde toplu işlem formu save.php sözleşmesine uyar',
        $page['status'] === 200
        && str_contains($body, $title1)
        && $formTag !== ''
        && preg_match('/\bmethod="post"/i', $formTag) === 1
        && preg_match('/\baction="[^"]*modules\/activities\/save\.php"/i', $formTag) === 1
        && preg_match('/<input\b[^>]*name="module"[^>]*value="activities"/i', $formBody) === 1
        && preg_match('/<input\b[^>]*name="action"[^>]*value="bulk"/i', $formBody) === 1
        && preg_match('/<input\b[^>]*name="csrf_token"[^>]*value="[^"]+"/i', $formBody) === 1
        && $statusOptions === ['cancelled', 'completed', 'pending'],
        'durum=' . $page['status'] . ' ' . $formTag . ' options=' . implode(',', $statusOptions));

    $selectAllTag = '';
    if (preg_match('/<input\b[^>]*id="activitiesSelectAll"[^>]*>/i', $body, $selectAllMatch)) {
        $selectAllTag = $selectAllMatch[0];
    }
    $rowTags = [];
    if (preg_match_all('/<input\b[^>]*name="ids\[\]"[^>]*>/i', $body, $rowMatches)) {
        foreach ($rowMatches[0] as $tag) {
            if (preg_match('/\bvalue="(\d+)"/i', $tag, $valueMatch)) {
                $rowTags[(int)$valueMatch[1]] = $tag;
            }
        }
    }
    $rowWired = static function (int $id) use ($rowTags): bool {
        $tag = $rowTags[$id] ?? '';
        return $tag !== ''
            && preg_match('/\bform="activitiesBulkForm"/i', $tag) === 1
            && str_contains($tag, 'activity-select');
    };
    qa_http_check('manage kullanıcı toplu seçim kutularını görür ve satırlar forma bağlıdır',
        $selectAllTag !== ''
        && preg_match('/\btype="checkbox"/i', $selectAllTag) === 1
        && $rowWired($id1) && $rowWired($id2),
        json_encode(array_keys($rowTags)));

    $viewPage = $httpView->request('GET', 'modules/activities/index.php');
    $viewBody = $viewPage['body'];
    qa_http_check('view kullanıcı toplu formu ve seçim kutularını görmez',
        $viewPage['status'] === 200
        && str_contains($viewBody, $title1)
        && !str_contains($viewBody, 'id="activitiesBulkForm"')
        && !str_contains($viewBody, 'id="activitiesSelectAll"')
        && !str_contains($viewBody, 'name="ids[]"'),
        'durum=' . $viewPage['status']);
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
if ($createdUsernames) {
    $leftChecks[] = ['login_attempts', 'username IN (' . qa_http_in_list($createdUsernames) . ')', $createdUsernames];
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

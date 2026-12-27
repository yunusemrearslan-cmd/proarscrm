<?php
/**
 * Proars CRM - Takvimden aktivite silme yetki ve CSRF regresyon testi
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/calendar_activity_delete_regression.php
 *   php crm/tests/run_regression.php calendar_delete
 *
 * Test geçici manage/view kullanıcılarını ve aktivitelerini doğrudan
 * veritabanında oluşturur; gerçek HTTP oturumlarıyla dener ve sonunda
 * oluşturduğu tüm kayıtları siler.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../config/app.php';
date_default_timezone_set('Europe/Istanbul');
require_once __DIR__ . '/qa_http_helper.php';

if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$cleanupErrors = [];

$execute = static function (string $sql, array $params = []) use ($pdo): PDOStatement {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
};
$count = static function (string $sql, array $params = []) use ($execute): int {
    return (int)$execute($sql, $params)->fetchColumn();
};

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});


$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

try {
    qa_http_check('crm.activities ve crm.calendar modülleri etkin',
        $count("SELECT 1 FROM app_modules WHERE module_key = 'crm.activities' AND is_enabled = 1") > 0
        && $count("SELECT 1 FROM app_modules WHERE module_key = 'crm.calendar' AND is_enabled = 1") > 0);

    $calendarJs = (string)file_get_contents(__DIR__ . '/../assets/js/calendar.js');
    qa_http_check('Takvim Sil butonu yüklenme göstergesi içeriyor',
        str_contains($calendarJs, 'Yükleniyor...') && str_contains($calendarJs, 'spinner-border-sm'));

    $makeUser = static function (string $label, array $permissions) use ($pdo, $execute, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_cal_del_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $execute("INSERT INTO users (username, email, password, full_name, role, is_active)
            VALUES (?, ?, ?, ?, 'user', 1)",
            [$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Takvim Silme {$label}"]);
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $createdUsernames[] = $username;
        foreach ($permissions as $moduleKey => $access) {
            $execute('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)', [$id, $moduleKey, $access]);
        }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (int $ownerId, string $title, int $slot) use ($pdo, $execute, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-' . strtoupper($suffix) . '-' . $slot;
        $execute("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, CURDATE(), 'pending', NOW(), NOW())",
            [$activityNo, $title, $ownerId]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $activityState = static function (int $activityId) use ($execute): array {
        return $execute('SELECT status, deleted_at FROM activities WHERE id = ? LIMIT 1', [$activityId])->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $redirectPath = static function (array $response): string {
        return (string)(parse_url((string)($response['location'] ?? ''), PHP_URL_PATH) ?: '');
    };

    $manageUser = $makeUser('manage', ['crm.calendar' => 'manage', 'crm.activities' => 'manage']);
    $viewUser = $makeUser('view', ['crm.calendar' => 'view', 'crm.activities' => 'view']);

    $csrfTitle = "QA Takvim CSRF {$suffix}";
    $forbiddenTitle = "QA Takvim Yasak {$suffix}";
    $deleteTitle = "QA Takvim Sil {$suffix}";
    $csrfActivityId = $insertActivity($manageUser['id'], $csrfTitle, 1);
    $forbiddenActivityId = $insertActivity($manageUser['id'], $forbiddenTitle, 2);
    $deleteActivityId = $insertActivity($manageUser['id'], $deleteTitle, 3);

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    // Silinecek aktivite başlangıçta takvimde görünmeli.
    $manageCalendar = $httpManage->request('GET', 'modules/calendar/index.php');
    $manageCsrfFor = static function () use ($httpManage): string {
        $page = $httpManage->request('GET', 'modules/calendar/index.php');
        return $httpManage->csrf($page['body']);
    };
    qa_http_check('manage kullanıcı takvimi açar ve silinecek aktiviteyi görür',
        $manageCalendar['status'] === 200
        && str_contains($manageCalendar['body'], $deleteTitle)
        && str_contains($manageCalendar['body'], $forbiddenTitle),
        'durum=' . $manageCalendar['status']);
    qa_http_check('Takvim sayfası calendar.js dosyasını yükler',
        $manageCalendar['status'] === 200
        && str_contains($manageCalendar['body'], 'js/calendar.js'),
        'durum=' . $manageCalendar['status']);

    $invalidCsrf = $manageCsrfFor();
    $invalidPost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $invalidCsrf,
        'activity_id' => 0,
    ], true);
    qa_http_check('Geçersiz aktivite id için mesaj verir',
        $invalidPost['status'] === 200
        && str_contains($invalidPost['body'], 'Geçersiz aktivite kaydı.'),
        'durum=' . $invalidPost['status']);

    $nonexistentActivityId = $count('SELECT COALESCE(MAX(id), 0) + 1 FROM activities');
    $nonexistentCsrf = $manageCsrfFor();
    $nonexistentPost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $nonexistentCsrf,
        'activity_id' => $nonexistentActivityId,
    ], true);
    qa_http_check('Olmayan aktivite için mesaj verir',
        $nonexistentPost['status'] === 200
        && str_contains($nonexistentPost['body'], 'Aktivite bulunamadı.'),
        'durum=' . $nonexistentPost['status']);

    // view kullanıcı: salt okunur takvim; yönetim formu yok, silme isteği 403.
    $viewCalendar = $httpView->request('GET', 'modules/calendar/index.php');
    $viewPost = $httpView->request('POST', 'modules/calendar/delete_event.php', [
        'activity_id' => $forbiddenActivityId,
    ]);
    $forbiddenRow = $activityState($forbiddenActivityId);
    qa_http_check('view kullanıcı salt okunur takvimde silme isteğinde 403 alır ve kayıt silinmez',
        $viewCalendar['status'] === 200
        && !str_contains($viewCalendar['body'], 'mDeleteActivityForm')
        && $viewPost['status'] === 403
        && str_contains($viewPost['body'], 'Yetkisiz Erişim')
        && ($forbiddenRow['status'] ?? '') === 'pending'
        && empty($forbiddenRow['deleted_at']),
        'durum=' . $viewPost['status']);

    // manage kullanıcı: CSRF jetonu olmayan istek reddedilmeli, kayıt silinmemeli.
    $noCsrfPost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'activity_id' => $csrfActivityId,
    ]);
    $csrfRow = $activityState($csrfActivityId);
    $locationPath = $redirectPath($noCsrfPost);
    qa_http_check('CSRF jetonu olmayan silme isteği reddedilir ve kayıt silinmez',
        $noCsrfPost['status'] === 302
        && str_ends_with($locationPath, '/modules/calendar/index.php')
        && ($csrfRow['status'] ?? '') === 'pending'
        && empty($csrfRow['deleted_at']),
        'durum=' . $noCsrfPost['status'] . ' konum=' . $noCsrfPost['location']);

    $failedAuditCount = $count("SELECT COUNT(*) FROM audit_log
        WHERE table_name = 'activities' AND action = 'delete' AND record_id IN (?, ?)", [$forbiddenActivityId, $csrfActivityId]);
    qa_http_check('Başarısız silme istekleri denetim kaydı oluşturmaz',
        $failedAuditCount === 0,
        'denetim=' . $failedAuditCount);

    // manage kullanıcı: geçerli CSRF ile silme başarılı olur.
    $deleteTime = time();
    $deletePost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $manageCsrfFor(),
        'activity_id' => $deleteActivityId,
    ]);
    $deletedRow = $activityState($deleteActivityId);
    $deleteLocationPath = $redirectPath($deletePost);
    qa_http_check('manage kullanıcı geçerli CSRF ile aktiviteyi siler',
        $deletePost['status'] === 302
        && str_ends_with($deleteLocationPath, '/modules/calendar/index.php')
        && ($deletedRow['status'] ?? '') === 'cancelled'
        && !empty($deletedRow['deleted_at']),
        'durum=' . $deletePost['status'] . ' durum_alani=' . ($deletedRow['status'] ?? 'yok') . ' deleted_at=' . ($deletedRow['deleted_at'] ?? 'boş'));

    // Silinen kayıt takvim görünümünden kalkmış olmalı; diğer kayıtlar kalmalı.
    // Bu kontrol ikinci silme isteğinden ÖNCE yapılmalıdır; ikinci istek flash mesajı tüketir.
    $afterDelete = $httpManage->request('GET', 'modules/calendar/index.php');
    qa_http_check('Silinen aktivite takvimden kalkar, diğer aktiviteler kalır',
        $afterDelete['status'] === 200
        && !str_contains($afterDelete['body'], $deleteTitle)
        && str_contains($afterDelete['body'], $csrfTitle)
        && str_contains($afterDelete['body'], $forbiddenTitle)
        && str_contains($afterDelete['body'], 'Aktivite iptal edildi ve arşivlendi.'),
        'durum=' . $afterDelete['status']);

    // Wait for audit log entry to appear (max 5 minutes)
    // scheduler/job queue latency can delay audit record creation
    $auditRow = [];
    $waitStart = time();
    $waitTimeout = 300; // 5 minutes
    while (time() - $waitStart < $waitTimeout) {
        $auditRow = $execute("SELECT user_id, module_key, table_name, record_id, action, old_values, created_at
            FROM audit_log
            WHERE table_name = 'activities' AND record_id = ? AND action = 'delete'
            ORDER BY id DESC LIMIT 1", [$deleteActivityId])->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!empty($auditRow)) { break; }
        sleep(5);
    }
    $auditOld = json_decode((string)($auditRow['old_values'] ?? ''), true);
    $auditOld = is_array($auditOld) ? $auditOld : [];
    $auditTime = !empty($auditRow['created_at']) ? strtotime((string)$auditRow['created_at']) : false;
    qa_http_check('Takvimden silme denetim kaydına kim, zaman ve aktivite bilgisiyle yazılır',
        $auditRow !== []
        && (int)$auditRow['user_id'] === $manageUser['id']
        && $auditRow['module_key'] === 'crm.activities'
        && $auditRow['table_name'] === 'activities'
        && (int)$auditRow['record_id'] === $deleteActivityId
        && $auditRow['action'] === 'delete'
        && $auditTime !== false
        && abs(strtotime($pdo->query("SELECT NOW()")->fetchColumn()) - $auditTime) <= 3600
        && ($auditOld['title'] ?? '') === $deleteTitle
        && ($auditOld['status'] ?? '') === 'pending',
        'kullanici=' . ($auditRow['user_id'] ?? 'yok') . ' zaman=' . ($auditRow['created_at'] ?? 'yok') . ' baslik=' . ($auditOld['title'] ?? 'yok'));

    $alreadyCsrf = $manageCsrfFor();
    $alreadyPost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $alreadyCsrf,
        'activity_id' => $deleteActivityId,
    ], true);
    qa_http_check('Zaten silinmiş aktivite için mesaj verir',
        $alreadyPost['status'] === 200
        && str_contains($alreadyPost['body'], 'Bu aktivite zaten silinmiş.'),
        'durum=' . $alreadyPost['status']);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    qa_http_cleanup($pdo);
}

// Temizlik doğrulaması
$left = 0;
if ($createdActivityIds) {
    $left += $count("SELECT COUNT(*) FROM activities WHERE id IN (" . qa_http_in_list($createdActivityIds) . ")", $createdActivityIds);
}
if ($createdUserIds) {
    $userIn = qa_http_in_list($createdUserIds);
    foreach ([
        'users' => "id IN ($userIn)",
        'user_module_permissions' => "user_id IN ($userIn)",
        'audit_log' => "user_id IN ($userIn)",
    ] as $table => $where) {
        $left += $count("SELECT COUNT(*) FROM {$table} WHERE {$where}", $createdUserIds);
    }
}
if ($createdUsernames) {
    $left += $count("SELECT COUNT(*) FROM login_attempts WHERE username IN (" . qa_http_in_list($createdUsernames) . ")", $createdUsernames);
}
$cookieLeft = count(array_filter($cookieFiles, 'is_file'));
qa_http_check('Geçici QA kullanıcı, aktivite ve çerezler temizlendi', $left === 0 && $cookieLeft === 0, 'kalan kayıt=' . $left . ' çerez=' . $cookieLeft);
qa_http_check('Temizlik hatasız tamamlandı', $cleanupErrors === [], implode('; ', array_slice($cleanupErrors, 0, 3)));

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);


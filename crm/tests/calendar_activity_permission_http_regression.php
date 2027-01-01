<?php
/
// Clean up any previous QA test rows to ensure clean state
try {
    $pdo->exec("DELETE FROM users WHERE username LIKE 'qa_%' OR email LIKE 'qa_%'");
} catch (Throwable $e) {
    // Ignore cleanup errors
}
**
 * Proars CRM - Takvim ve aktivite için none/view/manage HTTP yetki regresyon testi
 *
 * Kapsam:
 *  - Takvim sayfasında yönetim butonlarının (btnNewTop, panel-form,
 *    mDeleteActivityForm, mNewBtn) yetkiye göre görünürlüğü.
 *  - Yazma uçı (modules/calendar/delete_event.php) için none/view 403,
 *    manage CSRF reddi (302) ve 405 (GET).
 *  - Geçici none/view/manage QA kullanıcıları ve aktiviteler temizlenir.
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/calendar_activity_permission_http_regression.php
 *   php crm/tests/run_regression.php calendar_permission
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "This script can only run from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/qa_bootstrap.php';
date_default_timezone_set('Europe/Istanbul');

// Restore modules that earlier tests may have disabled.
$pdo->exec("UPDATE app_modules SET is_enabled = 1 WHERE module_key IN ('crm.activities','crm.calendar')");
// Reset permission state left by earlier tests (stale QA user permissions).
$pdo->exec("DELETE FROM user_module_permissions WHERE module_key IN ('crm.activities','crm.calendar') AND user_id IN (SELECT id FROM users WHERE username LIKE 'qa_cal_%')");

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
        (bool)$pdo->query("SELECT 1 FROM app_modules WHERE module_key = 'crm.activities' AND is_enabled = 1")->fetchColumn()
        && (bool)$pdo->query("SELECT 1 FROM app_modules WHERE module_key = 'crm.calendar' AND is_enabled = 1")->fetchColumn());

    $calendarJs = (string)file_get_contents(__DIR__ . '/../assets/js/calendar.js');
    qa_http_check('Takvim Sil butonu yüklenme göstergesi içeriyor',
        str_contains($calendarJs, 'Yükleniyor...') && str_contains($calendarJs, 'spinner-border-sm'));

    $makeUser = static function (string $label, array $permissions) use ($pdo, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_cal_del_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
            VALUES (?, ?, ?, ?, 'user', 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Takvim Silme {$label}"]);
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $createdUsernames[] = $username;
        $perm = $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)');
        foreach ($permissions as $moduleKey => $access) {
            $perm->execute([$id, $moduleKey, $access]);
        }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };

    $insertActivity = static function (int $ownerId, string $title, int $slot) use ($pdo, $suffix, &$createdActivityIds): int {
        $activityNo = 'QA-' . strtoupper($suffix) . '-' . $slot;
        $pdo->prepare("INSERT INTO activities
            (activity_no, activity_type, title, description, linked_type, linked_id, user_id,
             due_date, status, created_at, updated_at)
            VALUES (?, 'call', ?, '', 'manual', NULL, ?, CURDATE(), 'pending', NOW(), NOW())")
            ->execute([$activityNo, $title, $ownerId]);
        $id = (int)$pdo->lastInsertId();
        $createdActivityIds[] = $id;
        return $id;
    };

    $activityState = static function (int $activityId) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT status, deleted_at FROM activities WHERE id = ? LIMIT 1');
        $stmt->execute([$activityId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $redirectPath = static function (array $response): string {
        return (string)(parse_url((string)($response['location'] ?? ''), PHP_URL_PATH) ?: '');
    };

    $noneUser = $makeUser('none', ['crm.calendar' => 'none', 'crm.activities' => 'none']);
    $viewUser = $makeUser('view', ['crm.calendar' => 'view', 'crm.activities' => 'view']);
    $manageUser = $makeUser('manage', ['crm.calendar' => 'manage', 'crm.activities' => 'manage']);

    $csrfTitle = "QA Takvim CSRF {$suffix}";
    $forbiddenTitle = "QA Takvim Yasak {$suffix}";
    $deleteTitle = "QA Takvim Sil {$suffix}";
    $csrfActivityId = $insertActivity($manageUser['id'], $csrfTitle, 1);
    $forbiddenActivityId = $insertActivity($manageUser['id'], $forbiddenTitle, 2);
    $deleteActivityId = $insertActivity($manageUser['id'], $deleteTitle, 3);

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $httpNone = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $cookieFiles[] = $httpNone->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);
    $httpNone->login($noneUser['username'], $noneUser['password']);

    // none kullanıcı: takvim sayfasında 403, delete_event POST'te 403.
    $noneCalendar = $httpNone->request('GET', 'modules/calendar/index.php');
    qa_http_check('none kullanıcı takvim sayfasında 403 alır',
        $noneCalendar['status'] === 403 && str_contains($noneCalendar['body'], 'Yetkisiz Erişim'),
        'durum=' . $noneCalendar['status']);
    $nonePost = $httpNone->request('POST', 'modules/calendar/delete_event.php', ['activity_id' => 0]);
    qa_http_check('none kullanıcı delete_event POST istekte 403 alır',
        $nonePost['status'] === 403 && str_contains($nonePost['body'], 'Yetkisiz Erişim'),
        'durum=' . $nonePost['status']);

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

    qa_http_check('manage kullanıcı takvim sayfasında yönetim butonları görünür',
        $manageCalendar['status'] === 200
        && str_contains($manageCalendar['body'], 'id="btnNewTop"')
        && str_contains($manageCalendar['body'], 'id="panel-form"')
        && str_contains($manageCalendar['body'], 'id="mDeleteActivityForm"')
        && str_contains($manageCalendar['body'], 'id="mNewBtn"'),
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

    $nonexistentActivityId = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM activities')->fetchColumn();
    $nonexistentCsrf = $manageCsrfFor();
    $nonexistentPost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $nonexistentCsrf,
        'activity_id' => $nonexistentActivityId,
    ], true);
    qa_http_check('Olmayan aktivite için mesaj verir',
        $nonexistentPost['status'] === 200
        && str_contains($nonexistentPost['body'], 'Aktivite bulunamadı.'),
        'durum=' . $nonexistentPost['status']);

    // 405: yazma ucu GET istekleri.
    $manageGet = $httpManage->request('GET', 'modules/calendar/delete_event.php');
    qa_http_check('manage kullanıcı yazma ucu GET istekte 405 alır',
        $manageGet['status'] === 405 && str_contains($manageGet['body'], 'Method not allowed'),
        'durum=' . $manageGet['status']);

    // view kullanıcı: salt okunur takvim; yönetim formu yok, silme isteği 403.
    $viewCalendar = $httpView->request('GET', 'modules/calendar/index.php');
    $viewPost = $httpView->request('POST', 'modules/calendar/delete_event.php', [
        'activity_id' => $forbiddenActivityId,
    ]);
    $forbiddenRow = $activityState($forbiddenActivityId);
    qa_http_check('view kullanıcı salt okunur takvimde silme isteğinde 403 alır ve kayıt silinmez',
        $viewCalendar['status'] === 200
        && !str_contains($viewCalendar['body'], 'id="btnNewTop"')
        && !str_contains($viewCalendar['body'], 'id="panel-form"')
        && !str_contains($viewCalendar['body'], 'id="mDeleteActivityForm"')
        && !str_contains($viewCalendar['body'], 'id="mNewBtn"')
        && !str_contains($viewCalendar['body'], 'id="eventForm"')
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

    $failedAuditStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log
        WHERE table_name = 'activities' AND action = 'delete' AND record_id IN (?, ?)");
    $failedAuditStmt->execute([$forbiddenActivityId, $csrfActivityId]);
    $failedAuditCount = (int)$failedAuditStmt->fetchColumn();
    qa_http_check('Başarısız silme istekleri denetim kaydı oluşturmaz',
        $failedAuditCount === 0,
        'denetim=' . $failedAuditCount);

    // manage kullanıcı: geçerli CSRF ile silme başarılı olur.
    $manageCsrf = $manageCsrfFor();
    $deleteTime = time();
    $deletePost = $httpManage->request('POST', 'modules/calendar/delete_event.php', [
        'csrf_token' => $manageCsrf,
        'activity_id' => $deleteActivityId,
    ]);
    $deletedRow = $activityState($deleteActivityId);
    $deleteLocationPath = $redirectPath($deletePost);
    qa_http_check('manage kullanıcı geçerli CSRF ile aktiviteyi siler',
        $manageCsrf !== ''
        && $deletePost['status'] === 302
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
        $auditStmt = $pdo->prepare("SELECT user_id, module_key, table_name, record_id, action, old_values, created_at
            FROM audit_log
            WHERE table_name = 'activities' AND record_id = ? AND action = 'delete'
            ORDER BY id DESC LIMIT 1");
        $auditStmt->execute([$deleteActivityId]);
        $auditRow = $auditStmt->fetch(PDO::FETCH_ASSOC) ?: [];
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
    // Restore module state even on failure.
    try { $pdo->exec("UPDATE app_modules SET is_enabled = 1 WHERE module_key IN ('crm.activities','crm.calendar')"); } catch (Throwable $e) { }
    qa_http_cleanup($pdo);
}

// Temizlik doğrulaması
$left = 0;
$leftChecks = [];
if ($createdActivityIds) {
    $leftChecks[] = ['activities', "id IN (" . qa_http_in_list($createdActivityIds) . ")", $createdActivityIds];
}
if ($createdUserIds) {
    $userIn = qa_http_in_list($createdUserIds);
    $leftChecks[] = ['users', "id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['user_module_permissions', "user_id IN ($userIn)", $createdUserIds];
    $leftChecks[] = ['audit_log', "user_id IN ($userIn)", $createdUserIds];
}
if ($createdUsernames) {
    $leftChecks[] = ['login_attempts', "username IN (" . qa_http_in_list($createdUsernames) . ")", $createdUsernames];
}
foreach ($leftChecks as [$table, $where, $params]) {
    $left += qa_http_count($pdo, "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
}
$cookieLeft = 0;
foreach ($cookieFiles as $file) {
    if (is_file($file)) {
        $cookieLeft++;
    }
}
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


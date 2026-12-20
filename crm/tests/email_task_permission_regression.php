<?php
/**
 * Proars CRM - E-posta modülünden görev oluşturma yetkisi HTTP regresyon testi
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/email_task_permission_regression.php
 *   php crm/tests/run_regression.php email_task
 *   php crm/tests/run_regression.php email
 *
 * Test geçici manage/view kullanıcılarını, maillerini ve görevlerini doğrudan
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

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

function email_task_insert_message(PDO $pdo, int $userId, string $subject): int
{
    $body = 'QA görev testi gövdesi: ' . $subject;
    $stmt = $pdo->prepare("INSERT INTO mail_messages
        (account_id, user_id, folder, direction, from_name, from_email, to_emails, subject, body_text, body_html, snippet,
         has_attachments, is_read, send_status, received_at, created_at, updated_at)
        VALUES (NULL, ?, 'inbox', 'in', 'QA Gönderen', 'qa-gorev-gonderen@example.invalid', 'qa-alici@example.invalid',
                ?, ?, ?, ?, 0, 0, 'none', NOW(), NOW(), NOW())");
    $stmt->execute([$userId, $subject, $body, '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>', mb_substr($body, 0, 200)]);
    return (int)$pdo->lastInsertId();
}

try {
    $probe = curl_init($baseUrl . 'index.php');
    curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
    $probeBody = curl_exec($probe);
    $probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
    curl_close($probe);
    if ($probeBody === false || $probeCode === 0) {
        fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
        exit(2);
    }

    qa_http_check('crm.email ve crm.activities modülleri etkin',
        (bool)$pdo->query("SELECT 1 FROM app_modules WHERE module_key = 'crm.email' AND is_enabled = 1")->fetchColumn()
        && (bool)$pdo->query("SELECT 1 FROM app_modules WHERE module_key = 'crm.activities' AND is_enabled = 1")->fetchColumn());

    $makeUser = static function (string $label, array $permissions) use ($pdo, $suffix, &$createdUserIds, &$createdUsernames): array {
        $username = "qa_mail_task_{$label}_{$suffix}";
        $password = 'Qa!' . bin2hex(random_bytes(8));
        $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
            VALUES (?, ?, ?, ?, 'user', 1)")
            ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Mail Görev {$label}"]);
        $id = (int)$pdo->lastInsertId();
        $createdUserIds[] = $id;
        $createdUsernames[] = $username;
        $perm = $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE access = VALUES(access)");
        foreach ($permissions as $moduleKey => $access) {
            $perm->execute([$id, $moduleKey, $access]);
        }
        return ['id' => $id, 'username' => $username, 'password' => $password];
    };

    $coreView = ['crm.customers' => 'view', 'crm.quotes' => 'view'];
    $manageUser = $makeUser('manage', ['crm.email' => 'view', 'crm.activities' => 'manage'] + $coreView);
    $viewUser = $makeUser('view', ['crm.email' => 'view', 'crm.activities' => 'view'] + $coreView);

    $msgManage = email_task_insert_message($pdo, $manageUser['id'], "QA-GOREV-MAIL-MANAGE-{$suffix}");
    $msgView = email_task_insert_message($pdo, $viewUser['id'], "QA-GOREV-MAIL-VIEW-{$suffix}");

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    // --- Manage kullanıcı: kart görünür, görev oluşturur ---
    $manageView = $httpManage->request('GET', "modules/email/view.php?id={$msgManage}");
    qa_http_check('crm.activities manage kullanıcı mailde görev kartını ve butonunu görür',
        $manageView['status'] === 200
        && str_contains($manageView['body'], "QA-GOREV-MAIL-MANAGE-{$suffix}")
        && str_contains($manageView['body'], 'Mailden Aksiyon Oluştur')
        && str_contains($manageView['body'], 'Görev oluştur')
        && str_contains($manageView['body'], "modules/email/action.php?message_id={$msgManage}&kind=task"),
        'durum=' . $manageView['status']);

    $manageForm = $httpManage->request('GET', "modules/email/action.php?message_id={$msgManage}&kind=task");
    $manageCsrf = $httpManage->csrf($manageForm['body']);
    qa_http_check('crm.activities manage kullanıcı görev formunu açar',
        $manageForm['status'] === 200
        && $manageCsrf !== ''
        && str_contains($manageForm['body'], 'create_action')
        && str_contains($manageForm['body'], 'Görev Bilgileri'),
        'durum=' . $manageForm['status'] . ' csrf=' . ($manageCsrf !== '' ? 'var' : 'yok'));

    $taskTitle = "QA-GOREV-MANAGE-{$suffix}";
    $managePost = $httpManage->request('POST', 'modules/email/action.php', [
        'csrf_token' => $manageCsrf,
        'action' => 'create_action',
        'message_id' => $msgManage,
        'kind' => 'task',
        'title' => $taskTitle,
        'description' => 'QA görev açıklaması',
        'due_date' => date('Y-m-d'),
    ]);
    $taskStmt = $pdo->prepare('SELECT id, activity_type, user_id, status, deleted_at FROM activities WHERE title = ? ORDER BY id DESC LIMIT 1');
    $taskStmt->execute([$taskTitle]);
    $taskRow = $taskStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $taskActivityId = (int)($taskRow['id'] ?? 0);
    if ($taskActivityId > 0) {
        $createdActivityIds[] = $taskActivityId;
    }
    $taskLink = $taskActivityId > 0
        ? (int)$pdo->query("SELECT COUNT(*) FROM mail_links WHERE message_id = {$msgManage} AND entity_type = 'activity' AND entity_id = {$taskActivityId}")->fetchColumn()
        : 0;
    $taskLocation = (string)(parse_url((string)$managePost['location'], PHP_URL_PATH) ?: '');
    qa_http_check('crm.activities manage kullanıcı e-posta görevini oluşturur',
        $managePost['status'] >= 300 && $managePost['status'] < 400
        && str_ends_with($taskLocation, '/modules/email/view.php')
        && $taskRow
        && ($taskRow['activity_type'] ?? '') === 'follow_up'
        && (int)($taskRow['user_id'] ?? 0) === $manageUser['id']
        && ($taskRow['status'] ?? '') === 'pending'
        && empty($taskRow['deleted_at'])
        && $taskLink === 1,
        'durum=' . $managePost['status'] . ' aktivite=' . $taskActivityId . ' tür=' . ($taskRow['activity_type'] ?? 'yok') . ' bağlantı=' . $taskLink);

    // --- View kullanıcı: kart görünmez ---
    $viewPage = $httpView->request('GET', "modules/email/view.php?id={$msgView}");
    $viewCsrf = $httpView->csrf($viewPage['body']);
    qa_http_check('crm.activities view kullanıcı mailde görev kartını ve butonunu görmez',
        $viewPage['status'] === 200
        && str_contains($viewPage['body'], "QA-GOREV-MAIL-VIEW-{$suffix}")
        && !str_contains($viewPage['body'], 'Mailden Aksiyon Oluştur')
        && !str_contains($viewPage['body'], 'Görev oluştur')
        && !str_contains($viewPage['body'], "modules/email/action.php?message_id={$msgView}&kind=task"),
        'durum=' . $viewPage['status']);

    // --- View kullanıcı: görev formu açılamaz (403) ---
    $viewForm = $httpView->request('GET', "modules/email/action.php?message_id={$msgView}&kind=task");
    qa_http_check('crm.activities view kullanıcı görev formunda 403 alır',
        $viewForm['status'] === 403 && str_contains($viewForm['body'], 'Yetkisiz Erişim'),
        'durum=' . $viewForm['status']);

    // --- View kullanıcı: CSRF'li POST create_action 403 ---
    $csrfTitle = "QA-GOREV-VIEW-CSRF-{$suffix}";
    $csrfPost = $httpView->request('POST', 'modules/email/action.php', [
        'csrf_token' => $viewCsrf,
        'action' => 'create_action',
        'message_id' => $msgView,
        'kind' => 'task',
        'title' => $csrfTitle,
        'due_date' => date('Y-m-d'),
    ]);
    $csrfCountStmt = $pdo->prepare('SELECT COUNT(*) FROM activities WHERE title = ?');
    $csrfCountStmt->execute([$csrfTitle]);
    $csrfActivityCount = (int)$csrfCountStmt->fetchColumn();
    qa_http_check("crm.activities view kullanıcı CSRF'li POST create_action isteğinde 403 alır ve kayıt oluşmaz",
        $viewCsrf !== ''
        && $csrfPost['status'] === 403
        && str_contains($csrfPost['body'], 'Yetkisiz Erişim')
        && $csrfActivityCount === 0,
        'durum=' . $csrfPost['status'] . ' csrf=' . ($viewCsrf !== '' ? 'var' : 'yok') . ' kayıt=' . $csrfActivityCount);

    // --- View kullanıcı: CSRF'siz POST create_action 403 ---
    $noCsrfTitle = "QA-GOREV-VIEW-NOCSRF-{$suffix}";
    $noCsrfPost = $httpView->request('POST', 'modules/email/action.php', [
        'action' => 'create_action',
        'message_id' => $msgView,
        'kind' => 'task',
        'title' => $noCsrfTitle,
        'due_date' => date('Y-m-d'),
    ]);
    $noCsrfCountStmt = $pdo->prepare('SELECT COUNT(*) FROM activities WHERE title = ?');
    $noCsrfCountStmt->execute([$noCsrfTitle]);
    $noCsrfActivityCount = (int)$noCsrfCountStmt->fetchColumn();
    qa_http_check("crm.activities view kullanıcı CSRF'siz POST create_action isteğinde 403 alır ve kayıt oluşmaz",
        $noCsrfPost['status'] === 403
        && str_contains($noCsrfPost['body'], 'Yetkisiz Erişim')
        && $noCsrfActivityCount === 0,
        'durum=' . $noCsrfPost['status'] . ' kayıt=' . $noCsrfActivityCount);
} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    qa_http_cleanup($pdo);

    $left = 0;
    if ($createdUserIds) {
        $in = qa_http_in_list($createdUserIds);
        foreach ([
            'users' => "id IN ($in)",
            'user_module_permissions' => "user_id IN ($in)",
            'mail_messages' => "user_id IN ($in)",
            'mail_links' => "created_by IN ($in)",
            'activities' => "user_id IN ($in)",
            'audit_log' => "user_id IN ($in)",
        ] as $table => $where) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            $stmt->execute($createdUserIds);
            $left += (int)$stmt->fetchColumn();
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE table_name = 'users' AND record_id IN ($in)");
        $stmt->execute($createdUserIds);
        $left += (int)$stmt->fetchColumn();
    }
    if ($createdActivityIds) {
        $inA = qa_http_in_list($createdActivityIds);
        foreach ([
            'activities' => "id IN ($inA)",
            'mail_links' => "entity_type = 'activity' AND entity_id IN ($inA)",
        ] as $table => $where) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            $stmt->execute($createdActivityIds);
            $left += (int)$stmt->fetchColumn();
        }
    }
    if ($createdUsernames) {
        $inU = qa_http_in_list($createdUsernames);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE username IN ($inU)");
        $stmt->execute($createdUsernames);
        $left += (int)$stmt->fetchColumn();
    }
    $cookieLeft = 0;
    foreach ($cookieFiles as $file) {
        if (is_file($file)) {
            $cookieLeft++;
        }
    }
    qa_http_check('Geçici QA kullanıcı, mail, aktivite, bağlantı ve çerezleri temizlendi',
        $left === 0 && $cookieLeft === 0,
        'kalan kayıt=' . $left . ' çerez=' . $cookieLeft);
    qa_http_check('Temizlik hatasız tamamlandı', $cleanupErrors === [], implode('; ', array_slice($cleanupErrors, 0, 3)));
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
if ($results['fail'] > 0) {
    echo "Başarısız kontroller:\n";
    foreach ($results['failures'] as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
exit(0);

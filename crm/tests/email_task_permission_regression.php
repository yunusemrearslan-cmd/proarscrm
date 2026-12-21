<?php
/**
 * Proars CRM - E-posta modülünden görev/hatırlatma/toplantı oluşturma yetkisi HTTP regresyon testi
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://127.0.0.1:8080/crm/ php crm/tests/email_task_permission_regression.php
 *   php crm/tests/run_regression.php email_task
 *   php crm/tests/run_regression.php email
 *
 * Test geçici manage/view kullanıcılarını, maillerini ve aksiyon kayıtlarını doğrudan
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
qa_http_precleanup($pdo);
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

    $kinds = [
        'task' => ['lower' => 'görev', 'type' => 'follow_up', 'noun' => 'görevini'],
        'reminder' => ['lower' => 'hatırlatma', 'type' => 'reminder', 'noun' => 'hatırlatmasını'],
        'meeting' => ['lower' => 'toplantı', 'type' => 'meeting', 'noun' => 'toplantısını'],
    ];

    $httpManage = new QaHttpClient($baseUrl);
    $httpView = new QaHttpClient($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    // --- Manage kullanıcı: kart görünür, görev/hatırlatma/toplantı oluşturur ---
    $manageView = $httpManage->request('GET', "modules/email/view.php?id={$msgManage}");
    $manageCardOk = $manageView['status'] === 200
        && str_contains($manageView['body'], "QA-GOREV-MAIL-MANAGE-{$suffix}")
        && str_contains($manageView['body'], 'Mailden Aksiyon Oluştur');
    foreach ($kinds as $kind => $meta) {
        $manageCardOk = $manageCardOk
            && str_contains($manageView['body'], ucfirst($meta['lower']) . ' oluştur')
            && str_contains($manageView['body'], "modules/email/action.php?message_id={$msgManage}&kind={$kind}");
    }
    qa_http_check('crm.activities manage kullanıcı mailde aksiyon kartını ve görev/hatırlatma/toplantı butonlarını görür',
        $manageCardOk, 'durum=' . $manageView['status']);

    foreach ($kinds as $kind => $meta) {
        $manageForm = $httpManage->request('GET', "modules/email/action.php?message_id={$msgManage}&kind={$kind}");
        $manageCsrf = $httpManage->csrf($manageForm['body']);
        qa_http_check("crm.activities manage kullanıcı {$meta['lower']} formunu açar",
            $manageForm['status'] === 200
            && $manageCsrf !== ''
            && str_contains($manageForm['body'], 'create_action')
            && str_contains($manageForm['body'], ucfirst($meta['lower']) . ' Bilgileri'),
            'durum=' . $manageForm['status'] . ' csrf=' . ($manageCsrf !== '' ? 'var' : 'yok'));

        $title = 'QA-GOREV-' . strtoupper($kind) . "-MANAGE-{$suffix}";
        $postData = [
            'csrf_token' => $manageCsrf,
            'action' => 'create_action',
            'message_id' => $msgManage,
            'kind' => $kind,
            'title' => $title,
            'description' => "QA {$meta['lower']} açıklaması",
            'due_date' => date('Y-m-d'),
        ];
        if ($kind === 'meeting') {
            $postData['start_time'] = '09:00';
            $postData['end_time'] = '10:00';
        }
        $managePost = $httpManage->request('POST', 'modules/email/action.php', $postData);
        $rowStmt = $pdo->prepare('SELECT id, activity_type, user_id, status, deleted_at FROM activities WHERE title = ? ORDER BY id DESC LIMIT 1');
        $rowStmt->execute([$title]);
        $activityRow = $rowStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $activityId = (int)($activityRow['id'] ?? 0);
        if ($activityId > 0) {
            $createdActivityIds[] = $activityId;
        }
        $linkCount = $activityId > 0
            ? (int)$pdo->query("SELECT COUNT(*) FROM mail_links WHERE message_id = {$msgManage} AND entity_type = 'activity' AND entity_id = {$activityId}")->fetchColumn()
            : 0;
        $location = (string)(parse_url((string)$managePost['location'], PHP_URL_PATH) ?: '');
        qa_http_check("crm.activities manage kullanıcı e-posta {$meta['noun']} oluşturur",
            $managePost['status'] >= 300 && $managePost['status'] < 400
            && str_ends_with($location, '/modules/email/view.php')
            && $activityRow
            && ($activityRow['activity_type'] ?? '') === $meta['type']
            && (int)($activityRow['user_id'] ?? 0) === $manageUser['id']
            && ($activityRow['status'] ?? '') === 'pending'
            && empty($activityRow['deleted_at'])
            && $linkCount === 1,
            'durum=' . $managePost['status'] . ' aktivite=' . $activityId . ' tür=' . ($activityRow['activity_type'] ?? 'yok') . ' bağlantı=' . $linkCount);
    }

    // --- View kullanıcı: kart görünmez ---
    $viewPage = $httpView->request('GET', "modules/email/view.php?id={$msgView}");
    $viewCsrf = $httpView->csrf($viewPage['body']);
    $viewCardHidden = $viewPage['status'] === 200
        && str_contains($viewPage['body'], "QA-GOREV-MAIL-VIEW-{$suffix}")
        && !str_contains($viewPage['body'], 'Mailden Aksiyon Oluştur');
    foreach ($kinds as $kind => $meta) {
        $viewCardHidden = $viewCardHidden
            && !str_contains($viewPage['body'], ucfirst($meta['lower']) . ' oluştur')
            && !str_contains($viewPage['body'], "modules/email/action.php?message_id={$msgView}&kind={$kind}");
    }
    qa_http_check('crm.activities view kullanıcı mailde aksiyon kartını ve butonunu görmez',
        $viewCardHidden, 'durum=' . $viewPage['status']);

    // --- View kullanıcı: görev/hatırlatma/toplantı formu açılamaz (403) ---
    foreach ($kinds as $kind => $meta) {
        $viewForm = $httpView->request('GET', "modules/email/action.php?message_id={$msgView}&kind={$kind}");
        qa_http_check("crm.activities view kullanıcı {$meta['lower']} formunda 403 alır",
            $viewForm['status'] === 403 && str_contains($viewForm['body'], 'Yetkisiz Erişim'),
            'durum=' . $viewForm['status']);
    }

    // --- View kullanıcı: CSRF'li ve CSRF'siz POST create_action 403 ---
    $viewActionPost = static function (string $kind, string $title, ?string $csrfToken = null) use ($httpView, $msgView, $pdo): array {
        $post = [
            'action' => 'create_action',
            'message_id' => $msgView,
            'kind' => $kind,
            'title' => $title,
            'due_date' => date('Y-m-d'),
        ];
        if ($kind === 'meeting') {
            $post['start_time'] = '09:00';
            $post['end_time'] = '10:00';
        }
        if ($csrfToken !== null) {
            $post['csrf_token'] = $csrfToken;
        }
        $res = $httpView->request('POST', 'modules/email/action.php', $post);
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM activities WHERE title = ?');
        $countStmt->execute([$title]);
        return [
            'status' => $res['status'],
            'body' => $res['body'],
            'activity_count' => (int)$countStmt->fetchColumn(),
        ];
    };

    foreach ($kinds as $kind => $meta) {
        $kindTitle = strtoupper($kind);
        $csrfResult = $viewActionPost($kind, "QA-GOREV-VIEW-CSRF-{$kindTitle}-{$suffix}", $viewCsrf);
        qa_http_check("crm.activities view kullanıcı {$meta['lower']} CSRF'li POST create_action isteğinde 403 alır ve kayıt oluşmaz",
            $viewCsrf !== ''
            && $csrfResult['status'] === 403
            && str_contains($csrfResult['body'], 'Yetkisiz Erişim')
            && $csrfResult['activity_count'] === 0,
            'durum=' . $csrfResult['status'] . ' csrf=' . ($viewCsrf !== '' ? 'var' : 'yok') . ' kayıt=' . $csrfResult['activity_count']);

        $noCsrfResult = $viewActionPost($kind, "QA-GOREV-VIEW-NOCSRF-{$kindTitle}-{$suffix}");
        qa_http_check("crm.activities view kullanıcı {$meta['lower']} CSRF'siz POST create_action isteğinde 403 alır ve kayıt oluşmaz",
            $noCsrfResult['status'] === 403
            && str_contains($noCsrfResult['body'], 'Yetkisiz Erişim')
            && $noCsrfResult['activity_count'] === 0,
            'durum=' . $noCsrfResult['status'] . ' kayıt=' . $noCsrfResult['activity_count']);
    }

} catch (Throwable $e) {
    qa_http_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    qa_http_cleanup($pdo);
    try {
        if ($createdUserIds) {
            $in = qa_http_in_list($createdUserIds);
            $msgStmt = $pdo->prepare("SELECT id FROM mail_messages WHERE user_id IN ($in)");
            $msgStmt->execute($createdUserIds);
            $msgIds = array_values(array_filter(array_map('intval', $msgStmt->fetchAll(PDO::FETCH_COLUMN))));
            if ($msgIds) {
                $min = qa_http_in_list($msgIds);
                qa_http_execute($pdo, "DELETE FROM mail_links WHERE message_id IN ($min)", $msgIds);
            }
            qa_http_execute($pdo, "DELETE FROM mail_links WHERE created_by IN ($in)", $createdUserIds);
            qa_http_execute($pdo, "DELETE FROM mail_messages WHERE user_id IN ($in)", $createdUserIds);
        }
        if ($createdActivityIds) {
            $inA = qa_http_in_list($createdActivityIds);
            qa_http_execute($pdo, "DELETE FROM mail_links WHERE entity_type = 'activity' AND entity_id IN ($inA)", $createdActivityIds);
        }
    } catch (Throwable $e) {
        $cleanupErrors[] = 'mail cleanup warning: ' . $e->getMessage();
    }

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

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

function email_task_check(string $name, bool $condition, string $detail = ''): void
{
    global $results;
    if ($condition) {
        $results['pass']++;
        echo "[PASS] {$name}\n";
    } else {
        $results['fail']++;
        $results['failures'][] = $name . ($detail !== '' ? ' — ' . $detail : '');
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function email_task_in_list(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

function email_task_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdUsernames, $createdActivityIds, $cookieFiles, $cleanedUp, $cleanupErrors;
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;

    $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
    $activityIds = array_values(array_filter(array_map('intval', $createdActivityIds)));

    try {
        if ($userIds) {
            $in = email_task_in_list($userIds);

            $stmt = $pdo->prepare("SELECT id FROM mail_messages WHERE user_id IN ($in)");
            $stmt->execute($userIds);
            $msgIds = array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
            if ($msgIds) {
                $min = email_task_in_list($msgIds);
                $pdo->prepare("DELETE FROM mail_links WHERE message_id IN ($min)")->execute($msgIds);
            }
            $pdo->prepare("DELETE FROM mail_links WHERE created_by IN ($in)")->execute($userIds);
            if ($activityIds) {
                $inA = email_task_in_list($activityIds);
                $pdo->prepare("DELETE FROM mail_links WHERE entity_type = 'activity' AND entity_id IN ($inA)")->execute($activityIds);
                $pdo->prepare("DELETE FROM activities WHERE id IN ($inA)")->execute($activityIds);
            }
            $pdo->prepare("DELETE FROM activities WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM mail_messages WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM user_module_permissions WHERE user_id IN ($in)")->execute($userIds);
            try {
                $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in) OR (table_name = 'users' AND record_id IN ($in))")
                    ->execute(array_merge($userIds, $userIds));
            } catch (Throwable $e) {
                $cleanupErrors[] = 'audit_log: ' . $e->getMessage();
            }
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }

        if ($createdUsernames) {
            $inU = email_task_in_list($createdUsernames);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN ($inU)")->execute($createdUsernames);
        }
    } catch (Throwable $e) {
        $cleanupErrors[] = 'temizlik: ' . $e->getMessage();
        fwrite(STDERR, 'TEMİZLİK HATASI: ' . $e->getMessage() . "\n");
    }

    foreach ($cookieFiles as $file) {
        if (is_file($file) && !@unlink($file)) {
            $cleanupErrors[] = 'çerez silinemedi: ' . basename($file);
        }
    }
}

register_shutdown_function(static function () use ($pdo): void {
    email_task_cleanup($pdo);
});

final class EmailTaskHttp
{
    public string $cookieFile;

    public function __construct(private string $base)
    {
        $file = tempnam(sys_get_temp_dir(), 'crm_mail_task_qa_');
        if ($file === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
        $this->cookieFile = $file;
        chmod($this->cookieFile, 0600);
    }

    /**
     * @return array{status:int,headers:string,body:string,location:string,url:string}
     */
    public function request(string $method, string $path, array $post = [], bool $follow = false): array
    {
        $url = $this->base . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl başlatılamadı.');
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'ProarsCRM-QA-EmailTaskPermission/1.0',
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP isteği başarısız: {$method} {$url} — {$err}");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $location = '';
        if (preg_match_all('/^Location:\s*(.+)$/mi', $headers, $lm)) {
            $location = trim((string)end($lm[1]));
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'location' => $location, 'url' => $effectiveUrl];
    }

    public function csrf(string $html): string
    {
        if (preg_match_all('/<input\b[^>]*>/i', $html, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\bname=["\']csrf_token["\']/i', $tag)
                    && preg_match('/\bvalue=["\']([^"\']*)["\']/i', $tag, $m)) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        return '';
    }

    public function login(string $username, string $password): void
    {
        $page = $this->request('GET', 'index.php');
        $csrf = $this->csrf($page['body']);
        $res = $this->request('POST', 'index.php', [
            'csrf_token' => $csrf,
            'username' => $username,
            'password' => $password,
        ], true);
        $loginPath = (string)(parse_url($res['url'], PHP_URL_PATH) ?: '');
        if ($res['status'] !== 200 || str_ends_with($loginPath, '/index.php')) {
            throw new RuntimeException("QA kullanıcısı ile giriş yapılamadı: {$username}");
        }
    }
}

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

    email_task_check('crm.email ve crm.activities modülleri etkin',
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

    $httpManage = new EmailTaskHttp($baseUrl);
    $httpView = new EmailTaskHttp($baseUrl);
    $cookieFiles[] = $httpManage->cookieFile;
    $cookieFiles[] = $httpView->cookieFile;
    $httpManage->login($manageUser['username'], $manageUser['password']);
    $httpView->login($viewUser['username'], $viewUser['password']);

    // --- Manage kullanıcı: kart görünür, görev oluşturur ---
    $manageView = $httpManage->request('GET', "modules/email/view.php?id={$msgManage}");
    email_task_check('crm.activities manage kullanıcı mailde görev kartını ve butonunu görür',
        $manageView['status'] === 200
        && str_contains($manageView['body'], "QA-GOREV-MAIL-MANAGE-{$suffix}")
        && str_contains($manageView['body'], 'Mailden Aksiyon Oluştur')
        && str_contains($manageView['body'], 'Görev oluştur')
        && str_contains($manageView['body'], "modules/email/action.php?message_id={$msgManage}&kind=task"),
        'durum=' . $manageView['status']);

    $manageForm = $httpManage->request('GET', "modules/email/action.php?message_id={$msgManage}&kind=task");
    $manageCsrf = $httpManage->csrf($manageForm['body']);
    email_task_check('crm.activities manage kullanıcı görev formunu açar',
        $manageForm['status'] === 200
        && $manageCsrf !== ''
        && str_contains($manageForm['body'], 'value="create_action"')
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
    email_task_check('crm.activities manage kullanıcı e-posta görevini oluşturur',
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
    email_task_check('crm.activities view kullanıcı mailde görev kartını ve butonunu görmez',
        $viewPage['status'] === 200
        && str_contains($viewPage['body'], "QA-GOREV-MAIL-VIEW-{$suffix}")
        && !str_contains($viewPage['body'], 'Mailden Aksiyon Oluştur')
        && !str_contains($viewPage['body'], 'Görev oluştur')
        && !str_contains($viewPage['body'], "modules/email/action.php?message_id={$msgView}&kind=task"),
        'durum=' . $viewPage['status']);

    // --- View kullanıcı: görev formu açılamaz (403) ---
    $viewForm = $httpView->request('GET', "modules/email/action.php?message_id={$msgView}&kind=task");
    email_task_check('crm.activities view kullanıcı görev formunda 403 alır',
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
    email_task_check("crm.activities view kullanıcı CSRF'li POST create_action isteğinde 403 alır ve kayıt oluşmaz",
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
    email_task_check("crm.activities view kullanıcı CSRF'siz POST create_action isteğinde 403 alır ve kayıt oluşmaz",
        $noCsrfPost['status'] === 403
        && str_contains($noCsrfPost['body'], 'Yetkisiz Erişim')
        && $noCsrfActivityCount === 0,
        'durum=' . $noCsrfPost['status'] . ' kayıt=' . $noCsrfActivityCount);
} catch (Throwable $e) {
    email_task_check('Test çalıştırma hatası', false, $e->getMessage());
} finally {
    email_task_cleanup($pdo);

    $left = 0;
    if ($createdUserIds) {
        $in = email_task_in_list($createdUserIds);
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
    }
    if ($createdUsernames) {
        $inU = email_task_in_list($createdUsernames);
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
    email_task_check('Geçici QA kullanıcı, mail, aktivite, bağlantı ve çerezleri temizlendi',
        $left === 0 && $cookieLeft === 0,
        'kalan kayıt=' . $left . ' çerez=' . $cookieLeft);
    email_task_check('Temizlik hatasız tamamlandı', $cleanupErrors === [], implode('; ', array_slice($cleanupErrors, 0, 3)));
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

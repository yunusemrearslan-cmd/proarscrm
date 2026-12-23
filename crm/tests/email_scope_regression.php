<?php
/**
 * Proars CRM - E-posta arama kapsamı regresyon testi
 *
 * Kullanım:
 *   CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/email_scope_regression.php
 *   php crm/tests/run_regression.php email_scope
 *
 * Kontroller: klasör kapsamı yalnız o klasörü döndürür, "tüm posta" kapsamı
 * gönderilenleri ve klasör etiketlerini içerir, AJAX sayfa uç noktası
 * scope ve q parametrelerini korur.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once INCLUDES_PATH . 'email_module.php';
require_once __DIR__ . '/qa_http_helper.php';

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$stmt = $pdo->prepare("INSERT IGNORE INTO users (id, username, email, password, full_name, role, is_active, created_at, updated_at) VALUES (1, 'qa_admin', 'qa_admin@example.invalid', ?, 'QA Admin', 'admin', 1, NOW(), NOW())");
$stmt->execute(['$2y$10$4kwRATZITaTr1CvZmR4DZetQr6udGeP4XihlZ/iA9DLQ58KJ8AW7a']);
$stmt = $pdo->prepare("INSERT IGNORE INTO customers (id, customer_type, first_name, last_name, email, phone, is_active, created_at, updated_at) VALUES (1, 'individual', 'QA', 'Customer1', 'qa1@example.invalid', '05320000001', 1, NOW(), NOW())");
$stmt->execute();
$stmt = $pdo->prepare("INSERT IGNORE INTO quotes (id, quote_no, customer_id, user_id, status, grand_total, created_at, updated_at) VALUES (1, 'QA-QUOTE-1', 1, 1, 'draft', 100.00, NOW(), NOW())");
$stmt->execute();
$suffix = bin2hex(random_bytes(4));
$token = 'QASCOPE' . strtoupper($suffix);
$userId = 0;
$username = '';
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$createdUserIds = [];
$createdUsernames = [];
$createdActivityIds = [];
$cookieFiles = [];
$cleanedUp = false;
$cleanupErrors = [];
$client = new QaHttpClient($baseUrl, true);
$cookieFiles[] = $client->cookieFile;

register_shutdown_function(static function () use ($pdo): void {
    qa_http_cleanup($pdo);
});

try {
    $username = 'qa_scope_' . $suffix;
    $password = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
        VALUES (?, ?, ?, 'QA Scope Test', 'user', 1)")
        ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT)]);
    $userId = (int)$pdo->lastInsertId();
    $createdUserIds[] = $userId;
    $createdUsernames[] = $username;
    foreach (['crm.email' => 'view', 'crm.customers' => 'view', 'crm.quotes' => 'view'] as $module => $access) {
        $pdo->prepare('INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE access = VALUES(access)')->execute([$userId, $module, $access]);
    }

    $insert = static function (string $folder, string $subject, array $extra = []) use ($pdo, $userId): void {
        $body = 'Gövde: ' . $subject;
        $customFolder = (string)($extra['custom_folder'] ?? '');
        $isStarred = !empty($extra['is_starred']) ? 1 : 0;
        $pdo->prepare("INSERT INTO mail_messages
            (account_id, user_id, folder, direction, from_name, from_email, to_emails, subject, body_text, body_html,
             snippet, has_attachments, is_read, is_starred, custom_folder, send_status, received_at, created_at, updated_at)
            VALUES (NULL, ?, ?, ?, 'QA Gönderen', 'qa-gonderen@example.invalid', 'qa-alici@example.invalid', ?, ?, ?,
             ?, 0, 1, ?, ?, 'none', NOW(), NOW(), NOW())")
            ->execute([
                $userId, $folder, $folder === 'sent' ? 'out' : 'in', $subject, $body,
                '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>', mb_substr($body, 0, 200),
                $isStarred, $customFolder !== '' ? $customFolder : null,
            ]);
    };

    $inboxCount = 51;
    for ($i = 1; $i <= 50; $i++) {
        $insert('inbox', "{$token}-INBOX-" . sprintf('%02d', $i));
    }
    $sentSubject = "{$token}-SENT";
    $insert('sent', $sentSubject);

    // Özel klasör maili (custom_folder)
    $customFolder = 'QACustomFolder_' . $suffix;
    $insert('inbox', "{$token}-CUSTOM-", ['custom_folder' => $customFolder]);
    $insert('sent', "{$token}-CUSTOM-SENT", ['custom_folder' => $customFolder]);

    // Yıldızlı mail (is_starred)
    $starredSubject = "{$token}-STARRED";
    $insert('inbox', $starredSubject, ['is_starred' => true]);

    // Sunucu erişimi ve giriş
    $login = true;
    try {
        $client->login($username, $password);
    } catch (Throwable $e) {
        $login = false;
    }
    qa_http_check('QA kullanıcısı ile giriş', $login);

    // 1) Klasör kapsamı: yalnız gelen kutusu
    $folderPage = $client->request('GET', 'modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token]));
    qa_http_check('Klasör kapsamı gelen kutusu satırlarını döndürür',
        $folderPage['status'] === 200 && str_contains($folderPage['body'], "{$token}-INBOX-50"));
    qa_http_check('Klasör kapsamı gönderilen maili içermez',
        !str_contains($folderPage['body'], $sentSubject));
    qa_http_check('Klasör kapsamı listeyi işaretler',
        str_contains($folderPage['body'], 'data-scope="folder"'));

    // 2) Tüm posta kapsamı: gönderilen + klasör etiketi
    $allPage = $client->request('GET', 'modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'scope' => 'all']));
    qa_http_check('Tüm posta kapsamı gönderilen maili içerir',
        str_contains($allPage['body'], $sentSubject));
    qa_http_check('Tüm posta kapsamı klasör etiketini gösterir',
        str_contains($allPage['body'], '<span class="mr-folder-badge">Gönderilen</span>'));
    qa_http_check('Tüm posta kapsamı listeyi işaretler',
        str_contains($allPage['body'], 'data-scope="all"'));

    // 3) AJAX sayfa uç noktası: scope ve q korunur
    $ajaxFolder = json_decode($client->request('GET', 'modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token, 'scope' => 'folder', 'ajax' => '1',
    ]))['body'], true);
    qa_http_check('AJAX klasör kapsamı 50 kayıt döndürür',
        is_array($ajaxFolder) && ($ajaxFolder['ok'] ?? false) === true
        && (int)($ajaxFolder['total'] ?? -1) === $inboxCount,
        'total=' . (is_array($ajaxFolder) ? (string)($ajaxFolder['total'] ?? 'yok') : 'JSON hatası'));
    qa_http_check('AJAX klasör kapsamı gönderilen maili içermez',
        is_array($ajaxFolder) && !str_contains((string)($ajaxFolder['html'] ?? ''), $sentSubject));

    $ajaxAll = json_decode($client->request('GET', 'modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token, 'scope' => 'all', 'ajax' => '1',
    ]))['body'], true);
    qa_http_check('AJAX tüm posta kapsamı gönderileni de sayar',
        is_array($ajaxAll) && (int)($ajaxAll['total'] ?? -1) === 54,
        'total=' . (is_array($ajaxAll) ? (string)($ajaxAll['total'] ?? 'yok') : 'JSON hatası'));
    qa_http_check('AJAX sonraki sayfa var', is_array($ajaxAll) && ($ajaxAll['hasMore'] ?? false) === true);
    // 3) Özel klasör kapsamı: yalnız custom_folder mailleri
    $customFolder = 'QACustomFolder_' . $suffix;
    $customPage = $client->request('GET', 'modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'cf' => $customFolder, 'scope' => 'folder']));
    qa_http_check('Özel klasör: custom_folder mailleri listelenir',
        str_contains($customPage['body'], "{$token}-CUSTOM-"));
    qa_http_check('Özel klasör: sent maili içinde',
        str_contains($customPage['body'], "{$token}-CUSTOM-SENT"));
    qa_http_check('Özel klasör: diğer inbox mailleri içinde değil',
        !str_contains($customPage['body'], "{$token}-INBOX-"));

    // 4) Yıldızlı view: sadece is_starred = 1 mailleri
    $starredPage = $client->request('GET', 'modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'starred' => 1, 'scope' => 'folder']));
    qa_http_check('Yıldızlı view: yıldızlı mail listelenir',
        str_contains($starredPage['body'], $starredSubject));
    qa_http_check('Yıldızlı view: normal inbox mailleri içinde değil',
        !str_contains($starredPage['body'], "{$token}-INBOX-"));
    qa_http_check('Yıldızlı view: gönderilen mailleri içinde değil',
        !str_contains($starredPage['body'], $sentSubject));

    // 5) Tüm posta kapsamı içinde custom ve starred
    $allPage = $client->request('GET', 'modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'scope' => 'all']));
    qa_http_check('Tüm posta kapsamı içinde custom folder maili',
        str_contains($allPage['body'], "{$token}-CUSTOM-"));
    qa_http_check('Tüm posta kapsamı içinde starred mail',
        str_contains($allPage['body'], $starredSubject));
} catch (Throwable $e) {
    $results['fail']++;
    echo '[FAIL] Test hatası — ' . $e->getMessage() . "\n";
}

echo "\nSonuç: {$results['pass']} geçti, {$results['fail']} başarısız.\n";
exit($results['fail'] === 0 ? 0 : 1);

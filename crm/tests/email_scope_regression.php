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

$baseUrl = rtrim((string)(getenv('CRM_TEST_BASE_URL') ?: 'http://localhost:8080/crm/'), '/') . '/';
if (!function_exists('curl_init')) {
    fwrite(STDERR, "HATA: PHP curl eklentisi gerekli.\n");
    exit(2);
}

$pdo = getDBConnection();
$suffix = bin2hex(random_bytes(4));
$token = 'QASCOPE' . strtoupper($suffix);
$userId = 0;
$cookieFile = '';
$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "[PASS] {$name}\n";
    } else {
        $fail++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
};

$http = function (string $path, ?array $post = null) use ($baseUrl, &$cookieFile): array {
    $ch = curl_init($baseUrl . ltrim($path, '/'));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'ProarsCRM-QA-EmailScope/1.0',
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("HTTP isteği başarısız: {$path} — {$err}");
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['status' => $status, 'body' => substr($raw, $headerSize)];
};

$csrf = static function (string $html): string {
    if (preg_match('/name=["\']csrf_token["\'][^>]*value=["\']([^"\']*)["\']/i', $html, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
};

$cleanup = static function () use ($pdo, &$userId, &$cookieFile): void {
    if ($userId > 0) {
        $pdo->prepare('DELETE FROM mail_messages WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM user_module_permissions WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM activities WHERE user_id = ?')->execute([$userId]);
        try {
            $pdo->prepare("DELETE FROM audit_log WHERE user_id = ? OR (table_name = 'users' AND record_id = ?)")
                ->execute([$userId, $userId]);
        } catch (Throwable $e) {
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        $userId = 0;
    }
    if ($cookieFile !== '' && is_file($cookieFile)) {
        @unlink($cookieFile);
    }
};
register_shutdown_function($cleanup);

try {
    $username = 'qa_scope_' . $suffix;
    $password = 'Qa!' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
        VALUES (?, ?, ?, 'QA Scope Test', 'user', 1)")
        ->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT)]);
    $userId = (int)$pdo->lastInsertId();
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
    $cookieFile = (string)tempnam(sys_get_temp_dir(), 'crm_scope_qa_');
    chmod($cookieFile, 0600);
    $loginPage = $http('index.php');
    $login = $http('index.php', [
        'csrf_token' => $csrf($loginPage['body']),
        'username' => $username,
        'password' => $password,
    ]);
    $check('QA kullanıcısı ile giriş', $login['status'] === 200, 'HTTP ' . $login['status']);

    // 1) Klasör kapsamı: yalnız gelen kutusu
    $folderPage = $http('modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token]));
    $check('Klasör kapsamı gelen kutusu satırlarını döndürür',
        $folderPage['status'] === 200 && str_contains($folderPage['body'], "{$token}-INBOX-50"));
    $check('Klasör kapsamı gönderilen maili içermez',
        !str_contains($folderPage['body'], $sentSubject));
    $check('Klasör kapsamı listeyi işaretler',
        str_contains($folderPage['body'], 'data-scope="folder"'));

    // 2) Tüm posta kapsamı: gönderilen + klasör etiketi
    $allPage = $http('modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'scope' => 'all']));
    $check('Tüm posta kapsamı gönderilen maili içerir',
        str_contains($allPage['body'], $sentSubject));
    $check('Tüm posta kapsamı klasör etiketini gösterir',
        str_contains($allPage['body'], '<span class="mr-folder-badge">Gönderilen</span>'));
    $check('Tüm posta kapsamı listeyi işaretler',
        str_contains($allPage['body'], 'data-scope="all"'));

    // 3) AJAX sayfa uç noktası: scope ve q korunur
    $ajaxFolder = json_decode($http('modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token, 'scope' => 'folder', 'ajax' => '1',
    ]))['body'], true);
    $check('AJAX klasör kapsamı 50 kayıt döndürür',
        is_array($ajaxFolder) && ($ajaxFolder['ok'] ?? false) === true
        && (int)($ajaxFolder['total'] ?? -1) === $inboxCount,
        'total=' . (is_array($ajaxFolder) ? (string)($ajaxFolder['total'] ?? 'yok') : 'JSON hatası'));
    $check('AJAX klasör kapsamı gönderilen maili içermez',
        is_array($ajaxFolder) && !str_contains((string)($ajaxFolder['html'] ?? ''), $sentSubject));

    $ajaxAll = json_decode($http('modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token, 'scope' => 'all', 'ajax' => '1',
    ]))['body'], true);
    $check('AJAX tüm posta kapsamı gönderileni de sayar',
        is_array($ajaxAll) && (int)($ajaxAll['total'] ?? -1) === 54,
        'total=' . (is_array($ajaxAll) ? (string)($ajaxAll['total'] ?? 'yok') : 'JSON hatası'));
    $check('AJAX sonraki sayfa var', is_array($ajaxAll) && ($ajaxAll['hasMore'] ?? false) === true);
    $check('AJAX ilk sayfa gönderilen maili ve etiketi getirir',
        is_array($ajaxAll) && str_contains((string)($ajaxAll['html'] ?? ''), $sentSubject)
        && str_contains((string)($ajaxAll['html'] ?? ''), '<span class="mr-folder-badge">Gönderilen</span>'));

    $ajaxPage2 = json_decode($http('modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token, 'scope' => 'all', 'ajax' => '1', 'page' => 2,
    ]))['body'], true);
    $page2Html = is_array($ajaxPage2) ? (string)($ajaxPage2['html'] ?? '') : '';
    $check('AJAX sayfa 2 numarasını korur',
        is_array($ajaxPage2) && (int)($ajaxPage2['page'] ?? 0) === 2,
        'page=' . (is_array($ajaxPage2) ? (string)($ajaxPage2['page'] ?? 'yok') : 'JSON hatası'));
    $check('AJAX sayfa 2 aynı arama kapsamında kalır',
        str_contains($page2Html, "{$token}-INBOX-") && !str_contains($page2Html, $sentSubject)
        && is_array($ajaxPage2) && ($ajaxPage2['hasMore'] ?? true) === false);

    $ajaxMiss = json_decode($http('modules/email/index.php?' . http_build_query([
        'folder' => 'inbox', 'q' => $token . 'YOK', 'scope' => 'all', 'ajax' => '1',
    ]))['body'], true);
    $check('AJAX arama metnini korur',
        is_array($ajaxMiss) && (int)($ajaxMiss['total'] ?? -1) === 0
        && trim((string)($ajaxMiss['html'] ?? '')) === '',
        'total=' . (is_array($ajaxMiss) ? (string)($ajaxMiss['total'] ?? 'yok') : 'JSON hatası'));

    // 4) Özel klasör kapsamı: yalnız custom_folder mailleri
    $customFolder = 'QACustomFolder_' . $suffix;
    $customPage = $http('modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'cf' => $customFolder, 'scope' => 'folder']));
    // Note: this test uses GET request body capture from cookie-driven scope
    // The cookie will contain the last scope from previous test runs
    $check('Özel klasör: custom_folder mailleri listelenir',
        str_contains($customPage['body'], "{$token}-CUSTOM-"));
    $check('Özel klasör: sent maili içinde',
        str_contains($customPage['body'], "{$token}-CUSTOM-SENT"));
    $check('Özel klasör: diğer inbox mailleri içinde değil',
        !str_contains($customPage['body'], "{$token}-INBOX-"));

    // 5) Yıldızlı view: sadece is_starred = 1 mailleri
    $starredPage = $http('modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'starred' => 1, 'scope' => 'folder']));
    $check('Yıldızlı view: yıldızlı mail listelenir',
        str_contains($starredPage['body'], $starredSubject));
    $check('Yıldızlı view: normal inbox mailleri içinde değil',
        !str_contains($starredPage['body'], "{$token}-INBOX-"));
    $check('Yıldızlı view: gönderilen mailleri içinde değil',
        !str_contains($starredPage['body'], $sentSubject));

    // 6) Tüm posta kapsamı içinde custom ve starred
    $allPage = $http('modules/email/index.php?' . http_build_query(['folder' => 'inbox', 'q' => $token, 'scope' => 'all']));
    $check('Tüm posta kapsamı içinde custom folder maili',
        str_contains($allPage['body'], "{$token}-CUSTOM-"));
    $check('Tüm posta kapsamı içinde starred mail',
        str_contains($allPage['body'], $starredSubject));
} catch (Throwable $e) {
    $fail++;
    echo '[FAIL] Test hatası — ' . $e->getMessage() . "\n";
}

echo "\nSonuç: {$pass} geçti, {$fail} başarısız.\n";
exit($fail === 0 ? 0 : 1);

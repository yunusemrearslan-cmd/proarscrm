<?php
/**
 * Proars CRM - E-posta güvenlik regresyon testi (yetki, veri görünürlüğü, CSRF)
 *
 * Kullanım (tek komut):
 *   Windows      : test-email.cmd
 *   Git Bash     : .localphp/php82/php.exe -c .localphp/php82/php.ini crm/tests/run_regression.php email
 *   Doğrudan PHP : CRM_TEST_BASE_URL=http://localhost:8080/crm/ php crm/tests/email_security_regression.php
 *
 * Test kendi geçici QA kullanıcılarını, hesaplarını, maillerini ve eklerini
 * doğrudan veritabanında oluşturur; HTTP kontrollerini gerçek oturumlarla
 * çalıştırır ve sonunda oluşturduğu tüm kayıtları siler.
 * Sunucu adresi CRM_TEST_BASE_URL ile değiştirilebilir; varsayılan 8080'dir.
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
$createdUserIds = [];
$createdUsernames = [];
$createdAccountIds = [];
$cookieFiles = [];
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$cleanedUp = false;
$cleanupErrors = [];
$smtpCapture = null;

function qa_mail_check(string $name, bool $condition, string $detail = ''): void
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

function qa_mail_in_list(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

/** Yerel SMTP yakalayıcısı: taslak gönderimindeki MIME iletisini dosyaya yazar. */
function qa_mail_start_smtp_capture(): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_mail_smtp_' . bin2hex(random_bytes(4));
    if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('SMTP test dizini oluşturulamadı.');
    }
    $script = $dir . DIRECTORY_SEPARATOR . 'server.php';
    $portFile = $dir . DIRECTORY_SEPARATOR . 'port.txt';
    $outFile = $dir . DIRECTORY_SEPARATOR . 'message.eml';
    $code = <<<'PHP'
<?php
$portFile = $argv[1];
$outFile = $argv[2];
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
    file_put_contents($portFile, 'ERR:' . $errstr);
    exit(1);
}
$name = (string)stream_socket_get_name($server, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
file_put_contents($portFile, (string)$port);
stream_set_timeout($server, 20);
$conn = @stream_socket_accept($server, 20);
if (!$conn) {
    fclose($server);
    exit(1);
}
stream_set_timeout($conn, 10);
fwrite($conn, "220 localhost ESMTP\r\n");
$inData = false;
$data = '';
while (!feof($conn)) {
    $line = fgets($conn, 8192);
    if ($line === false) {
        break;
    }
    if ($inData) {
        if ($line === ".\r\n" || $line === ".\n") {
            $inData = false;
            file_put_contents($outFile, $data);
            fwrite($conn, "250 OK\r\n");
        } else {
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }
            $data .= $line;
        }
        continue;
    }
    $cmd = strtoupper(trim($line));
    if (str_starts_with($cmd, 'EHLO')) {
        fwrite($conn, "250-localhost\r\n250 AUTH PLAIN LOGIN\r\n");
    } elseif (str_starts_with($cmd, 'HELO')) {
        fwrite($conn, "250 localhost\r\n");
    } elseif (str_starts_with($cmd, 'DATA')) {
        $inData = true;
        $data = '';
        fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n");
    } elseif (str_starts_with($cmd, 'QUIT')) {
        fwrite($conn, "221 Bye\r\n");
        break;
    } else {
        fwrite($conn, "250 OK\r\n");
    }
}
fclose($conn);
fclose($server);
PHP;
    file_put_contents($script, $code);
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $script, $portFile, $outFile], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('SMTP yakalayıcısı başlatılamadı.');
    }
    $port = 0;
    for ($i = 0; $i < 100; $i++) {
        if (is_file($portFile)) {
            $raw = trim((string)file_get_contents($portFile));
            if (ctype_digit($raw) && (int)$raw > 0) {
                $port = (int)$raw;
                break;
            }
            if (str_starts_with($raw, 'ERR:')) {
                throw new RuntimeException('SMTP yakalayıcısı bağlanamadı: ' . $raw);
            }
        }
        usleep(50000);
    }
    if ($port <= 0) {
        @proc_terminate($proc);
        @proc_close($proc);
        throw new RuntimeException('SMTP yakalayıcısı port bilgisini yazmadı.');
    }
    return ['dir' => $dir, 'port' => $port, 'out' => $outFile, 'proc' => $proc, 'pipes' => $pipes];
}

function qa_mail_stop_smtp_capture(?array &$capture): void
{
    if (!$capture) {
        return;
    }
    foreach ((array)($capture['pipes'] ?? []) as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    if (isset($capture['proc']) && is_resource($capture['proc'])) {
        @proc_terminate($capture['proc']);
        @proc_close($capture['proc']);
    }
    $dir = (string)($capture['dir'] ?? '');
    if ($dir !== '' && is_dir($dir)) {
        foreach ((glob($dir . DIRECTORY_SEPARATOR . '*') ?: []) as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
    $capture = null;
}

function qa_mail_cleanup(PDO $pdo): void
{
    global $createdUserIds, $createdUsernames, $createdAccountIds, $cookieFiles, $cleanedUp, $cleanupErrors;
    if ($cleanedUp) {
        return;
    }
    $cleanedUp = true;

    $userIds = array_values(array_filter(array_map('intval', $createdUserIds)));
    try {
        if ($userIds) {
            $in = qa_mail_in_list($userIds);
            $msgIds = [];
            $stmt = $pdo->prepare("SELECT id FROM mail_messages WHERE user_id IN ($in)");
            $stmt->execute($userIds);
            $msgIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($msgIds) {
                $min = qa_mail_in_list($msgIds);
                // Diskteki ek dosyalarini da temizle.
                $fpStmt = $pdo->prepare("SELECT file_path FROM mail_attachments WHERE message_id IN ($min) AND file_path IS NOT NULL AND file_path <> ''");
                $fpStmt->execute($msgIds);
                foreach ($fpStmt->fetchAll(PDO::FETCH_COLUMN) as $relPath) {
                    $abs = emailAttachmentAbsolutePath((string)$relPath);
                    if ($abs !== '' && is_file($abs)) @unlink($abs);
                }
                $pdo->prepare("DELETE FROM mail_attachments WHERE message_id IN ($min)")->execute($msgIds);
                // Kopya eklerini de temizle
                try {
                    $cpStmt = $pdo->prepare("SELECT file_path FROM mail_copy_attachments WHERE copy_id IN (SELECT id FROM mail_copies WHERE source_message_id IN ($min)) AND file_path IS NOT NULL AND file_path <> ''");
                    $cpStmt->execute($msgIds);
                    foreach ($cpStmt->fetchAll(PDO::FETCH_COLUMN) as $relPath) {
                        $abs = emailAttachmentAbsolutePath((string)$relPath);
                        if ($abs !== '' && is_file($abs)) @unlink($abs);
                    }
                    $pdo->prepare("DELETE FROM mail_copy_attachments WHERE copy_id IN (SELECT id FROM mail_copies WHERE source_message_id IN ($min))")->execute($msgIds);
                } catch (Throwable $e) {}
                // Yetim ek dosyalarini da temizle
                try { emailCleanupOrphanAttachments($pdo); } catch (Throwable $e) {}
                $pdo->prepare("DELETE FROM mail_links WHERE message_id IN ($min) OR created_by IN ($in)")->execute(array_merge($msgIds, $userIds));
            } else {
                $pdo->prepare("DELETE FROM mail_links WHERE created_by IN ($in)")->execute($userIds);
            }
            try {
                $pdo->prepare("DELETE FROM mail_outbox WHERE user_id IN ($in)")->execute($userIds);
            } catch (Throwable $e) {
                // mail_outbox bazı kurulumlarda henüz oluşturulmamış olabilir.
            }
            $pdo->prepare("DELETE FROM mail_messages WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM mail_accounts WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM activities WHERE user_id IN ($in)")->execute($userIds);
            $pdo->prepare("DELETE FROM user_module_permissions WHERE user_id IN ($in)")->execute($userIds);
            try {
                $pdo->prepare("DELETE FROM audit_log WHERE user_id IN ($in) OR (table_name = 'users' AND record_id IN ($in))")
                    ->execute(array_merge($userIds, $userIds));
            } catch (Throwable $e) {
                $cleanupErrors[] = 'audit_log: ' . $e->getMessage();
            }
            $pdo->prepare("DELETE FROM users WHERE id IN ($in)")->execute($userIds);
        }
        $accountIds = array_values(array_filter(array_map('intval', $createdAccountIds)));
        if ($accountIds) {
            $inA = qa_mail_in_list($accountIds);
            $pdo->prepare("UPDATE mail_messages SET account_id = NULL WHERE account_id IN ($inA)")->execute($accountIds);
            $pdo->prepare("DELETE FROM mail_accounts WHERE id IN ($inA)")->execute($accountIds);
        }
        if ($createdUsernames) {
            $inU = qa_mail_in_list($createdUsernames);
            $pdo->prepare("DELETE FROM login_attempts WHERE username IN ($inU)")->execute($createdUsernames);
        }
    } catch (Throwable $e) {
        $cleanupErrors[] = 'temizlik: ' . $e->getMessage();
        fwrite(STDERR, "TEMİZLİK HATASI: " . $e->getMessage() . "\n");
    }
    foreach ($cookieFiles as $file) {
        if (is_file($file) && !@unlink($file)) {
            $cleanupErrors[] = 'çerez silinemedi: ' . basename($file);
        }
    }
}

register_shutdown_function(static function () use ($pdo, &$smtpCapture): void {
    qa_mail_cleanup($pdo);
    qa_mail_stop_smtp_capture($smtpCapture);
});

final class QaMailHttp
{
    public string $cookieFile;

    public function __construct(private string $base)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'crm_mail_qa_');
        if ($this->cookieFile === false) {
            throw new RuntimeException('Çerez dosyası oluşturulamadı.');
        }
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
            CURLOPT_USERAGENT => 'ProarsCRM-QA-MailRegression/1.0',
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $hasFile = false;
            foreach ($post as $value) {
                if ($value instanceof CURLFile) {
                    $hasFile = true;
                    break;
                }
            }
            $opts[CURLOPT_POSTFIELDS] = $hasFile ? $post : http_build_query($post);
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

function qa_mail_client(string $baseUrl): QaMailHttp
{
    global $cookieFiles;
    $client = new QaMailHttp($baseUrl);
    $cookieFiles[] = $client->cookieFile;
    return $client;
}

function qa_mail_insert_message(PDO $pdo, ?int $accountId, int $userId, string $subject, string $folder = 'inbox', int $isRead = 0): int
{
    $stmt = $pdo->prepare("INSERT INTO mail_messages
        (account_id, user_id, folder, direction, from_name, from_email, to_emails, subject, body_text, body_html, snippet,
         has_attachments, is_read, send_status, received_at, created_at, updated_at)
        VALUES (?, ?, ?, 'in', 'QA Gönderen', 'qa-gonderen@example.invalid', 'qa-alici@example.invalid', ?, ?, ?, ?, 0, ?, 'none', NOW(), NOW(), NOW())");
    $body = 'QA gövde: ' . $subject;
    $stmt->execute([$accountId, $userId, $folder, $subject, $body, '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>', mb_substr($body, 0, 200), $isRead]);
    return (int)$pdo->lastInsertId();
}

/* ------------------------------------------------------------------ */
/* Hazırlık: geçici QA kullanıcıları, hesapları, mailleri, ekleri     */
/* ------------------------------------------------------------------ */

$probe = curl_init($baseUrl . 'index.php');
curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
$probeBody = curl_exec($probe);
$probeCode = (int)curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
curl_close($probe);
if ($probeBody === false || $probeCode === 0) {
    fwrite(STDERR, "HATA: Sunucuya ulaşılamadı: {$baseUrl}\n");
    exit(2);
}

$makeUser = static function (string $label, array $permissions = [], string $role = 'user') use ($pdo, $suffix, &$createdUserIds, &$createdUsernames): array {
    $username = "qa_mail_{$label}_{$suffix}";
    $password = 'Qa!' . bin2hex(random_bytes(8));
    $stmt = $pdo->prepare("INSERT INTO users (username, email, password, full_name, role, is_active)
        VALUES (?, ?, ?, ?, ?, 1)");
    $stmt->execute([$username, "{$username}@example.invalid", password_hash($password, PASSWORD_DEFAULT), "QA Mail Test {$label}", $role]);
    $id = (int)$pdo->lastInsertId();
    $createdUserIds[] = $id;
    $createdUsernames[] = $username;
    foreach ($permissions as $moduleKey => $access) {
        $pdo->prepare("INSERT INTO user_module_permissions (user_id, module_key, access) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE access = VALUES(access)")->execute([$id, $moduleKey, $access]);
    }
    return ['id' => $id, 'username' => $username, 'password' => $password];
};

try {
    qa_mail_check('crm.email modülü app_modules içinde etkin', (bool)$pdo->query("SELECT 1 FROM app_modules WHERE module_key = 'crm.email' AND is_enabled = 1")->fetchColumn());

    $unsafeHtml = emailSanitizeHtml('<p onclick="alert(1)" style="color:#123456; background:url(//evil/x)">Merhaba</p><a href="javascript:alert(1)">x</a><img src="https://evil/x.png" alt="x">');
    qa_mail_check('HTML temizleyici olay, uzak görsel ve javascript bağlantısını kaldırır',
        str_contains($unsafeHtml, 'Merhaba') && str_contains($unsafeHtml, '#123456')
        && !str_contains($unsafeHtml, 'onclick') && !str_contains($unsafeHtml, 'javascript:')
        && !str_contains($unsafeHtml, 'evil/x.png') && str_contains($unsafeHtml, 'data-blocked-image'));
    $escapedCss = emailSanitizeHtml('<span style="color:#123456; background-image:u\72l(//evil/x)">x</span>');
    qa_mail_check('HTML temizleyici CSS kaçışıyla uzak kaynak yüklenmesini engeller',
        str_contains($escapedCss, '#123456') && !str_contains($escapedCss, 'background-image')
        && !str_contains($escapedCss, 'evil') && !str_contains($escapedCss, 'u\\72l'));

    $coreView = ['crm.customers' => 'view', 'crm.quotes' => 'view'];
    $userA = $makeUser('a', ['crm.email' => 'view', 'crm.activities' => 'view'] + $coreView);
    $userB = $makeUser('b', ['crm.email' => 'view'] + $coreView);
    $userC = $makeUser('c', ['crm.email' => 'none'] + $coreView);
    $userTask = $makeUser('task', ['crm.email' => 'view', 'crm.activities' => 'manage'] + $coreView);

    $insertAccount = static function (?int $ownerId, string $label) use ($pdo, $suffix, &$createdAccountIds): int {
        $stmt = $pdo->prepare("INSERT INTO mail_accounts
            (user_id, name, host, port, encryption, username, password, folder, is_active, is_default, created_at, updated_at)
            VALUES (?, ?, 'imap.qa.invalid', 993, 'ssl', ?, ?, 'INBOX', 1, 0, NOW(), NOW())");
        $stmt->execute([$ownerId, "QA Hesap {$label} {$suffix}", "qa-{$label}-{$suffix}@example.invalid", secretEncrypt('qa-secret-' . $label)]);
        $id = (int)$pdo->lastInsertId();
        $createdAccountIds[] = $id;
        return $id;
    };
    $accA = $insertAccount($userA['id'], 'a');
    $accB = $insertAccount($userB['id'], 'b');

    $msgA = qa_mail_insert_message($pdo, $accA, $userA['id'], "QA-A-OWN-{$suffix}");
    $msgB = qa_mail_insert_message($pdo, $accB, $userB['id'], "QA-B-OWN-{$suffix}");
    $msgBSystem = qa_mail_insert_message($pdo, null, $userB['id'], "QA-B-SYSTEM-{$suffix}");
    // Mesaj sahibi A, mail hesabı sahibi B: iki kullanıcı da görmemeli.
    $msgCross = qa_mail_insert_message($pdo, $accB, $userA['id'], "QA-CROSS-{$suffix}");
    $msgCsrf1 = qa_mail_insert_message($pdo, $accA, $userA['id'], "QA-CSRF-1-{$suffix}");
    $msgCsrf2 = qa_mail_insert_message($pdo, $accA, $userA['id'], "QA-CSRF-2-{$suffix}");
    $msgTask = qa_mail_insert_message($pdo, null, $userTask['id'], "QA-TASK-OWN-{$suffix}");

    $insertAttachment = static function (int $messageId, string $filename, string $content, string $contentType = 'text/plain') use ($pdo): int {
        $stmt = $pdo->prepare("INSERT INTO mail_attachments (message_id, filename, content_type, size_bytes, content, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$messageId, $filename, $contentType, strlen($content), $content]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE mail_messages SET has_attachments = 1 WHERE id = ?')->execute([$messageId]);
        return $id;
    };
    $attAContent = 'QA ek içeriği A';
    $attA = $insertAttachment($msgA, 'qa-a.txt', $attAContent);
    $attB = $insertAttachment($msgB, 'qa-b.txt', 'QA ek içeriği B');
    $pdfAContent = "%PDF-1.4\n% QA PDF {$suffix}\n%%EOF\n";
    $attAPdf = $insertAttachment($msgA, 'qa-a.pdf', $pdfAContent, 'application/pdf');

    // İlgili Mailler kartı testi için mevcut bir teklif (yoksa aktif müşteri) kaydı.
    $relatedType = '';
    $relatedPath = '';
    $relatedId = 0;
    $quoteId = (int)$pdo->query('SELECT id FROM quotes WHERE deleted_at IS NULL ORDER BY id LIMIT 1')->fetchColumn();
    if ($quoteId > 0) {
        $relatedType = 'quote';
        $relatedId = $quoteId;
        $relatedPath = 'modules/quotes/view.php?id=' . $quoteId;
    } else {
        $customerId = (int)$pdo->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
        if ($customerId > 0) {
            $relatedType = 'customer';
            $relatedId = $customerId;
            $relatedPath = 'modules/customers/view.php?id=' . $customerId;
        }
    }
    if ($relatedType !== '') {
        $linkStmt = $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at)
            VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE created_by = VALUES(created_by)');
        $linkStmt->execute([$msgA, $relatedType, $relatedId, $userA['id']]);
        $linkStmt->execute([$msgB, $relatedType, $relatedId, $userB['id']]);
    }

    /* -------------------------------------------------------------- */
    /* 1) Fonksiyon düzeyi: veri görünürlüğü kuralları                */
    /* -------------------------------------------------------------- */
    qa_mail_check('A kendi mesajını görür', emailFindVisibleMessage($pdo, $msgA, $userA['id'], false) !== null);
    qa_mail_check('A, B mesajını görmez', emailFindVisibleMessage($pdo, $msgB, $userA['id'], false) === null);
    qa_mail_check('A, B sistem mesajını görmez', emailFindVisibleMessage($pdo, $msgBSystem, $userA['id'], false) === null);
    qa_mail_check('B sistem mesajını (account_id NULL) görür', emailFindVisibleMessage($pdo, $msgBSystem, $userB['id'], false) !== null);
    qa_mail_check('Çapraz mesajı A görmez (hesap B sahibi)', emailFindVisibleMessage($pdo, $msgCross, $userA['id'], false) === null);
    qa_mail_check('Çapraz mesajı B görmez (mesaj A sahibi)', emailFindVisibleMessage($pdo, $msgCross, $userB['id'], false) === null);
    qa_mail_check('Admin çapraz mesajı görür', emailFindVisibleMessage($pdo, $msgCross, $userA['id'], true) !== null);
    qa_mail_check('Kullanıcısız görünürlük filtresi mesaj ve hesap döndürmez',
        emailFindVisibleMessage($pdo, $msgA, 0, false) === null
        && emailVisibleAccounts($pdo, 0, false) === []
        && emailVisibilitySql('m', 0, false)[0] === '0=1');
    qa_mail_check('Geçersiz tablo takma adı görünürlük filtresini kapatır',
        emailVisibilitySql('m; DROP TABLE x', 1, true)[0] === '0=1');
    qa_mail_check('A, B hesabını göremez', !emailAccountVisible(['id' => $accB, 'user_id' => $userB['id']], $userA['id'], false));
    qa_mail_check('B kendi hesabını görür', emailAccountVisible(['id' => $accB, 'user_id' => $userB['id']], $userB['id'], false));
    $visibleA = array_map('intval', array_column(emailVisibleAccounts($pdo, $userA['id'], false), 'id'));
    $visibleB = array_map('intval', array_column(emailVisibleAccounts($pdo, $userB['id'], false), 'id'));
    qa_mail_check('A hesap listesinde yalnız accA var', in_array($accA, $visibleA, true) && !in_array($accB, $visibleA, true));
    qa_mail_check('B hesap listesinde yalnız accB var', in_array($accB, $visibleB, true) && !in_array($accA, $visibleB, true));

    /* -------------------------------------------------------------- */
    /* 2) HTTP oturumları                                             */
    /* -------------------------------------------------------------- */
    $httpA = qa_mail_client($baseUrl);
    $httpB = qa_mail_client($baseUrl);
    $httpC = qa_mail_client($baseUrl);
    $httpA->login($userA['username'], $userA['password']);
    $httpB->login($userB['username'], $userB['password']);
    $httpC->login($userC['username'], $userC['password']);
    $httpTask = qa_mail_client($baseUrl);
    $httpTask->login($userTask['username'], $userTask['password']);

    /* -------------------------------------------------------------- */
    /* 3) Modül yetkisi (crm.email)                                   */
    /* -------------------------------------------------------------- */
    $res = $httpA->request('GET', 'modules/email/index.php');
    qa_mail_check('Yetkili kullanıcı e-posta ana sayfasını açar (200)', $res['status'] === 200 && str_contains($res['body'], 'Gelen Kutusu'), 'durum=' . $res['status']);

    foreach ([
        'ana sayfa' => 'modules/email/index.php',
        'hesaplar' => 'modules/email/accounts.php',
        'yeni mail' => 'modules/email/compose.php',
    ] as $label => $path) {
        $res = $httpC->request('GET', $path);
        qa_mail_check("crm.email yetkisi kapalı kullanıcı {$label} sayfasına erişemez (403)", $res['status'] === 403, 'durum=' . $res['status']);
    }
    $res = $httpC->request('GET', "modules/email/view.php?id={$msgA}");
    qa_mail_check('crm.email yetkisi kapalı kullanıcı mail görüntüleyemez (403)', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpC->request('GET', "modules/email/attachment.php?id={$attA}");
    qa_mail_check('crm.email yetkisi kapalı kullanıcı ek indiremez (403)', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpC->request('GET', "modules/email/action.php?message_id={$msgCsrf1}&action=mark_read");
    qa_mail_check('crm.email yetkisi kapalı kullanıcı mail işlemi yapamaz (403)', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpC->request('GET', 'modules/email/ajax_entity_search.php?type=customer&q=qa');
    qa_mail_check('crm.email yetkisi kapalı kullanıcı varlık araması yapamaz (403)', $res['status'] === 403, 'durum=' . $res['status']);

    $menuA = $httpA->request('GET', 'dashboard.php');
    $menuC = $httpC->request('GET', 'dashboard.php');
    qa_mail_check('Yetkili kullanıcı üst menüde E-posta bağlantısını görür', str_contains($menuA['body'], 'modules/email/index.php'));
    qa_mail_check('Yetkisiz kullanıcı üst menüde E-posta bağlantısını görmez', !str_contains($menuC['body'], 'modules/email/index.php'));

    $res = $httpA->request('GET', 'modules/email/ajax_entity_search.php?type=ticket&q=qa');
    qa_mail_check('İzin verilmeyen kayıt türü araması 403 döner', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpA->request('GET', 'modules/email/ajax_entity_search.php?type=customer&q=qa');
    qa_mail_check('İzin verilen kayıt türü araması 200 döner', $res['status'] === 200, 'durum=' . $res['status']);

    // İlgili Mailler kartı: yetkili görür, crm.email kapalı kullanıcı görmez.
    if ($relatedType !== '') {
        $cardNeedle = 'data-related-mails="' . $relatedType . '"';
        $resOn = $httpA->request('GET', $relatedPath);
        qa_mail_check('Yetkili kullanıcı detay sayfasında İlgili Mailler kartını görür',
            $resOn['status'] === 200 && str_contains($resOn['body'], $cardNeedle) && str_contains($resOn['body'], 'İlgili Mailler'),
            'durum=' . $resOn['status'] . ' tür=' . $relatedType);
        qa_mail_check('İlgili Mailler kartı A’ya yalnız kendi mailini gösterir',
            str_contains($resOn['body'], "QA-A-OWN-{$suffix}") && !str_contains($resOn['body'], "QA-B-OWN-{$suffix}"));
        $resOnB = $httpB->request('GET', $relatedPath);
        qa_mail_check('İlgili Mailler kartı B’ye yalnız kendi mailini gösterir',
            $resOnB['status'] === 200 && str_contains($resOnB['body'], "QA-B-OWN-{$suffix}") && !str_contains($resOnB['body'], "QA-A-OWN-{$suffix}"),
            'durum=' . $resOnB['status']);
        $resOff = $httpC->request('GET', $relatedPath);
        qa_mail_check('crm.email kapalı kullanıcıda İlgili Mailler kartı gizlenir',
            $resOff['status'] === 200 && !str_contains($resOff['body'], $cardNeedle) && !str_contains($resOff['body'], 'İlgili Mailler'),
            'durum=' . $resOff['status'] . ' tür=' . $relatedType);
    } else {
        qa_mail_check('İlgili Mailler kartı testi için kayıt bulunamadı', false, 'teklif veya müşteri yok');
    }

    /* -------------------------------------------------------------- */
    /* 3b) E-posta görev oluşturma yetkisi                            */
    /* -------------------------------------------------------------- */
    $viewTaskForbiddenTitle = "QA-GOREV-YETKISIZ-{$suffix}";

    // Yalnız view (crm.activities view) kullanıcı: buton görünmez.
    $viewA = $httpA->request('GET', "modules/email/view.php?id={$msgA}");
    qa_mail_check('crm.activities view kullanıcı mail görünümünde Görev oluştur butonunu görmez',
        $viewA['status'] === 200
        && str_contains($viewA['body'], "QA-A-OWN-{$suffix}")
        && !str_contains($viewA['body'], 'Görev oluştur')
        && !str_contains($viewA['body'], 'Mailden Aksiyon Oluştur'),
        'durum=' . $viewA['status']);

    // Yalnız view kullanıcı: görev formu GET 403.
    $viewTaskForm = $httpA->request('GET', "modules/email/action.php?message_id={$msgA}&kind=task");
    qa_mail_check('crm.activities view kullanıcı görev formunda 403 alır',
        $viewTaskForm['status'] === 403 && str_contains($viewTaskForm['body'], 'Yetkisiz Erişim'),
        'durum=' . $viewTaskForm['status']);

    // Yalnız view kullanıcı: geçerli oturum CSRF token'ıyla POST create_action 403.
    $viewTaskCsrf = $httpA->csrf($viewA['body']);
    $viewTaskPost = $httpA->request('POST', 'modules/email/action.php', [
        'csrf_token' => $viewTaskCsrf,
        'action' => 'create_action',
        'message_id' => $msgA,
        'kind' => 'task',
        'title' => $viewTaskForbiddenTitle,
        'due_date' => date('Y-m-d'),
    ]);
    $forbiddenTaskCount = (int)$pdo->query("SELECT COUNT(*) FROM activities WHERE title = " . $pdo->quote($viewTaskForbiddenTitle))->fetchColumn();
    qa_mail_check('crm.activities view kullanıcı görev POST isteğinde 403 alır ve kayıt oluşmaz',
        $viewTaskCsrf !== ''
        && $viewTaskPost['status'] === 403
        && str_contains($viewTaskPost['body'], 'Yetkisiz Erişim')
        && $forbiddenTaskCount === 0,
        'durum=' . $viewTaskPost['status'] . ' csrf=' . ($viewTaskCsrf !== '' ? 'var' : 'yok') . ' kayıt=' . $forbiddenTaskCount);

    // crm.activities manage kullanıcı: buton görünür, form açılır, görev oluşur.
    $taskTitle = "QA-GOREV-{$suffix}";
    $viewTask = $httpTask->request('GET', "modules/email/view.php?id={$msgTask}");
    qa_mail_check('crm.activities manage kullanıcı mail görünümünde Görev oluştur butonunu görür',
        $viewTask['status'] === 200
        && str_contains($viewTask['body'], 'Görev oluştur')
        && str_contains($viewTask['body'], "modules/email/action.php?message_id={$msgTask}&kind=task"),
        'durum=' . $viewTask['status']);
    $taskForm = $httpTask->request('GET', "modules/email/action.php?message_id={$msgTask}&kind=task");
    $taskFormOk = $taskForm['status'] === 200
        && str_contains($taskForm['body'], 'name="action" value="create_action"')
        && str_contains($taskForm['body'], 'Görev Bilgileri');
    qa_mail_check('crm.activities manage kullanıcı görev formunu açar', $taskFormOk, 'durum=' . $taskForm['status']);
    $taskCsrf = $httpTask->csrf($taskForm['body']);
    $taskPost = $httpTask->request('POST', 'modules/email/action.php', [
        'csrf_token' => $taskCsrf,
        'action' => 'create_action',
        'message_id' => $msgTask,
        'kind' => 'task',
        'title' => $taskTitle,
        'description' => 'QA görev açıklaması',
        'due_date' => date('Y-m-d'),
    ]);
    $taskRow = $pdo->query("SELECT id, activity_type, user_id, status FROM activities WHERE title = " . $pdo->quote($taskTitle) . " AND deleted_at IS NULL LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $taskActivityId = (int)($taskRow['id'] ?? 0);
    $taskLink = $taskActivityId > 0
        ? (int)$pdo->query("SELECT COUNT(*) FROM mail_links WHERE message_id = {$msgTask} AND entity_type = 'activity' AND entity_id = {$taskActivityId}")->fetchColumn()
        : 0;
    $taskLocation = (string)(parse_url((string)$taskPost['location'], PHP_URL_PATH) ?: '');
    qa_mail_check('crm.activities manage kullanıcı e-posta görevini oluşturur',
        $taskCsrf !== ''
        && $taskPost['status'] >= 300 && $taskPost['status'] < 400
        && str_ends_with($taskLocation, '/modules/email/view.php')
        && $taskRow && $taskRow['activity_type'] === 'follow_up'
        && (int)$taskRow['user_id'] === $userTask['id']
        && $taskRow['status'] === 'pending'
        && $taskLink === 1,
        'durum=' . $taskPost['status'] . ' aktivite=' . $taskActivityId . ' tür=' . ($taskRow['activity_type'] ?? 'yok') . ' bağlantı=' . $taskLink . ' csrf=' . ($taskCsrf !== '' ? 'var' : 'yok'));

    /* -------------------------------------------------------------- */
    /* 4) HTTP veri görünürlüğü                                       */
    /* -------------------------------------------------------------- */
    $resAIndex = $httpA->request('GET', 'modules/email/index.php?folder=inbox');
    qa_mail_check('A gelen kutusu kendi mailini listeler', str_contains($resAIndex['body'], "QA-A-OWN-{$suffix}"));
    qa_mail_check('A gelen kutusu B mailini listelemez', !str_contains($resAIndex['body'], "QA-B-OWN-{$suffix}"));
    qa_mail_check('A gelen kutusu B sistem mailini listelemez', !str_contains($resAIndex['body'], "QA-B-SYSTEM-{$suffix}"));
    qa_mail_check('A gelen kutusu çapraz maili listelemez', !str_contains($resAIndex['body'], "QA-CROSS-{$suffix}"));

    $resBIndex = $httpB->request('GET', 'modules/email/index.php?folder=inbox');
    qa_mail_check('B gelen kutusu kendi mailini listeler', str_contains($resBIndex['body'], "QA-B-OWN-{$suffix}"));
    qa_mail_check('B gelen kutusu sistem mailini listeler', str_contains($resBIndex['body'], "QA-B-SYSTEM-{$suffix}"));
    qa_mail_check('B gelen kutusu A mailini listelemez', !str_contains($resBIndex['body'], "QA-A-OWN-{$suffix}"));
    qa_mail_check('B gelen kutusu çapraz maili listelemez', !str_contains($resBIndex['body'], "QA-CROSS-{$suffix}"));

    $res = $httpA->request('GET', "modules/email/view.php?id={$msgA}");
    qa_mail_check('A kendi mailini görüntüler (200)', $res['status'] === 200 && str_contains($res['body'], "QA-A-OWN-{$suffix}"), 'durum=' . $res['status']);

    foreach ([
        ['A → B mesajı', $httpA, $msgB],
        ['A → B sistem mesajı', $httpA, $msgBSystem],
        ['A → çapraz mesaj', $httpA, $msgCross],
        ['B → çapraz mesaj', $httpB, $msgCross],
        ['B → A mesajı', $httpB, $msgA],
    ] as [$label, $client, $msgId]) {
        $res = $client->request('GET', "modules/email/view.php?id={$msgId}");
        qa_mail_check("{$label} görüntüleme engellenir (yönlendirme)", $res['status'] >= 300 && $res['status'] < 400 && str_contains($res['location'], 'modules/email/index.php'), 'durum=' . $res['status'] . ' location=' . $res['location']);
    }

    $res = $httpA->request('GET', "modules/email/attachment.php?id={$attB}");
    qa_mail_check('A, B ekini indiremez (403)', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpB->request('GET', "modules/email/attachment.php?id={$attA}");
    qa_mail_check('B, A ekini indiremez (403)', $res['status'] === 403, 'durum=' . $res['status']);
    $res = $httpA->request('GET', "modules/email/attachment.php?id={$attA}");
    qa_mail_check('A kendi ekini indirir (200 + içerik)', $res['status'] === 200 && $res['body'] === $attAContent, 'durum=' . $res['status']);
    qa_mail_check('Ek indirme yanıtında CSP sandbox ve nosniff başlığı var',
        stripos($res['headers'], 'Content-Security-Policy: sandbox') !== false && stripos($res['headers'], 'X-Content-Type-Options: nosniff') !== false);

    $res = $httpA->request('GET', "modules/email/attachment.php?id={$attAPdf}&inline=1");
    qa_mail_check('PDF eki inline sunulur ve CSP sandbox + nosniff başlığı taşır',
        $res['status'] === 200 && $res['body'] === $pdfAContent
        && stripos($res['headers'], 'Content-Type: application/pdf') !== false
        && stripos($res['headers'], 'Content-Disposition: inline') !== false
        && stripos($res['headers'], 'Content-Security-Policy: sandbox') !== false
        && stripos($res['headers'], "default-src 'none'") !== false
        && stripos($res['headers'], "frame-ancestors 'self'") !== false
        && stripos($res['headers'], 'X-Content-Type-Options: nosniff') !== false,
        'durum=' . $res['status'] . ' başlıklar=' . str_replace("\r\n", ' | ', trim($res['headers'])));

    /* -------------------------------------------------------------- */
    /* 5) Hesap sahipliği ve hesap kaydı sıkılaştırmaları             */
    /* -------------------------------------------------------------- */
    $page = $httpA->request('GET', 'modules/email/accounts.php');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/accounts.php', [
        'csrf_token' => $token, 'action' => 'delete', 'id' => $accB,
    ]);
    $existsB = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE id = {$accB}")->fetchColumn();
    qa_mail_check('A, B hesabını silemez (kayıt korunur)', $res['status'] >= 300 && $res['status'] < 400 && $existsB === 1, 'durum=' . $res['status'] . ' kalan=' . $existsB);

    $page = $httpA->request('GET', 'modules/email/accounts.php');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/accounts.php', [
        'csrf_token' => $token, 'action' => 'toggle', 'id' => $accB,
    ]);
    $activeB = (int)$pdo->query("SELECT is_active FROM mail_accounts WHERE id = {$accB}")->fetchColumn();
    qa_mail_check('A, B hesabının durumunu değiştiremez', $activeB === 1 && $res['status'] >= 300 && $res['status'] < 400, 'is_active=' . $activeB);

    // Başka kullanıcının hesabıyla taslak oluşturma denemesi
    $page = $httpA->request('GET', 'modules/email/compose.php?mode=new');
    $token = $httpA->csrf($page['body']);
    $crossDraftSubject = "QA-CROSSACC-DRAFT-{$suffix}";
    $res = $httpA->request('POST', 'modules/email/compose.php', [
        'csrf_token' => $token, 'submit_action' => 'draft', 'account_id' => $accB,
        'to' => 'qa-alici@example.invalid', 'subject' => $crossDraftSubject, 'body' => 'QA',
    ]);
    $crossDraftCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE subject = " . $pdo->quote($crossDraftSubject))->fetchColumn();
    qa_mail_check('A, B hesabıyla taslak oluşturamaz', $res['status'] >= 300 && $res['status'] < 400 && $crossDraftCount === 0, 'durum=' . $res['status'] . ' taslak=' . $crossDraftCount);

    // Geçerli CSRF ile kayıt: sahip zorla A, parola şifreli saklanır
    $saveName = "QA-SAVE-{$suffix}";
    $plainPass = 'DuzMetin!' . $suffix;
    $page = $httpA->request('GET', 'modules/email/accounts.php');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/accounts.php', [
        'csrf_token' => $token, 'action' => 'save', 'name' => $saveName, 'host' => 'imap.qa.invalid',
        'port' => 993, 'encryption' => 'ssl', 'username' => "qa-save-{$suffix}@example.invalid",
        'password' => $plainPass, 'folder' => 'INBOX', 'is_active' => 1, 'owner_user_id' => $userB['id'],
    ]);
    $saved = $pdo->query("SELECT * FROM mail_accounts WHERE name = " . $pdo->quote($saveName) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Geçerli CSRF ile hesap kaydı oluşur', $res['status'] >= 300 && $res['status'] < 400 && $saved !== false, 'durum=' . $res['status']);
    if ($saved) {
        qa_mail_check('Normal kullanıcı hesap sahibini başkası olarak seçemez', (int)$saved['user_id'] === $userA['id'], 'user_id=' . $saved['user_id']);
        $savedVersion = secretCipherVersion((string)$saved['password']);
        qa_mail_check('Hesap parolası etkin anahtar sürümüyle şifreli saklanır', secretIsEncrypted((string)$saved['password']) && $savedVersion === secretActiveKeyVersion() && $saved['password'] !== $plainPass, 'sürüm=' . $savedVersion);
        qa_mail_check('Hesap parolası geri çözülebilir', secretDecrypt((string)$saved['password']) === $plainPass);

        $savedId = (int)$saved['id'];
        $prefixedPass = 'enc:v1:kullanici-parolasi-' . $suffix;
        $prefixedSmtp = 'enc:v1:smtp-parolasi-' . $suffix;
        $page = $httpA->request('GET', 'modules/email/accounts.php?edit=' . $savedId);
        $token = $httpA->csrf($page['body']);
        $res = $httpA->request('POST', 'modules/email/accounts.php', [
            'csrf_token' => $token, 'action' => 'save', 'id' => $savedId, 'name' => (string)$saved['name'],
            'host' => (string)$saved['host'], 'port' => (int)$saved['port'], 'encryption' => (string)$saved['encryption'],
            'username' => (string)$saved['username'], 'password' => $prefixedPass, 'folder' => (string)$saved['folder'],
            'smtp_host' => 'mock', 'smtp_port' => 587, 'smtp_password' => $prefixedSmtp, 'is_active' => 1,
        ]);
        $updated = $pdo->query("SELECT password, smtp_password FROM mail_accounts WHERE id = {$savedId}")->fetch(PDO::FETCH_ASSOC);
        qa_mail_check('enc:v1: önekli düz parola şifrelenerek saklanır',
            $res['status'] >= 300 && $res['status'] < 400 && $updated
            && $updated['password'] !== $prefixedPass && secretCipherVersion((string)$updated['password']) === secretActiveKeyVersion()
            && secretDecryptStrict((string)$updated['password']) === $prefixedPass
            && $updated['smtp_password'] !== $prefixedSmtp && secretDecryptStrict((string)$updated['smtp_password']) === $prefixedSmtp,
            'durum=' . $res['status']);

        $beforeBlank = $pdo->query("SELECT password, smtp_password FROM mail_accounts WHERE id = {$savedId}")->fetch(PDO::FETCH_ASSOC);
        $page = $httpA->request('GET', 'modules/email/accounts.php?edit=' . $savedId);
        $token = $httpA->csrf($page['body']);
        $res = $httpA->request('POST', 'modules/email/accounts.php', [
            'csrf_token' => $token, 'action' => 'save', 'id' => $savedId, 'name' => (string)$saved['name'],
            'host' => (string)$saved['host'], 'port' => (int)$saved['port'], 'encryption' => (string)$saved['encryption'],
            'username' => (string)$saved['username'], 'password' => '', 'folder' => (string)$saved['folder'],
            'smtp_host' => 'mock', 'smtp_port' => 587, 'smtp_password' => '', 'is_active' => 1,
        ]);
        $afterBlank = $pdo->query("SELECT password, smtp_password FROM mail_accounts WHERE id = {$savedId}")->fetch(PDO::FETCH_ASSOC);
        qa_mail_check('Parola alanları boş bırakılınca mevcut şifreli değerler aynen korunur',
            $res['status'] >= 300 && $res['status'] < 400 && $beforeBlank && $afterBlank
            && $afterBlank['password'] === $beforeBlank['password']
            && $afterBlank['smtp_password'] === $beforeBlank['smtp_password'],
            'durum=' . $res['status']);
    } else {
        qa_mail_check('Normal kullanıcı hesap sahibini başkası olarak seçemez', false, 'kayıt bulunamadı');
        qa_mail_check('Hesap parolası etkin anahtar sürümüyle şifreli saklanır', false, 'kayıt bulunamadı');
        qa_mail_check('Hesap parolası geri çözülebilir', false, 'kayıt bulunamadı');
        qa_mail_check('enc:v1: önekli düz parola şifrelenerek saklanır', false, 'kayıt bulunamadı');
        qa_mail_check('Parola alanları boş bırakılınca mevcut şifreli değerler aynen korunur', false, 'kayıt bulunamadı');
    }

    // Geçersiz sunucu adı reddedilir
    $badHostName = "QA-BADHOST-{$suffix}";
    $page = $httpA->request('GET', 'modules/email/accounts.php');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/accounts.php', [
        'csrf_token' => $token, 'action' => 'save', 'name' => $badHostName, 'host' => 'bad host!',
        'port' => 993, 'encryption' => 'ssl', 'username' => 'qa@example.invalid', 'password' => 'Gizli123!', 'is_active' => 1,
    ]);
    $badHostCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE name = " . $pdo->quote($badHostName))->fetchColumn();
    qa_mail_check('Geçersiz IMAP sunucu adı reddedilir', $badHostCount === 0, 'kayıt=' . $badHostCount);

    /* -------------------------------------------------------------- */
    /* 6) CSRF kontrolleri                                            */
    /* -------------------------------------------------------------- */
    $csrfName = "QA-CSRF-SAVE-{$suffix}";
    $csrfPayload = [
        'action' => 'save', 'name' => $csrfName, 'host' => 'imap.qa.invalid', 'port' => 993,
        'encryption' => 'ssl', 'username' => 'qa-csrf@example.invalid', 'password' => 'Gizli123!', 'is_active' => 1,
    ];
    // Token yok
    $res = $httpA->request('POST', 'modules/email/accounts.php', $csrfPayload);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE name = " . $pdo->quote($csrfName))->fetchColumn();
    qa_mail_check('CSRF tokensiz hesap kaydı reddedilir', $res['status'] >= 300 && $res['status'] < 400 && $count === 0, 'durum=' . $res['status'] . ' kayıt=' . $count);

    // Yanlış token
    $res = $httpA->request('POST', 'modules/email/accounts.php', $csrfPayload + ['csrf_token' => str_repeat('a', 64)]);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE name = " . $pdo->quote($csrfName))->fetchColumn();
    qa_mail_check('CSRF yanlış token ile hesap kaydı reddedilir', $res['status'] >= 300 && $res['status'] < 400 && $count === 0, 'durum=' . $res['status'] . ' kayıt=' . $count);

    // Başka oturumun token'ı
    $pageA = $httpA->request('GET', 'modules/email/accounts.php');
    $tokenA = $httpA->csrf($pageA['body']);
    $csrfNameB = "QA-CSRF-B-{$suffix}";
    $payloadB = [
        'csrf_token' => $tokenA, 'action' => 'save', 'name' => $csrfNameB, 'host' => 'imap.qa.invalid', 'port' => 993,
        'encryption' => 'ssl', 'username' => 'qa-csrf-b@example.invalid', 'password' => 'Gizli123!', 'is_active' => 1,
    ];
    $res = $httpB->request('POST', 'modules/email/accounts.php', $payloadB);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE name = " . $pdo->quote($csrfNameB))->fetchColumn();
    qa_mail_check('Başka oturumun CSRF token\'ı reddedilir', $res['status'] >= 300 && $res['status'] < 400 && $count === 0, 'durum=' . $res['status'] . ' kayıt=' . $count);

    // action.php: tokensiz / yanlış token / geçerli token / tek kullanımlık
    $res = $httpA->request('POST', 'modules/email/action.php', ['action' => 'mark_read', 'message_id' => $msgCsrf1]);
    $isRead = (int)$pdo->query("SELECT is_read FROM mail_messages WHERE id = {$msgCsrf1}")->fetchColumn();
    qa_mail_check('CSRF tokensiz mail işlemi reddedilir', $isRead === 0 && $res['status'] >= 300 && $res['status'] < 400, 'durum=' . $res['status'] . ' is_read=' . $isRead);

    $res = $httpA->request('POST', 'modules/email/action.php', ['csrf_token' => str_repeat('b', 64), 'action' => 'mark_read', 'message_id' => $msgCsrf1]);
    $isRead = (int)$pdo->query("SELECT is_read FROM mail_messages WHERE id = {$msgCsrf1}")->fetchColumn();
    qa_mail_check('CSRF yanlış token ile mail işlemi reddedilir', $isRead === 0 && $res['status'] >= 300 && $res['status'] < 400, 'durum=' . $res['status'] . ' is_read=' . $isRead);

    $page = $httpA->request('GET', 'modules/email/compose.php?mode=new');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/action.php', ['csrf_token' => $token, 'action' => 'mark_read', 'message_id' => $msgCsrf1]);
    $isRead = (int)$pdo->query("SELECT is_read FROM mail_messages WHERE id = {$msgCsrf1}")->fetchColumn();
    qa_mail_check('Geçerli CSRF token ile mail işlemi çalışır', $isRead === 1 && $res['status'] >= 300 && $res['status'] < 400, 'durum=' . $res['status'] . ' is_read=' . $isRead);

    $res = $httpA->request('POST', 'modules/email/action.php', ['csrf_token' => $token, 'action' => 'mark_unread', 'message_id' => $msgCsrf2]);
    $isRead2 = (int)$pdo->query("SELECT is_read FROM mail_messages WHERE id = {$msgCsrf2}")->fetchColumn();
    qa_mail_check('Aynı CSRF token ikinci kez kullanılamaz', $isRead2 === 0, 'is_read=' . $isRead2);

    // compose.php: tokensiz taslak kaydı reddedilir
    $csrfDraftSubject = "QA-CSRF-DRAFT-{$suffix}";
    $res = $httpA->request('POST', 'modules/email/compose.php', [
        'submit_action' => 'draft', 'account_id' => $accA, 'to' => 'qa-alici@example.invalid',
        'subject' => $csrfDraftSubject, 'body' => 'QA',
    ]);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE subject = " . $pdo->quote($csrfDraftSubject))->fetchColumn();
    qa_mail_check('CSRF tokensiz taslak kaydı reddedilir', $res['status'] >= 300 && $res['status'] < 400 && $count === 0, 'durum=' . $res['status'] . ' taslak=' . $count);

    // compose.php: geçerli CSRF ile taslak kaydı çalışır
    $validDraftSubject = "QA-VALID-DRAFT-{$suffix}";
    $page = $httpA->request('GET', 'modules/email/compose.php?mode=new');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/compose.php', [
        'csrf_token' => $token, 'submit_action' => 'draft', 'account_id' => $accA,
        'to' => 'qa-alici@example.invalid', 'subject' => $validDraftSubject, 'body' => 'QA',
    ]);
    $validDraft = $pdo->query("SELECT user_id, folder, account_id FROM mail_messages WHERE subject = " . $pdo->quote($validDraftSubject) . " LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Geçerli CSRF ile taslak kaydı oluşur (sahip A)',
        $res['status'] >= 300 && $res['status'] < 400 && $validDraft !== false
        && (int)$validDraft['user_id'] === $userA['id'] && $validDraft['folder'] === 'drafts' && (int)$validDraft['account_id'] === $accA,
        'durum=' . $res['status']);

    /* -------------------------------------------------------------- */
    /* 6b) Taslaktaki eklerin SMTP ile gönderilmesi                   */
    /* -------------------------------------------------------------- */
    $smtpCapture = qa_mail_start_smtp_capture();
    $accDraftSend = $insertAccount($userA['id'], 'draft-send');
    $pdo->prepare("UPDATE mail_accounts SET smtp_host = '127.0.0.1', smtp_port = ?, smtp_encryption = NULL, smtp_username = '', smtp_password = '', smtp_from_email = 'qa-gonderen@example.com' WHERE id = ?")
        ->execute([(int)$smtpCapture['port'], $accDraftSend]);
    $draftAttName = 'qa-taslak-eki.txt';
    $draftAttContent = "QA taslak eki içeriği {$suffix}\n";
    $uploadPath = $smtpCapture['dir'] . DIRECTORY_SEPARATOR . $draftAttName;
    file_put_contents($uploadPath, $draftAttContent);
    $draftSendSubject = "QA-DRAFT-SEND-ATT-{$suffix}";
    $draftSendBody = "QA taslak gövdesi {$suffix}";
    $page = $httpA->request('GET', 'modules/email/compose.php?mode=new');
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/compose.php', [
        'csrf_token' => $token, 'submit_action' => 'draft', 'account_id' => $accDraftSend,
        'to' => 'qa-alici@example.invalid', 'subject' => $draftSendSubject, 'body' => $draftSendBody,
        'attachments[0]' => new CURLFile($uploadPath, 'text/plain', $draftAttName),
    ]);
    $draftSendRow = $pdo->query("SELECT id FROM mail_messages WHERE subject = " . $pdo->quote($draftSendSubject) . " AND folder = 'drafts' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $draftSendId = (int)($draftSendRow['id'] ?? 0);
    $draftAttStored = false;
    if ($draftSendId > 0) {
        $st = $pdo->prepare('SELECT filename, content, file_path FROM mail_attachments WHERE message_id = ? LIMIT 1');
        $st->execute([$draftSendId]);
        $draftAttStored = $st->fetch(PDO::FETCH_ASSOC);
    }
    qa_mail_check('Taslak, yüklenen ekle kaydedilir',
        $res['status'] >= 300 && $res['status'] < 400 && $draftSendId > 0
        && $draftAttStored && $draftAttStored['filename'] === $draftAttName && emailAttachmentReadContent($draftAttStored) === $draftAttContent,
        'durum=' . $res['status'] . ' taslak=' . $draftSendId . ' ek=' . ($draftAttStored ? 'var' : 'yok'));

    $page = $httpA->request('GET', 'modules/email/compose.php?draft=' . $draftSendId);
    $token = $httpA->csrf($page['body']);
    $res = $httpA->request('POST', 'modules/email/compose.php', [
        'csrf_token' => $token, 'submit_action' => 'send', 'draft_id' => $draftSendId,
        'account_id' => $accDraftSend, 'to' => 'qa-alici@example.invalid',
        'subject' => $draftSendSubject, 'body' => $draftSendBody,
    ]);
    // 2. faz: gönderim 8 sn geri al süresiyle kuyruğa alınır; testte süreyi geçirip gönder.
    $pdo->exec("UPDATE mail_send_queue SET send_after = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE status = 'queued'");
    $dbg = emailProcessSendQueue($pdo, 10); error_log('DBG_QUEUE=' . json_encode($dbg));
    $newSentId = 0;
    if (preg_match('/[?&](?:id|open)=(\d+)/', (string)$res['location'], $m)) {
        $newSentId = (int)$m[1];
    }
    $deadline = microtime(true) + 5;
    while (!is_file($smtpCapture['out']) && microtime(true) < $deadline) {
        usleep(50000);
    }
    $rawMime = is_file($smtpCapture['out']) ? (string)file_get_contents($smtpCapture['out']) : '';
    $mimeCompact = preg_replace('/\s+/', '', $rawMime) ?? '';
    $smtpHasContent = $rawMime !== '' && str_contains($mimeCompact, base64_encode($draftAttContent));
    $smtpHasFilename = $rawMime !== '' && stripos($rawMime, $draftAttName) !== false;
    qa_mail_check('Taslaktan gönderimde önceden yüklenen ek SMTP iletisine eklenir',
        $res['status'] >= 300 && $res['status'] < 400 && $newSentId > 0 && $smtpHasContent && $smtpHasFilename,
        'durum=' . $res['status'] . ' yeni=' . $newSentId . ' mime=' . strlen($rawMime) . ' içerik=' . ($smtpHasContent ? 'var' : 'yok') . ' ad=' . ($smtpHasFilename ? 'var' : 'yok'));

    $sentAtt = false;
    $sentRow = false;
    if ($newSentId > 0) {
        $sentRow = $pdo->query("SELECT id, folder, send_status FROM mail_messages WHERE id = {$newSentId}")->fetch(PDO::FETCH_ASSOC);
        $st = $pdo->prepare('SELECT filename, content, file_path FROM mail_attachments WHERE message_id = ? LIMIT 1');
        $st->execute([$newSentId]);
        $sentAtt = $st->fetch(PDO::FETCH_ASSOC);
    }
    $draftLeftCount = $draftSendId > 0 ? (int)$pdo->query("SELECT COUNT(*) FROM mail_messages WHERE id = {$draftSendId}")->fetchColumn() : -1;
    qa_mail_check('Taslak gönderilince ek yeni gönderilen mesaja taşınır',
        $sentRow && $sentRow['folder'] === 'sent' && $sentRow['send_status'] === 'sent'
        && $sentAtt && $sentAtt['filename'] === $draftAttName && emailAttachmentReadContent($sentAtt) === $draftAttContent
        && $draftLeftCount === 0,
        'mesaj=' . ($sentRow ? $sentRow['folder'] . '/' . $sentRow['send_status'] : 'yok') . ' ek=' . ($sentAtt ? 'var' : 'yok') . ' taslak_kalan=' . $draftLeftCount);

    qa_mail_stop_smtp_capture($smtpCapture);

    /* -------------------------------------------------------------- */
    /* 7) Hesap sahibi değişimi ve silme tutarlılığı                  */
    /* -------------------------------------------------------------- */
    $admin = $makeUser('admin', [], 'admin');
    $httpAdmin = qa_mail_client($baseUrl);
    $httpAdmin->login($admin['username'], $admin['password']);

    // İlgili Mailler kartı hedef kayıt modülü yetkisi: crm.email yetkisi ve
    // mail görünürlüğü olsa da hedef modül yetkisi yoksa kart gizlenir.
    $targetEntityId = 900000000 + random_int(1, 50000000);
    $pdo->prepare('INSERT INTO mail_links (message_id, entity_type, entity_id, created_by, created_at)
        VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE created_by = VALUES(created_by)')
        ->execute([$msgA, 'ticket', $targetEntityId, $userA['id']]);
    $previousSession = $_SESSION ?? null;
    $_SESSION = ['user_id' => (int)$admin['id'], 'user_role' => 'admin'];
    $cardForAdmin = emailRelatedMailsHtml($pdo, 'ticket', $targetEntityId);
    $_SESSION = ['user_id' => (int)$userA['id'], 'user_role' => 'user'];
    $userAEmailAllowed = canAccessModule('crm.email', 'view');
    $userATicketAllowed = emailCanAccessEntity('ticket');
    $cardWithoutTargetPermission = emailRelatedMailsHtml($pdo, 'ticket', $targetEntityId);
    if ($previousSession === null) {
        unset($_SESSION);
    } else {
        $_SESSION = $previousSession;
    }
    qa_mail_check('İlgili Mailler kartı hedef kayıt modülü yetkisi yoksa gizlenir',
        str_contains($cardForAdmin, 'data-related-mails="ticket"')
        && str_contains($cardForAdmin, "QA-A-OWN-{$suffix}")
        && $userAEmailAllowed && !$userATicketAllowed && $cardWithoutTargetPermission === '',
        'email=' . var_export($userAEmailAllowed, true) . ' ticket=' . var_export($userATicketAllowed, true));

    $accOwner = $insertAccount($userA['id'], 'owner');
    $msgOwner = qa_mail_insert_message($pdo, $accOwner, $userA['id'], "QA-OWNER-{$suffix}");
    $savePayload = [
        'action' => 'save', 'id' => $accOwner, 'name' => "QA Hesap owner {$suffix}",
        'host' => 'imap.qa.invalid', 'port' => 993, 'encryption' => 'ssl',
        'username' => "qa-owner-{$suffix}@example.invalid", 'password' => '', 'folder' => 'INBOX',
        'smtp_host' => '', 'smtp_port' => 0, 'smtp_encryption' => '', 'smtp_username' => '',
        'smtp_password' => '', 'smtp_from_email' => '', 'is_active' => 1, 'owner_user_id' => $userB['id'],
    ];
    $page = $httpAdmin->request('GET', 'modules/email/accounts.php?edit=' . $accOwner);
    $savePayload['csrf_token'] = $httpAdmin->csrf($page['body']);
    $res = $httpAdmin->request('POST', 'modules/email/accounts.php', $savePayload);
    $accOwnerRow = $pdo->query("SELECT user_id FROM mail_accounts WHERE id = {$accOwner}")->fetch(PDO::FETCH_ASSOC);
    $msgOwnerRow = $pdo->query("SELECT user_id, account_id FROM mail_messages WHERE id = {$msgOwner}")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Hesap sahibi değişince mevcut mailler yeni sahibe aktarılır ve yeni sahibe görünür',
        $res['status'] >= 300 && $res['status'] < 400 && $accOwnerRow && (int)$accOwnerRow['user_id'] === $userB['id']
        && $msgOwnerRow && (int)$msgOwnerRow['user_id'] === $userB['id']
        && emailFindVisibleMessage($pdo, $msgOwner, $userB['id'], false) !== null
        && emailFindVisibleMessage($pdo, $msgOwner, $userA['id'], false) === null,
        'durum=' . $res['status'] . ' mail_owner=' . ($msgOwnerRow['user_id'] ?? 'yok'));

    $page = $httpAdmin->request('GET', 'modules/email/accounts.php?edit=' . $accOwner);
    $savePayload['csrf_token'] = $httpAdmin->csrf($page['body']);
    $savePayload['owner_user_id'] = 0;
    $res = $httpAdmin->request('POST', 'modules/email/accounts.php', $savePayload);
    $accOwnerRow = $pdo->query("SELECT user_id FROM mail_accounts WHERE id = {$accOwner}")->fetch(PDO::FETCH_ASSOC);
    $msgOwnerRow = $pdo->query("SELECT user_id, account_id FROM mail_messages WHERE id = {$msgOwner}")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Hesap sahipsiz sisteme alınınca mailler eski sahibinden ayrılmaz',
        $res['status'] >= 300 && $res['status'] < 400 && $accOwnerRow && $accOwnerRow['user_id'] === null
        && $msgOwnerRow && (int)$msgOwnerRow['user_id'] === $userB['id'] && $msgOwnerRow['account_id'] === null
        && emailFindVisibleMessage($pdo, $msgOwner, $userB['id'], false) !== null,
        'durum=' . $res['status'] . ' account=' . (string)($msgOwnerRow['account_id'] ?? 'null'));

    $page = $httpAdmin->request('GET', 'modules/email/accounts.php');
    $token = $httpAdmin->csrf($page['body']);
    $res = $httpAdmin->request('POST', 'modules/email/accounts.php', ['csrf_token' => $token, 'action' => 'delete', 'id' => $accOwner]);
    $accStill = (int)$pdo->query("SELECT COUNT(*) FROM mail_accounts WHERE id = {$accOwner}")->fetchColumn();
    $msgOwnerRow = $pdo->query("SELECT user_id, account_id FROM mail_messages WHERE id = {$msgOwner}")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Hesap silinince mailler sahipliğini korur ve eski sahibe görünür',
        $res['status'] >= 300 && $res['status'] < 400 && $accStill === 0 && $msgOwnerRow
        && $msgOwnerRow['account_id'] === null && (int)$msgOwnerRow['user_id'] === $userB['id']
        && emailFindVisibleMessage($pdo, $msgOwner, $userB['id'], false) !== null,
        'durum=' . $res['status'] . ' kalan_hesap=' . $accStill);

    // Eski/bozuk sahiplik: hesap sahibi B, mesaj sahibi A. Silme öncesi B'ye çekilir.
    $accDetach = $insertAccount($userB['id'], 'detach');
    $msgDetach = qa_mail_insert_message($pdo, $accDetach, $userA['id'], "QA-DETACH-{$suffix}");
    $detachAccount = $pdo->query("SELECT * FROM mail_accounts WHERE id = {$accDetach}")->fetch(PDO::FETCH_ASSOC);
    emailAccountDetachMessages($pdo, $detachAccount, $admin['id']);
    $msgDetachRow = $pdo->query("SELECT user_id, account_id FROM mail_messages WHERE id = {$msgDetach}")->fetch(PDO::FETCH_ASSOC);
    qa_mail_check('Silme öncesi eski sahipli mail hesabın güncel sahibine bağlanır',
        $msgDetachRow && (int)$msgDetachRow['user_id'] === $userB['id'] && $msgDetachRow['account_id'] === null
        && emailFindVisibleMessage($pdo, $msgDetach, $userB['id'], false) !== null
        && emailFindVisibleMessage($pdo, $msgDetach, $userA['id'], false) === null);

    // Sistem hesabı silinirken sahipli mailler korunur, sahipsiz kalanlar silen yöneticiye bağlanır.
    $accSystem = $insertAccount(null, 'system');
    $msgSysA = qa_mail_insert_message($pdo, $accSystem, $userA['id'], "QA-SYS-A-{$suffix}");
    $msgSysB = qa_mail_insert_message($pdo, $accSystem, $userB['id'], "QA-SYS-B-{$suffix}");
    $sysAccount = $pdo->query("SELECT * FROM mail_accounts WHERE id = {$accSystem}")->fetch(PDO::FETCH_ASSOC);
    emailAccountDetachMessages($pdo, $sysAccount, $admin['id']);
    $sysRows = [];
    foreach ($pdo->query("SELECT id, user_id, account_id FROM mail_messages WHERE id IN ({$msgSysA}, {$msgSysB})")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sysRows[(int)$row['id']] = $row;
    }
    qa_mail_check('Sistem hesabı silinince sahipli mailler korunur ve hesapsız kalır',
        isset($sysRows[$msgSysA], $sysRows[$msgSysB])
        && (int)$sysRows[$msgSysA]['user_id'] === $userA['id'] && $sysRows[$msgSysA]['account_id'] === null
        && (int)$sysRows[$msgSysB]['user_id'] === $userB['id'] && $sysRows[$msgSysB]['account_id'] === null
        && emailFindVisibleMessage($pdo, $msgSysA, $userA['id'], false) !== null
        && emailFindVisibleMessage($pdo, $msgSysB, $userB['id'], false) !== null);
    $pdo->prepare('DELETE FROM mail_accounts WHERE id = ?')->execute([$accSystem]);

    /* -------------------------------------------------------------- */
    /* 9) Klasör izolasyonu: aynı adlı klasörler, kullanıcı bazlı     */
    /* -------------------------------------------------------------- */
    $folderA = "QA-FOLDER-A-{$suffix}";
    $folderB = "QA-FOLDER-B-{$suffix}";
    $sharedFolder = "QA-SHARED-FOLDER-{$suffix}";

    // Her kullanıcıya ayrı klasör oluştur
    $pdo->prepare("INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, 0, NOW())")->execute([$userA['id'], $folderA]);
    $pdo->prepare("INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, 0, NOW())")->execute([$userB['id'], $folderB]);
    // Aynı adlı klasör: her iki kullanıcıda da aynı isim
    $pdo->prepare("INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, 0, NOW())")->execute([$userA['id'], $sharedFolder]);
    $pdo->prepare("INSERT INTO mail_folders (user_id, name, sort_order, created_at) VALUES (?, ?, 0, NOW())")->execute([$userB['id'], $sharedFolder]);

    // B, A'nın klasörünü yeniden adlandırmaya çalışır → başarısız olmalı
    $pageB = $httpB->request('GET', 'modules/email/compose.php?mode=new');
    $tokenB = $httpB->csrf($pageB['body']);
    $res = $httpB->request('POST', 'modules/email/action.php', [
        'csrf_token' => $tokenB,
        'action' => 'folder_rename',
        'old_name' => $folderA,
        'new_name' => "QA-HACKED-{$suffix}",
    ]);
    $aFolderStillThere = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userA['id']} AND name = " . $pdo->quote($folderA))->fetchColumn();
    qa_mail_check('B, A\'nın klasörünü yeniden adlandıramaz', $aFolderStillThere === 1, 'durum=' . $res['status']);

    // B, A'nın klasörünü silmeye çalışır → başarısız olmalı
    $pageB = $httpB->request('GET', 'modules/email/compose.php?mode=new');
    $tokenB = $httpB->csrf($pageB['body']);
    $res = $httpB->request('POST', 'modules/email/action.php', [
        'csrf_token' => $tokenB,
        'action' => 'folder_delete',
        'name' => $folderA,
    ]);
    $aFolderStillThere2 = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userA['id']} AND name = " . $pdo->quote($folderA))->fetchColumn();
    qa_mail_check('B, A\'nın klasörünü silemez', $aFolderStillThere2 === 1, 'durum=' . $res['status']);

    // emailUserFolders admin için de sadece kendi klasörlerini döner
    qa_mail_check('emailUserFolders admin için de sadece kendi klasörlerini döner',
        !in_array($folderA, emailUserFolders($pdo, $userB['id'], true), true));

    // Aynı adlı klasörler: B kendi sharedFolder'ını yeniden adlandırır, A'nınki korunur
    $pageB = $httpB->request('GET', 'modules/email/compose.php?mode=new');
    $tokenB = $httpB->csrf($pageB['body']);
    $res = $httpB->request('POST', 'modules/email/action.php', [
        'csrf_token' => $tokenB,
        'action' => 'folder_rename',
        'old_name' => $sharedFolder,
        'new_name' => "QA-RENAMED-B-{$suffix}",
    ]);
    $bRenamed = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userB['id']} AND name = " . $pdo->quote("QA-RENAMED-B-{$suffix}"))->fetchColumn();
    $aSharedUnchanged = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userA['id']} AND name = " . $pdo->quote($sharedFolder))->fetchColumn();
    qa_mail_check('Aynı adlı klasörlerde B rename yalnız B\'yi etkiler (A korunur)',
        $bRenamed === 1 && $aSharedUnchanged === 1,
        'durum=' . $res['status'] . ' B_yenilendi=' . $bRenamed . ' A_korundu=' . $aSharedUnchanged);

    // B kendi renamed klasörünü siler, A'nın aynı adlı klasörü korunur
    $pageB = $httpB->request('GET', 'modules/email/compose.php?mode=new');
    $tokenB = $httpB->csrf($pageB['body']);
    $res = $httpB->request('POST', 'modules/email/action.php', [
        'csrf_token' => $tokenB,
        'action' => 'folder_delete',
        'name' => "QA-RENAMED-B-{$suffix}",
    ]);
    $bDeleted = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userB['id']} AND name = " . $pdo->quote("QA-RENAMED-B-{$suffix}"))->fetchColumn();
    $aSharedStillThere = (int)$pdo->query("SELECT COUNT(*) FROM mail_folders WHERE user_id = {$userA['id']} AND name = " . $pdo->quote($sharedFolder))->fetchColumn();
    qa_mail_check('Aynı adlı klasörlerde B delete yalnız B\'yi etkiler (A korunur)',
        $bDeleted === 0 && $aSharedStillThere === 1,
        'durum=' . $res['status'] . ' B_silindi=' . $bDeleted . ' A_korundu=' . $aSharedStillThere);

    // Temizlik: test klasörlerini sil
    $pdo->prepare("DELETE FROM mail_folders WHERE user_id = ? AND name = ?")->execute([$userA['id'], $folderA]);
    $pdo->prepare("DELETE FROM mail_folders WHERE user_id = ? AND name = ?")->execute([$userB['id'], $folderB]);
    $pdo->prepare("DELETE FROM mail_folders WHERE user_id = ? AND name = ?")->execute([$userA['id'], $sharedFolder]);
    $pdo->prepare("DELETE FROM mail_folders WHERE user_id = ? AND name = ?")->execute([$userB['id'], $sharedFolder]);
    $pdo->prepare("DELETE FROM mail_folders WHERE user_id = ? AND name = ?")->execute([$userB['id'], "QA-RENAMED-B-{$suffix}"]);

    /* -------------------------------------------------------------- */
    /* 10) Bildirim (notification) API kullanıcı izolasyonu            */
    /* -------------------------------------------------------------- */
    // Kullanıcı A için okunmamış mail ekle
    $notifMsgA = qa_mail_insert_message($pdo, $accA ?? null, $userA['id'], "QA-NOTIF-A-{$suffix}", 'inbox', 0);
    // Kullanıcı B için okunmamış mail ekle
    $notifMsgB = qa_mail_insert_message($pdo, $accB ?? null, $userB['id'], "QA-NOTIF-B-{$suffix}", 'inbox', 0);

    // A'nın bildirim API'si A'nın verisini döner
    $resA = $httpA->request('GET', 'modules/email/notifications.php');
    $jsonA = json_decode($resA['body'], true);
    qa_mail_check('Bildirim API A için okunur ve geçerli JSON döner',
        is_array($jsonA) && ($jsonA['ok'] ?? false) === true && ($jsonA['user_id'] ?? 0) === $userA['id'],
        'durum=' . $resA['status'] . ' user_id=' . ($jsonA['user_id'] ?? 'yok'));

    // B'nins bildirim API'si B'nin verisini döner
    $resB = $httpB->request('GET', 'modules/email/notifications.php');
    $jsonB = json_decode($resB['body'], true);
    qa_mail_check('Bildirim API B için okunur ve geçerli JSON döner',
        is_array($jsonB) && ($jsonB['ok'] ?? false) === true && ($jsonB['user_id'] ?? 0) === $userB['id'],
        'durum=' . $resB['status'] . ' user_id=' . ($jsonB['user_id'] ?? 'yok'));

    // A'nın bildirim verisi B'nins verisini içermez (kullanıcı izolasyonu)
    $aSubjects = array_column($jsonA['mails'] ?? [], 'subject');
    $bSubjects = array_column($jsonB['mails'] ?? [], 'subject');
    $aHasBMail = in_array("QA-NOTIF-B-{$suffix}", $aSubjects, true);
    $bHasAMail = in_array("QA-NOTIF-A-{$suffix}", $bSubjects, true);
    qa_mail_check('Bildirim API A, B\'nin okunmamış mailini görmez', !$aHasBMail, 'A_subjects=' . implode(',', $aSubjects));
    qa_mail_check('Bildirim API B, A\'nin okunmamış mailini görmez', !$bHasAMail, 'B_subjects=' . implode(',', $bSubjects));

    // Temizlik: test maillerini sil
    $pdo->prepare("DELETE FROM mail_messages WHERE id IN (?, ?)")->execute([$notifMsgA, $notifMsgB]);

} catch (Throwable $e) {
    echo "[FAIL] Test çalıştırma hatası — " . $e->getMessage() . "\n";
    $results['fail']++;
    $results['failures'][] = 'Test çalıştırma hatası: ' . $e->getMessage();
} finally {
    qa_mail_stop_smtp_capture($smtpCapture);
    qa_mail_cleanup($pdo);

    // Temizlik doğrulaması: kullanıcıya bağlı kayıtlar, sahipsiz kalan
    // hesaplar, giriş denemeleri ve geçici çerez dosyaları dahil.
    $left = 0;
    if ($createdUserIds) {
        $in = qa_mail_in_list($createdUserIds);
        foreach ([
            'users' => "id IN ($in)",
            'mail_accounts' => "user_id IN ($in)",
            'mail_messages' => "user_id IN ($in)",
            'user_module_permissions' => "user_id IN ($in)",
            'mail_links' => "created_by IN ($in)",
            'activities' => "user_id IN ($in)",
            'audit_log' => "user_id IN ($in)",
        ] as $table => $where) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            $stmt->execute($createdUserIds);
            $left += (int)$stmt->fetchColumn();
        }
    }
    if ($createdAccountIds) {
        $inA = qa_mail_in_list($createdAccountIds);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM mail_accounts WHERE id IN ($inA)");
        $stmt->execute($createdAccountIds);
        $left += (int)$stmt->fetchColumn();
    }
    if ($createdUsernames) {
        $inU = qa_mail_in_list($createdUsernames);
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
    qa_mail_check('Geçici QA kullanıcı, hesap, veri ve çerezleri temizlendi', $left === 0 && $cookieLeft === 0, 'kalan kayıt=' . $left . ' çerez=' . $cookieLeft);
    qa_mail_check('Temizlik hatasız tamamlandı', $cleanupErrors === [], implode('; ', array_slice($cleanupErrors, 0, 3)));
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

<?php
/** Proars CRM - E-posta: posta kutusu hesapları (IMAP/SMTP), bağlantı testi, senkronizasyon */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();
$backUrl = BASE_URL . 'modules/email/accounts.php';

$encryptions = ['ssl' => 'SSL/TLS (993 / 465)', 'tls' => 'STARTTLS (143 / 587)', 'none' => 'Şifresiz'];
$syncAccount = static function (array $account) use ($pdo, $userId): array {
    return emailSyncAccount($pdo, $account, $userId);
};

/* ---------- OAuth bağlantı başlatma (GET) ---------- */
if (isset($_GET['oauth_connect'])) {
    $connectId = (int)$_GET['oauth_connect'];
    $connectAccount = $connectId > 0 ? emailFindAccount($pdo, $connectId, $userId, $isAdmin) : null;
    if (!$connectAccount || ($connectAccount['auth_type'] ?? '') !== 'oauth') {
        setFlashMessage('OAuth hesabı bulunamadı.', 'danger');
        redirect($backUrl);
    }
    $stateToken = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $stateToken;
    $state = $connectId . ':' . $stateToken;
    $url = emailOAuthAuthorizationUrl($connectAccount, $state);
    if ($url === '') {
        setFlashMessage('OAuth yetkilendirme URL\'si oluşturulamadı. Client ID ve sağlayıcıyı kontrol edin.', 'danger');
        redirect($backUrl);
    }
    redirect($url);
}

/* ---------- POST işlemleri ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect($backUrl);
    }
    $action = (string)($_POST['action'] ?? '');
    $accountId = (int)($_POST['id'] ?? 0);
    $account = $accountId > 0 ? emailFindAccount($pdo, $accountId, $userId, $isAdmin) : null;
    if ($accountId > 0 && !$account) {
        setFlashMessage('Hesap bulunamadı veya bu hesaba erişim yetkiniz yok.', 'danger');
        redirect($backUrl);
    }

    if ($action === 'delete' && $account) {
        $pdo->beginTransaction();
        try {
            emailAccountDetachMessages($pdo, $account, $userId);
            $pdo->prepare('DELETE FROM mail_accounts WHERE id = ?')->execute([(int)$account['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlashMessage('E-posta hesabı silinemedi. Lütfen tekrar deneyin.', 'danger');
            redirect($backUrl);
        }
        setFlashMessage('E-posta hesabı silindi. Mailler kullanıcı klasörlerinde kaldı.', 'success');
        redirect($backUrl);
    }

    if ($action === 'toggle' && $account) {
        $pdo->prepare('UPDATE mail_accounts SET is_active = 1 - is_active, updated_at = NOW() WHERE id = ?')->execute([(int)$account['id']]);
        setFlashMessage('Hesap durumu değiştirildi.', 'success');
        redirect($backUrl);
    }

    if ($action === 'test' && $account) {
        $results = [];
        $imapOk = false;
        try {
            require_once $imapClientFile;
            $client = ImapMailbox::fromAccount($account, 10, $pdo);
            $client->connect();
            $uidvalidity = $client->selectFolder();
            $client->logout();
            $imapOk = true;
            $results[] = 'IMAP bağlantısı başarılı (UIDVALIDITY ' . $uidvalidity . ')';
        } catch (Throwable $e) {
            $plainAccount = emailAccountDecrypted($account);
            $secrets = [(string)($plainAccount['password'] ?? ''), (string)($plainAccount['smtp_password'] ?? '')];
            $results[] = 'IMAP hatası: ' . secretScrub(mb_substr($e->getMessage(), 0, 160), $secrets);
        }
        $smtpHost = trim((string)($account['smtp_host'] ?? ''));
        if ($smtpHost === 'mock') {
            $results[] = 'SMTP: simülasyon modu (gerçek gönderim yapılmaz)';
        } elseif ($smtpHost !== '') {
            $smtpPort = (int)($account['smtp_port'] ?: 587);
            $transport = (($account['smtp_encryption'] ?? '') === 'ssl') ? 'ssl://' : 'tcp://';
            $errno = 0; $errstr = '';
            $fp = @stream_socket_client($transport . $smtpHost . ':' . $smtpPort, $errno, $errstr, 4);
            if ($fp) {
                fclose($fp);
                $results[] = 'SMTP bağlantısı başarılı (' . $smtpHost . ':' . $smtpPort . ')';
            } else {
                $results[] = 'SMTP bağlantısı kurulamadı (' . $smtpHost . ':' . $smtpPort . '): ' . ($errstr ?: 'yanıt yok');
            }
        } else {
            $results[] = 'SMTP: hesaba özel tanım yok (genel Mail Ayarları kullanılır)';
        }
        $statusText = mb_substr(implode(' | ', $results), 0, 250);
        $pdo->prepare('UPDATE mail_accounts SET last_checked_at = NOW(), last_status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$statusText, (int)$account['id']]);
        setFlashMessage('Bağlantı testi: ' . $statusText, $imapOk ? 'success' : 'warning');
        redirect($backUrl);
    }

    if ($action === 'sync' && $account) {
        $res = $syncAccount($account);
        if ($res['ok']) {
            setFlashMessage('Senkronizasyon tamamlandı: ' . $res['new'] . ' yeni mail alındı.', 'success');
        } else {
            setFlashMessage('Senkronizasyon başarısız: ' . $res['error'], 'danger');
        }
        redirect($backUrl);
    }

    if ($action === 'save') {
        $name = trim((string)($_POST['name'] ?? ''));
        $host = trim((string)($_POST['host'] ?? ''));
        $port = (int)($_POST['port'] ?? 0);
        $encryption = (string)($_POST['encryption'] ?? 'ssl');
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $folder = trim((string)($_POST['folder'] ?? 'INBOX')) ?: 'INBOX';
        $sentFolder = trim((string)($_POST['sent_folder'] ?? '')) ?: 'Sent';
        $syncSent = isset($_POST['sync_sent']) ? 1 : 0;
        $smtpHost = trim((string)($_POST['smtp_host'] ?? ''));
        $smtpPort = (int)($_POST['smtp_port'] ?? 0);
        $smtpEncryption = (string)($_POST['smtp_encryption'] ?? '');
        $smtpUsername = trim((string)($_POST['smtp_username'] ?? ''));
        $smtpPassword = (string)($_POST['smtp_password'] ?? '');
        $smtpFrom = trim((string)($_POST['smtp_from_email'] ?? ''));
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        $isDefault = isset($_POST['is_default']) ? 1 : 0;
        $syncInterval = emailNormalizeSyncInterval($_POST['sync_interval_minutes'] ?? ($account['sync_interval_minutes'] ?? 5));
        $signature = emailSanitizeHtml((string)($_POST['signature_html'] ?? ''), true);
        $authType = (string)($_POST['auth_type'] ?? 'password');
        if (!in_array($authType, ['password', 'oauth'], true)) $authType = 'password';
        $oauthProvider = (string)($_POST['oauth_provider'] ?? '');
        if (!in_array($oauthProvider, ['google', 'microsoft'], true)) $oauthProvider = '';
        $oauthClientId = trim((string)($_POST['oauth_client_id'] ?? ''));
        $oauthExpiresRaw = trim((string)($_POST['oauth_expires_at'] ?? ''));
        $oauthExpiresAt = null;
        if ($oauthExpiresRaw !== '') {
            $dtO = date_create(str_replace('T', ' ', $oauthExpiresRaw));
            if ($dtO) $oauthExpiresAt = $dtO->format('Y-m-d H:i:s');
        }
        $keepOrEncrypt = static function (string $value, $existing): string {
            $value = trim($value);
            return $value === '' ? (string)$existing : secretEncrypt($value);
        };
        $oauthClientSecret = $keepOrEncrypt((string)($_POST['oauth_client_secret'] ?? ''), $account['oauth_client_secret'] ?? '');
        $oauthRefreshToken = $keepOrEncrypt((string)($_POST['oauth_refresh_token'] ?? ''), $account['oauth_refresh_token'] ?? '');
        $oauthAccessToken = $keepOrEncrypt((string)($_POST['oauth_access_token'] ?? ''), $account['oauth_access_token'] ?? '');

        if ($name === '' || $host === '' || $username === '') {
            setFlashMessage('Hesap adı, IMAP sunucusu ve kullanıcı adı zorunludur.', 'danger');
            redirect($backUrl . ($account ? '?edit=' . (int)$account['id'] : ''));
        }
        $hostPattern = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,188}[A-Za-z0-9])?$/';
        if (!preg_match($hostPattern, $host) || ($smtpHost !== '' && !preg_match($hostPattern, $smtpHost))) {
            setFlashMessage('Sunucu adı geçersiz. Yalnızca harf, rakam, nokta ve tire kullanın.', 'danger');
            redirect($backUrl . ($account ? '?edit=' . (int)$account['id'] : ''));
        }
        if (!array_key_exists($encryption, $encryptions)) $encryption = 'ssl';
        if ($port <= 0 || $port > 65535) $port = $encryption === 'ssl' ? 993 : 143;
        if (!in_array($smtpEncryption, ['', 'ssl', 'tls', 'none'], true)) $smtpEncryption = '';
        if ($smtpEncryption === 'none') $smtpEncryption = '';
        if ($smtpHost !== '' && ($smtpPort <= 0 || $smtpPort > 65535)) {
            $smtpPort = $smtpEncryption === 'ssl' ? 465 : 587;
        } elseif ($smtpHost === '') {
            $smtpPort = 0;
        }
        if ($smtpFrom !== '' && !filter_var($smtpFrom, FILTER_VALIDATE_EMAIL)) {
            setFlashMessage('Gönderen e-posta adresi geçersiz.', 'danger');
            redirect($backUrl . ($account ? '?edit=' . (int)$account['id'] : ''));
        }
        if (!$account && $password === '') {
            setFlashMessage('Yeni hesap için IMAP parolası zorunludur.', 'danger');
            redirect($backUrl);
        }
        if ($account) {
            $password = $password === '' ? (string)$account['password'] : secretEncrypt($password);
            $smtpPassword = $smtpPassword === '' ? (string)($account['smtp_password'] ?? '') : secretEncrypt($smtpPassword);
        } else {
            $password = secretEncrypt($password);
            $smtpPassword = secretEncrypt($smtpPassword);
        }

        // Hesap sahibi: admin seçebilir; diğer kullanıcı yalnız kendisi adına hesap açar
        $previousOwnerId = $account ? ((int)($account['user_id'] ?? 0) ?: null) : null;
        $ownerId = $previousOwnerId;
        if ($isAdmin) {
            if (isset($_POST['owner_user_id'])) {
                $wanted = (int)$_POST['owner_user_id'];
                if ($wanted > 0) {
                    $chk = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
                    $chk->execute([$wanted]);
                    $ownerId = $chk->fetchColumn() ? $wanted : null;
                } else {
                    $ownerId = null;
                }
            } elseif (!$account) {
                $ownerId = null; // admin yeni hesap: varsayılan sistem hesabı
            }
        } else {
            $ownerId = $userId;
        }

        $pdo->beginTransaction();
        try {
            if ($account) {
                $pdo->prepare('UPDATE mail_accounts SET user_id = ?, name = ?, host = ?, port = ?, encryption = ?, username = ?, password = ?, folder = ?,
                        sent_folder = ?, sync_sent = ?,
                        smtp_host = ?, smtp_port = ?, smtp_encryption = ?, smtp_username = ?, smtp_password = ?, smtp_from_email = ?,
                        signature_html = ?, auth_type = ?, oauth_provider = ?, oauth_client_id = ?, oauth_client_secret = ?,
                        oauth_refresh_token = ?, oauth_access_token = ?, oauth_expires_at = ?,
                        is_active = ?, is_default = ?, sync_interval_minutes = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$ownerId, $name, $host, $port, $encryption, $username, $password, $folder,
                        $sentFolder, $syncSent,
                        $smtpHost ?: null, $smtpHost !== '' ? $smtpPort : null, $smtpEncryption ?: null,
                        $smtpUsername ?: null, $smtpPassword !== '' ? $smtpPassword : null, $smtpFrom ?: null,
                        $signature !== '' ? $signature : null, $authType, $oauthProvider ?: null, $oauthClientId ?: null, $oauthClientSecret ?: null,
                        $oauthRefreshToken ?: null, $oauthAccessToken ?: null, $oauthExpiresAt,
                        $isActive, $isDefault, $syncInterval, (int)$account['id']]);
                $savedId = (int)$account['id'];
                emailAccountSyncMessageOwnership($pdo, $savedId, $previousOwnerId, $ownerId);
            } else {
                $pdo->prepare('INSERT INTO mail_accounts (user_id, name, host, port, encryption, username, password, folder, sent_folder, sync_sent,
                        smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, smtp_from_email,
                        signature_html, auth_type, oauth_provider, oauth_client_id, oauth_client_secret,
                        oauth_refresh_token, oauth_access_token, oauth_expires_at,
                        is_active, is_default, sync_interval_minutes, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
                    ->execute([$ownerId, $name, $host, $port, $encryption, $username, $password, $folder, $sentFolder, $syncSent,
                        $smtpHost ?: null, $smtpHost !== '' ? $smtpPort : null, $smtpEncryption ?: null,
                        $smtpUsername ?: null, $smtpPassword !== '' ? $smtpPassword : null, $smtpFrom ?: null,
                        $signature !== '' ? $signature : null, $authType, $oauthProvider ?: null, $oauthClientId ?: null, $oauthClientSecret ?: null,
                        $oauthRefreshToken ?: null, $oauthAccessToken ?: null, $oauthExpiresAt,
                        $isActive, $isDefault, $syncInterval]);
                $savedId = (int)$pdo->lastInsertId();
            }
            if ($isDefault) {
                $pdo->prepare('UPDATE mail_accounts SET is_default = 0 WHERE user_id <=> ? AND id <> ?')->execute([$ownerId, $savedId]);
                $pdo->prepare('UPDATE mail_accounts SET is_default = 1 WHERE id = ?')->execute([$savedId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            setFlashMessage('E-posta hesabı kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
            redirect($backUrl . ($account ? '?edit=' . (int)$account['id'] : ''));
        }
        setFlashMessage($account ? 'E-posta hesabı güncellendi.' : 'E-posta hesabı eklendi.', 'success');
        redirect($backUrl);
    }

    if ($action === 'save_smtp' && $account) {
        $smtpHost = trim((string)($_POST['smtp_host'] ?? ''));
        $smtpPort = (int)($_POST['smtp_port'] ?? 0);
        $smtpEncryption = (string)($_POST['smtp_encryption'] ?? '');
        $smtpUsername = trim((string)($_POST['smtp_username'] ?? ''));
        $smtpPassword = (string)($_POST['smtp_password'] ?? '');
        $smtpFrom = trim((string)($_POST['smtp_from_email'] ?? ''));
        if (!in_array($smtpEncryption, ['', 'ssl', 'tls'], true)) {
            $smtpEncryption = '';
        }
        if ($smtpHost !== '' && ($smtpPort <= 0 || $smtpPort > 65535)) {
            $smtpPort = $smtpEncryption === 'ssl' ? 465 : 587;
        } elseif ($smtpHost === '') {
            $smtpPort = null;
        }
        if ($smtpFrom !== '' && !filter_var($smtpFrom, FILTER_VALIDATE_EMAIL)) {
            setFlashMessage('Gönderen e-posta adresi geçersiz.', 'danger');
            redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
        }
        $smtpHostPattern = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,188}[A-Za-z0-9])?$/';
        if ($smtpHost !== '' && !preg_match($smtpHostPattern, $smtpHost)) {
            setFlashMessage('SMTP sunucu adı geçersiz.', 'danger');
            redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
        }
        if ($smtpPassword === '') {
            $smtpPassword = (string)($account['smtp_password'] ?? '');
        } else {
            $smtpPassword = secretEncrypt($smtpPassword);
        }
        $pdo->prepare('UPDATE mail_accounts SET smtp_host = ?, smtp_port = ?, smtp_encryption = ?, smtp_username = ?, smtp_password = ?, smtp_from_email = ?, updated_at = NOW() WHERE id = ?')
            ->execute([
                $smtpHost ?: null,
                $smtpPort,
                $smtpEncryption ?: null,
                $smtpUsername ?: null,
                $smtpPassword !== '' ? $smtpPassword : null,
                $smtpFrom ?: null,
                (int)$account['id'],
            ]);
        setFlashMessage('SMTP ayarları güncellendi.', 'success');
        redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
    }

    if ($action === 'test_smtp_form' && $account) {
        $host = trim((string)($_POST['smtp_host'] ?? ''));
        $port = (int)($_POST['smtp_port'] ?? 0);
        $enc = (string)($_POST['smtp_encryption'] ?? '');
        if ($host === '') {
            $host = trim((string)($account['smtp_host'] ?? ''));
        }
        if ($port <= 0) {
            $port = (int)($account['smtp_port'] ?? 0);
        }
        if ($enc === '') {
            $enc = (string)($account['smtp_encryption'] ?? '');
        }
        $pass = (string)($_POST['smtp_password'] ?? '');
        if ($pass === '') {
            $pass = secretDecrypt((string)($account['smtp_password'] ?? ''));
        }
        if ($host === '') {
            setFlashMessage('SMTP sunucusu boş. Önce host girin.', 'danger');
            redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
        }
        if ($port <= 0 || $port > 65535) {
            $port = $enc === 'ssl' ? 465 : 587;
        }
        $transport = ($enc === 'ssl') ? 'ssl://' : 'tcp://';
        $errno = 0; $errstr = '';
        $fp = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, 5);
        if (!$fp) {
            setFlashMessage('SMTP bağlantısı kurulamadı (' . $host . ':' . $port . '): ' . ($errstr ?: 'yanıt yok') . ' — port/şifreleme uyumsuzluğu olabilir.', 'danger');
            redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
        }
        stream_set_timeout($fp, 5);
        $resultMsg = 'SMTP bağlantısı başarılı (' . $host . ':' . $port . ')';
        if ($enc === 'tls') {
            $greeting = fgets($fp, 512);
            fwrite($fp, "EHLO proars\r\n");
            $ehlo = '';
            while (($line = fgets($fp, 512)) !== false) {
                $ehlo .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            if (stripos($ehlo, 'STARTTLS') === false) {
                $resultMsg = 'SMTP bağlantısı kuruldu ancak STARTTLS desteklenmiyor (' . $host . ':' . $port . ').';
            } else {
                fwrite($fp, "STARTTLS\r\n");
                $resp = fgets($fp, 512);
                if (strpos($resp, '220') === 0) {
                    $cryptoOk = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                    if ($cryptoOk) {
                        $resultMsg = 'SMTP STARTTLS bağlantısı başarılı (' . $host . ':' . $port . ')';
                    } else {
                        $resultMsg = 'SMTP STARTTLS el sıkışması başarısız (' . $host . ':' . $port . ') — port/şifreleme uyumsuzluğu.';
                    }
                } else {
                    $resultMsg = 'SMTP STARTTLS komutu reddedildi (' . $host . ':' . $port . ').';
                }
            }
        }
        fclose($fp);
        $isFail = (strpos($resultMsg, 'başarısız') !== false || strpos($resultMsg, 'reddedildi') !== false || strpos($resultMsg, 'desteklenmiyor') !== false);
        setFlashMessage($resultMsg, $isFail ? 'danger' : 'success');
        redirect($backUrl . '?smtp=' . (int)$account['id'] . '#smtpForm');
    }

    redirect($backUrl);
}

/* ---------- Veriler ---------- */
$accounts = emailVisibleAccounts($pdo, $userId, $isAdmin);
$editId = (int)($_GET['edit'] ?? 0);
$editAccount = $editId > 0 ? emailFindAccount($pdo, $editId, $userId, $isAdmin) : null;
$users = [];
if ($isAdmin) {
    $users = $pdo->query('SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name')->fetchAll(PDO::FETCH_ASSOC);
}
$ownerNames = [];
$ownerIds = array_values(array_unique(array_filter(array_map(static fn($a) => (int)($a['user_id'] ?? 0), $accounts))));
if ($ownerIds) {
    $oStmt = $pdo->prepare('SELECT id, full_name FROM users WHERE id IN (' . implode(',', array_fill(0, count($ownerIds), '?')) . ')');
    $oStmt->execute($ownerIds);
    foreach ($oStmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $ownerNames[(int)$o['id']] = (string)$o['full_name'];
    }
}
$unread = emailUnreadCount($pdo, $userId, $isAdmin);

$pageTitle = 'E-posta Hesap Ayarları';
$emailCssVersion = APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'css/email.css');
require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= $emailCssVersion ?>" rel="stylesheet">
<div class="email-page">
    <div class="page-header">
        <div>
            <h1><i class="bi bi-gear me-2"></i>E-posta Hesap Ayarları</h1>
            <p>Gelen (IMAP) ve giden (SMTP) posta kutusu hesaplarını yönetin.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="<?= BASE_URL ?>modules/email/index.php" class="btn btn-outline-secondary"><i class="bi bi-inbox me-1"></i> Gelen Kutusu<?= $unread > 0 ? ' (' . $unread . ')' : '' ?></a>
            <a href="<?= BASE_URL ?>modules/settings/mail.php" class="btn btn-outline-secondary"><i class="bi bi-envelope-at me-1"></i> Genel Mail Ayarları</a>
        </div>
    </div>

    <div class="alert alert-info" role="alert" style="font-size:13px;">
        <i class="bi bi-shield-lock me-1"></i> Parolalar ekranda gösterilmez ve günlüklere yazılmaz. Düzenlemede parola alanını boş bırakırsanız mevcut parola korunur.
        Kullanıcılar yalnız kendi hesaplarını görür; sistem hesaplarını yalnız yöneticiler yönetir.
    </div>

    <div class="row g-3">
        <?php if (!$accounts): ?>
        <div class="col-12">
            <div class="card"><div class="email-empty"><i class="bi bi-envelope-plus"></i>Henüz posta kutusu hesabınız yok. Aşağıdaki formdan ekleyin.</div></div>
        </div>
        <?php endif; ?>
        <?php foreach ($accounts as $acc): ?>
        <div class="col-lg-6">
            <div class="card email-account-card h-100">
                <div class="card-header">
                    <span class="text-truncate"><i class="bi bi-envelope me-2"></i><?= e((string)$acc['name']) ?></span>
                    <span class="d-flex gap-1 flex-wrap">
                        <?php if (!empty($acc['is_default'])): ?><span class="email-badge">Varsayılan</span><?php endif; ?>
                        <?php if ((int)$acc['is_active'] === 1): ?><span class="email-badge is-sent">Aktif</span><?php else: ?><span class="email-badge is-muted">Pasif</span><?php endif; ?>
                    </span>
                </div>
                <div class="card-body">
                    <div class="email-account-meta">
                        <div class="row-line mb-1"><span class="k">Sahip:</span>
                            <?php if ((int)($acc['user_id'] ?? 0) > 0): ?>
                                <?= e($ownerNames[(int)$acc['user_id']] ?? ('Kullanıcı #' . (int)$acc['user_id'])) ?>
                            <?php else: ?>Sistem (yalnız yönetici)<?php endif; ?>
                        </div>
                        <div class="row-line mb-1"><span class="k">IMAP:</span> <?= e((string)$acc['username']) ?> · <?= e((string)$acc['host']) ?>:<?= (int)$acc['port'] ?> (<?= e(strtoupper((string)$acc['encryption'])) ?>) · <?= e((string)$acc['folder']) ?></div>
                        <div class="row-line mb-1"><span class="k">SMTP:</span>
                            <?php if (!empty($acc['smtp_host'])): ?>
                                <?= e((string)$acc['smtp_host']) ?>:<?= (int)($acc['smtp_port'] ?: 587) ?><?= !empty($acc['smtp_encryption']) ? ' (' . e(strtoupper((string)$acc['smtp_encryption'])) . ')' : '' ?>
                            <?php else: ?>
                                <span class="text-muted">Hesaba özel tanım yok — genel Mail Ayarları kullanılır</span>
                            <?php endif; ?>
                        </div>
                        <div class="row-line mb-1" data-field="last-check"><span class="k">Son senkron:</span> <?= !empty($acc['last_checked_at']) ? e(date('d.m.Y H:i', strtotime((string)$acc['last_checked_at']))) : '—' ?> · <span class="k">Aralık:</span> <?= (int)emailNormalizeSyncInterval($acc['sync_interval_minutes'] ?? 5) ?> dk</div>
                        <?= (!empty($acc['password']) && str_starts_with($acc['password'], 'enc:v1:')) ? '<div class="row-line mb-1" data-field="v1-warning"><span class="k">Parola:</span> <span class="text-warning">v1 şifreli — yenileme gerekli</span></div>' : '' ?>
                        <?= (!empty($acc['smtp_password']) && str_starts_with($acc['smtp_password'], 'enc:v1:')) ? '<div class="row-line mb-1" data-field="v1-smtp-warning"><span class="k">SMTP parola:</span> <span class="text-warning">v1 şifreli — yenileme gerekli</span></div>' : '' ?>
                        <?php if (!empty($acc['last_status'])): ?>
                            <div class="row-line mb-1" data-field="status"><span class="k">Durum:</span> <span class="<?= str_starts_with((string)$acc['last_status'], 'Hata') ? 'text-danger' : 'text-muted' ?>"><?= e((string)$acc['last_status']) ?></span></div>
                        <?php endif; ?>
                    </div>
                    <div class="email-account-actions">
                        <form method="POST" action="accounts.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="test">
                            <input type="hidden" name="id" value="<?= (int)$acc['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-plug me-1"></i> Bağlantı testi</button>
                        </form>
                        <form method="POST" action="accounts.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="sync">
                            <input type="hidden" name="id" value="<?= (int)$acc['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat me-1"></i> Senkronize et</button>
                        </form>
                        <form method="POST" action="accounts.php" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$acc['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary"><?= (int)$acc['is_active'] === 1 ? 'Pasife al' : 'Aktifleştir' ?></button>
                        </form>
                        <?php if (($acc['auth_type'] ?? '') === 'oauth'): ?>
                        <a class="btn btn-sm btn-outline-success" href="accounts.php?oauth_connect=<?= (int)$acc['id'] ?>"><i class="bi bi-link-45deg me-1"></i> OAuth Bağlan</a>
                        <?php endif; ?>
                        <a class="btn btn-sm btn-outline-secondary" href="accounts.php?edit=<?= (int)$acc['id'] ?>#accountForm"><i class="bi bi-pencil me-1"></i> Düzenle</a>
                        <form method="POST" action="accounts.php" class="d-inline" onsubmit="return confirm('Bu hesap silinsin mi? Mailler kullanıcı klasörlerinde kalır.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$acc['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3 me-1"></i> Sil</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

<?php if ($smtpAccount): ?>
    <div class="card form-card email-account-form mt-4" id="smtpForm">
        <div class="card-header">
            <span><i class="bi bi-send-gear me-2"></i><?= e((string)$smtpAccount['name']) ?> — SMTP Ayarları</span>
            <a class="btn btn-sm btn-outline-secondary" href="accounts.php">Kapat</a>
        </div>
        <form method="POST" action="accounts.php" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_smtp">
            <input type="hidden" name="id" value="<?= (int)$smtpAccount['id'] ?>">
            <div class="card-body">
                <p class="form-text mb-3">Boş bırakılırsa bu hesap için genel Mail Ayarları (Ayarlar &gt; Mail Ayarları) kullanılır.</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="smtpHost">SMTP sunucusu</label>
                        <input type="text" class="form-control" id="smtpHost" name="smtp_host" maxlength="190" value="<?= e((string)($smtpAccount['smtp_host'] ?? '')) ?>" placeholder="smtp.firma.com">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="smtpPort">Port</label>
                        <input type="number" class="form-control" id="smtpPort" name="smtp_port" min="1" max="65535" value="<?= e((string)($smtpAccount['smtp_port'] ?? 587)) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="smtpEnc">Şifreleme</label>
                        <select class="form-select" id="smtpEnc" name="smtp_encryption">
                            <option value="" <?= empty($smtpAccount['smtp_encryption']) ? 'selected' : '' ?>>Yok / otomatik</option>
                            <option value="ssl" <?= (($smtpAccount['smtp_encryption'] ?? '') === 'ssl') ? 'selected' : '' ?>>SSL/TLS (465)</option>
                            <option value="tls" <?= (($smtpAccount['smtp_encryption'] ?? '') === 'tls') ? 'selected' : '' ?>>STARTTLS (587)</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="smtpFrom">Gönderen e-posta</label>
                        <input type="email" class="form-control" id="smtpFrom" name="smtp_from_email" maxlength="190" value="<?= e((string)($smtpAccount['smtp_from_email'] ?? '')) ?>" placeholder="satis@firma.com">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="smtpUser">SMTP kullanıcı adı</label>
                        <input type="text" class="form-control" id="smtpUser" name="smtp_username" maxlength="190" autocomplete="off" value="<?= e((string)($smtpAccount['smtp_username'] ?? '')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="smtpPass">SMTP parolası</label>
                        <?php if (!empty($smtpAccount['smtp_password']) && str_starts_with((string)$smtpAccount['smtp_password'], 'enc:v1:')): ?>
                        <div class="alert alert-warning py-1 mb-1 small"><i class="bi bi-exclamation-triangle me-1"></i> Eski (v1) anahtarla şifreli. Yeniden girin ve kaydedin.</div>
                        <?php endif; ?>
                        <input type="password" class="form-control" id="smtpPass" name="smtp_password" autocomplete="new-password" placeholder="<?= !empty($smtpAccount['smtp_password']) ? 'Mevcut parola korunur' : 'Parola' ?>">
                    </div>
                </div>
            </div>
            <div class="email-compose-actions">
                <button type="submit" name="action" value="test_smtp_form" class="btn btn-outline-primary"><i class="bi bi-plug me-1"></i> Bağlantıyı Test Et</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i> SMTP Ayarlarını Kaydet</button>
            </div>
        </form>
    </div>
<?php endif; ?>
    <div class="card form-card email-account-form mt-4" id="accountForm">
        <div class="card-header">
            <span><i class="bi <?= $editAccount ? 'bi-pencil' : 'bi-plus-circle' ?> me-2"></i><?= $editAccount ? 'Hesabı Düzenle' : 'Yeni Hesap Ekle' ?></span>
            <?php if ($editAccount): ?><a class="btn btn-sm btn-outline-secondary" href="accounts.php">Yeni hesap formuna geç</a><?php endif; ?>
        </div>
        <form method="POST" action="accounts.php" autocomplete="off">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $editAccount ? (int)$editAccount['id'] : 0 ?>">
            <div class="card-body">
                <p class="email-section-title">Hesap bilgileri</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="accName">Hesap adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="accName" name="name" maxlength="100" required value="<?= e((string)($editAccount['name'] ?? '')) ?>" placeholder="Örn. Satış Postası">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accUser">E-posta / kullanıcı adı <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="accUser" name="username" maxlength="190" required value="<?= e((string)($editAccount['username'] ?? '')) ?>" placeholder="satis@firma.com">
                    </div>
                    <?php if ($isAdmin): ?>
                    <div class="col-md-4">
                        <label class="form-label" for="accOwner">Hesap sahibi</label>
                        <select class="form-select" id="accOwner" name="owner_user_id">
                            <option value="0" <?= ($editAccount && empty($editAccount['user_id'])) ? 'selected' : '' ?>>Sistem (yalnız yönetici)</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?= (int)$u['id'] ?>" <?= ($editAccount && (int)($editAccount['user_id'] ?? 0) === (int)$u['id']) ? 'selected' : '' ?>><?= e((string)$u['full_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>

                <p class="email-section-title">Gelen posta (IMAP)</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="accHost">IMAP sunucusu <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="accHost" name="host" maxlength="190" required value="<?= e((string)($editAccount['host'] ?? '')) ?>" placeholder="mail.firma.com">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="accPort">Port</label>
                        <input type="number" class="form-control" id="accPort" name="port" min="1" max="65535" value="<?= e((string)($editAccount['port'] ?? 993)) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="accEnc">Şifreleme</label>
                        <select class="form-select" id="accEnc" name="encryption">
                            <?php foreach ($encryptions as $ek => $el): ?>
                                <option value="<?= e($ek) ?>" <?= (($editAccount['encryption'] ?? 'ssl') === $ek) ? 'selected' : '' ?>><?= e($el) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="accFolder">Klasör</label>
                        <input type="text" class="form-control" id="accFolder" name="folder" maxlength="100" value="<?= e((string)($editAccount['folder'] ?? 'INBOX')) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="accPass">IMAP parolası <?= $editAccount ? '' : '<span class="text-danger">*</span>' ?></label>
                        <?php if ($editAccount && str_starts_with((string)($editAccount['password'] ?? ''), 'enc:v1:')): ?>
                        <div class="alert alert-warning py-1 mb-1 small">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Bu hesabın parolası eski (v1) anahtarla şifreli ve çözülemedi. Senkronizasyon çalışmayacak.
                            Parolayı yeniden girin ve kaydedin; yeni anahtarla yeniden şifrelenecek.
                        </div>
                        <?php endif; ?>
                        <input type="password" class="form-control" id="accPass" name="password" autocomplete="new-password" placeholder="<?= $editAccount ? 'Mevcut parola korunur (değiştirmek için yazın)' : 'Parola' ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accSentFolder">Gönderilen klasörü (IMAP)</label>
                        <input type="text" class="form-control" id="accSentFolder" name="sent_folder" maxlength="100" value="<?= e((string)($editAccount['sent_folder'] ?? 'Sent')) ?>" placeholder="Sent / [Gmail]/Sent Mail">
                        <div class="form-text">Sunucudaki gönderilen klasörünün adı.</div>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check pb-2">
                            <input class="form-check-input" type="checkbox" id="accSyncSent" name="sync_sent" <?= (!$editAccount || (int)($editAccount['sync_sent'] ?? 1) === 1) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="accSyncSent" style="font-size:13px;">Gönderilen klasörünü de senkronize et</label>
                        </div>
                    </div>
                </div>

                <p class="email-section-title">Giden posta (SMTP) — isteğe bağlı</p>
                <p class="form-text mb-2">Boş bırakılırsa Ayarlar &gt; Mail Ayarları'ndaki genel SMTP kullanılır.</p>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="accSmtpHost">SMTP sunucusu</label>
                        <input type="text" class="form-control" id="accSmtpHost" name="smtp_host" maxlength="190" value="<?= e((string)($editAccount['smtp_host'] ?? '')) ?>" placeholder="smtp.firma.com">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="accSmtpPort">Port</label>
                        <input type="number" class="form-control" id="accSmtpPort" name="smtp_port" min="1" max="65535" value="<?= e((string)($editAccount['smtp_port'] ?? 587)) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="accSmtpEnc">Şifreleme</label>
                        <select class="form-select" id="accSmtpEnc" name="smtp_encryption">
                            <option value="" <?= empty($editAccount['smtp_encryption']) ? 'selected' : '' ?>>Yok / otomatik</option>
                            <option value="ssl" <?= (($editAccount['smtp_encryption'] ?? '') === 'ssl') ? 'selected' : '' ?>>SSL/TLS (465)</option>
                            <option value="tls" <?= (($editAccount['smtp_encryption'] ?? '') === 'tls') ? 'selected' : '' ?>>STARTTLS (587)</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="accSmtpFrom">Gönderen e-posta</label>
                        <input type="email" class="form-control" id="accSmtpFrom" name="smtp_from_email" maxlength="190" value="<?= e((string)($editAccount['smtp_from_email'] ?? '')) ?>" placeholder="satis@firma.com">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accSmtpUser">SMTP kullanıcı adı</label>
                        <input type="text" class="form-control" id="accSmtpUser" name="smtp_username" maxlength="190" autocomplete="off" value="<?= e((string)($editAccount['smtp_username'] ?? '')) ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accSmtpPass">SMTP parolası</label>
                        <?php if ($editAccount && str_starts_with((string)($editAccount['smtp_password'] ?? ''), 'enc:v1:')): ?>
                        <div class="alert alert-warning py-1 mb-1 small">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Bu hesabın SMTP parolası eski (v1) anahtarla şifreli. Yeniden girin ve kaydedin.
                        </div>
                        <?php endif; ?>
                        <input type="password" class="form-control" id="accSmtpPass" name="smtp_password" autocomplete="new-password" placeholder="<?= !empty($editAccount['smtp_password']) ? 'Mevcut parola korunur' : 'Parola' ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accSyncInterval">Otomatik senkron aralığı</label>
                        <select class="form-select" id="accSyncInterval" name="sync_interval_minutes">
                            <?php $accInterval = emailNormalizeSyncInterval($editAccount['sync_interval_minutes'] ?? 5); ?>
                            <?php foreach (emailSyncIntervals() as $iv => $ivLabel): ?>
                                <option value="<?= (int)$iv ?>" <?= $accInterval === (int)$iv ? 'selected' : '' ?>><?= e($ivLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-8 d-flex align-items-end">
                        <div class="d-flex flex-wrap gap-3 pb-1">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="accActive" name="is_active" <?= (!$editAccount || (int)$editAccount['is_active'] === 1) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="accActive" style="font-size:13px;">Aktif</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="accDefault" name="is_default" <?= !empty($editAccount['is_default']) ? 'checked' : '' ?>>
                                <label class="form-check-label" for="accDefault" style="font-size:13px;">Varsayılan hesap</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
                <p class="email-section-title">İmza</p>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label" for="accSignature">Yeni mail ve yanıtlara eklenecek imza</label>
                        <textarea class="form-control" id="accSignature" name="signature_html" rows="4" maxlength="20000" placeholder="Örn. Ad Soyad, Firma, Telefon"><?= e((string)($editAccount['signature_html'] ?? '')) ?></textarea>
                        <div class="form-text">Basit HTML kullanabilirsiniz (kalın, satır, bağlantı). Kaydederken güvenli etiketlere göre temizlenir.</div>
                    </div>
                </div>

                <p class="email-section-title">Kimlik doğrulama ve OAuth hazırlığı</p>
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label" for="accAuthType">Kimlik doğrulama</label>
                        <select class="form-select" id="accAuthType" name="auth_type">
                            <option value="password" <?= (($editAccount['auth_type'] ?? 'password') === 'password') ? 'selected' : '' ?>>Uygulama şifresi (mevcut akış)</option>
                            <option value="oauth" <?= (($editAccount['auth_type'] ?? '') === 'oauth') ? 'selected' : '' ?>>OAuth (bağlantı)</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="accOauthProvider">Sağlayıcı</label>
                        <select class="form-select" id="accOauthProvider" name="oauth_provider">
                            <option value="">Seçilmedi</option>
                            <option value="google" <?= (($editAccount['oauth_provider'] ?? '') === 'google') ? 'selected' : '' ?>>Google (Gmail)</option>
                            <option value="microsoft" <?= (($editAccount['oauth_provider'] ?? '') === 'microsoft') ? 'selected' : '' ?>>Microsoft (Outlook)</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="accOauthClient">Client ID</label>
                        <input type="text" class="form-control" id="accOauthClient" name="oauth_client_id" maxlength="190" value="<?= e((string)($editAccount['oauth_client_id'] ?? '')) ?>" autocomplete="off">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accOauthSecret">Client secret</label>
                        <input type="password" class="form-control" id="accOauthSecret" name="oauth_client_secret" autocomplete="new-password" placeholder="<?= !empty($editAccount['oauth_client_secret']) ? 'Kayıtlı (değiştirmek için yazın)' : 'Client secret' ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accOauthRefresh">Refresh token</label>
                        <input type="password" class="form-control" id="accOauthRefresh" name="oauth_refresh_token" autocomplete="new-password" placeholder="<?= !empty($editAccount['oauth_refresh_token']) ? 'Kayıtlı (değiştirmek için yazın)' : 'OAuth akışından gelecek' ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="accOauthExpires">Access token bitiş</label>
                        <input type="datetime-local" class="form-control" id="accOauthExpires" name="oauth_expires_at" value="<?= e(!empty($editAccount['oauth_expires_at']) ? date('Y-m-d\TH:i', strtotime((string)$editAccount['oauth_expires_at'])) : '') ?>">
                    </div>
                    <div class="col-12">
                        <div class="alert alert-secondary py-2 mb-0" style="font-size:13px;">
                            <i class="bi bi-info-circle me-1"></i>
                            OAuth hesabı için Client ID ve secret girin, kaydedin, ardından "OAuth Bağlan" ile sağlayıcıya yönlendirin. Adımlar: <code>docs/oauth-email-setup.md</code>
                        </div>
                    </div>
                </div>
            <div class="email-compose-actions">
                <?php if ($editAccount): ?><a href="accounts.php" class="btn btn-outline-secondary">İptal</a><?php endif; ?>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i> <?= $editAccount ? 'Güncelle' : 'Hesabı Kaydet' ?></button>
            </div>
        </form>
    </div>
</div>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>

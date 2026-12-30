<?php
/**
 * Proars CRM — merkezi e-posta gönderim yolu.
 *
 * Tüm e-postalar buradan geçer: teklif gönderimi/hatırlatma, aktivite
 * hatırlatması, şifre sıfırlama, SLA eskalasyonu ve ayarlardaki test
 * e-postası. PHPMailer bir kez, korumalı biçimde yüklenir; her gönderim
 * denemesi mail_outbox tablosuna yazılır (crm/sql/migrate_023_mail_outbox.sql).
 *
 * sendMailWithSettings() seçenekleri:
 *   to           string|string[]  (zorunlu)
 *   subject      string
 *   body         string           HTML gövde
 *   alt_body     string           düz metin alternatifi
 *   cc / bcc     string|string[]
 *   reply_to     ['email' => ..., 'name' => ...]
 *   from_name    string           gönderici adını ezme
 *   attachments  [['data' => $bytes, 'name' => 'x.pdf'], ['path' => '/tam/yol', 'name' => 'y.pdf']]
 *   context      string           'quote' | 'activity_reminder' | 'password_reset' | 'sla' | 'test'
 *   related_type string           ör. 'quote', 'activity', 'ticket'
 *   related_id   int
 *   user_id      int              işlemi yapan kullanıcı
 */
// PHPMailer'ı güvenli yükle: composer autoload varsa onu, yoksa doğrudan kaynak dosyaları kullan.
// platform_check.php PHP sürümünü beğenmezse autoloader RuntimeException atar ve
// kendini kaydetmez; bu yüzden hata yutulup aşağıdaki kaynak dosya yolu kullanılır.
$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($composerAutoload)) {
    try {
        require_once $composerAutoload;
    } catch (\Throwable $e) {
        error_log('[mailer] Composer autoloader yuklenemedi: ' . $e->getMessage());
    }
}

if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
    $phpmailerSources = [
        __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php',
        __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php',
        __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php',
    ];
    foreach ($phpmailerSources as $source) {
        if (is_file($source)) {
            require_once $source;
        }
    }
}

// Mail ile ilgili loglar uygulama loglarından ayrı tutulur.
$mailLogPath = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'mail.log';
if (is_writable($mailLogPath) || (is_dir(dirname($mailLogPath)) && is_writable(dirname($mailLogPath)))) {
    ini_set('error_log', $mailLogPath);
}

/**
 * Son gönderim hatası (mail_outbox'a da yazılır).
 */
function mailLastError(): string
{
    return (string)($GLOBALS['__mailer_last_error'] ?? '');
}

/**
 * Test mode: log the mail as status 'test' without contacting SMTP.
 * Enabled with CRM_NOTIFICATION_TEST_MODE=1.
 */
function mailNotificationTestMode(): bool
{
    $v = getenv('CRM_NOTIFICATION_TEST_MODE');
    if ($v === false || trim((string)$v) === '') {
        return false;
    }
    return filter_var((string)$v, FILTER_VALIDATE_BOOLEAN);
}

/**
 * SMTP bağlantı/komut zaman aşımı (saniye). CRM_SMTP_TIMEOUT ile değişir.
 * Varsayılan 10 sn: SMTP yavaş veya kapalıyken istek uzun süre beklemez.
 */
function mailSmtpTimeoutSeconds(): int
{
    $env = getenv('CRM_SMTP_TIMEOUT');
    if (is_string($env) && trim($env) !== '' && is_numeric(trim($env))) {
        return max(3, min(60, (int)trim($env)));
    }
    // Sayfa açılışı 5 saniyelik bütçesini aşmamak için varsayılan 5 saniye.
    // Ardışık görev (90sn bütçeli) her zaman açık bütçe geçer, bu yüzden
    // varsayılan timeout yalnızca bütçe geçilmemiş çağrılarda kullanılır.
    return 5;
}

/**
 * Gönderim denemesini mail_outbox'a yazar. Tablo yoksa gönderim durmaz.
 */
function mailOutboxLog(PDO $db, array $record): void
{
    // Adres listesi tek yerde normalize edilir; dizi elemanı gelse bile
    // trim() TypeError atmaz (bu kod try bloğunun dışında çalışır).
    $addressList = static fn($list): string => implode(', ', array_filter(array_map(
        static fn($v) => trim((string)$v),
        array_filter((array)$list, 'is_scalar')
    )));

    $toList = $addressList($record['to'] ?? []);
    // Şema sent/failed/skipped/test kabul eder; bilinmeyen değer failed olur.
    $rawStatus = (string)($record['status'] ?? '');
    $status = in_array($rawStatus, ['sent', 'failed', 'skipped', 'test'], true) ? $rawStatus : 'failed';

    // Parola sıfırlama e-postalarının gövdesi (token içerir) veritabanına
    // yazılmaz; audit alanları (alıcı, konu, durum, zaman) korunur.
    $bodyToLog = isset($record['body']) ? (string)$record['body'] : null;
    if (($record['context'] ?? '') === 'password_reset') {
        $bodyToLog = '[REDACTED - password reset token]';
    }

    try {
        $stmt = $db->prepare("INSERT INTO mail_outbox
                (to_emails, cc_emails, subject, body, status, error_message,
                 context, related_type, related_id, user_id, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");

        $stmt->execute([
            mb_substr($toList, 0, 1000),
            mb_substr($addressList($record['cc'] ?? []), 0, 1000) ?: null,
            mb_substr((string)($record['subject'] ?? ''), 0, 255),
            $bodyToLog,
            $status,
            ($record['error'] ?? '') !== '' ? (string)$record['error'] : null,
            ($record['context'] ?? '') !== '' ? mb_substr((string)$record['context'], 0, 50) : null,
            ($record['related_type'] ?? '') !== '' ? mb_substr((string)$record['related_type'], 0, 50) : null,
            !empty($record['related_id']) ? (int)$record['related_id'] : null,
            !empty($record['user_id']) ? (int)$record['user_id'] : null,
        ]);
    } catch (Throwable $e) {
        error_log('[mailer] mail_outbox kaydi yazilamadi: ' . $e->getMessage());
    }
}

/**
 * Var olan bir outbox kaydını yeniden gönderim sonucuyla günceller.
 * İlk deneme zamanı korunur; yalnızca durum ve hata metni değişir.
 */
function mailOutboxUpdateResult(PDO $db, int $outboxId, array $record): void
    {
        $status = in_array($record['status'] ?? '', ['sent', 'failed', 'skipped', 'test'], true)
            ? $record['status']
            : 'failed';
        $now = date('Y-m-d H:i:s');
        $error = ($record['error'] ?? '') !== '' ? (string)$record['error'] : '';

        // bounced_at: bounce tespiti — SMTP 5xx hata kodu veya bilinen bounce kalıpları
        $bouncedAt = null;
        $errLower = strtolower($error);
        if (preg_match('/^5\d{2}/', $errLower) ||
            str_contains($errLower, 'user unknown') ||
            str_contains($errLower, 'bounce') ||
            str_contains($errLower, 'mailbox full') ||
            str_contains($errLower, 'over quota')) {
            $bouncedAt = $now;
        }

        try {
            $stmt = $db->prepare('UPDATE mail_outbox SET status = ?, error_message = ?, bounced_at = ?, resent_at = NOW() WHERE id = ?');
            $stmt->execute([
                $status,
                ($record['error'] ?? '') !== '' ? (string)$record['error'] : null,
                $bouncedAt,
                $outboxId,
            ]);
        } catch (Throwable $e) {
            error_log('[mailer] mail_outbox guncellenemedi: ' . $e->getMessage());
    }
}

/**
 * Gönderim yapılmadan atlanan yol: hatayı kaydeder, outbox'a 'skipped'
 * yazar ve çağıranın `return` edebileceği false döndürür.
 * Yeniden gönderimde yeni satır açılmaz; mevcut satır güncellenir.
 */
function mailSkip(PDO $db, array $logBase, string $message, int $resendOutboxId = 0): bool
{
    $GLOBALS['__mailer_last_error'] = $message;
    error_log('[mailer] ' . $message);
    $record = $logBase + ['status' => 'skipped', 'error' => $message];

    if ($resendOutboxId > 0) {
        mailOutboxUpdateResult($db, $resendOutboxId, $record);
    } else {
        mailOutboxLog($db, $record);
    }

    return false;
}

/**
 * SMTP ayarlarını settings tablosundan okur (istek başına önbellekli).
 */
/**
 * Password source: environment > config/secrets.php > encrypted settings.
 * This fallback also keeps the mailer usable when the full functions.php
 * helper set is not available in a CLI or partial deployment.
 */
function mailSmtpPassword(string $dbValue = ''): string
{
    $source = function_exists('appSecretSource') ? appSecretSource('smtp_password') : 'settings';

    if ($source === 'environment') {
        $env = getenv('SMTP_PASSWORD');
        return is_string($env) ? trim($env) : '';
    }

    if ($source === 'secrets' && function_exists('appSecret')) {
        return trim((string)appSecret('smtp_password'));
    }

    if ($dbValue !== '') {
        return function_exists('secretDecrypt')
            ? (string)secretDecrypt($dbValue)
            : $dbValue;
    }

    return '';
}

/**
 * Empty encryption on a standard SMTP port means the old form did not save
 * the selection. Pick the secure mode that matches the port.
 */
function mailSmtpEncryption(string $raw, int $port): string
{
    $enc = strtolower(trim($raw));
    if ($enc !== '') {
        return $enc;
    }
    if ($port === 465) {
        return 'ssl';
    }
    if ($port === 587) {
        return 'tls';
    }
    return '';
}


function getSmtpSettings(PDO $db): array
{
    // Her gönderimde taze okunur: ayar düzeltmesi aynı istekte de görünür.
    try {
        $rows = $db->query("SELECT setting_key, setting_value FROM settings ORDER BY id")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        error_log('[mailer] SMTP ayarlari okunamadi: ' . $e->getMessage());
        $rows = [];
    }

    return [
        'smtp_host'       => $rows['smtp_host']       ?? '',
        'smtp_port'       => (int)($rows['smtp_port'] ?? 587),
        'smtp_username'   => $rows['smtp_username']   ?? '',
        // Parola DB'de değil: ortam değişkeni > config/secrets.php > settings (yedek).
        'smtp_password'   => mailSmtpPassword((string)($rows['smtp_password'] ?? '')),
        'smtp_encryption' => mailSmtpEncryption((string)($rows['smtp_encryption'] ?? ''), (int)($rows['smtp_port'] ?? 587)),
        'mail_from_email' => $rows['mail_from_email'] ?? '',
        'mail_from_name'  => $rows['mail_from_name']  ?? '',
        'mail_signature'  => $rows['mail_signature']  ?? '',
    ];
}

/**
 * Kullanıcının varsayılan aktif mail hesabı kimliğini döndürür.
 * Kullanıcının aktif hesabı yoksa 0 döner (global SMTP kullanılır).
 */
function mailResolveDefaultAccountId(PDO $db, ?int $userId = null): int
{
    $userId = $userId ?? (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return 0;
    }
    try {
        $stmt = $db->prepare(
            "SELECT id FROM mail_accounts
             WHERE user_id = ? AND is_active = 1
             ORDER BY is_default DESC, id ASC
             LIMIT 1"
        );
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Tek e-posta gönderir; sonucu döndürür ve denemeyi mail_outbox'a kaydeder.
 */
function sendMailWithSettings(PDO $db, array $opts): bool
{
    $GLOBALS['__mailer_last_error'] = '';
    $resendOutboxId = (int)($opts['resend_outbox_id'] ?? 0);

    $to = $opts['to'] ?? [];
    if (!is_array($to)) {
        $to = [$to];
    }
    $to = array_values(array_filter(array_map(
        static fn($v) => trim((string)$v),
        array_filter($to, 'is_scalar')
    )));

    $subject = (string)($opts['subject'] ?? 'ProARS Email');
    $body    = (string)($opts['body'] ?? '');

    $logBase = [
        'to'           => $to,
        'cc'           => (array)($opts['cc'] ?? []),
        'subject'      => $subject,
        'body'         => $body,
        'context'      => (string)($opts['context'] ?? ''),
        'related_type' => (string)($opts['related_type'] ?? ''),
        'related_id'   => (int)($opts['related_id'] ?? 0),
        'user_id'      => (int)($opts['user_id'] ?? ($_SESSION['user_id'] ?? 0)),
    ];

    if (!$to) {
        return mailSkip($db, $logBase, 'Alici adresi bos.', $resendOutboxId);
    }

    if (mailNotificationTestMode()) {
        $GLOBALS['__mailer_last_error'] = '';
        $record = $logBase + ['status' => 'test', 'error' => ''];
        if ($resendOutboxId > 0) {
            mailOutboxUpdateResult($db, $resendOutboxId, $record);
        } else {
            mailOutboxLog($db, $record);
        }
        return true;
    }

    if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        return mailSkip($db, $logBase, 'PHPMailer kutuphanesi yuklenemedi.', $resendOutboxId);
    }

    $accountId = (int)($opts['account_id'] ?? 0);
    $accountOverride = false;
    $s = getSmtpSettings($db);
    if ($accountId > 0) {
        $acctStmt = $db->prepare('SELECT smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password, smtp_from_email, auth_type, oauth_provider, oauth_client_id, oauth_client_secret, oauth_access_token, oauth_refresh_token, oauth_expires_at, username FROM mail_accounts WHERE id = ?');
        $acctStmt->execute([$accountId]);
        $acct = $acctStmt->fetch(PDO::FETCH_ASSOC);
        if ($acct && $acct['smtp_host'] !== '') {
            $accountOverride      = true;
            $s['smtp_host']       = $acct['smtp_host'];
            $s['smtp_port']       = (int)($acct['smtp_port'] ?: 587);
            $s['smtp_encryption'] = trim((string)($acct['smtp_encryption'] ?? ''));
            $s['smtp_username']   = (string)($acct['smtp_username'] ?? '');
            $s['smtp_password']   = secretDecrypt((string)($acct['smtp_password'] ?? ''));
            $acctFrom = trim((string)($acct['smtp_from_email'] ?? ''));
            if ($acctFrom === '') {
                $acctFrom = trim((string)($acct['username'] ?? ''));
            }
            if ($acctFrom !== '') {
                $s['mail_from_email'] = $acctFrom;
            }
            $s['auth_type']       = (string)($acct['auth_type'] ?? 'password');
            $s['account']         = $acct;
        }
    }

    if ($s['smtp_host'] === '') {
        return mailSkip($db, $logBase, 'SMTP host ayari bos.', $resendOutboxId);
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = $s['smtp_host'];
        $mail->Port = (int)$s['smtp_port'];
        $mail->Timeout = isset($opts['smtp_timeout']) && (int)$opts['smtp_timeout'] > 0
            ? max(1, min(60, (int)$opts['smtp_timeout']))
            : mailSmtpTimeoutSeconds();
        // Windows stream_set_timeout limitation: stream_set_timeout() (controlled
        // by Timeout) does not reliably enforce the deadline on SSL/TLS streams
        // (PHP bug #69582). PHPMailer's legacy Timelimit property is not
        // declared in this version, so only Timeout is set here.

        $enc = strtolower(trim((string)$s['smtp_encryption']));
        if ($enc === 'ssl') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($enc === 'tls') {
            $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure  = '';
            $mail->SMTPAutoTLS = false;
        }

        $authType = (string)($s['auth_type'] ?? 'password');
        $smtpUser = trim((string)($s['smtp_username'] ?? ''));
        if ($smtpUser === '' && !empty($s['account'])) {
            $smtpUser = trim((string)($s['account']['username'] ?? ''));
        }
        if ($authType === 'oauth' && !empty($s['account'])) {
            $token = null;
            if (function_exists('emailOAuthAccessToken')) {
                $token = emailOAuthAccessToken($db, $s['account']);
            }
            if ($token) {
                $mail->SMTPAuth = true;
                $mail->AuthType = 'XOAUTH2';
                $mail->Username = $smtpUser;
                $mail->Password = '';
                $oauthObj = new class($smtpUser, $token) implements \PHPMailer\PHPMailer\OAuthTokenProvider {
                    private string $user;
                    private string $token;
                    public function __construct(string $user, string $token) {
                        $this->user = $user;
                        $this->token = $token;
                    }
                    public function getOauth64(): string {
                        return base64_encode('user=' . $this->user . "\x01auth=Bearer " . $this->token . "\x01\x01");
                    }
                };
                $mail->setOAuth($oauthObj);
            }
        } elseif ($smtpUser !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $smtpUser;
            $mail->Password = $s['smtp_password'];
        }

        $mail->CharSet = 'UTF-8';

        $hostFallback = parse_url($s['smtp_host'], PHP_URL_HOST);
        $fromAddr = $s['mail_from_email'] !== '' ? $s['mail_from_email'] : 'noreply@' . ($hostFallback ?: 'localhost');
        $fromName = ($opts['from_name'] ?? '') !== '' ? (string)$opts['from_name'] : ($s['mail_from_name'] ?: 'ProARS CRM');
        $mail->setFrom($fromAddr, $fromName);

        if (!empty($opts['reply_to']) && is_array($opts['reply_to'])) {
            $replyEmail = $accountOverride
                ? trim((string)($s['mail_from_email'] ?? ''))
                : trim((string)($opts['reply_to']['email'] ?? ''));
            if ($replyEmail === '') {
                $replyEmail = trim((string)($s['mail_from_email'] ?? ''));
            }
            if ($replyEmail !== '') {
                $mail->addReplyTo($replyEmail, (string)($opts['reply_to']['name'] ?? $fromName));
            }
        }

        foreach ($to as $addr) {
            $mail->addAddress($addr);
        }
        foreach ((array)($opts['cc'] ?? []) as $addr) {
            if (trim((string)$addr) !== '') {
                $mail->addCC((string)$addr);
            }
        }
        foreach ((array)($opts['bcc'] ?? []) as $addr) {
            if (trim((string)$addr) !== '') {
                $mail->addBCC((string)$addr);
            }
        }

        foreach ((array)($opts['attachments'] ?? []) as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $name = (string)($attachment['name'] ?? 'ek');
            if (!empty($attachment['data'])) {
                $mail->addStringAttachment((string)$attachment['data'], $name);
            } elseif (!empty($attachment['path']) && is_file((string)$attachment['path'])) {
                $mail->addAttachment((string)$attachment['path'], $name);
            }
        }

        $mail->isHTML($body !== '');
        $mail->Subject = $subject;
        $mail->Body    = $body;
        if (!empty($opts['alt_body'])) {
            $mail->AltBody = (string)$opts['alt_body'];
        }

        if ($s['mail_signature'] !== '' && $body !== '') {
            $mail->Body    .= "\n" . $s['mail_signature'];
            if ($mail->AltBody !== '') {
                $mail->AltBody .= "\n" . strip_tags($s['mail_signature']);
            }
        }

        $mail->send();

        error_log('[mailer] E-posta gonderildi: ' . $subject . ' -> ' . implode(', ', $to));
        if ($resendOutboxId > 0) {
            mailOutboxUpdateResult($db, $resendOutboxId, $logBase + ['status' => 'sent']);
        } else {
            mailOutboxLog($db, $logBase + ['status' => 'sent']);
        }

        return true;

    } catch (Throwable $e) {
        $error = method_exists($e, 'getMessage') ? $e->getMessage() : 'Bilinmeyen hata';
        if (isset($mail) && $mail instanceof \PHPMailer\PHPMailer\PHPMailer && $mail->ErrorInfo !== '') {
            $error = $mail->ErrorInfo;
        }

        $GLOBALS['__mailer_last_error'] = $error;
        error_log('[mailer] E-posta gonderilemedi. Hata: ' . $error
            . ' Konu: ' . $subject . ' Alicilar: ' . implode(', ', $to));
        if ($resendOutboxId > 0) {
            mailOutboxUpdateResult($db, $resendOutboxId, $logBase + ['status' => 'failed', 'error' => $error]);
        } else {
            mailOutboxLog($db, $logBase + ['status' => 'failed', 'error' => $error]);
        }

        return false;
    }
}

/**
 * Eski sendMail() çağrıları için uyumluluk sarmalayıcısı.
 * Eski imza: sendMail($to, $from, $subject, $body, $attachments = [])
 * Gönderim yine sendMailWithSettings() üzerinden yapılır.
 */
if (!function_exists('sendMail')) {
    function sendMail($to, $from, $subject, $body, $attachments = [], $cc = [], $bcc = []): bool
    {
        if (!function_exists('getDBConnection')) {
            error_log('[mailer] sendMail: getDBConnection bulunamadi.');
            return false;
        }

        $options = [
            'to'       => $to,
            'subject'  => (string)$subject,
            'body'     => (string)$body,
            'alt_body' => trim(strip_tags((string)$body)),
            'context'  => 'legacy',
        ];

        if (is_array($from) && !empty($from['name'])) {
            $options['from_name'] = (string)$from['name'];
        }
        if ($cc) {
            $options['cc'] = $cc;
        }
        if ($bcc) {
            $options['bcc'] = $bcc;
        }

        if (is_array($attachments) && (isset($attachments['data']) || isset($attachments['path']))) {
            $attachments = [$attachments];
        }
        foreach ((array)$attachments as $attachment) {
            if (is_string($attachment) && $attachment !== '') {
                $options['attachments'][] = ['path' => $attachment, 'name' => basename($attachment)];
            } elseif (is_array($attachment)) {
                $options['attachments'][] = $attachment;
            }
        }

        try {
            return sendMailWithSettings(getDBConnection(), $options);
        } catch (Throwable $e) {
            error_log('[mailer] sendMail hatasi: ' . $e->getMessage());
            return false;
        }
    }
}

/**
 * Şifre sıfırlama bağlantısı e-postası.
 */
function sendPasswordResetMail(PDO $pdo, array $user, string $token): bool
{
    $companyName = getSetting('company_name', APP_NAME);
    $resetLink   = BASE_URL . 'reset_password.php?val=' . $token;

    $htmlBody = '<p>Merhaba ' . e($user['full_name'] ?? '') . ',</p>'
        . '<p>' . e($companyName) . ' hesabınız için şifre sıfırlama talebinde bulunuldu.</p>'
        . '<p><a href="' . e($resetLink) . '" style="display:inline-block;padding:10px 22px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;">Şifremi Sıfırla</a></p>'
        . '<p>Bu bağlantı <strong>1 saat</strong> geçerlidir. Eğer bu talebi siz oluşturmadıysanız bu e-postayı dikkate almayın.</p>';

    $ok = sendMailWithSettings($pdo, [
        'to'           => (string)($user['email'] ?? ''),
        'subject'      => $companyName . ' - Şifre Sıfırlama',
        'body'         => $htmlBody,
        'alt_body'     => 'Şifre sıfırlama bağlantınız (1 saat geçerli): ' . $resetLink,
        'context'      => 'password_reset',
        'related_type' => 'user',
        'related_id'   => (int)($user['id'] ?? 0),
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);

    if (!$ok) {
        error_log('[password_reset] Sifre sifirlama postasi gonderilemedi: user_id='
            . ($user['id'] ?? '') . ', to=' . ($user['email'] ?? ''));
    }

    return $ok;
}

/**
 * Aktivite hatırlatma e-postası.
 */
function sendActivityReminderEmail(PDO $pdo, int $activityId, string $status): bool
{
    $activityStmt = $pdo->prepare('SELECT * FROM activities WHERE id = ?');
    $activityStmt->execute([$activityId]);
    $activity = $activityStmt->fetch();
    if (!$activity) {
        $GLOBALS['__mailer_last_error'] = 'Aktivite bulunamadi (ID ' . $activityId . ').';
        return false;
    }

    $subject = 'Aktivite Hatırlatı - ' . $activity['activity_no'];

    $userEmail = '';
    if ((int)($activity['user_id'] ?? 0) > 0) {
        $uStmt = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $uStmt->execute([(int)$activity['user_id']]);
        $userEmail = (string)($uStmt->fetchColumn() ?: '');
    }
    if ($userEmail === '') {
        // Alıcı yok: sessiz dönmek yerine outbox'a 'skipped' yazılır; çağıran
        // taraf (activities/save.php) kullanıcıya uyarı gösterir.
        return mailSkip($pdo, [
            'to'           => '',
            'subject'      => $subject,
            'context'      => 'activity_reminder',
            'related_type' => 'activity',
            'related_id'   => $activityId,
        ], 'Aktivite sorumlusunun e-posta adresi tanimli degil.');
    }

    $statusLabel = match ($status) {
        'pending'   => 'Beklemede',
        'completed' => 'Tamamlandı',
        'overdue'   => 'Gecikmiş',
        default     => $status,
    };

    $htmlBody = '<h3>Aktivite Hatırlatı</h3>'
        . '<p><strong>Aktivite:</strong> ' . e($activity['title']) . '</p>'
        . '<p><strong>Durum:</strong> ' . e($statusLabel) . '</p>'
        . '<p><strong>Tarih:</strong> ' . e(formatDate($activity['created_at'], 'd.m.Y H:i')) . '</p>';

    // Sonuç çağırana döner: başarısızlık formda uyarı olarak gösterilir
    // (deneme + hata metni mail_outbox'a sendMailWithSettings içinde yazılır).
    return sendMailWithSettings($pdo, [
        'to'           => $userEmail,
        'subject'      => $subject,
        'body'         => $htmlBody,
        'alt_body'     => strip_tags($htmlBody),
        'context'      => 'activity_reminder',
        'related_type' => 'activity',
        'related_id'   => $activityId,
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);
}

/**
 * Satın alma siparişi onay bildirimi.
 *
 * Sipariş onaya düştüğünde geçerli onaylayıcıya haber verir. Onaylayıcı
 * tanımlı değilse admine düşer; hiç alıcı yoksa outbox'a 'skipped' yazılır.
 */
function sendPurchaseOrderApprovalAlert(PDO $pdo, int $poId): bool
{
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ?');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    if (!$po) {
        $GLOBALS['__mailer_last_error'] = 'Sipariş bulunamadı (ID ' . $poId . ').';
        return false;
    }

    // Onay akışı yalnızca approval_workflow.php yüklüyken hesaplanabilir.
    if (!function_exists('poApprovalState')) {
        require_once __DIR__ . '/approval_workflow.php';
    }

    $state = poApprovalState($pdo, $po);
    if (($state['stage'] ?? '') !== 'pending' || empty($state['current'])) {
        // Onay beklenmiyor: bildirim gönderilmez, sessizce çıkılır.
        return false;
    }

    $poNo    = (string)($po['po_no'] ?? ('#' . $poId));
    $subject = 'Onay Bekliyor - Satın Alma ' . $poNo;

    // Alıcı: adıma atanmış kişi -> rol -> ilk admin
    $recipientEmail = '';
    $approverId     = (int)($state['approver_id'] ?? 0);
    if ($approverId > 0) {
        $uStmt = $pdo->prepare('SELECT email FROM users WHERE id = ? AND is_active = 1');
        $uStmt->execute([$approverId]);
        $recipientEmail = trim((string)($uStmt->fetchColumn() ?: ''));
    }
    if ($recipientEmail === '' && !empty($state['approver_role'])) {
        $uStmt = $pdo->prepare('SELECT email FROM users WHERE role = ? AND is_active = 1 AND email <> "" ORDER BY id LIMIT 1');
        $uStmt->execute([(string)$state['approver_role']]);
        $recipientEmail = trim((string)($uStmt->fetchColumn() ?: ''));
    }
    if ($recipientEmail === '') {
        $uStmt = $pdo->query('SELECT email FROM users WHERE role = "admin" AND is_active = 1 AND email <> "" ORDER BY id LIMIT 1');
        $recipientEmail = trim((string)($uStmt->fetchColumn() ?: ''));
    }

    if ($recipientEmail === '') {
        return mailSkip($pdo, [
            'to'           => '',
            'subject'      => $subject,
            'context'      => 'po_approval',
            'related_type' => 'purchase_order',
            'related_id'   => $poId,
        ], 'Onay bildirimi için alıcı e-posta adresi bulunamadı (PO ' . $poNo . ').');
    }

    $currency = (string)($po['currency'] ?? 'TRY');
    $amount   = number_format((float)($po['grand_total'] ?? 0), 2, ',', '.') . ' ' . $currency;
    $stepName = (string)($state['current']['label'] ?? '');
    $link     = BASE_URL . 'modules/purchase/form.php?id=' . $poId;

    $htmlBody = '<h3>Onayınız Bekleniyor</h3>'
        . '<p><strong>Sipariş:</strong> ' . e($poNo) . '</p>'
        . '<p><strong>Tedarikçi:</strong> ' . e((string)($po['supplier_name'] ?? '-')) . '</p>'
        . '<p><strong>Tutar:</strong> ' . e($amount) . '</p>'
        . ($stepName !== '' ? '<p><strong>Adım:</strong> ' . e($stepName) . '</p>' : '')
        . '<p><a href="' . e($link) . '" style="display:inline-block;padding:10px 22px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;">Siparişi Aç</a></p>';

    return sendMailWithSettings($pdo, [
        'to'           => $recipientEmail,
        'subject'      => $subject,
        'body'         => $htmlBody,
        'alt_body'     => strip_tags($htmlBody),
        'context'      => 'po_approval',
        'related_type' => 'purchase_order',
        'related_id'   => $poId,
        'account_id'   => mailResolveDefaultAccountId($pdo),
    ]);
}

/**
 * Ayarlar > Mail Ayarları ekranındaki test gönderimi.
 */
function sendTestEmail(PDO $db, string $to): bool
{
    $addresses = [];
    foreach ((array)$to as $addr) {
        $addr = trim((string)$addr);
        if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            $addresses[] = $addr;
        }
    }

    if (!$addresses) {
        error_log('[mailer] sendTestEmail: gecerli e-posta bulunamadi.');
        mailOutboxLog($db, [
            'to'      => [(string)$to],
            'subject' => 'Proars CRM Test E-postası',
            'status'  => 'skipped',
            'error'   => 'Geçerli e-posta adresi yok.',
            'context' => 'test',
        ]);
        return false;
    }

    $html = '<h3 style="margin:0 0 10px;">Proars CRM Test E-postası</h3>'
        . '<p>Bu e-posta, <strong>Mail Ayarları</strong> sayfasından gönderilen bir test mesajıdır.</p>'
        . '<p>Bu e-postayı alıyorsanız SMTP ayarları doğru çalışmaktadır.</p>'
        . '<p style="margin-top:20px; font-size:0.85em; color:#666;">İyi çalışmalar,<br>Proars CRM</p>';

    return sendMailWithSettings($db, [
        'to'       => $addresses,
        'subject'  => 'Proars CRM Test E-postası',
        'body'     => $html,
        'alt_body' => strip_tags($html),
        'context'    => 'test',
        'account_id' => mailResolveDefaultAccountId($db),
    ]);
}

/**
 * Teklif, fatura ve satın alma siparişi e-postalarının eklerini yeniden üretir.
 * Outbox gövdeyi saklar, ekleri saklamaz; ekler ilişkili kayıttan yeniden oluşturulur.
 */
function mailOutboxAttachments(PDO $db, array $row): array
{
    $context = (string)($row['context'] ?? '');
    $relatedType = (string)($row['related_type'] ?? '');
    $relatedId = (int)($row['related_id'] ?? 0);

    $isInvoiceMail = ($relatedType === 'invoice' || $context === 'invoice');
    $isQuoteMail = ($relatedType === 'quote' || in_array($context, ['quote', 'quote_reminder'], true));
    $isPurchaseOrderMail = in_array($context, ['purchase_order', 'po_send'], true);
    if ($relatedId <= 0 || (!$isInvoiceMail && !$isQuoteMail && !$isPurchaseOrderMail)) {
        return [];
    }

    if (!class_exists('Dompdf\\Dompdf')) {
        error_log('[mailer] Ek yeniden olusturulamadi: Dompdf yok.');
        return [];
    }

    if ($isPurchaseOrderMail) {
        require_once __DIR__ . '/po_pdf.php';
        try {
            $poData = getPurchaseOrderPdfData($db, $relatedId);
            if ($poData) {
                $poPdf = buildPurchaseOrderPdf($poData);
                if (is_string($poPdf) && $poPdf !== '') {
                    $poNo = (string)($poData['po']['po_no'] ?? $relatedId);
                    return [[
                        'data' => $poPdf,
                        'name' => 'PO_' . preg_replace('/[^A-Za-z0-9._-]+/u', '_', $poNo) . '.pdf',
                    ]];
                }
            }
        } catch (Throwable $e) {
            error_log('[mailer] Satin alma siparisi PDF eki olusturulamadi: ' . $e->getMessage());
        }
        return [];
    }

    if ($isInvoiceMail) {
        require_once __DIR__ . '/invoice_pdf.php';
        try {
            $invoiceData = getInvoicePdfData($db, $relatedId);
            if ($invoiceData) {
                $invoicePdf = buildInvoicePdf($invoiceData);
                if (is_string($invoicePdf) && $invoicePdf !== '') {
                    $invoiceNo = (string)($invoiceData['invoice']['invoice_no'] ?? $relatedId);
                    return [[
                        'data' => $invoicePdf,
                        'name' => 'Fatura_' . preg_replace('/[^A-Za-z0-9._-]+/u', '_', $invoiceNo) . '.pdf',
                    ]];
                }
            }
        } catch (Throwable $e) {
            error_log('[mailer] Fatura PDF eki olusturulamadi: ' . $e->getMessage());
        }
        return [];
    }

    require_once __DIR__ . '/quote_pdf.php';

    $pdfData = getQuotePdfData($db, $relatedId);
    if (!$pdfData || empty($pdfData['quote'])) {
        return [];
    }

    try {
        $pdfOutput = buildQuotePdf($pdfData, 'teklif');
    } catch (Throwable $e) {
        error_log('[mailer] Teklif PDF eki olusturulamadi: ' . $e->getMessage());
        return [];
    }
    if ($pdfOutput === '') {
        return [];
    }

    $quote = $pdfData['quote'];
    $attachments = [[
        'data' => $pdfOutput,
        'name' => 'Teklif_' . (string)($quote['quote_no'] ?? $relatedId) . '.pdf',
    ]];

    foreach (($pdfData['quoteDocuments'] ?? []) as $doc) {
        $fileName = (string)($doc['file_name'] ?? '');
        if ($fileName === '' || !function_exists('documentReadBytes')) {
            continue;
        }
        $bytes = documentReadBytes($fileName);
        if ($bytes === false || $bytes === '') {
            continue;
        }
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $title = (string)($doc['title'] ?? 'Belge');
        $attachments[] = [
            'data' => $bytes,
            'name' => $title . ($extension !== '' ? '.' . $extension : ''),
        ];
    }

    return $attachments;
}

/**
 * Başarısız veya atlanmış bir outbox kaydını yeniden gönderir.
 * Saklanan alıcı, konu ve gövde kullanılır; teklif ekleri yeniden üretilir.
 */
function resendMailOutboxEntry(PDO $db, int $outboxId): bool
{
    $GLOBALS['__mailer_last_error'] = '';

    if ($outboxId <= 0) {
        $GLOBALS['__mailer_last_error'] = 'Geçersiz gönderim kaydı.';
        return false;
    }

    try {
        $stmt = $db->prepare('SELECT * FROM mail_outbox WHERE id = ? LIMIT 1');
        $stmt->execute([$outboxId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $GLOBALS['__mailer_last_error'] = 'Gönderim kaydı okunamadı: ' . $e->getMessage();
        return false;
    }

    if (!$row) {
        $GLOBALS['__mailer_last_error'] = 'Gönderim kaydı bulunamadı.';
        return false;
    }

    // Parola sıfırlama e-postaları token içerir ve gövde redakte edilmiştir;
    // yeniden gönderim anlamsızdır çünkü token süresi dolmuştur.
    if (($row['context'] ?? '') === 'password_reset') {
        $GLOBALS['__mailer_last_error'] = 'Parola sıfırlama e-postası yeniden gönderilemez (token süresi dolmuş).';
        return false;
    }

    if (($row['status'] ?? '') === 'sent') {
        $GLOBALS['__mailer_last_error'] = 'Bu e-posta zaten gönderildi.';
        return false;
    }

    $to = array_values(array_filter(array_map('trim', explode(',', (string)($row['to_emails'] ?? '')))));
    $cc = array_values(array_filter(array_map('trim', explode(',', (string)($row['cc_emails'] ?? '')))));

    $body = (string)($row['body'] ?? '');
    $altBody = trim(html_entity_decode(
        strip_tags(str_replace(['<br />', '<br/>', '<br>'], "\n", $body)),
        ENT_QUOTES,
        'UTF-8'
    ));

    $attachments = [];
    try {
        $attachments = mailOutboxAttachments($db, $row);
    } catch (Throwable $e) {
        error_log('[mailer] Ek yeniden olusturulamadi (outbox #' . $outboxId . '): ' . $e->getMessage());
    }

    // Quote resends require the PDF attachment. If it could not be rebuilt,
    // mark the resend as failed instead of sending without it.
    $isQuoteContext = in_array((string)($row['context'] ?? ''), ['quote', 'quote_reminder'], true)
        || (string)($row['related_type'] ?? '') === 'quote';
    $isPurchaseOrderContext = in_array((string)($row['context'] ?? ''), ['purchase_order', 'po_send'], true);

    if (($isQuoteContext || $isPurchaseOrderContext) && empty($attachments)) {
        $error = $isPurchaseOrderContext
            ? 'Satin alma siparisi PDF yeniden olusturulamadi; e-posta gonderilmedi.'
            : 'Teklif PDF yeniden olusturulamadi; e-posta gonderilmedi.';
        $GLOBALS['__mailer_last_error'] = $error;
        mailOutboxUpdateResult($db, $outboxId, ['status' => 'failed', 'error' => $error]);
        return false;
    }

    $options = [
        'to'               => $to,
        'cc'               => $cc,
        'subject'          => (string)($row['subject'] ?? ''),
        'body'             => $body,
        'alt_body'         => $altBody,
        'context'          => (string)($row['context'] ?? ''),
        'related_type'     => (string)($row['related_type'] ?? ''),
        'related_id'       => (int)($row['related_id'] ?? 0),
        'resend_outbox_id' => $outboxId,
        'account_id'       => mailResolveDefaultAccountId($db, (int)($row['user_id'] ?? 0)),
    ];
    if ($attachments) {
        $options['attachments'] = $attachments;
    }

    return sendMailWithSettings($db, $options);
}

/**
 * Başarısız ve atlanmış kayıtları en eskiden başlayarak yeniden dener.
 *
 * @return array{attempted:int,sent:int,failed:int}
 */
function resendFailedMailOutbox(PDO $db, int $limit = 50): array
{
    $summary = ['attempted' => 0, 'sent' => 0, 'failed' => 0];
    $limit = max(1, min(500, $limit));

    try {
        $stmt = $db->prepare(
            "SELECT id FROM mail_outbox
              WHERE status IN ('failed', 'skipped')
              ORDER BY id ASC
              LIMIT " . $limit
        );
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        error_log('[mailer] Yeniden gonderilecek kayitlar okunamadi: ' . $e->getMessage());
        return $summary;
    }

    foreach ($ids as $id) {
        $summary['attempted']++;
        if (resendMailOutboxEntry($db, (int)$id)) {
            $summary['sent']++;
        } else {
            $summary['failed']++;
        }
    }

    return $summary;
}

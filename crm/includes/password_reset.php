<?php
/** Proars CRM - Şifre sıfırlama ortak yardımcıları
 *
 * Hem "Şifremi unuttum" formu (forgot_password.php) hem de yönetim
 * panelinden gönderilen sıfırlama bağlantısı (modules/users/send_reset.php)
 * bu dosyayı kullanır. Jeton üretimi, hız sınırı ve mail gönderimi tek yerde.
 *
 * Not: sendPasswordResetMail fonksiyonu crm/includes/mailer.php içinde tanımlıdır.
 * Mail gönderimi çağrılmadan önce mailer.php gerekliyse yüklenir.
 */

if (!defined('PWR_WINDOW_MINUTES')) define('PWR_WINDOW_MINUTES', 15);
if (!defined('PWR_MAX_PER_USER'))     define('PWR_MAX_PER_USER', 3);
if (!defined('PWR_MAX_PER_IP'))       define('PWR_MAX_PER_IP', 5);
if (!defined('PWR_TOKEN_TTL'))        define('PWR_TOKEN_TTL', 3600); // saniye

/** İsteğin geldiği IP (proxy başlıklarına güvenilmez). */
function clientIpAddress(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return substr(is_string($ip) ? $ip : '', 0, 45);
}

/** Son PWR_WINDOW_MINUTES içinde gönderilen sıfırlama maili sayısı.
 * @param string $column 'user_id' veya 'ip_address'
 * @return int|null Tablo yoksa/hata olursa null (sınırlama uygulanmaz)
 */
function countRecentResetRequests(PDO $pdo, string $column, $value): ?int
{
    if (!in_array($column, ['user_id', 'ip_address'], true)) {
        return null;
    }

    try {
        // 1 günden eski kayıtları temizle (istek başına bir kez)
        if (empty($GLOBALS['__pwr_cleanup_done'])) {
            $pdo->exec("DELETE FROM password_reset_requests WHERE created_at < (NOW() - INTERVAL 1 DAY)");
            $GLOBALS['__pwr_cleanup_done'] = true;
        }

        $sql = "SELECT COUNT(*) FROM password_reset_requests
                WHERE {$column} = ? AND created_at > (NOW() - INTERVAL " . (int)PWR_WINDOW_MINUTES . " MINUTE)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$value]);
        return (int)$stmt->fetchColumn();
    } catch (\Throwable $e) {
        error_log('Şifre sıfırlama hız sınırı okunamadı: ' . $e->getMessage());
        return null;
    }
}

/** Gönderilen sıfırlama mailini hız sınırı günlüğüne yazar. */
function logResetRequest(PDO $pdo, int $userId, string $ip): void
{
    try {
        $stmt = $pdo->prepare("INSERT INTO password_reset_requests (user_id, ip_address) VALUES (?, ?)");
        $stmt->execute([$userId, $ip !== '' ? $ip : null]);
    } catch (\Throwable $e) {
        error_log('Şifre sıfırlama isteği kaydedilemedi: ' . $e->getMessage());
    }
}

/** Hız sınırını değerlendirir.
 * @return array{allowed:bool, ip_limited:bool}
 */
function passwordResetRateLimit(PDO $pdo, int $userId, string $ip, bool $ignoreIpLimit = false): array
{
    $userHits = countRecentResetRequests($pdo, 'user_id', $userId);
    $ipHits = countRecentResetRequests($pdo, 'ip_address', $ip);

    $userAllowed = ($userHits === null || $userHits < PWR_MAX_PER_USER);
    $ipAllowed = ($ignoreIpLimit || $ipHits === null || $ipHits < PWR_MAX_PER_IP);

    return [
        'allowed'    => $userAllowed && $ipAllowed,
        'ip_limited' => (!$ipAllowed && $ipHits !== null),
    ];
}

/** Yeni tek kullanıllık jeton üretir; önceki bekleyen jetonları geçersiz kılar.
 * @return string|null Ham jeton (yalnızca e-postada kullanılmalı, DB'de hash tutulur)
 */
function createPasswordResetToken(PDO $pdo, int $userId): ?string
{
    try {
        $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
            ->execute([$userId]);

        $validator = bin2hex(random_bytes(32));

        $stmt = $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)");
        $stmt->execute([$userId,
            hash('sha256', $validator),
            date('Y-m-d H:i:s', time() + PWR_TOKEN_TTL)]);

        return $validator;
    } catch (\Throwable $e) {
        error_log('Şifre sıfırlama jetonu oluşturulamadı: ' . $e->getMessage());
        return null;
    }
}

/** Hız sınırı + jeton + mail akışını birlikte yürütür.
 *
 * @param bool $ignoreIpLimit Yönetim panelinden gönderimde IP sınırı atlanır
 *                            (kullanıcı başına sınır yine geçerli).
 * @return string 'sent' | 'limited_user' | 'limited_ip' | 'no_email' | 'send_failed'
 */
function requestPasswordReset(PDO $pdo, array $user, string $ip, bool $ignoreIpLimit = false): string
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0) {
        return 'no_email';
    }
    if (empty($user['email'])) {
        return 'no_email';
    }

    $limit = passwordResetRateLimit($pdo, $userId, $ip, $ignoreIpLimit);
    if (!$limit['allowed']) {
        return $limit['ip_limited'] ? 'limited_ip' : 'limited_user';
    }

    $token = createPasswordResetToken($pdo, $userId);
    if ($token === null) {
        return 'send_failed';
    }

    // Gönderim denemesi hız sınırına yazılır (SMTP hatası olsa da sayılır)
    logResetRequest($pdo, $userId, $ip);

    if (!function_exists('sendPasswordResetMail')) {
        require_once __DIR__ . '/mailer.php';
    }

    return sendPasswordResetMail($pdo, $user, $token) ? 'sent' : 'send_failed';
}
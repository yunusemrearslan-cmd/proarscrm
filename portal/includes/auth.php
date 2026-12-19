<?php
/**
 * Proars CRM - Portal kimlik doğrulama
 *
 * Oturum anahtarları: portal_user_id, portal_customer_id, portal_name
 * Kaba kuvvet koruması: oturum başına 5 hatalı denemeden sonra 10 dk kilit.
 */

const PORTAL_MAX_FAILS = 5;
const PORTAL_LOCK_SECONDS = 600;

/**
 * Oturumdaki portal kullanıcısı (aktif değilse oturum temizlenir)
 */
function portalUser(): ?array
{
    if (array_key_exists('__portal_user_cache', $GLOBALS)) {
        return $GLOBALS['__portal_user_cache'];
    }

    $userId = (int)($_SESSION['portal_user_id'] ?? 0);
    if ($userId <= 0) {
        return $GLOBALS['__portal_user_cache'] = null;
    }

    $stmt = getDBConnection()->prepare("SELECT pu.*, c.company_name, c.first_name, c.last_name, c.email AS customer_email
                                        FROM portal_users pu
                                        JOIN customers c ON c.id = pu.customer_id
                                        WHERE pu.id = ? AND pu.is_active = 1 LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        portalLogout();

        return $GLOBALS['__portal_user_cache'] = null;
    }

    return $GLOBALS['__portal_user_cache'] = $user;
}

/**
 * Portal kullanıcısının görünen adı (firma adı öncelikli)
 */
function portalDisplayName(array $user): string
{
    $company = trim((string)($user['company_name'] ?? ''));
    if ($company !== '') {
        return $company;
    }

    $person = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    if ($person !== '') {
        return $person;
    }

    return (string)($user['full_name'] ?? 'Müşteri');
}

/**
 * Oturum yoksa giriş sayfasına yönlendirir
 */
function portalRequireLogin(): array
{
    $user = portalUser();
    if (!$user) {
        redirect('index.php');
    }

    return $user;
}

/**
 * Giriş denemesi kilidi
 */
function portalIsLocked(): bool
{
    return (int)($_SESSION['portal_lock_until'] ?? 0) > time();
}

/**
 * Giriş denemesi
 *
 * @return array{ok: bool, error?: string}
 */
function portalLogin(string $email, string $password): array
{
    if (portalIsLocked()) {
        $minutes = max(1, (int)ceil(((int)$_SESSION['portal_lock_until'] - time()) / 60));
        return ['ok' => false, 'error' => "Çok fazla hatalı deneme. {$minutes} dakika sonra tekrar deneyin."];
    }

    $email = mb_strtolower(trim($email));
    $pdo = getDBConnection();

    $stmt = $pdo->prepare('SELECT id, customer_id, password_hash, is_active, full_name, totp_secret, backup_codes FROM portal_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    $valid = $user && password_verify($password, (string)$user['password_hash']);

    if (!$valid || (int)$user['is_active'] !== 1) {
        $_SESSION['portal_login_fails'] = (int)($_SESSION['portal_login_fails'] ?? 0) + 1;
        if ($_SESSION['portal_login_fails'] >= PORTAL_MAX_FAILS) {
            $_SESSION['portal_lock_until'] = time() + PORTAL_LOCK_SECONDS;
            $_SESSION['portal_login_fails'] = 0;
        }
        // Kullanıcı var/yok bilgisini sızdırmamak için tek mesaj
        return ['ok' => false, 'error' => 'E-posta veya parola hatalı.'];
    }

    // Başarılı giriş: oturumu yenile, sayaçları sıfırla
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
    unset($_SESSION['portal_login_fails'], $_SESSION['portal_lock_until']);

    // 2FA etkinse şifre doğrulandı ama oturum henüz açılmaz; doğrulama sayfasına yönlendirilir.
    $totpSecret = (string)($user['totp_secret'] ?? '');
    if ($totpSecret !== '') {
        $_SESSION['2fa_pending_user_id'] = (int)$user['id'];
        $_SESSION['2fa_pending_customer_id'] = (int)$user['customer_id'];
        $_SESSION['2fa_challenge_secret'] = $totpSecret;
        $backupCodes = json_decode((string)($user['backup_codes'] ?? ''), true);
        $_SESSION['2fa_challenge_backup_codes'] = is_array($backupCodes) ? $backupCodes : [];
        unset($GLOBALS['__portal_user_cache']);

        return ['ok' => true, 'two_factor' => true];
    }

    $_SESSION['portal_user_id'] = (int)$user['id'];
    $_SESSION['portal_customer_id'] = (int)$user['customer_id'];
    $_SESSION['portal_name'] = (string)($user['full_name'] ?? '');
    unset($GLOBALS['__portal_user_cache']);

    $pdo->prepare('UPDATE portal_users SET last_login_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([(int)$user['id']]);

    return ['ok' => true];
}

/**
 * POST, PUT, DELETE istekleri için tek yetki ve CSRF kapısı.
 * PUT/DELETE gövdesi $_POST'a taşınır; CSRF jetonu yalnız POST'ta tüketilir.
 * @param callable $authorize portalRequireAccess çağıran yetki kontrolü
 * @param bool $checkCsrfOnPost POST için CSRF'yi burada doğrula
 * @return bool Kapı geçildiyse true
 */
function portalGuardWriteRequest(callable $authorize, bool $checkCsrfOnPost = true): bool
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        return true;
    }
    if ($method !== 'POST') {
        parse_str((string)file_get_contents('php://input'), $_POST);
    }
    $authorize();
    if ($method === 'POST' && !$checkCsrfOnPost) {
        return true;
    }
    return validateCSRFToken($method === 'POST');
}

/**
 * Portal oturumunu kapatır
 */
function portalLogout(): void
{
    unset($_SESSION['portal_user_id'], $_SESSION['portal_customer_id'], $_SESSION['portal_name'], $GLOBALS['__portal_user_cache']);
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

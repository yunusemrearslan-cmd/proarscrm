<?php
/** Proars CRM - E-posta: OAuth geri dönüş (authorization code → token) */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'email_module.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();

$code = (string)($_GET['code'] ?? '');
$state = (string)($_GET['state'] ?? '');
$error = (string)($_GET['error'] ?? '');
$backUrl = BASE_URL . 'modules/email/accounts.php';

if ($error !== '') {
    setFlashMessage('OAuth yetkilendirme reddedildi: ' . $error, 'danger');
    redirect($backUrl);
}

if ($code === '' || $state === '') {
    setFlashMessage('OAuth geri dönüşünde eksik parametre.', 'danger');
    redirect($backUrl);
}

// state format: accountId:csrfToken
$parts = explode(':', $state, 2);
$accountId = (int)($parts[0] ?? 0);
$csrfToken = $parts[1] ?? '';
if ($accountId <= 0 || !hash_equals((string)($_SESSION['oauth_state'] ?? ''), $csrfToken)) {
    setFlashMessage('OAuth güvenlik doğrulaması başarısız.', 'danger');
    redirect($backUrl);
}
unset($_SESSION['oauth_state']);

$account = emailFindAccount($pdo, $accountId, $userId, $isAdmin);
if (!$account) {
    setFlashMessage('Hesap bulunamadı.', 'danger');
    redirect($backUrl);
}

$res = emailOAuthExchangeCode($account, $code);
if (!$res['ok']) {
    setFlashMessage('Token değişimi başarısız: ' . $res['error'], 'danger');
    redirect($backUrl);
}

$encAccess = function_exists('secretEncrypt') ? secretEncrypt($res['access_token']) : $res['access_token'];
$encRefresh = $res['refresh_token'] !== ''
    ? (function_exists('secretEncrypt') ? secretEncrypt($res['refresh_token']) : $res['refresh_token'])
    : (string)($account['oauth_refresh_token'] ?? '');
$expiresAt = date('Y-m-d H:i:s', time() + max(60, (int)$res['expires_in']));

try {
    $pdo->prepare('UPDATE mail_accounts SET auth_type = ?, oauth_access_token = ?, oauth_refresh_token = ?, oauth_expires_at = ?, updated_at = NOW() WHERE id = ?')
        ->execute(['oauth', $encAccess, $encRefresh, $expiresAt, $accountId]);
    setFlashMessage('OAuth bağlantısı tamamlandı.', 'success');
} catch (Throwable $e) {
    setFlashMessage('Token kaydedilemedi: ' . $e->getMessage(), 'danger');
}
redirect($backUrl);

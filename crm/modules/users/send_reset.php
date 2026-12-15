<?php
/**
 * Proars CRM - Kullanıcıya Şifre Sıfırlama Bağlantısı Gönder
 * Yalnızca yöneticiler kullanabilir (POST + CSRF).
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'password_reset.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . 'modules/users/index.php');
}

if (!validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    setFlashMessage('Geçersiz kullanıcı.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

$pdo = getDBConnection();
$stmt = $pdo->prepare("SELECT id, username, email, full_name, is_active FROM users WHERE id = ?");
$stmt->execute([$id]);
$user = $stmt->fetch();

if (!$user) {
    setFlashMessage('Kullanıcı bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/users/index.php');
}

if (empty($user['email'])) {
    setFlashMessage(e($user['full_name']) . ' için kayıtlı e-posta adresi yok. Önce kullanıcıyı düzenleyip e-posta ekleyin.', 'warning');
    redirect(BASE_URL . 'modules/users/index.php');
}

if (!$user['is_active']) {
    setFlashMessage('Pasif hesaplara sıfırlama bağlantısı gönderilemez.', 'warning');
    redirect(BASE_URL . 'modules/users/index.php');
}

// Yönetim işlemi olduğu için IP sınırı atlanır, kullanıcı başına sınır geçerli
$result = requestPasswordReset($pdo, $user, clientIpAddress(), true);

switch ($result) {
    case 'sent':
        setFlashMessage(e($user['full_name']) . ' kullanıcısına şifre sıfırlama bağlantısı gönderildi (' . e($user['email']) . ').', 'success');
        break;
    case 'limited_user':
        setFlashMessage('Bu kullanıcı için son ' . (int)PWR_WINDOW_MINUTES . ' dakikada çok fazla bağlantı gönderildi. Lütfen biraz sonra tekrar deneyin.', 'warning');
        break;
    case 'limited_ip':
        setFlashMessage('Çok fazla istek gönderildi. Lütfen ' . (int)PWR_WINDOW_MINUTES . ' dakika sonra tekrar deneyin.', 'warning');
        break;
    case 'no_email':
        setFlashMessage('Kullanıcının e-posta adresi yok.', 'warning');
        break;
    default:
        setFlashMessage('Sıfırlama bağlantısı gönderilemedi. Mail (SMTP) ayarlarını kontrol edin.', 'danger');
        break;
}

redirect(BASE_URL . 'modules/users/index.php');

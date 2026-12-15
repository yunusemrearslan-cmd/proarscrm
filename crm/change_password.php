<?php
/**
 * Proars CRM - Şifremi Değiştir
 * Giriş yapmış kullanıcı kendi şifresini değiştirir.
 */
$pageTitle = 'Şifremi Değiştir';
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$userId = (int)$_SESSION['user_id'];

$stmt = $pdo->prepare("SELECT id, username, email, full_name, password FROM users WHERE id = ?");
$stmt->execute([$userId]);
$current = $stmt->fetch();

if (!$current) {
    setFlashMessage('Kullanıcı kaydı bulunamadı. Lütfen tekrar giriş yapın.', 'danger');
    redirect(BASE_URL . 'logout.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $error = 'Güvenlik doğrulaması başarısız. Lütfen formu yeniden gönderin.';
    } else {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $newPasswordConfirm = $_POST['new_password_confirm'] ?? '';

        if ($currentPassword === '' || $newPassword === '' || $newPasswordConfirm === '') {
            $error = 'Tüm alanları doldurun.';
        } elseif (!password_verify($currentPassword, $current['password'])) {
            $error = 'Mevcut şifreniz hatalı.';
        } elseif (strlen($newPassword) < 8) {
            $error = 'Yeni şifre en az 8 karakter olmalıdır.';
        } elseif (!preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
            $error = 'Yeni şifre en az bir harf ve bir rakam içermelidir.';
        } elseif ($newPassword !== $newPasswordConfirm) {
            $error = 'Yeni şifreler birbiriyle eşleşmiyor.';
        } elseif (password_verify($newPassword, $current['password'])) {
            $error = 'Yeni şifre mevcut şifrenizle aynı olamaz.';
        } else {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hash, $userId]);

            // Bekleyen sıfırlama bağlantılarını geçersiz kıl
            try {
                $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
                    ->execute([$userId]);
            } catch (\Throwable $e) {
                // tablo yoksa sorun değil
            }

            setFlashMessage('Şifreniz güncellendi.', 'success');
            redirect(BASE_URL . 'change_password.php');
        }
    }
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-key"></i>Şifremi Değiştir</h1>
        <div class="page-subtitle">Hesabınızın giriş şifresini güncelleyin</div>
    </div>
</div>

<div class="row justify-content-center">
    <div class="col-lg-7 col-xl-6">

        <div class="card mb-3">
            <div class="list-row" style="border-top:none;">
                <span class="avatar-soft"><?= e(mb_strtoupper(mb_substr($current['full_name'], 0, 1, 'UTF-8'), 'UTF-8')) ?></span>
                <div class="list-main">
                    <div class="list-title"><?= e($current['full_name']) ?> <span class="chip muted">@<?= e($current['username']) ?></span></div>
                    <div class="list-meta"><?= e($current['email'] ?: 'E-posta tanımlı değil') ?></div>
                </div>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger d-flex align-items-center py-2" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <small><?= e($error) ?></small>
            </div>
        <?php endif; ?>

        <form method="POST" action="" autocomplete="off">
            <?= csrfField() ?>

            <div class="card">
                <div class="card-header"><i class="bi bi-shield-lock me-2"></i>Şifre Bilgileri</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label" for="current_password">Mevcut şifre</label>
                        <input type="password" class="form-control" id="current_password" name="current_password"
                               placeholder="••••••••" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="new_password">Yeni şifre</label>
                        <input type="password" class="form-control" id="new_password" name="new_password"
                               minlength="8" placeholder="••••••••" required>
                        <div class="form-text">En az 8 karakter, bir harf ve bir rakam.</div>
                    </div>
                    <div class="mb-1">
                        <label class="form-label" for="new_password_confirm">Yeni şifre (tekrar)</label>
                        <input type="password" class="form-control" id="new_password_confirm" name="new_password_confirm"
                               minlength="8" placeholder="••••••••" required>
                    </div>
                </div>
                <div class="card-footer d-flex justify-content-between align-items-center">
                    <span class="text-muted small"><i class="bi bi-info-circle me-1"></i>Değişiklik sonrası bekleyen sıfırlama bağlantıları geçersiz olur.</span>
                    <button type="submit" class="btn btn-app">
                        <i class="bi bi-check-lg me-2"></i>Şifreyi Güncelle
                    </button>
                </div>
            </div>
        </form>

        <div class="text-center mt-3">
            <a href="<?= BASE_URL ?>forgot_password.php" class="text-decoration-none small">Şifremi hatırlamıyorum</a>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

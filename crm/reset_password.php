<?php
/**
 * Proars CRM - Yeni Şifre Belirleme
 * forgot_password.php tarafından gönderilen tek kullanımlık bağlantı ile çalışır.
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();

if (isLoggedIn()) {
    redirect(BASE_URL . 'dashboard.php');
}

$token = trim($_GET['val'] ?? $_POST['val'] ?? '');
$error = '';
$done = false;

/**
 * Jetonu doğrular ve (varsa) kullanıcı kaydını döndürür.
 */
function findResetUser(PDO $pdo, string $token): ?array
{
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT pr.id AS reset_id, pr.expires_at, u.id, u.username, u.full_name, u.is_active
                           FROM password_resets pr
                           JOIN users u ON u.id = pr.user_id
                           WHERE pr.token_hash = ? AND pr.used_at IS NULL
                           ORDER BY pr.id DESC LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();

    if (!$row || !$row['is_active']) {
        return null;
    }
    if (strtotime($row['expires_at']) < time()) {
        return null;
    }
    return $row;
}

$pdo = getDBConnection();
$resetUser = findResetUser($pdo, $token);

if (!$resetUser && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $error = 'Bu sıfırlama bağlantısı geçersiz veya süresi dolmuş. Lütfen yeni bir talep oluşturun.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $resetUser) {
    if (!validateCSRFToken()) {
        $error = 'Güvenlik doğrulaması başarısız. Lütfen formu yeniden gönderin.';
    } else {
        $password = $_POST['password'] ?? '';
        $passwordConfirm = $_POST['password_confirm'] ?? '';

        if (strlen($password) < 8) {
            $error = 'Şifre en az 8 karakter olmalıdır.';
        } elseif (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $error = 'Şifre en az bir harf ve bir rakam içermelidir.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'Şifreler birbiriyle eşleşmiyor.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);

            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                $stmt->execute([$hash, (int)$resetUser['id']]);

                // Jetonu tüket: bu kullanıcıya ait tüm bekleyen jetonlar geçersiz olur
                $stmt = $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
                $stmt->execute([(int)$resetUser['id']]);

                $pdo->commit();
                $done = true;
            } catch (\Throwable $e) {
                $pdo->rollBack();
                error_log('Şifre sıfırlama hatası: ' . $e->getMessage());
                $error = 'Şifre güncellenemedi. Lütfen tekrar deneyin.';
            }
        }
    }
}

// Tema renklerini çek
try {
    $appSettings = getSettings();
} catch (\Throwable $e) {
    $appSettings = [];
}
$primaryColor = $appSettings['theme_primary_color'] ?? '#2563eb';
$companyName = $appSettings['company_name'] ?? APP_NAME;
$logo = $appSettings['company_logo'] ?? '';
$hasLogo = $logo && file_exists(UPLOADS_PATH . 'logo/' . $logo);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Yeni şifre belirleme — <?= e(APP_BRAND) ?>">
    <meta name="application-name" content="<?= e(APP_BRAND) ?>">
    <meta name="theme-color" content="#2563eb">
    <title>Yeni Şifre | <?= e(APP_BRAND) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.15.0/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link href="<?= ASSETS_URL ?>css/style.css?v=<?= APP_VERSION ?>" rel="stylesheet">
    <style>
        :root {
            --app-primary: <?= e($primaryColor) ?>;
            --app-primary-hover: <?= e(adjustBrightness($primaryColor, -20)) ?>;
            --app-primary-light: <?= e($primaryColor) ?>1a;
            --app-primary-ring: <?= e($primaryColor) ?>2e;
        }
    </style>
</head>
<body>

<div class="auth-shell">
    <!-- Sol: marka paneli -->
    <aside class="auth-aside">
        <div class="auth-aside-brand">
            <?php if ($hasLogo): ?>
                <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="<?= e($companyName) ?>" style="max-height:38px; border-radius:8px;">
            <?php else: ?>
                <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
            <?php endif; ?>
            <span><?= e(APP_NAME) ?></span>
            <span class="brand-tag"><?= e(APP_SUBTITLE) ?></span>
        </div>

        <div class="auth-aside-body">
            <h2>Yeni şifrenizi<br>belirleyin.</h2>
            <p>Güvenliğiniz için en az 8 karakter, bir harf ve bir rakam içeren bir şifre seçin.</p>

            <ul class="auth-features">
                <li><i class="bi bi-shield-check"></i> Bağlantı tek kullanımlıktır</li>
                <li><i class="bi bi-clock"></i> 1 saat sonra geçersiz olur</li>
                <li><i class="bi bi-lock"></i> Şifreler geri döndürülemez şekilde saklanır</li>
            </ul>
        </div>

        <div class="auth-aside-foot">
            <span><strong>7/24</strong> erişim</span>
            <span class="ms-auto">v<?= APP_VERSION ?></span>
        </div>
    </aside>

    <!-- Sağ: yeni şifre formu -->
    <section class="auth-panel">
        <div class="auth-card">
            <div class="auth-brand-mobile">
                <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
                <span><?= e(APP_NAME) ?></span>
                <span class="brand-tag"><?= e(APP_SUBTITLE) ?></span>
            </div>

            <?php if ($done): ?>
                <h1>Şifreniz güncellendi</h1>
                <p class="auth-welcome">Yeni şifrenizle giriş yapabilirsiniz.</p>
                <div class="alert alert-success d-flex align-items-center py-2 mb-3">
                    <i class="bi bi-check-circle-fill me-2"></i>
                    <small>İşlem başarıyla tamamlandı.</small>
                </div>
                <a href="index.php" class="btn btn-app w-100" style="padding:0.68rem 1rem;">
                    <i class="bi bi-box-arrow-in-right me-2"></i> Giriş Yap
                </a>
            <?php else: ?>
                <h1>Yeni şifre belirle</h1>
                <?php if ($resetUser): ?>
                    <p class="auth-welcome"><?= e($resetUser['full_name']) ?> (@<?= e($resetUser['username']) ?>) hesabı için yeni şifre.</p>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div class="alert alert-danger d-flex align-items-center py-2 mb-3" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <small><?= e($error) ?></small>
                    </div>
                <?php endif; ?>

                <?php if ($resetUser): ?>
                <form method="POST" action="" autocomplete="off">
                    <?= csrfField() ?>
                    <input type="hidden" name="val" value="<?= e($token) ?>">

                    <div class="mb-3">
                        <label for="password" class="form-label">Yeni şifre</label>
                        <div class="password-field">
                            <input type="password" class="form-control" id="password" name="password"
                                   minlength="8" placeholder="••••••••" required autofocus>
                            <button class="password-toggle" type="button" id="togglePassword" tabindex="-1" aria-label="Şifreyi göster">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                        <div class="form-text">En az 8 karakter, bir harf ve bir rakam.</div>
                    </div>

                    <div class="mb-4">
                        <label for="password_confirm" class="form-label">Yeni şifre (tekrar)</label>
                        <input type="password" class="form-control" id="password_confirm" name="password_confirm"
                               minlength="8" placeholder="••••••••" required>
                    </div>

                    <button type="submit" class="btn btn-app w-100" style="padding:0.68rem 1rem;">
                        <i class="bi bi-check-lg me-2"></i> Şifreyi Güncelle
                    </button>
                </form>
                <?php endif; ?>
            <?php endif; ?>

            <div class="auth-alt mt-3">
                <a href="forgot_password.php" class="text-decoration-none">Yeni bağlantı iste</a>
                <span class="text-muted mx-1">&middot;</span>
                <a href="index.php" class="text-decoration-none">Giriş ekranı</a>
            </div>

            <div class="auth-alt">
                <?= e(APP_BRAND) ?> &middot; Teklif Yönetim Sistemi
            </div>
        </div>
    </section>
</div>

<script>
var toggle = document.getElementById('togglePassword');
if (toggle) {
    toggle.addEventListener('click', function() {
        var pwd = document.getElementById('password');
        var icon = this.querySelector('i');
        if (pwd.type === 'password') {
            pwd.type = 'text';
            icon.className = 'bi bi-eye-slash';
            this.setAttribute('aria-label', 'Şifreyi gizle');
        } else {
            pwd.type = 'password';
            icon.className = 'bi bi-eye';
            this.setAttribute('aria-label', 'Şifreyi göster');
        }
    });
}
</script>
</body>
</html>

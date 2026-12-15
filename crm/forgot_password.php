<?php
/**
 * Proars CRM - Şifre Sıfırlama İsteği
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();

if (isLoggedIn()) {
    redirect(BASE_URL . 'dashboard.php');
}

require_once INCLUDES_PATH . 'password_reset.php';

$message = '';
$messageType = 'info';
$ipLimited = false;

// Şifre sıfırlama isteği
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $message = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
        $messageType = 'danger';
    } else {
        $identifier = trim($_POST['identifier'] ?? '');

        if ($identifier === '') {
            $message = 'Kullanıcı adı veya e-posta girin.';
            $messageType = 'danger';
        } else {
            $pdo = getDBConnection();
            $stmt = $pdo->prepare("SELECT id, username, email, full_name FROM users WHERE (username = ? OR email = ?) AND is_active = 1");
            $stmt->execute([$identifier, $identifier]);
            $user = $stmt->fetch();

            if ($user && !empty($user['email'])) {
                $result = requestPasswordReset($pdo, $user, clientIpAddress());

                // IP sınırı hesap bilgisi sızdırmaz; kullanıcıya açıkça söylenebilir.
                // Kullanıcı sınırında ise hesap varlığı belli olmasın diye sessiz geçilir.
                $ipLimited = ($result === 'limited_ip');
            }

            if ($ipLimited) {
                // Hesap bilgisi içermez; yalnızca bu IP'nin sınırı aştığını söyler
                $message = 'Çok fazla şifre sıfırlama talebi gönderildi. Lütfen ' . (int)PWR_WINDOW_MINUTES . ' dakika sonra tekrar deneyin.';
                $messageType = 'warning';
            } else {
                // Hesap olsun olmasın aynı mesaj (kullanıcı tespiti engelleme)
                $message = 'Bilgiler doğruysa şifre sıfırlama bağlantısı e-posta adresinize gönderildi. Lütfen gelen kutunuzu kontrol edin.';
                $messageType = 'success';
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
    <meta name="description" content="Şifre sıfırlama — <?= e(APP_BRAND) ?>">
    <meta name="application-name" content="<?= e(APP_BRAND) ?>">
    <meta name="theme-color" content="#2563eb">
    <title>Şifre Sıfırlama | <?= e(APP_BRAND) ?></title>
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
            <h2>Şifrenizi mi<br>unuttunuz?</h2>
            <p>Kullanıcı adınızı veya e-posta adresinizi yazın, size özel sıfırlama bağlantısı gönderelim.</p>

            <ul class="auth-features">
                <li><i class="bi bi-shield-lock"></i> Bağlantı 1 saat geçerlidir</li>
                <li><i class="bi bi-envelope-check"></i> Kayıtlı e-postanıza gönderilir</li>
                <li><i class="bi bi-key"></i> Tek kullanımlık güvenli jeton</li>
            </ul>
        </div>

        <div class="auth-aside-foot">
            <span><strong>7/24</strong> erişim</span>
            <span class="ms-auto">v<?= APP_VERSION ?></span>
        </div>
    </aside>

    <!-- Sağ: sıfırlama formu -->
    <section class="auth-panel">
        <div class="auth-card">
            <div class="auth-brand-mobile">
                <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
                <span><?= e(APP_NAME) ?></span>
                <span class="brand-tag"><?= e(APP_SUBTITLE) ?></span>
            </div>

            <h1>Şifre sıfırlama</h1>
            <p class="auth-welcome">Hesabınıza ait kullanıcı adı veya e-postayı girin.</p>

            <?php if ($message): ?>
                <div class="alert alert-<?= e($messageType) ?> d-flex align-items-center py-2 mb-3" role="alert">
                    <i class="bi bi-info-circle-fill me-2"></i>
                    <small><?= e($message) ?></small>
                </div>
            <?php endif; ?>

            <?php if ($messageType !== 'success'): ?>
            <form method="POST" action="" autocomplete="off">
                <?= csrfField() ?>
                <div class="mb-3">
                    <label for="identifier" class="form-label">Kullanıcı adı veya e-posta</label>
                    <div class="input-group">
                        <span class="input-group-text border-end-0" style="border-radius:11px 0 0 11px;"><i class="bi bi-person"></i></span>
                        <input type="text" class="form-control border-start-0" id="identifier" name="identifier"
                               value="<?= e($_POST['identifier'] ?? '') ?>" placeholder="admin"
                               style="border-radius:0 11px 11px 0;" required autofocus>
                    </div>
                </div>

                <button type="submit" class="btn btn-app w-100" style="padding:0.68rem 1rem;">
                    <i class="bi bi-envelope-paper me-2"></i> Sıfırlama Bağlantısı Gönder
                </button>
            </form>
            <?php endif; ?>

            <div class="auth-alt mt-3">
                <a href="index.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Giriş ekranına dön</a>
            </div>

            <div class="auth-alt">
                <?= e(APP_BRAND) ?> &middot; Teklif Yönetim Sistemi
            </div>
        </div>
    </section>
</div>

</body>
</html>

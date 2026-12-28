<?php
/**
 * Proars CRM - Giriş Sayfası
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'login_throttle.php';



// Aktivite listesindeki "Detay" düğmesi ?module=activities&action=detail&id=...
// üretiyor; genel yönlendirici olmadığı için bu URL giriş ekranına düşüyordu.
// Kanonik forma (form.php) çevrilir. Yalnızca oturum açmış kullanıcı için;
// aksi hâlde aşağıdaki giriş akışı devreye girer.
if (($_GET['module'] ?? '') === 'activities'
    && in_array($_GET['action'] ?? '', ['detail', 'edit'], true)
    && isLoggedIn()) {
    redirect(BASE_URL . 'modules/activities/form.php?id=' . (int)($_GET['id'] ?? 0) . '&action=edit');
}

// Zaten giriş yapmışsa panele yönlendir
if (isLoggedIn()) {
    redirect(BASE_URL . 'dashboard.php');
}

$error = '';

// Login işlemi
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validateCSRFToken()) {
    $error = 'Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $pdo = getDBConnection();
    $loginIp = loginIpAddress();

    if (empty($username) || empty($password)) {
        $error = 'Kullanıcı adı ve şifre gereklidir.';
    } else {
        $stmt = $pdo->prepare("SELECT id, username, email, password, full_name, role, is_active FROM users WHERE username = ? OR email = ?");
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch();

        // Non-existent users share one counter so an attacker cannot bypass
        // the per-account throttle by trying many different usernames.
        $throttleName = loginThrottleName($user ?: null, $username);
        $throttle = loginThrottleStatus($pdo, $loginIp, $throttleName);

        if ($throttle['locked']) {
            $error = loginLockoutMessage($throttle['retry_minutes']);
        } elseif ($user && password_verify($password, $user['password'])) {
            if (!$user['is_active']) {
                logLoginFailure($pdo, $loginIp, $throttleName);
                $error = 'Hesabınız devre dışı bırakılmıştır.';
                auditLog('crm.auth', 'users', (int)$user['id'], 'login_blocked', ['username' => $user['username']], null, (int)$user['id']);
                if (is_file(INCLUDES_PATH . 'notifications.php')) {
                    require_once INCLUDES_PATH . 'notifications.php';
                    // notify admins
                    try {
                        $admins = getDBConnection()->query("SELECT id, email, full_name FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_ASSOC);
                        $recs = array_map(fn($a) => ['email' => $a['email'], 'name' => $a['full_name']], $admins);
                        $adminIds = array_map(fn($a) => (int)$a['id'], $admins);
                        if ($recs) notify('security.login_blocked', ['username' => $user['username'], 'recipient_ids' => $adminIds], $recs);
                    } catch (Throwable $e) {}
                }
            } else {
                clearLoginFailures($pdo, $loginIp, $throttleName);

                // Session yenile (fixation saldırısına karşı)
                session_regenerate_id(true);

                $_SESSION['user_id']   = $user['id'];
                $_SESSION['username']  = $user['username'];
                $_SESSION['full_name'] = $user['full_name'];
                $_SESSION['user_role'] = $user['role'];

                // Son giriş zamanını güncelle
                $stmt = $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
                $stmt->execute([$user['id']]);

                auditLog('crm.auth', 'users', (int)$user['id'], 'login', ['username' => $user['username'], 'role' => $user['role']]);

                // Hatırlatmalar Cron job ile çalıştırılır; login akışı engellenmez.

                redirect(BASE_URL . 'dashboard.php');
            }
        } else {
            logLoginFailure($pdo, $loginIp, $throttleName);
            // Recompute lock state from the just-logged failure
            $throttle = loginThrottleStatus($pdo, $loginIp, $throttleName);
            $error = $throttle['locked']
                ? loginLockoutMessage($throttle['retry_minutes'])
                : 'Kullanıcı adı veya şifre hatalı.';
            auditLog('crm.auth', 'users', 0, 'login_failed', ['username' => $username]);
            if (is_file(INCLUDES_PATH . 'notifications.php')) {
                require_once INCLUDES_PATH . 'notifications.php';
                try {
                    $admins = getDBConnection()->query("SELECT id, email, full_name FROM users WHERE role='admin' AND is_active=1")->fetchAll(PDO::FETCH_ASSOC);
                    $recs = array_map(fn($a) => ['email' => $a['email'], 'name' => $a['full_name']], $admins);
                    $adminIds = array_map(fn($a) => (int)$a['id'], $admins);
                    if ($recs) notify('security.login_failed', ['username' => $username, 'recipient_ids' => $adminIds], $recs);
                } catch (Throwable $e) {}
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
    <meta name="description" content="<?= e(APP_DESCRIPTION) ?>">
    <meta name="application-name" content="<?= e(APP_BRAND) ?>">
    <meta name="theme-color" content="#2563eb">
    <title>Giriş | <?= e(APP_BRAND) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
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
                <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="<?= e(APP_BRAND) ?>" style="max-height:38px; border-radius:8px;">
            <?php else: ?>
                <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
            <?php endif; ?>
            <span><?= e(APP_NAME) ?></span>
            <span class="brand-tag"><?= e(APP_SUBTITLE) ?></span>
        </div>

        <div class="auth-aside-body">
            <h2>Teklif süreçleriniz,<br>tek panelde.</h2>
            <p>Teklif oluşturun, kâr analizini anında görün, müşteri ve demo takibini aynı yerden yönetin.</p>

            <ul class="auth-features">
                <li><i class="bi bi-graph-up-arrow"></i> Aylık satış ve kâr analizleri</li>
                <li><i class="bi bi-file-earmark-pdf"></i> Kurumsal PDF, proforma ve e-posta</li>
                <li><i class="bi bi-clock-history"></i> Numaralı teklif revizyon geçmişi</li>
            </ul>
        </div>

        <div class="auth-aside-foot">
            <span><strong>7/24</strong> teklif erişimi</span>
            <span><strong>Rev.</strong> bazlı kayıt</span>
            <?php if ($companyName !== '' && $companyName !== APP_NAME): ?>
                <span class="d-none d-md-inline"><?= e($companyName) ?></span>
            <?php endif; ?>
            <span class="ms-auto">v<?= APP_VERSION ?></span>
        </div>
    </aside>

    <!-- Sağ: giriş formu -->
    <section class="auth-panel">
        <div class="auth-card">
            <div class="auth-brand-mobile">
                <span class="app-brand-mark"><i class="bi bi-bar-chart-line-fill"></i></span>
                <span><?= e(APP_NAME) ?></span>
                <span class="brand-tag"><?= e(APP_SUBTITLE) ?></span>
            </div>

            <h1>Tekrar hoş geldiniz</h1>
            <p class="auth-welcome">Devam etmek için hesabınıza giriş yapın.</p>

            <?php if ($error): ?>
                <div class="alert alert-danger d-flex align-items-center py-2 mb-3" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <small><?= e($error) ?></small>
                </div>
            <?php endif; ?>

            <?php
            $flashMessage = $_SESSION['flash_message'] ?? null;
            $flashText = is_array($flashMessage) ? ($flashMessage['text'] ?? '') : (string)$flashMessage;
            $flashType = is_array($flashMessage) ? ($flashMessage['type'] ?? 'info') : ($_SESSION['flash_type'] ?? 'info');
            if (!in_array($flashType, ['success', 'danger', 'warning', 'info'], true)) {
                $flashType = 'info';
            }
            unset($_SESSION['flash_message'], $_SESSION['flash_type']);
            ?>
            <?php if ($flashText !== ''): ?>
                <div class="alert alert-<?= e($flashType) ?> d-flex align-items-center py-2 mb-3">
                    <i class="bi bi-info-circle-fill me-2"></i>
                    <small><?= e($flashText) ?></small>
                </div>
            <?php endif; ?>

            <form method="POST" action="" autocomplete="off" id="loginForm">
                <?= csrfField() ?>
                <div class="mb-3">
                    <label for="username" class="form-label">Kullanıcı adı veya e-posta</label>
                    <div class="input-group">
                        <span class="input-group-text border-end-0" style="border-radius:11px 0 0 11px;"><i class="bi bi-person"></i></span>
                        <input type="text" class="form-control border-start-0" id="username" name="username"
                               value="<?= e($_POST['username'] ?? '') ?>" placeholder="admin"
                               style="border-radius:0 11px 11px 0;" required autofocus>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="password" class="form-label">Şifre</label>
                    <div class="password-field">
                        <input type="password" class="form-control" id="password" name="password"
                               placeholder="••••••••" required>
                        <button class="password-toggle" type="button" id="togglePassword" tabindex="-1" aria-label="Şifreyi göster">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-app w-100" id="loginBtn" style="padding:0.68rem 1rem;">
                    <i class="bi bi-box-arrow-in-right me-2"></i> Giriş Yap
                </button>
            </form>

            <div class="auth-alt">
                <?= e(APP_BRAND) ?> &middot; Teklif Yönetim Sistemi
                <?php if ($companyName !== '' && $companyName !== APP_NAME): ?>
                    <span class="d-block mt-1"><?= e($companyName) ?></span>
                <?php endif; ?>
            </div>
            <div class="auth-alt mt-2">
                <a href="forgot_password.php" class="text-decoration-none">Şifrenizi mi unuttunuz?</a>
            </div>
        </div>
    </section>
</div>

<script>
document.getElementById('togglePassword').addEventListener('click', function() {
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
</script>
</body>
</html>

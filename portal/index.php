<?php
/**
 * Proars CRM - Müşteri Portalı giriş
 */
require_once __DIR__ . '/includes/bootstrap.php';

if (portalUser()) {
    redirect('dashboard.php');
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        $error = 'E-posta ve parola gereklidir.';
    } else {
        $result = portalLogin($email, $password);
        if ($result['ok']) {
            if (!empty($result['two_factor'])) {
                redirect('2fa_verify.php');
            }
            redirect('dashboard.php');
        }
        $error = $result['error'] ?? 'Giriş yapılamadı.';
    }
}

$company = portalCompanyName();
$primary = (string)getSetting('theme_primary_color', '#2563eb');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" href="data:,">
    <title>Giriş · <?= e($company) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <style>
        :root { --portal-primary: <?= e($primary) ?>; }
        body { background: #f4f6fb; }
        .text-muted { color: #475569 !important; }
        .login-card { width: calc(100% - 24px); max-width: 420px; margin: 8vh auto 0; border: 1px solid #e5eaf3; box-shadow: 0 10px 30px rgba(15, 23, 42, .08); }
        .brand-mark { color: var(--portal-primary); }
        .btn-primary {
            --bs-btn-bg: var(--portal-primary);
            --bs-btn-border-color: var(--portal-primary);
            --bs-btn-hover-bg: var(--portal-primary);
            --bs-btn-hover-border-color: var(--portal-primary);
        }
        .btn-primary:hover { filter: brightness(0.93); }
    </style>
</head>
<body>
<div class="card login-card">
    <div class="card-body p-4 p-md-5">
        <div class="text-center mb-4">
            <i class="bi bi-box-seam brand-mark" style="font-size: 2.2rem;"></i>
            <h1 class="h4 mt-2 mb-1"><?= e($company) ?></h1>
            <div class="text-muted small"><?= e(PORTAL_NAME) ?></div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger py-2 small" role="alert">
                <i class="bi bi-exclamation-triangle me-1"></i><?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="index.php" autocomplete="off">
            <div class="mb-3">
                <label class="form-label" for="email">E-posta</label>
                <input type="email" class="form-control" id="email" name="email" value="<?= e($email) ?>" required autofocus>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Parola</label>
                <input type="password" class="form-control" id="password" name="password" required>
            </div>
            <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-box-arrow-in-right me-1"></i>Giriş yap
            </button>
        </form>

        <p class="text-muted small mt-4 mb-0 text-center">
            Erişim bilgileriniz yoksa lütfen bizimle iletişime geçin.
        </p>
    </div>
</div>
</body>
</html>

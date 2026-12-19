<?php
/**
 * Proars CRM - 2FA Setup
 *
 * Allows logged-in portal users to enable/disable TOTP-based 2FA.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('profile', 'view');
$pdo = getDBConnection();
$canManageProfile = portalCan('profile', 'update');
$userId = (int)$user['id'];

require_once INCLUDES_PATH . 'totp.php';

$step = $_GET['step'] ?? 'view';
$secret = '';
$qrUrl = '';
$backupCodes = [];
$error = '';
$success = '';

// POST, PUT, DELETE: tek yetki kapısı; 2FA yalnız POST ile değişir
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE'], true)) {
    portalRequireAccess('profile', 'update');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        parse_str((string)file_get_contents('php://input'), $_POST);
        if (!validateCSRFToken(false)) {
            $error = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
        }
    }
}

// Check if 2FA already enabled
$isEnabled = totpIsEnabled($pdo, $userId);

// Handle disable request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disable') {
    if (!validateCSRFToken()) {
        $error = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    } else {
        $code = trim($_POST['code'] ?? '');
        $secStmt = $pdo->prepare('SELECT totp_secret FROM portal_users WHERE id = ? LIMIT 1');
        $secStmt->execute([$userId]);
        $storedSecret = (string)($secStmt->fetchColumn() ?: '');

        if ($storedSecret !== '' && totpVerifyCode($storedSecret, $code)) {
            totpDisable($pdo, $userId);
            $success = '2FA başarıyla devre dışı bırakıldı.';
            $isEnabled = false;
        } else {
            $error = 'Doğrulama kodu hatalı.';
        }
    }
}

// Handle enable request - show QR code
if ($step === 'enable' && !$isEnabled && $canManageProfile && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $secret = totpGenerateSecret();
    $_SESSION['2fa_setup_secret'] = $secret;
    $qrUrl = totpQrUrl($secret, 'Proars CRM', (string)$user['email']);
}

// Handle verification step
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify') {
    if (!validateCSRFToken()) {
        $error = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
        $secret = '';
    } else {
    $code = trim($_POST['code'] ?? '');
    $secret = $_SESSION['2fa_setup_secret'] ?? '';

    if ($secret === '') {
        $error = 'Önce QR kodunu tarayın.';
    } elseif (totpVerifyCode($secret, $code)) {
        // Generate backup codes
        $backupCodes = totpGenerateBackupCodes(8);
        totpEnable($pdo, $userId, $secret, $backupCodes);
        unset($_SESSION['2fa_setup_secret']);
        $success = '2FA başarıyla etkinleştirildi. Lütfen yedek kodlarınızı güvenli bir yerde saklayın.';
        $isEnabled = true;
    } else {
        $error = 'Doğrulama kodu hatalı. Lütfen tekrar deneyin.';
    }
    }
}

portalHeader('2FA Ayarları', '2fa');
?>

<div class="container pb-4">
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header"><i class="bi bi-shield-lock me-2"></i>İki Faktörlü Doğrulama (2FA)</div>
                <div class="card-body">

                    <?php if ($success): ?>
                        <div class="alert alert-success"><?= e($success) ?></div>
                    <?php endif; ?>

                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= e($error) ?></div>
                    <?php endif; ?>

                    <?php if ($isEnabled): ?>
                        <!-- 2FA is enabled - show disable option -->
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle me-2"></i>2FA etkin.
                        </div>
                        <p class="text-muted small">2FA'yı devre dışı bırakmak için doğrulama kodunu girin.</p>
                        <form method="POST" class="row g-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="disable">
                            <div class="col-8">
                                <input type="text" name="code" class="form-control" placeholder="6 haneli kod" maxlength="6" pattern="\d{6}" required>
                            </div>
                            <div class="col-4">
                                <button class="btn btn-danger w-100" type="submit">Devre Dışı Bırak</button>
                            </div>
                        </form>

                        <?php if (!empty($backupCodes)): ?>
                            <hr>
                            <h6>Yedek Kodlar (güvenli bir yerde saklayın)</h6>
                            <div class="alert alert-warning small">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Bu kodlar yalnızca bir kez gösterilir. Her kod yalnızca bir kez kullanılabilir.
                            </div>
                            <div class="row g-2">
                                <?php foreach ($backupCodes as $code): ?>
                                    <div class="col-6 col-md-4">
                                        <code class="d-block text-center p-2 bg-light rounded"><?= e($code) ?></code>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                    <?php elseif ($step === 'enable' && $secret !== ''): ?>
                        <!-- Show QR code -->
                        <p class="text-muted small">Google Authenticator veya benzeri bir uygulama ile QR kodunu tarayın.</p>
                        <div class="text-center mb-3">
                            <img src="<?= e($qrUrl) ?>" alt="QR Code" class="img-fluid" style="max-width: 200px;">
                        </div>
                        <div class="alert alert-info small text-center">
                            <strong>Manuel giriş:</strong> <code><?= e($secret) ?></code>
                        </div>
                        <form method="POST" class="row g-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="verify">
                            <div class="col-8">
                                <input type="text" name="code" class="form-control" placeholder="6 haneli kod" maxlength="6" pattern="\d{6}" required autofocus>
                            </div>
                            <div class="col-4">
                                <button class="btn btn-success w-100" type="submit">Doğrula ve Etkinleştir</button>
                            </div>
                        </form>

                    <?php else: ?>
                        <!-- Initial state - offer to enable -->
                        <p class="text-muted">İki faktörlü doğrulama ile hesabınızı daha güvenli hale getirin.</p>
                        <?php if ($canManageProfile): ?>
                        <a href="2fa_setup.php?step=enable" class="btn btn-primary">
                            <i class="bi bi-shield-plus me-1"></i>2FA'yı Etkinleştir
                        </a>
                        <?php else: ?>
                        <div class="alert alert-secondary small mb-0">Rolünüz 2FA ayarlarını değiştirmeye izin vermiyor.</div>
                        <?php endif; ?>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </div>
</div>

<?php portalFooter(); ?>
<?php
/**
 * Proars CRM - 2FA Verification
 *
 * Verifies TOTP code after password login when 2FA is enabled.
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDES_PATH . 'totp.php';

$userId = (int)($_SESSION['2fa_pending_user_id'] ?? 0);

if ($userId <= 0) {
    unset($_SESSION['2fa_pending_user_id'], $_SESSION['2fa_pending_customer_id'], $_SESSION['2fa_challenge_secret'], $_SESSION['2fa_challenge_backup_codes']);
    redirect('index.php');
}

$pdo = getDBConnection();
$error = '';
$secret = (string)($_SESSION['2fa_challenge_secret'] ?? '');
$backupCodes = $_SESSION['2fa_challenge_backup_codes'] ?? [];
$backupCodes = is_array($backupCodes) ? $backupCodes : [];
$pendingCustomerId = (int)($_SESSION['2fa_pending_customer_id'] ?? 0);

// Handle verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['2fa_verify'])) {
    if (!validateCSRFToken()) {
        $error = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    } elseif (totpIsLocked($pdo, $userId)) {
        $error = 'Çok fazla hatalı deneme. Lütfen 15 dakika sonra tekrar deneyin.';
    } else {
        $code = trim((string)($_POST['code'] ?? ''));

        if ($code === '') {
            $error = 'Lütfen bir kod girin.';
        } else {
            $verified = totpVerifyCode($secret, $code);
            $remainingBackupCodes = null;
            if (!$verified) {
                $remainingBackupCodes = totpConsumeBackupCode($code, $backupCodes);
                $verified = $remainingBackupCodes !== null;
            }

            if ($verified && ($remainingBackupCodes === null || totpUpdateBackupCodes($pdo, $userId, $remainingBackupCodes))) {
                totpResetFailures($pdo, $userId);
                unset(
                    $_SESSION['2fa_pending_user_id'],
                    $_SESSION['2fa_pending_customer_id'],
                    $_SESSION['2fa_challenge_secret'],
                    $_SESSION['2fa_challenge_backup_codes']
                );
                $_SESSION['portal_user_id'] = $userId;
                $_SESSION['portal_customer_id'] = $pendingCustomerId;
                $_SESSION['portal_name'] = '';
                $pdo->prepare('UPDATE portal_users SET last_login_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$userId]);
                redirect('dashboard.php');
            } elseif (!$verified) {
                totpRecordFailure($pdo, $userId);
                $error = totpIsLocked($pdo, $userId)
                    ? 'Çok fazla hatalı deneme. Lütfen 15 dakika sonra tekrar deneyin.'
                    : 'Doğrulama kodu hatalı. Lütfen tekrar deneyin.';
            } else {
                $error = 'Yedek kod güncellenemedi. Lütfen tekrar deneyin.';
            }
        }
    }
}

// Show verification form
portalHeader('2FA Doğrulama', '2fa');
?>

<div class="container pb-4">
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header"><i class="bi bi-headphones me-2"></i>İki Faktörlü Doğrulama</div>
                <div class="card-body">
                    <?php if ($error): ?>
                        <div class="alert alert-danger"><?= e($error) ?></div>
                    <?php endif; ?>

                    <form method="POST" action="2fa_verify.php" autocomplete="off">
                        <?= csrfField() ?>
                        <div class="mb-3">
                            <label class="form-label" for="code">Doğrulama Kodu</label>
                            <input type="text" name="code" class="form-control" id="code" placeholder="6 haneli kod veya 8 haneli yedek kod" maxlength="8" pattern="\d{6,8}" inputmode="numeric" autocomplete="one-time-code" required autofocus>
                        </div>

                        <div class="mb-3 text-muted small">
                            <strong>Yedek Kodlar</strong>: Yedek kodunuz varsa bu alana yazabilirsiniz.
                        </div>

                        <div class="d-grid gap-2 mt-3">
                            <button class="btn btn-primary w-100" type="submit" name="2fa_verify" value="1">Doğrula</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<?php portalFooter(); ?>

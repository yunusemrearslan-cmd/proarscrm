<?php
/**
 * Proars CRM - Firma Bilgileri Ayarları
 */
$pageTitle = 'Firma Bilgileri';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$settings = getSettings(true);

$pdo = getDBConnection();
$bankAccounts = $pdo->query("SELECT * FROM bank_accounts ORDER BY sort_order ASC, id ASC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-building me-2"></i>Firma Bilgileri</h1>
        <div class="page-subtitle">Teklif çıktılarında kullanılacak firma bilgilerini düzenleyin</div>
    </div>
</div>

<form method="POST" action="save.php" enctype="multipart/form-data">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="company">

    <div class="row g-4">
        <!-- Logo -->
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-image me-2"></i>Firma Logosu</div>
                <div class="card-body text-center">
                    <?php $logo = $settings['company_logo'] ?? ''; ?>
                    <?php if ($logo && file_exists(UPLOADS_PATH . 'logo/' . $logo)): ?>
                        <img src="<?= UPLOADS_URL ?>logo/<?= e($logo) ?>" alt="Logo" class="img-fluid mb-3" style="max-height:120px; border-radius:10px;" id="logoPreview">
                    <?php else: ?>
                        <div class="empty-state py-3">
                            <i class="bi bi-image display-4 text-muted"></i>
                            <p class="text-muted small mt-2">Logo yüklenmemiş</p>
                        </div>
                        <img src="" alt="" class="img-fluid mb-3" style="max-height:120px; display:none; border-radius:10px;" id="logoPreview">
                    <?php endif; ?>
                    <input type="file" class="form-control" name="company_logo" id="logoInput" accept="image/*"
                           onchange="previewImage(this, 'logoPreview'); checkFileSize(this, 5);">
                    <small class="text-muted mt-2 d-block">Maks. 5MB — JPG, PNG, WEBP</small>
                </div>
            </div>
        </div>

        <!-- Firma Bilgileri -->
        <div class="col-md-8">
            <div class="card">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Ticari Bilgiler</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Firma Ünvanı</label>
                            <input type="text" class="form-control" name="company_name" value="<?= e($settings['company_name'] ?? '') ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label">Adres</label>
                            <textarea class="form-control" name="company_address" rows="2"><?= e($settings['company_address'] ?? '') ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Vergi Dairesi</label>
                            <input type="text" class="form-control" name="company_tax_office" value="<?= e($settings['company_tax_office'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Vergi No</label>
                            <input type="text" class="form-control" name="company_tax_no" value="<?= e($settings['company_tax_no'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Telefon</label>
                            <input type="text" class="form-control" name="company_phone" value="<?= e($settings['company_phone'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">E-posta</label>
                            <input type="email" class="form-control" name="company_email" value="<?= e($settings['company_email'] ?? '') ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Banka Bilgileri -->
            <div class="card mt-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-bank me-2"></i>Banka Bilgileri</span>
                    <button type="button" class="btn btn-sm btn-app" id="addBankBtn"><i class="bi bi-plus-lg me-1"></i> Banka Ekle</button>
                </div>
                <div class="card-body">
                    <div id="bankAccountsContainer">
                        <?php foreach ($bankAccounts as $idx => $bank): ?>
                        <div class="bank-account-row fade-in mb-3" data-index="<?= $idx ?>">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-3">
                                    <label class="form-label small">Banka Adı</label>
                                    <input type="text" class="form-control form-control-sm" name="bank_accounts[<?= $idx ?>][bank_name]" value="<?= e($bank['bank_name']) ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">Şube</label>
                                    <input type="text" class="form-control form-control-sm" name="bank_accounts[<?= $idx ?>][branch]" value="<?= e($bank['branch'] ?? '') ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small">IBAN</label>
                                    <input type="text" class="form-control form-control-sm" name="bank_accounts[<?= $idx ?>][iban]" value="<?= e($bank['iban'] ?? '') ?>" placeholder="TR00 0000 0000 0000 0000 0000 00">
                                </div>
                                <div class="col-md-1 text-center">
                                    <label class="form-label small d-block">Teklifte Göster</label>
                                    <input type="checkbox" class="form-check-input" name="bank_accounts[<?= $idx ?>][show_on_quote]" value="1" <?= $bank['show_on_quote'] ? 'checked' : '' ?>>
                                </div>
                                <div class="col-md-1 text-center">
                                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeBankRow(this)"><i class="bi bi-x-lg"></i></button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text">Yalnızca "Teklifte Göster" işaretli bankalar, tekliflerin en altında gösterilir.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-end mt-4">
        <button type="submit" class="btn btn-app btn-lg">
            <i class="bi bi-check-lg me-2"></i>Kaydet
        </button>
    </div>
<div class="col-12">
        <label class="form-label">Dashboard Refresh Interval (seconds)</label>
        <input type="number" class="form-control" name="dashboard_refresh_interval" min="30" value="<?= e($settings['dashboard_refresh_interval'] ?? 300) ?>" style="width:120px;">
    </div>

</form>

<a href="<?= htmlspecialchars(BASE_URL . 'modules/settings/mail_log.php') ?>" class="btn btn-outline-secondary mt-3">Mail Log</a>

<script>
var bankIndex = <?= count($bankAccounts) ?>;

document.getElementById('addBankBtn').addEventListener('click', function() {
    var html = '<div class="bank-account-row fade-in mb-3" data-index="' + bankIndex + '">' +
        '<div class="row g-2 align-items-end">' +
        '<div class="col-md-3"><label class="form-label small">Banka Adı</label>' +
        '<input type="text" class="form-control form-control-sm" name="bank_accounts[' + bankIndex + '][bank_name]"></div>' +
        '<div class="col-md-3"><label class="form-label small">Şube</label>' +
        '<input type="text" class="form-control form-control-sm" name="bank_accounts[' + bankIndex + '][branch]"></div>' +
        '<div class="col-md-4"><label class="form-label small">IBAN</label>' +
        '<input type="text" class="form-control form-control-sm" name="bank_accounts[' + bankIndex + '][iban]" placeholder="TR00 0000 0000 0000 0000 0000 00"></div>' +
        '<div class="col-md-1 text-center"><label class="form-label small d-block">Teklifte Göster</label>' +
        '<input type="checkbox" class="form-check-input" name="bank_accounts[' + bankIndex + '][show_on_quote]" value="1" checked></div>' +
        '<div class="col-md-1 text-center"><button type="button" class="btn btn-sm btn-outline-danger" onclick="removeBankRow(this)"><i class="bi bi-x-lg"></i></button></div>' +
        '</div></div>';

    document.getElementById('bankAccountsContainer').insertAdjacentHTML('beforeend', html);
    bankIndex++;
});

function removeBankRow(btn) {
    var row = btn.closest('.bank-account-row');
    row.style.transition = 'opacity 0.2s';
    row.style.opacity = '0';
    setTimeout(function() { row.remove(); }, 200);
}
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

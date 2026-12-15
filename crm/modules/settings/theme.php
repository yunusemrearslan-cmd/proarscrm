<?php
/**
 * Proars CRM - Tema Ayarları
 */
$pageTitle = 'Tema Ayarları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$settings = getSettings(true);
$pvPrimary = $settings['theme_primary_color'] ?? '#2563eb';
$pvBg = $settings['theme_bg_color'] ?? '#FFFFFF';

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-palette me-2"></i>Tema Ayarları</h1>
        <div class="page-subtitle">Arayüz renklerini panelden özelleştirin</div>
    </div>
</div>

<form method="POST" action="save.php">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="theme">

    <div class="row g-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><i class="bi bi-brush me-2"></i>Renk Ayarları</div>
                <div class="card-body">
                    <div class="mb-4">
                        <label class="form-label">Ana Renk (Primary)</label>
                        <div class="d-flex align-items-center gap-3">
                            <input type="color" class="form-control form-control-color color-preview" name="theme_primary_color" id="primaryColor"
                                   value="<?= e($settings['theme_primary_color'] ?? '#2563eb') ?>">
                            <input type="text" class="form-control" id="primaryColorText" value="<?= e($settings['theme_primary_color'] ?? '#2563eb') ?>" style="max-width:140px;">
                            <span class="badge rounded-pill" id="primaryPreviewBadge" style="background-color:<?= e($settings['theme_primary_color'] ?? '#2563eb') ?>; padding:8px 16px; color:#fff;">Önizleme</span>
                        </div>
                        <small class="text-muted">Navbar ve butonlarda kullanılır</small>
                    </div>
                    <div class="mb-4">
                        <label class="form-label">Arka Plan Rengi</label>
                        <div class="d-flex align-items-center gap-3">
                            <input type="color" class="form-control form-control-color color-preview" name="theme_bg_color" id="bgColor"
                                   value="<?= e($settings['theme_bg_color'] ?? '#FFFFFF') ?>">
                            <input type="text" class="form-control" id="bgColorText" value="<?= e($settings['theme_bg_color'] ?? '#FFFFFF') ?>" style="max-width:140px;">
                        </div>
                        <small class="text-muted">Sayfa içerik alanı arka plan rengi</small>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><i class="bi bi-eye me-2"></i>Canlı Önizleme</div>
                <div class="card-body">
                    <div id="themePreview" style="--pv-primary:<?= e($pvPrimary) ?>; --pv-bg:<?= e($pvBg) ?>; border-radius:14px; overflow:hidden; border:1px solid var(--app-border); box-shadow:var(--app-shadow);">
                        <!-- Mini cam navbar -->
                        <div style="display:flex; align-items:center; gap:.55rem; padding:.55rem .8rem; background:rgba(255,255,255,.85); border-bottom:1px solid var(--app-border);">
                            <span style="width:30px; height:30px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center; color:#fff; font-size:.9rem; background:linear-gradient(135deg, var(--pv-primary), color-mix(in srgb, var(--pv-primary), #1d4ed8 40%)); box-shadow:0 8px 18px -8px var(--pv-primary);">
                                <i class="bi bi-file-earmark-text"></i>
                            </span>
                            <span style="font-weight:700; font-size:.82rem; color:var(--app-text);"><?= e(APP_NAME) ?></span>
                            <span style="font-size:.6rem; font-weight:700; letter-spacing:.06em; padding:.14rem .34rem; border-radius:5px; color:var(--pv-primary); background:color-mix(in srgb, var(--pv-primary) 10%, #fff);"><?= e(APP_SUBTITLE) ?></span>
                            <span style="font-size:.74rem; font-weight:600; padding:.32rem .65rem; border-radius:9px; color:var(--pv-primary); background:color-mix(in srgb, var(--pv-primary) 12%, #fff); box-shadow:0 6px 16px -12px var(--pv-primary);">
                                <i class="bi bi-file-earmark-text me-1"></i>Teklifler
                            </span>
                            <span class="d-none d-sm-inline" style="font-size:.74rem; font-weight:500; padding:.32rem .65rem; border-radius:9px; color:var(--app-text-soft);">
                                <i class="bi bi-people me-1"></i>Müşteriler
                            </span>
                            <span class="ms-auto d-none d-sm-inline-flex" style="align-items:center; gap:.4rem; padding:.2rem .55rem .2rem .25rem; border:1px solid var(--app-border); border-radius:999px; background:#fff;">
                                <span style="width:22px; height:22px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; color:#fff; font-weight:600; font-size:.65rem; background:linear-gradient(135deg, var(--pv-primary), color-mix(in srgb, var(--pv-primary), #1d4ed8 40%));">S</span>
                                <span style="font-size:.68rem; font-weight:600; color:var(--app-text);">Yönetici</span>
                            </span>
                        </div>
                        <!-- Mini gövde: KPI kartı + butonlar -->
                        <div style="background:var(--pv-bg); padding:.9rem;">
                            <div style="border-radius:12px; padding:.8rem .9rem; background:linear-gradient(180deg, #fff, color-mix(in srgb, var(--pv-primary) 4%, #fff)); border:1px solid var(--app-border); box-shadow:var(--app-shadow);">
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:.5rem;">
                                    <span style="width:32px; height:32px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center; font-size:.95rem; background:color-mix(in srgb, var(--pv-primary) 10%, #fff); color:var(--pv-primary); border:1px solid color-mix(in srgb, var(--pv-primary) 18%, #fff);">
                                        <i class="bi bi-file-earmark-text"></i>
                                    </span>
                                    <span style="font-size:.68rem; font-weight:600; padding:.2rem .55rem; border-radius:999px; background:color-mix(in srgb, var(--pv-primary) 10%, #fff); color:var(--pv-primary); border:1px solid color-mix(in srgb, var(--pv-primary) 18%, #fff);">%60</span>
                                </div>
                                <div style="font-size:.64rem; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:var(--app-text-muted); margin-top:.6rem;">Onaylanan Teklif</div>
                                <div style="font-size:1.45rem; font-weight:700; color:var(--app-text); line-height:1.2;">12</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="button" id="previewBtn" style="background:linear-gradient(135deg, var(--pv-primary), color-mix(in srgb, var(--pv-primary), #1d4ed8 35%)); color:#fff; border:none; border-radius:10px; padding:.45rem 1rem; font-size:.8rem; font-weight:600; box-shadow:0 10px 22px -14px var(--pv-primary);">
                                    <i class="bi bi-check-lg me-1"></i>Örnek Buton
                                </button>
                                <button type="button" id="previewBtnOutline" style="color:var(--pv-primary); border:1px solid color-mix(in srgb, var(--pv-primary) 35%, #fff); background:rgba(255,255,255,.8); border-radius:10px; padding:.45rem 1rem; font-size:.8rem; font-weight:600;">
                                    İkincil Buton
                                </button>
                            </div>
                            <p class="text-muted small mb-0 mt-3">Arka plan rengi içerik alanına, ana renk navbar rozeti, KPI/buton vurgularına yansır.</p>
                        </div>
                    </div>
                    <div class="mt-3">
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="resetTheme()">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>Varsayılana Sıfırla
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-end mt-4">
        <button type="submit" class="btn btn-app btn-lg">
            <i class="bi bi-check-lg me-2"></i>Kaydet
        </button>
    </div>
</form>

<?php
$pageScripts = <<<'JS'
<script>
document.getElementById('primaryColor').addEventListener('input', function() {
    document.getElementById('primaryColorText').value = this.value;
    updatePreview();
});
document.getElementById('primaryColorText').addEventListener('input', function() {
    document.getElementById('primaryColor').value = this.value;
    updatePreview();
});
document.getElementById('bgColor').addEventListener('input', function() {
    document.getElementById('bgColorText').value = this.value;
    updatePreview();
});
document.getElementById('bgColorText').addEventListener('input', function() {
    document.getElementById('bgColor').value = this.value;
    updatePreview();
});

function updatePreview() {
    var pc = document.getElementById('primaryColor').value;
    var bg = document.getElementById('bgColor').value;
    var pv = document.getElementById('themePreview');
    pv.style.setProperty('--pv-primary', pc);
    pv.style.setProperty('--pv-bg', bg);
    document.getElementById('primaryPreviewBadge').style.backgroundColor = pc;
}

function resetTheme() {
    document.getElementById('primaryColor').value = '#2563eb';
    document.getElementById('primaryColorText').value = '#2563eb';
    document.getElementById('bgColor').value = '#FFFFFF';
    document.getElementById('bgColorText').value = '#FFFFFF';
    updatePreview();
}
</script>
JS;

require_once INCLUDES_PATH . 'footer.php';
?>

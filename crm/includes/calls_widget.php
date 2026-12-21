<?php
/**
 * Proars CRM / IT SM - Yüzen çağrı penceresi (çağrı merkezi widget'ı).
 * Beklenen değişkenler: $callsWidgetScope ('crm'|'itsm'), $callsWidgetApiUrl.
 * Yalnız ilgili modülde 'manage' yetkisi olan kullanıcılara yüklenir.
 */
if (!isset($callsWidgetScope, $callsWidgetApiUrl) || empty($_SESSION['user_id'])) {
    return;
}
if (!function_exists('callsCsrfToken')) {
    require_once __DIR__ . '/calls.php';
}
$callsWidgetToken = callsCsrfToken();
$callsAssetBase = defined('CRM_URL') ? CRM_URL : BASE_URL;
$callsWidgetCss = $callsAssetBase . 'assets/css/calls.css?v=' . APP_VERSION . '.' . (int)@filemtime(dirname(__DIR__) . '/assets/css/calls.css');
$callsWidgetJs = $callsAssetBase . 'assets/js/calls.js?v=' . APP_VERSION . '.' . (int)@filemtime(dirname(__DIR__) . '/assets/js/calls.js');
?>
<link rel="stylesheet" href="<?= e($callsWidgetCss) ?>">
<button type="button" class="pcalls-pill" id="pcallsPill" aria-label="Devam eden aramayı aç">
    <span class="dot"></span><i class="bi bi-telephone-fill"></i>
    <span>Devam eden arama</span><span id="pcallsPillTimer">00:00</span>
</button>

<div class="pcalls-window" id="pcallsWindow" role="dialog" aria-modal="false" aria-label="Çağrı penceresi">
    <div class="pcalls-head">
        <div class="pcalls-head-title">
            <i class="bi bi-telephone-fill"></i>
            <span id="pcallsTitle">Çağrı</span>
        </div>
        <button type="button" class="btn-close" id="pcallsClose" aria-label="Çağrı penceresini kapat"></button>
    </div>
    <div class="pcalls-body">
        <div class="pcalls-error" id="pcallsError" role="alert"></div>
        <div class="pcalls-notice" id="pcallsNotice" role="status"></div>
        <div class="pcalls-timer-row">
            <div class="pcalls-timer" id="pcallsTimer">00:00</div>
            <span class="pcalls-status" id="pcallsStatus">Aranıyor</span>
        </div>
        <div class="pcalls-card">
            <div class="name" id="pcallsCardName">Bilinmeyen numara</div>
            <div class="num" id="pcallsCardNum">—</div>
            <div class="pcalls-meta" id="pcallsCallNo"></div>
        </div>

        <div class="pcalls-actions" id="pcallsActions">
            <button type="button" class="btn btn-success btn-sm" id="pcallsAnswer" style="display:none;"><i class="bi bi-telephone-inbound me-1"></i>Cevapla</button>
            <button type="button" class="btn btn-warning btn-sm" id="pcallsClaim" style="display:none;"><i class="bi bi-person-check me-1"></i>Üstlen</button>
            <button type="button" class="btn btn-outline-primary btn-sm" id="pcallsHold"><i class="bi bi-pause-circle me-1"></i>Beklet</button>
            <button type="button" class="btn btn-outline-primary btn-sm" id="pcallsMute"><i class="bi bi-mic-mute me-1"></i>Sessiz</button>
            <button type="button" class="btn btn-outline-primary btn-sm" id="pcallsDtmfBtn" aria-expanded="false" aria-controls="pcallsDtmfPanel"><i class="bi bi-grid-3x3-gap me-1"></i>Tuşlar</button>
            <button type="button" class="btn btn-outline-primary btn-sm" id="pcallsTransferBtn" aria-expanded="false" aria-controls="pcallsTransferPanel"><i class="bi bi-arrow-left-right me-1"></i>Aktar</button>
            <button type="button" class="btn btn-outline-primary btn-sm" id="pcallsAddBtn" aria-expanded="false" aria-controls="pcallsAddPanel"><i class="bi bi-person-plus me-1"></i>İlave Ara</button>
        </div>

        <div class="pcalls-panel" id="pcallsDtmfPanel" style="display:none;">
            <label class="pcalls-label" for="pcallsDtmfInput">Tuş takımı (DTMF)</label>
            <div class="row-tight mb-2">
                <input type="text" class="form-control form-control-sm" id="pcallsDtmfInput" inputmode="numeric" maxlength="32" placeholder="Örn. 123#">
                <button type="button" class="btn btn-sm btn-primary" id="pcallsSendDtmf">Gönder</button>
            </div>
            <div class="pcalls-dtmf-grid">
                <?php foreach (['1','2','3','4','5','6','7','8','9','*','0','#'] as $key): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary pcalls-dtmf-key" data-dtmf="<?= e($key) ?>"><?= e($key) ?></button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="pcalls-panel" id="pcallsTransferPanel" style="display:none;">
            <label class="pcalls-label" for="pcallsTransferTarget">Aktarım hedefi (numara / dahili)</label>
            <div class="row-tight mb-2">
                <input type="text" class="form-control form-control-sm" id="pcallsTransferTarget" inputmode="tel" placeholder="Örn. 105 veya 0532...">
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-danger" id="pcallsBlind">Kör Aktar</button>
                <button type="button" class="btn btn-sm btn-outline-primary" id="pcallsAttend">Danışmalı Başlat</button>
                <button type="button" class="btn btn-sm btn-success" id="pcallsTransferComplete" style="display:none;">Aktarımı Tamamla</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="pcallsTransferCancel" style="display:none;">Danışmayı İptal Et</button>
            </div>
        </div>

        <div class="pcalls-panel" id="pcallsAddPanel" style="display:none;">
            <label class="pcalls-label" for="pcallsAddTarget">Görüşmeye eklenecek numara / dahili (üçlü görüşme)</label>
            <div class="row-tight">
                <input type="text" class="form-control form-control-sm" id="pcallsAddTarget" inputmode="tel" placeholder="Örn. 106 veya 0532...">
                <button type="button" class="btn btn-sm btn-primary" id="pcallsAddSubmit">Ekle</button>
            </div>
        </div>

        <div class="mb-2">
            <label class="pcalls-label" for="pcallsOutcome">Kapanış durumu</label>
            <select class="form-select form-select-sm" id="pcallsOutcome">
                <option value="0">Seçiniz</option>
            </select>
        </div>

        <div class="mb-1">
            <label class="pcalls-label" for="pcallsNote">Görüşme notu <span class="pcalls-save-state" id="pcallsSaveState">—</span></label>
            <div class="pcalls-save-state mb-1" id="pcallsNoteHint"></div>
            <textarea class="form-control pcalls-note" id="pcallsNote" rows="4" maxlength="20000" placeholder="Görüşme notunu buraya yazın; otomatik kaydedilir..."></textarea>
        </div>

        <div class="pcalls-foot">
            <button type="button" class="btn btn-danger btn-sm btn-end" id="pcallsEnd"><i class="bi bi-telephone-x me-1"></i><span id="pcallsEndLabel">Çağrıyı Bitir</span></button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="pcallsForceClose" style="display:none;">Pencereyi Kapat</button>
        </div>
    </div>
</div>

<div class="pcalls-leave-backdrop" id="pcallsLeaveBackdrop" role="dialog" aria-modal="true" aria-labelledby="pcallsLeaveTitle">
    <div class="pcalls-leave-box">
        <h6 id="pcallsLeaveTitle">Sayfadan ayrılmak istediğinize emin misiniz?</h6>
        <p id="pcallsLeaveText">Devam eden bir çağrı veya kaydedilmemiş görüşme notu var. Sayfadan ayrılırsanız çağrı penceresi kapanır; çağrı kaydı ve notlar silinmez.</p>
        <div class="pcalls-leave-actions">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="pcallsLeaveStay">Sayfada Kal</button>
            <button type="button" class="btn btn-danger btn-sm" id="pcallsLeaveGo">Yine de Ayrıl</button>
        </div>
    </div>
</div>

<script type="application/json" id="pcallsConfig"><?= json_encode([
    'apiUrl' => $callsWidgetApiUrl,
    'scope' => $callsWidgetScope,
    'csrf' => $callsWidgetToken,
    'pollMs' => 2000,
    'requestTimeoutMs' => 15000,
    'staleTimeoutSec' => 180,
    'settingsUrl' => ($callsWidgetScope === 'crm' && (($_SESSION['user_role'] ?? '') === 'admin')) ? BASE_URL . 'modules/calls/settings.php' : '',
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e($callsWidgetJs) ?>"></script>

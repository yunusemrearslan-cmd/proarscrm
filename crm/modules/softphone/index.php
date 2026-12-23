<?php
/** Proars CRM - WebRTC / SIP Telefon modülü */
$pageTitle = 'WebRTC Telefon';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'softphone.php';
requireModuleAccess('crm.softphone', 'manage');

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);
$role = (string)($_SESSION['user_role'] ?? 'user');
$isAdmin = $role === 'admin';
$config = softphoneUserConfig($pdo, $userId);
$publicConfig = softphonePublicConfig($config);
$history = softphoneHistory($pdo, $userId, 25);
$pageCsrf = callsCsrfToken();

$statusLabels = ['ringing' => 'Aranıyor', 'answered' => 'Görüşmede', 'held' => 'Beklemede', 'ended' => 'Sonlandı'];
$statusBadges = ['ringing' => 'warning text-dark', 'answered' => 'success', 'held' => 'info', 'ended' => 'secondary'];

$softphoneCss = ASSETS_URL . 'css/softphone.css?v=' . APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'css/softphone.css');
$softphoneJs = ASSETS_URL . 'js/softphone.js?v=' . APP_VERSION . '.' . (int)@filemtime(ASSETS_PATH . 'js/softphone.js');
$jssipJs = ASSETS_URL . 'vendor/jssip/JsSIP.browser.min.js';

require_once INCLUDES_PATH . 'header.php';
?>
<link rel="stylesheet" href="<?= e($softphoneCss) ?>">
<div class="softphone-page">
<div class="page-header">
    <div>
        <div class="small text-muted mb-1"><a href="<?= BASE_URL ?>modules/calls/index.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Çağrı Merkezi</a></div>
        <h1><i class="bi bi-headset me-2"></i>WebRTC Telefon</h1>
        <p class="text-muted mb-0">Tarayıcıdan SIP hesabınızla arayın. Görüşme kayıtları Çağrı Merkezi'ne işlenir.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($isAdmin): ?>
        <a href="<?= BASE_URL ?>modules/calls/settings.php#extensions" class="btn btn-outline-primary"><i class="bi bi-gear me-1"></i>Telefon Ayarları</a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>modules/calls/index.php" class="btn btn-outline-secondary"><i class="bi bi-telephone me-1"></i>Çağrı Listesi</a>
    </div>
</div>

<div id="spAlert" class="alert alert-info small <?= empty($publicConfig['ready']) ? '' : 'd-none' ?>" role="alert">
    <i class="bi bi-info-circle me-1"></i>
    <span id="spAlertText"><?= e(empty($publicConfig['ready']) ? implode(' ', $publicConfig['errors']) : 'SIP hesabı hazırlanıyor...') ?></span>
    <?php if ($isAdmin && empty($publicConfig['ready'])): ?>
    <a href="<?= BASE_URL ?>modules/calls/settings.php#extensions" class="alert-link ms-1">Ayarlara git</a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-hdd-network me-2"></i>Bağlantı</span>
                <span class="sp-conn-badge" id="spConnBadge"><span class="sp-dot"></span><span id="spConnText">Hazırlanıyor</span></span>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between small mb-2">
                    <span class="text-muted">Dahili / SIP kullanıcısı</span>
                    <span id="spAccount" class="fw-semibold">—</span>
                </div>
                <div class="d-flex justify-content-between small mb-3">
                    <span class="text-muted">Sunucu</span>
                    <span id="spServer" class="fw-semibold text-break">—</span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="spReconnectBtn"><i class="bi bi-arrow-clockwise me-1"></i>Yeniden Bağlan</button>
                <span class="small text-muted ms-2">Mikrofon izni ilk aramada istenir.</span>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-dialpad me-2"></i>Numara Tuş Takımı</div>
            <div class="card-body">
                <label class="form-label small fw-semibold" for="spPhone">Numara veya dahili</label>
                <input type="tel" class="form-control form-control-lg mb-2" id="spPhone" placeholder="Örn. 0532 000 00 00 veya 102" autocomplete="off" inputmode="tel">
                <div class="sp-search-wrap mb-2">
                    <input type="search" class="form-control form-control-sm" id="spContactSearch" placeholder="Müşteri / kişi ara (isim veya telefon)" autocomplete="off">
                    <div class="sp-search-results" id="spSearchResults"></div>
                </div>
                <div class="sp-keypad mb-3">
                    <?php foreach (['1','2','3','4','5','6','7','8','9','*','0','#'] as $key): ?>
                    <button type="button" class="btn btn-outline-secondary sp-key" data-key="<?= e($key) ?>"><?= e($key) ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-danger flex-grow-1" id="spCallBtn" disabled><i class="bi bi-telephone-fill me-1"></i>Ara</button>
                    <button type="button" class="btn btn-outline-secondary" id="spBackspaceBtn" title="Son karakteri sil" aria-label="Son karakteri sil"><i class="bi bi-backspace"></i></button>
                </div>
                <div class="form-text mt-2">Çağrı CRM'de otomatik kayıt ve aktivite oluşturur.</div>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card mb-4 d-none" id="spCallCard">
            <div class="card-header sp-call-head d-flex justify-content-between align-items-center">
                <span id="spCallTitle"><i class="bi bi-telephone me-2"></i>Çağrı</span>
                <span class="sp-call-status" id="spCallStatus">Aranıyor</span>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start gap-3 mb-2">
                    <div>
                        <div class="sp-call-name" id="spCallName">Bilinmeyen numara</div>
                        <div class="sp-call-num" id="spCallNumber">—</div>
                    </div>
                    <div class="sp-call-timer" id="spCallTimer">00:00</div>
                </div>
                <div class="sp-inline-alert d-none" id="spCallError" role="alert"></div>
                <div class="sp-inline-alert sp-info d-none" id="spCallNotice" role="status"></div>

                <div class="sp-call-actions">
                    <button type="button" class="btn btn-success btn-sm d-none" id="spAnswerBtn"><i class="bi bi-telephone-inbound me-1"></i>Cevapla</button>
                    <button type="button" class="btn btn-danger btn-sm d-none" id="spRejectBtn"><i class="bi bi-telephone-x me-1"></i>Reddet</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="spHoldBtn" disabled><i class="bi bi-pause-circle me-1"></i>Beklet</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="spMuteBtn" disabled><i class="bi bi-mic-mute me-1"></i>Sessiz</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="spDtmfToggle" disabled aria-controls="spDtmfPanel" aria-expanded="false"><i class="bi bi-grid-3x3-gap me-1"></i>Tuşlar</button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="spTransferToggle" disabled aria-controls="spTransferPanel" aria-expanded="false"><i class="bi bi-arrow-left-right me-1"></i>Aktar</button>
                    <button type="button" class="btn btn-danger btn-sm sp-hangup" id="spHangupBtn"><i class="bi bi-telephone-x me-1"></i>Bitir</button>
                </div>

                <div class="sp-panel d-none" id="spDtmfPanel">
                    <label class="sp-label">Tuş takımı (DTMF)</label>
                    <div class="sp-keypad sp-keypad-sm">
                        <?php foreach (['1','2','3','4','5','6','7','8','9','*','0','#'] as $key): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-dtmf="<?= e($key) ?>"><?= e($key) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="sp-panel d-none" id="spTransferPanel">
                    <label class="sp-label" for="spTransferTarget">Aktarım hedefi (numara / dahili)</label>
                    <div class="d-flex gap-2 mb-2">
                        <input type="tel" class="form-control form-control-sm" id="spTransferTarget" placeholder="Örn. 105 veya 0532...">
                        <button type="button" class="btn btn-sm btn-primary text-nowrap" id="spTransferBtn">Aktar</button>
                    </div>
                    <div class="small text-muted">Kör aktarım (SIP REFER) yapılır. Hedef çağrıyı devralana kadar hatta kalın.</div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>WebRTC Arama Geçmişim</div>
            <div class="card-body p-0">
                <?php if (!$history): ?>
                <div class="p-4 text-center text-muted">Henüz WebRTC araması yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="spHistoryTable">
                        <thead>
                            <tr>
                                <th>Tarih</th>
                                <th>Yön</th>
                                <th>Numara</th>
                                <th>Durum</th>
                                <th>Süre</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($history as $c):
                            $num = $c['direction'] === 'inbound' ? $c['from_number'] : $c['to_number'];
                        ?>
                            <tr data-call-id="<?= (int)$c['id'] ?>">
                                <td class="small text-muted text-nowrap"><?= formatDate($c['started_at'], 'd.m.Y H:i') ?><div><?= e($c['call_no']) ?></div></td>
                                <td><span class="badge bg-<?= $c['direction'] === 'inbound' ? 'success' : 'primary' ?>"><?= $c['direction'] === 'inbound' ? 'Gelen' : 'Giden' ?></span></td>
                                <td class="text-nowrap"><?= e($num ?: '—') ?></td>
                                <td><span class="badge bg-<?= $statusBadges[$c['status']] ?? 'secondary' ?>"><?= e($statusLabels[$c['status']] ?? $c['status']) ?></span></td>
                                <td class="small text-nowrap"><?= e(callsFormatDuration((int)$c['duration_seconds'])) ?></td>
                                <td class="text-end"><a href="<?= BASE_URL ?>modules/calls/detail.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Çağrı detayı"><i class="bi bi-eye"></i></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="alert alert-light border small mt-3 mb-0">
            <i class="bi bi-info-circle me-1"></i>
            WebRTC telefon için santralde kullanıcının SIP hesabı (kullanıcı adı ve şifre) ile
            <code>wss://</code> WebSocket adresi gerekir. Santral güvenlik duvarında WSS portu bu bilgisayara açık olmalıdır.
        </div>
    </div>
</div>
</div>

<audio id="spRemoteAudio" autoplay playsinline class="d-none"></audio>

<?php
$pageScripts = '<script type="application/json" id="softphoneConfig">' . json_encode([
    'apiUrl' => BASE_URL . 'modules/softphone/api.php',
    'csrf' => $pageCsrf,
    'baseUrl' => BASE_URL,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>'
    . '<script src="' . e($jssipJs) . '"></script>'
    . '<script src="' . e($softphoneJs) . '"></script>';
require_once INCLUDES_PATH . 'footer.php';
?>

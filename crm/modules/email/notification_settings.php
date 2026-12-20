<?php
/** Proars CRM - E-posta Bildirim Ayarları */
$pageTitle = 'E-posta Bildirim Ayarları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$userId = emailCurrentUserId();
$isAdmin = emailIsAdmin();

require_once INCLUDES_PATH . 'header.php';
?>
<link href="<?= ASSETS_URL ?>css/email.css?v=<?= APP_VERSION ?>" rel="stylesheet">

<div class="page-header">
    <div>
        <h1><i class="bi bi-bell me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Tarayıcı bildirimleri, sessiz saatler ve uygulama içi bildirim tercihleri</div>
    </div>
    <a href="<?= BASE_URL ?>modules/email/index.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i> E-postaya Dön
    </a>
</div>

<div class="row g-3">
    <!-- Browser Permission Card -->
    <div class="col-12 col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header"><i class="bi bi-browser-chrome me-2"></i>Tarayıcı Bildirimi İzni</div>
            <div class="card-body">
                <div id="permStatus" class="alert alert-secondary mb-3" role="status">
                    <i class="bi bi-info-circle me-2"></i>İzin durumu kontrol ediliyor...
                </div>
                <div id="permActions" class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-primary" id="btnRequestPerm">
                        <i class="bi bi-bell me-1"></i> İzin İste
                    </button>
                    <button type="button" class="btn btn-outline-secondary" id="btnResetOnboard">
                        <i class="bi bi-arrow-counterclockwise me-1"></i> Karşılama Mesajını Tekrar Göster
                    </button>
                </div>
                <div class="text-muted small mt-3">
                    Tarayıcı bildirimleri, yeni mail geldiğinde masaüstünde uyarı gösterir.
                    İzin vermezseniz yalnızca uygulama içi bildirimler gösterilir.
                    Ayarları değiştirmek için sayfayı yenileyin.
                </div>
            </div>
        </div>
    </div>

    <!-- Silent Hours Card -->
    <div class="col-12 col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header"><i class="bi bi-moon me-2"></i>Sessiz Saatler</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Sessiz saat başlangıcı</label>
                    <input type="time" class="form-control" id="silentStart" value="22:00">
                </div>
                <div class="mb-3">
                    <label class="form-label">Sessiz saat bitişi</label>
                    <input type="time" class="form-control" id="silentEnd" value="07:00">
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="silentEnabled">
                    <label class="form-check-label" for="silentEnabled">Sessiz saatleri etkinleştir</label>
                </div>
                <button type="button" class="btn btn-primary" id="btnSaveSilent">
                    <i class="bi bi-check-lg me-1"></i> Kaydet
                </button>
                <div class="text-muted small mt-3">
                    Sessiz saatlerde tarayıcı bildirimleri ve uygulama içi bildirimler gösterilmez.
                    Sekme başlığı ve menü sayacı çalışmaya devam eder.
                </div>
            </div>
        </div>
    </div>

    
    <!-- Notification Types Card -->
    <div class="col-12">
        <div class="card shadow-sm">
            <div class="card-header"><i class="bi bi-lightbulb me-2"></i>Bildirim Türleri</div>
            <div class="card-body">
                <p class="text-muted small">Hangi olaylar için bildirim almak istediğinizi seçin:</p>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="notifyNewMail" checked>
                    <label class="form-check-label" for="notifyNewMail">Yeni Mail</label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="notifySyncStatus" checked>
                    <label class="form-check-label" for="notifySyncStatus">Sinc Durum Güncellemeleri</label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="notifyErrors" checked>
                    <label class="form-check-label" for="notifyErrors">Hata Bildirimleri</label>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="browserToasts" checked>
                    <label class="form-check-label" for="browserToasts">Tarayıcı Bildirimi (Uygulama İçi Bildirimi Göster)</label>
                </div>
                <hr>
                <p class="text-muted small">Açık olanlar sadece ilgili olaylarda tetiklenir.</p>
            </div>
        </div>
    </div>
<!-- Test Notification Card -->
    <div class="col-12">
        <div class="card shadow-sm">
            <div class="card-header"><i class="bi bi-send me-2"></i>Test Bildirimi</div>
            <div class="card-body">
                <p class="text-muted small">Bildirim ayarlarınızı test etmek için bir test bildirimi gönderin.</p>
                <button type="button" class="btn btn-outline-primary" id="btnTestNotify">
                    <i class="bi bi-bell me-1"></i> Test Bildirimi Gönder
                </button>
                <div id="testResult" class="mt-2 small"></div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
  'use strict';
  var userId = <?= (int)$userId ?>;
  var storageKey = 'proars_mail_notify_settings_' + userId;

  function loadSettings() {
    try {
      var raw = localStorage.getItem(storageKey);
      if (raw) return JSON.parse(raw);
    } catch (e) {}
    return {
      silentEnabled: false,
      silentStart: '22:00',
      silentEnd: '07:00',
      notifyNewMail: true,
      notifySyncStatus: true,
      notifyErrors: true,
      browserToasts: true
    };
  }

  function saveSettings(s) {
    try { localStorage.setItem(storageKey, JSON.stringify(s)); } catch (e) {}
  

  function updatePermStatus() {
    var el = document.getElementById('permStatus');
    if (!('Notification' in window)) {
      el.className = 'alert alert-warning mb-3';
      el.innerHTML = '<i class="bi bi-exclamation-triangle me-2"></i>Tarayıcınız bildirimleri desteklemiyor.';
      return;
    }
    var perm = Notification.permission;
    if (perm === 'granted') {
      el.className = 'alert alert-success mb-3';
      el.innerHTML = '<i class="bi bi-check-circle me-2"></i>Bildirim izni verildi. Yeni maillerde uyarı alacaksınız.';
    } else if (perm === 'denied') {
      el.className = 'alert alert-danger mb-3';
      el.innerHTML = '<i class="bi bi-x-circle me-2"></i>Bildirim izni reddedildi. Tarayıcı ayarlarından izin vermeniz gerekir.';
    } else {
      el.className = 'alert alert-warning mb-3';
      el.innerHTML = '<i class="bi bi-exclamation-triangle me-2"></i>Bildirim izni henüz verilmedi. "İzin İste" butonuna tıklayın.';
    }
  }

  // Load saved settings
  var settings = loadSettings();
  document.getElementById('silentEnabled').checked = settings.silentEnabled || false;
  document.getElementById('silentStart').value = settings.silentStart || '22:00';
  document.getElementById('silentEnd').value = settings.silentEnd || '07:00';
  document.getElementById('notifyNewMail').checked = settings.notifyNewMail !== false;
  document.getElementById('notifySyncStatus').checked = settings.notifySyncStatus !== false;
  document.getElementById('notifyErrors').checked = settings.notifyErrors !== false;
  document.getElementById('browserToasts').checked = settings.browserToasts !== false;

  // Update permission status
  updatePermStatus();

  // Request permission button
  document.getElementById('btnRequestPerm').addEventListener('click', function () {
    if (!('Notification' in window)) return;
    Notification.requestPermission().then(function (p) {
      updatePermStatus();
      if (p === 'granted') {
        try { new Notification('Test Bildirimi', { body: 'Bildirimler başarıyla etkinleştirildi.' }); } catch (e) {}
      }
    });
  });

  // Reset onboarding
  document.getElementById('btnResetOnboard').addEventListener('click', function () {
    try { localStorage.removeItem('proars_mail_notify_onboarded_' + userId); } catch (e) {}
    alert('Karşılama mesajı sıfırlandı. E-posta sayfasına gidin, mesaj tekrar gösterilecek.');
  });

  // Save silent hours
  document.getElementById('btnSaveSilent').addEventListener('click', function () {
    settings.silentEnabled = document.getElementById('silentEnabled').checked;
    settings.silentStart = document.getElementById('silentStart').value;
    settings.silentEnd = document.getElementById('silentEnd').value;
    settings.notifyNewMail = document.getElementById('notifyNewMail').checked;
    settings.notifySyncStatus = document.getElementById('notifySyncStatus').checked;
    settings.notifyErrors = document.getElementById('notifyErrors').checked;
    settings.browserToasts = document.getElementById('browserToasts').checked;
    saveSettings(settings);
    alert('Ayarlar kaydedildi.');
  });

  // Test notification
  document.getElementById('btnTestNotify').addEventListener('click', function () {
    var result = document.getElementById('testResult');
    if (!('Notification' in window)) {
      result.textContent = 'Tarayıcınız bildirimleri desteklemiyor.';
      result.className = 'mt-2 small text-danger';
      return;
    }
    if (Notification.permission !== 'granted') {
      result.textContent = 'Önce bildirim izni vermeniz gerekir.';
      result.className = 'mt-2 small text-warning';
      return;
    }
    try {
      var n = new Notification('Test Bildirimi', {
        body: 'Bu bir test bildirimidir. Ayarlarınız çalışıyor.',
        icon: '<?= ASSETS_URL ?>icons/favicon.png'
      });
      result.textContent = 'Test bildirimi gönderildi.';
      result.className = 'mt-2 small text-success';
    } catch (e) {
      result.textContent = 'Bildirim gönderilemedi: ' + e.message;
      result.className = 'mt-2 small text-danger';
    }
  });
})();
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

// All known events
$events = [
    'ticket.created' => 'Yeni talep oluşturuldu',
    'invoice.paid' => 'Fatura ödendi',
    'invoice.overdue' => 'Fatura vadesi geçti',
    'contract.created' => 'Yeni sözleşme oluşturuldu',
    'contract.updated' => 'Sözleşme güncellendi',
    'contract.expiring' => 'Sözleşme süresi doluyor',
    'customer.created' => 'Yeni müşteri oluşturuldu',
    'order.updated' => 'Sipariş güncellendi',
    'security.login_failed' => 'Başarısız giriş denemesi',
    'security.login_blocked' => 'Pasif hesapla giriş',
    'sla.breached' => 'SLA ihlali',
    'telephony.health_failed' => 'Telefon sağlık kontrolü başarısız',
    'telephony.health_reminder' => 'Telefon sağlık hatırlatması',
    'telephony.health_recovery' => 'Telefon sağlık kontrolü toparlandı',
    'backup.failed' => 'Yedekleme başarısız',
    'job.health_failed' => 'Zamanlanmış iş sağlık kontrolü başarısız',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !validateCSRFToken()) {
    setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
    redirect(BASE_URL . 'modules/notifications/preferences.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_test'])) {
    $uStmt = $pdo->prepare('SELECT email, full_name FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $u = $uStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $email = trim((string)($u['email'] ?? ''));
    if ($email !== '') {
        notify('ticket.created', ['id' => 0, 'title' => 'Test bildirimi'], [['email' => $email, 'name' => (string)($u['full_name'] ?? '')]]);
        setFlashMessage('Test bildirimi gönderildi.', 'success');
    } else {
        setFlashMessage('E-posta adresi bulunamadı.', 'danger');
    }
    redirect(BASE_URL . 'modules/notifications/preferences.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($events) as $ev) {
        $enabled = isset($_POST['pref'][$ev]) ? 1 : 0;
        setNotificationPreference($pdo, $userId, $ev, (bool)$enabled);
    }

    if (isset($_POST['quiet_start'], $_POST['quiet_end'])) {
        $tz = trim((string)($_POST['timezone'] ?? ''));
        if ($tz === '') {
            $tz = null;
        }
        setUserQuietHours($pdo, $userId, (int)$_POST['quiet_start'], (int)$_POST['quiet_end'], $tz);
    }
    if (isset($_POST['digest_mode'])) {
        setUserDigestMode($pdo, $userId, (string)$_POST['digest_mode']);
    }
    header('Location: ' . BASE_URL . 'modules/notifications/preferences.php?saved=1');
    exit;
}

$prefs = [];
try {
    $stmt = $pdo->prepare('SELECT event, enabled FROM notification_preferences WHERE user_id = ?');
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $prefs[$r['event']] = (bool)$r['enabled'];
    }
} catch (Throwable $e) {
}

$settings = [];
try {
    $settings = getSettings();
} catch (Throwable $e) {
}
$qh = userQuietHours($pdo, $userId);
$quietStart = $qh ? $qh[0] : 22;
$quietEnd = $qh ? $qh[1] : 8;
$quietTz = $qh && isset($qh[2]) && $qh[2] ? $qh[2] : date_default_timezone_get();
$digestMode = userDigestMode($pdo, $userId);

$pageTitle = 'Bildirim Tercihleri';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-sliders me-2"></i>Bildirim Tercihleri</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Tercihler kaydedildi.</div>
    <?php endif; ?>
    <form method="post" class="card">
        <?= csrfField() ?>
        <div class="card-body">
            <h6 class="mb-2">Olay bazlı bildirimler</h6>
            <?php foreach ($events as $ev => $label): ?>
                <?php $on = $prefs[$ev] ?? true; ?>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" name="pref[<?= e($ev) ?>]" id="pref_<?= e($ev) ?>" <?= $on ? 'checked' : '' ?>>
                    <label class="form-check-label" for="pref_<?= e($ev) ?>"><?= e($label) ?></label>
                </div>

            <?php endforeach; ?>

            <hr>
            <h6 class="mb-2">E-posta özeti</h6>
            <div class="row g-2 mb-2">
                <div class="col-auto">
                    <select name="digest_mode" class="form-select form-select-sm" id="digestMode">
                        <option value="none" <?= $digestMode === 'none' ? 'selected' : '' ?>>Anında</option>
                        <option value="hourly" <?= $digestMode === 'hourly' ? 'selected' : '' ?>>Saatlik özet</option>
                        <option value="daily" <?= $digestMode === 'daily' ? 'selected' : '' ?>>Günlük özet</option>
                    </select>
                </div>
            </div>
            <small class="text-muted d-block mb-2">Saatlik/günlük özet seçildiğinde ilgili kayıtlara ait olaylar tek e-postada gruplanır. Acil bildirimler yine anında gönderilir.</small>

            <hr>
            <h6 class="mb-2">Sessiz saatler</h6>
            <div class="row g-2">
                <div class="col-auto">
                    <label class="form-label small">Başlangıç</label>
                    <select name="quiet_start" class="form-select form-select-sm">
                        <?php for ($h = 0; $h < 24; $h++): ?>
                            <option value="<?= $h ?>" <?= $h === $quietStart ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <label class="form-label small">Bitiş</label>
                    <select name="quiet_end" class="form-select form-select-sm">
                        <?php for ($h = 0; $h < 24; $h++): ?>
                            <option value="<?= $h ?>" <?= $h === $quietEnd ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="col-auto mt-2">
                <label class="form-label small">Saat dilimi</label>
                <select name="timezone" class="form-select form-select-sm" id="quietTzUser">
                    <option value=""><?= e(date_default_timezone_get()) ?> (varsayılan)</option>
                    <?php
                    $tzGroups = [];
                    foreach (DateTimeZone::listIdentifiers() as $tzId) {
                        $parts = explode('/', $tzId, 2);
                        $group = count($parts) > 1 ? $parts[0] : 'General';
                        $tzGroups[$group][] = $tzId;
                    }
                    ksort($tzGroups);
                    foreach ($tzGroups as $group => $ids): ?>
                        <optgroup label="<?= e($group) ?>">
                            <?php foreach ($ids as $tzId): ?>
                                <option value="<?= e($tzId) ?>" <?= $tzId === $quietTz ? 'selected' : '' ?>><?= e($tzId) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <small class="text-muted">Acil olmayan bildirimler bu saatlerde ertelenir.</small>
        </div>
        <div class="card-footer">
            <!-- Saat dilimi Select2, app.js'te başlatıldı -->
    <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
        </div>
    </form>

    <div class="card mt-3">
        <div class="card-header"><strong>Test bildirimi</strong></div>
        <div class="card-body">
            <p class="small text-muted mb-2">Bildirimlerin çalıştığını doğrulamak için kendinize bir test bildirimi gönderin.</p>
            <form method="post" class="m-0">
                <?= csrfField() ?>
                <button type="submit" name="send_test" value="1" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-send me-1"></i>Test bildirimi gönder
                </button>
            </form>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
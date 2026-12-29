<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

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
];

$channels = ['email' => 'E-posta', 'in_app' => 'Uygulama içi'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($channels) as $ch) {
        $enabled = isset($_POST['channel'][$ch]) ? 1 : 0;
        setUserChannelEnabled($pdo, $userId, $ch, (bool)$enabled);
    }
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
    header('Location: ' . BASE_URL . 'modules/notifications/my.php?saved=1');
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

$channelState = [];
foreach (array_keys($channels) as $ch) {
    $channelState[$ch] = isUserChannelEnabled($pdo, $userId, $ch);
}

$qh = userQuietHours($pdo, $userId);
$quietStart = $qh ? $qh[0] : 22;
$quietEnd = $qh ? $qh[1] : 8;
$quietTz = $qh && isset($qh[2]) && $qh[2] ? $qh[2] : date_default_timezone_get();

$pageTitle = 'Bildirimlerim';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-bell me-2"></i>Bildirimlerim</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Tercihler kaydedildi.</div>
    <?php endif; ?>
    <form method="post" class="card">
        <div class="card-body">
            <h6 class="mb-2">Kanallar</h6>
            <?php foreach ($channels as $ch => $label): ?>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" name="channel[<?= e($ch) ?>]" id="channel_<?= e($ch) ?>" <?= $channelState[$ch] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="channel_<?= e($ch) ?>"><?= e($label) ?></label>
                </div>
            <?php endforeach; ?>

            <hr>
            <h6 class="mb-2">Olay bazlı bildirimler</h6>
            <?php foreach ($events as $ev => $label): ?>
                <?php $on = $prefs[$ev] ?? true; ?>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" name="pref[<?= e($ev) ?>]" id="pref_<?= e($ev) ?>" <?= $on ? 'checked' : '' ?>>
                    <label class="form-check-label" for="pref_<?= e($ev) ?>"><?= e($label) ?></label>
                </div>
            <?php endforeach; ?>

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
        </div>
        <div class="card-footer">
            <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
        </div>
    </form>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>

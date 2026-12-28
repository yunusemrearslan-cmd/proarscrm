<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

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
];

$editUserId = (int)($_GET['user_id'] ?? 0);

// Handle POST: save preferences for a user
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $uid = (int)($_POST['user_id'] ?? 0);
    if ($uid > 0) {
        // Quiet hours
        if (isset($_POST['quiet_start'], $_POST['quiet_end'])) {
            setUserQuietHours($pdo, $uid, (int)$_POST['quiet_start'], (int)$_POST['quiet_end']);
        }
        // Per-event preferences
        foreach (array_keys($events) as $ev) {
            $enabled = isset($_POST['pref'][$ev]) ? 1 : 0;
            setNotificationPreference($pdo, $uid, $ev, (bool)$enabled);
        }
    }
    header('Location: ' . BASE_URL . 'modules/admin/notification_preferences.php?user_id=' . $uid . '&saved=1');
    exit;
}

// Load user list
$users = [];
try {
    $stmt = $pdo->query("SELECT id, username, email, role FROM users WHERE is_active = 1 ORDER BY username");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

// Load selected user's preferences
$prefs = [];
$quietStart = 22;
$quietEnd = 8;
$selectedUser = null;
if ($editUserId > 0) {
    foreach ($users as $u) {
        if ((int)$u['id'] === $editUserId) {
            $selectedUser = $u;
            break;
        }
    }
    if ($selectedUser) {
        try {
            $stmt = $pdo->prepare('SELECT event, enabled FROM notification_preferences WHERE user_id = ?');
            $stmt->execute([$editUserId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $prefs[$r['event']] = (bool)$r['enabled'];
            }
        } catch (Throwable $e) {
        }
        $qh = userQuietHours($pdo, $editUserId);
        if ($qh) {
            $quietStart = $qh[0];
            $quietEnd = $qh[1];
        }
    }
}

$pageTitle = 'Bildirim Tercihleri (Yönetici)';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-sliders me-2"></i>Bildirim Tercihleri (Yönetici)</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Kaydedildi.</div>
    <?php endif; ?>

    <?php if ($selectedUser): ?>
        <p class="text-muted small mb-3">
            <a href="<?= BASE_URL ?>modules/admin/notification_preferences.php" class="text-decoration-none">&larr; Kullanıcı listesine dön</a>
            &nbsp;&middot;&nbsp; <strong><?= e($selectedUser['username']) ?></strong> (<?= e($selectedUser['email']) ?>)
        </p>

        <form method="post" class="card">
            <input type="hidden" name="user_id" value="<?= (int)$selectedUser['id'] ?>">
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
                <small class="text-muted">Acil olmayan bildirimler bu saatlerde ertelenir.</small>
            </div>
            <div class="card-footer">
                <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
            </div>
        </form>
    <?php else: ?>
        <p class="text-muted small">Bir kullanıcı seçerek sessiz saatlerini ve bildirim tercihlerini yönetin.</p>
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle">
                <thead>
                    <tr>
                        <th>Kullanıcı</th>
                        <th>E-posta</th>
                        <th>Rol</th>
                        <th class="text-end">Düzenle</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td><?= e($u['username']) ?></td>
                            <td class="small"><?= e($u['email']) ?></td>
                            <td class="small"><?= e($u['role']) ?></td>
                            <td class="text-end">
                                <a href="<?= BASE_URL ?>modules/admin/notification_preferences.php?user_id=<?= (int)$u['id'] ?>" class="btn btn-sm btn-outline-secondary">Düzenle</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
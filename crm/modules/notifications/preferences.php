<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

// All known events
$events = [
    'ticket.created' => 'Yeni talep oluşturuldu',
    'ticket.updated' => 'Talep güncellendi',
    'quote.approved' => 'Teklif onaylandı',
    'telephony.health_failed' => 'Telefon sağlık kontrolü başarısız',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($events) as $ev) {
        $enabled = isset($_POST['pref'][$ev]) ? 1 : 0;
        setNotificationPreference($pdo, $userId, $ev, (bool)$enabled);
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

$pageTitle = 'Bildirim Tercihleri';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-sliders me-2"></i>Bildirim Tercihleri</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Tercihler kaydedildi.</div>
    <?php endif; ?>
    <form method="post" class="card">
        <div class="card-body">
            <?php foreach ($events as $ev => $label): ?>
                <?php $on = $prefs[$ev] ?? true; ?>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" name="pref[<?= e($ev) ?>]" id="pref_<?= e($ev) ?>" <?= $on ? 'checked' : '' ?>>
                    <label class="form-check-label" for="pref_<?= e($ev) ?>"><?= e($label) ?></label>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card-footer">
            <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
        </div>
    </form>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
<?php
$pageTitle = 'Bildirim Şablonları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!isManagerOrOwner()) {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

// Known events (keep in sync with notificationSubject/notificationBody)
$events = [
    'ticket.created' => 'Yeni talep oluşturuldu',
    'ticket.updated' => 'Talep güncellendi',
    'ticket.reply' => 'Talebe yanıt geldi',
    'invoice.paid' => 'Fatura ödendi',
    'invoice.overdue' => 'Fatura vadesi geçti',
    'customer.created' => 'Yeni müşteri oluşturuldu',
    'order.updated' => 'Sipariş güncellendi',
    'contract.created' => 'Yeni sözleşme',
    'contract.updated' => 'Sözleşme güncellendi',
    'contract.expiring' => 'Sözleşme süresi doluyor',
    'security.login_failed' => 'Başarısız giriş denemesi',
    'security.login_blocked' => 'Pasif hesapla giriş',
    'telephony.health_failed' => 'Telefon sağlık kontrolü başarısız',
    'telephony.health_reminder' => 'Telefon sağlık hatırlatması',
    'telephony.health_recovery' => 'Telefon sağlık kontrolü toparlandı',
    'sla.breached' => 'SLA ihlali',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['event'])) {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        header('Location: ' . BASE_URL . 'modules/notifications/templates.php?event=' . urlencode((string)($_POST['event'] ?? '')));
        exit;
    }
    $ev = (string)$_POST['event'];
    if (isset($events[$ev])) {
        $subject = trim((string)($_POST['subject'] ?? ''));
        $body = (string)($_POST['body'] ?? '');
        try {
            $stmt = $pdo->prepare("INSERT INTO notification_templates (event, subject, body) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body)");
            $stmt->execute([$ev, $subject, $body]);
            setFlashMessage('Şablon kaydedildi.', 'success');
        } catch (Throwable $e) {
            setFlashMessage('Kayıt hatası: ' . $e->getMessage(), 'danger');
        }
    }
    header('Location: ' . BASE_URL . 'modules/notifications/templates.php?event=' . urlencode($ev));
    exit;
}

$selectedEvent = $_GET['event'] ?? array_key_first($events);
if (!isset($events[$selectedEvent])) {
    $selectedEvent = array_key_first($events);
}

$tpl = null;
try {
    $stmt = $pdo->prepare('SELECT subject, body FROM notification_templates WHERE event = ?');
    $stmt->execute([$selectedEvent]);
    $tpl = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable $e) {
}

require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-pencil-square me-2"></i>Bildirim Şablonları</h1>
    <p class="text-muted small">Boş bırakılan alanlar varsayılan (kod içi) şablonu kullanır. Yer tutucular: {name}, {id}, {status}, {detail}</p>

    <form method="get" class="mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-auto">
                <label class="form-label small">Olay</label>
                <select name="event" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($events as $ev => $label): ?>
                        <option value="<?= e($ev) ?>" <?= $ev === $selectedEvent ? 'selected' : '' ?>><?= e($label) ?> (<?= e($ev) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
    </form>

    <form method="post" class="card">
        <input type="hidden" name="event" value="<?= e($selectedEvent) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(generateCSRFToken()) ?>">
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label">Konu (subject)</label>
                <input type="text" name="subject" class="form-control" value="<?= e($tpl['subject'] ?? '') ?>" placeholder="Varsayılan kullanılır">
            </div>
            <div class="mb-3">
                <label class="form-label">Gövde (body, HTML)</label>
                <textarea name="body" class="form-control" rows="8" placeholder="Varsayılan kullanılır"><?= e($tpl['body'] ?? '') ?></textarea>
            </div>
        </div>
        <div class="card-footer">
            <button type="submit" class="btn btn-sm btn-app">Kaydet</button>
        </div>
    </form>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>

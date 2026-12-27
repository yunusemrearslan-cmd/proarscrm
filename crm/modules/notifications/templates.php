<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';
require_once INCLUDES_PATH . 'functions.php';

$pdo = getDBConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['admin', 'manager'], true)) {
    http_response_code(403);
    echo 'Yetkisiz';
    exit;
}

$events = [
    'ticket.created' => 'Yeni talep oluşturuldu',
    'ticket.updated' => 'Talep güncellendi',
    'ticket.reply' => 'Talebe yanıt geldi',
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ev = (string)($_POST['event'] ?? '');
    if (isset($events[$ev])) {
        if (isset($_POST['reset'])) {
            try {
                $pdo->prepare('DELETE FROM notification_templates WHERE event = ?')->execute([$ev]);
            } catch (Throwable $e) {
            }
        } elseif (isset($_POST['save'])) {
            $subject = trim((string)($_POST['subject'] ?? ''));
            $body = trim((string)($_POST['body'] ?? ''));
            if ($subject !== '') {
                try {
                    $pdo->prepare("INSERT INTO notification_templates (event, subject, body) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE subject = VALUES(subject), body = VALUES(body)")
                        ->execute([$ev, $subject, $body]);
                } catch (Throwable $e) {
                }
            }
        }
    }
    header('Location: ' . BASE_URL . 'modules/notifications/templates.php?saved=1');
    exit;
}

$custom = [];
try {
    $stmt = $pdo->query('SELECT event, subject, body FROM notification_templates');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $custom[$r['event']] = $r;
    }
} catch (Throwable $e) {
}

$pageTitle = 'Bildirim Şablonları';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-file-earmark-text me-2"></i>Bildirim Şablonları</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success">Kaydedildi.</div>
    <?php endif; ?>
    <p class="text-muted small">Özel şablon kaydedilmediğinde varsayılan (kod içi) şablon kullanılır. {anahtar} yer tutucuları kullanabilirsiniz (örn. {id}, {invoice_no}, {name}).</p>

    <?php foreach ($events as $ev => $label): ?>
        <?php
        $c = $custom[$ev] ?? null;
        $defSubject = notificationSubject($ev, []);
        $defBody = notificationBody($ev, [], '');
        ?>
        <div class="card mb-3">
            <div class="card-header"><strong><?= e($label) ?></strong> <code class="ms-2 small"><?= e($ev) ?></code></div>
            <div class="card-body">
                <form method="post">
                    <input type="hidden" name="event" value="<?= e($ev) ?>">
                    <div class="mb-2">
                        <label class="form-label small">Konu</label>
                        <input type="text" name="subject" class="form-control form-control-sm" value="<?= e($c['subject'] ?? '') ?>" placeholder="<?= e($defSubject) ?>">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Gövde (HTML)</label>
                        <textarea name="body" class="form-control form-control-sm" rows="4" placeholder="<?= e(strip_tags($defBody)) ?>"><?= e($c['body'] ?? '') ?></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" name="save" value="1" class="btn btn-sm btn-app">Kaydet</button>
                        <?php if ($c): ?>
                            <button type="submit" name="reset" value="1" class="btn btn-sm btn-outline-danger">Varsayılana sıfırla</button>
                        <?php endif; ?>
                    </div>
                </form>
                <hr>
                <details>
                    <summary class="small text-muted">Varsayılan (kod içi) şablon</summary>
                    <div class="small mt-2">
                        <strong>Konu:</strong> <?= e($defSubject) ?><br>
                        <strong>Gövde:</strong><br><?= $defBody ?>
                    </div>
                </details>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
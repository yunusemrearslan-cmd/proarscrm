<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

// Save template
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_template'])) {
    $event = trim((string)($_POST['event'] ?? ''));
    $subject = trim((string)($_POST['subject_template'] ?? ''));
    $body = trim((string)($_POST['body_template'] ?? ''));
    if ($event !== '') {
        try {
            $pdo->prepare("INSERT INTO notification_templates (event, subject_template, body_template) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE subject_template = VALUES(subject_template), body_template = VALUES(body_template)")
                ->execute([$event, $subject !== '' ? $subject : null, $body !== '' ? $body : null]);
        } catch (Throwable $e) {
        }
    }
    header('Location: ' . BASE_URL . 'modules/admin/notification_templates.php?saved=1');
    exit;
}

// Delete template
if (isset($_GET['delete']) && $_GET['delete'] !== '') {
    try {
        $pdo->prepare('DELETE FROM notification_templates WHERE event = ?')->execute([trim((string)$_GET['delete'])]);
    } catch (Throwable $e) {
    }
    header('Location: ' . BASE_URL . 'modules/admin/notification_templates.php');
    exit;
}

// Load existing templates
$templates = [];
try {
    $st = $pdo->query('SELECT * FROM notification_templates ORDER BY event');
    $templates = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $templates = [];
}
$tplMap = [];
foreach ($templates as $t) {
    $tplMap[$t['event']] = $t;
}

// Known events
$events = [
    'ticket.created', 'customer.created', 'order.updated', 'contract.created', 'contract.updated',
    'telephony.health_failed', 'telephony.health_reminder', 'telephony.health_recovery',
    'invoice.paid', 'invoice.overdue', 'contract.expiring',
    'security.login_failed', 'security.login_blocked', 'sla.breached',
];

$pageTitle = 'Bildirim Şablonları';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="container-fluid px-3 px-lg-4 py-4">
    <h1 class="h4 mb-3"><i class="bi bi-file-text me-2"></i>Bildirim Şablonları</h1>
    <?php if (isset($_GET['saved'])): ?>
        <div class="alert alert-success alert-dismissible fade show">Şablon kaydedildi.</div>
    <?php endif; ?>
    <p class="text-muted small">Değişkenler: {{id}}, {{name}}, {{order_no}}, {{contract_no}}, {{invoice_no}}, {{username}}, {{detail}}</p>

    <?php foreach ($events as $ev): ?>
        <?php $t = $tplMap[$ev] ?? null; ?>
        <div class="card mb-3">
            <div class="card-header"><strong><?= e($ev) ?></strong></div>
            <div class="card-body">
                <form method="post">
                    <input type="hidden" name="event" value="<?= e($ev) ?>">
                    <div class="mb-2">
                        <label class="form-label small">Konu şablonu</label>
                        <input type="text" name="subject_template" class="form-control form-control-sm" value="<?= e($t['subject_template'] ?? '') ?>" placeholder="Varsayılan kullanılır">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small">Gövde şablonu (HTML)</label>
                        <textarea name="body_template" class="form-control form-control-sm" rows="4" placeholder="Varsayılan kullanılır"><?= e($t['body_template'] ?? '') ?></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" name="save_template" value="1" class="btn btn-sm btn-app">Kaydet</button>
                        <?php if ($t): ?>
                            <a href="?delete=<?= urlencode($ev) ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Şablon silinecek, varsayılan kullanılacak. Emin misiniz?')">Varsayılana dön</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>

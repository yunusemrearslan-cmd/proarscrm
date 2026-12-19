<?php
/**
 * Proars CRM - Mail Log
 * Read-only view of mail_outbox entries for admins, with a resend path.
 * Filters: status, date (simple).
 */

$pageTitle = 'Mail Log';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

require_once INCLUDES_PATH . 'mailer.php';

$pdo = getDBConnection();

// --- Resend actions ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/mail_log.php');
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'resend') {
        $outboxId = (int)($_POST['outbox_id'] ?? 0);
        if (resendMailOutboxEntry($pdo, $outboxId)) {
            setFlashMessage('E-posta yeniden gönderildi.', 'success');
        } else {
            $error = mailLastError();
            setFlashMessage('E-posta yeniden gönderilemedi' . ($error !== '' ? ': ' . $error : '.'), 'danger');
        }
    } elseif ($action === 'resend_failed') {
        $summary = resendFailedMailOutbox($pdo);
        if ($summary['attempted'] === 0) {
            setFlashMessage('Yeniden gönderilecek başarısız e-posta yok.', 'info');
        } else {
            setFlashMessage(
                $summary['sent'] . ' e-posta yeniden gönderildi, ' . $summary['failed'] . ' başarısız.',
                $summary['failed'] > 0 ? 'warning' : 'success'
            );
        }
    }

    redirect(BASE_URL . 'modules/settings/mail_log.php');
}

// --- Filters ---
$statusFilter = (string)($_GET['status'] ?? '');
$dateFrom = (string)($_GET['date_from'] ?? '');
$dateTo = (string)($_GET['date_to'] ?? '');

// Build WHERE clause
$where = [];
$params = [];

if ($statusFilter) {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
}
if ($dateFrom) {
    $where[] = 'created_at >= ?';
    $params[] = $dateFrom . ' 00:00:00';
}
if ($dateTo) {
    $where[] = 'created_at <= ?';
    $params[] = $dateTo . ' 23:59:59';
}
$whereClause = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("SELECT id, created_at, status, to_emails, subject, error_message, context, resent_at FROM mail_outbox $whereClause ORDER BY created_at DESC");
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pendingCount = 0;
try {
    $pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM mail_outbox WHERE status IN ('failed', 'skipped')")->fetchColumn();
} catch (Throwable $e) {
    $pendingCount = 0;
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-envelope-paper me-2"></i>Mail Log</h1>
        <div class="page-subtitle">Gönderim denemeleri ve yeniden gönderme</div>
    </div>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <a href="<?= BASE_URL ?>modules/settings/mail_health.php" class="btn btn-outline-secondary">Mail Sağlığı</a>
    <?php if ($pendingCount > 0): ?>
    <form method="POST" onsubmit="return confirm('Başarısız ve atlanmış tüm e-postalar yeniden gönderilsin mi?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="resend_failed">
        <button type="submit" class="btn btn-app">
            <i class="bi bi-arrow-repeat me-1"></i>Başarısızları Yeniden Gönder (<?= $pendingCount ?>)
        </button>
    </form>
    <?php endif; ?>
    </div>
</div>

<form method="GET" class="mb-3">
    <div class="row g-2">
        <div class="col-md-3">
            <select name="status" class="form-select form-select-sm">
                <option value="">Tüm</option>
                <option value="sent" <?= $statusFilter === 'sent' ? 'selected' : '' ?>>Sent</option>
                <option value="failed" <?= $statusFilter === 'failed' ? 'selected' : '' ?>>Failed</option>
                <option value="skipped" <?= $statusFilter === 'skipped' ? 'selected' : '' ?>>Skipped</option>
            </select>
        </div>
        <div class="col-md-3">
            <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-md-3">
            <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-md-3">
            <button type="submit" class="btn btn-sm btn-primary">Filtrele</button>
        </div>
    </div>
</form>

<div class="table-responsive">
<table class="table table-sm table-app mb-3">
    <thead>
        <tr>
            <th>#</th>
            <th>Tarih</th>
            <th>Yeniden Gönderildi</th>
            <th>Status</th>
            <th>Alıcı</th>
            <th>Konu</th>
            <th>Bağlam</th>
            <th>Hata</th>
            <th>İşlem</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($rows as $i => $r): ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><?= e($r['created_at'] ?? '') ?></td>
            <td><?= e($r['resent_at'] ?? '—') ?></td>
            <td><span class="badge bg-<?= $r['status'] === 'sent' ? 'success' : ($r['status'] === 'failed' ? 'danger' : 'warning') ?>"><?= e($r['status'] ?? '') ?></span></td>
            <td><?= e($r['to_emails'] ?? '-') ?></td>
            <td title="<?= e($r['subject'] ?? '') ?>"><?= e(mb_substr((string)($r['subject'] ?? ''), 0, 40)) ?></td>
            <td class="small text-muted"><?= e($r['context'] ?? '') ?></td>
            <td title="<?= e($r['error_message'] ?? '') ?>"><?= e(mb_substr((string)($r['error_message'] ?? ''), 0, 60)) ?></td>
            <td>
                <?php if (in_array($r['status'], ['failed', 'skipped'], true)): ?>
                <form method="POST" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="resend">
                    <input type="hidden" name="outbox_id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-arrow-repeat me-1"></i>Yeniden Gönder
                    </button>
                </form>
                <?php else: ?>
                <span class="text-muted small">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>

<p class="small text-muted">
    <a href="<?= e(BASE_URL . 'modules/settings/index.php') ?>">Ayarlar'a geri dön</a>
</p>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

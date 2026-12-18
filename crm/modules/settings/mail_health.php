<?php
/**
 * Proars CRM - Mail Sağlığı ve Başarısız Gönderim Yeniden Deneme Ekranı
 *
 * failed/skipped mail_outbox kayıtlarını listeler. Tekil kayıt veya tüm
 * bekleyen kayıtlar resendMailOutboxEntry() ile yeniden gönderilebilir.
 * Teklif ekleri (ve fatura PDF'i) yeniden üretilir.
 */
$pageTitle = 'Mail Sağlığı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

require_once INCLUDES_PATH . 'mail_health.php';

$pdo = getDBConnection();

$buildBackUrl = static function (string $status, string $context): string {
    $query = [];
    if ($status !== '') {
        $query['status'] = $status;
    }
    if ($context !== '') {
        $query['context'] = $context;
    }
    return BASE_URL . 'modules/settings/mail_health.php' . ($query ? '?' . http_build_query($query) : '');
};

// --- Retry actions ---
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/mail_health.php');
    }

    $action = (string)($_POST['action'] ?? '');
    $backStatus = trim((string)($_POST['back_status'] ?? ''));
    $backContext = trim((string)($_POST['back_context'] ?? ''));
    $backUrl = $buildBackUrl($backStatus, $backContext);

    if ($action === 'resend' || $action === 'retry') {
        $outboxId = (int)($_POST['outbox_id'] ?? $_POST['id'] ?? 0);
        if (resendMailOutboxEntry($pdo, $outboxId)) {
            setFlashMessage('E-posta yeniden gönderildi.', 'success');
        } else {
            $error = mailLastError();
            setFlashMessage('E-posta yeniden gönderilemedi' . ($error !== '' ? ': ' . $error : '.'), 'danger');
        }
        redirect($backUrl);
    }

    if (in_array($action, ['resend_failed', 'retry_failed', 'retry_all'], true)) {
        $limit = max(1, min(500, (int)($_POST['limit'] ?? 50)));
        $context = trim((string)($_POST['context'] ?? ''));
        $relatedType = trim((string)($_POST['related_type'] ?? ''));

        $where = ["status IN ('failed', 'skipped')"];
        $params = [];
        if ($context !== '') {
            $where[] = 'context = ?';
            $params[] = $context;
        }
        if ($relatedType !== '') {
            $where[] = 'related_type = ?';
            $params[] = $relatedType;
        }

        $ids = [];
        try {
            $stmt = $pdo->prepare(
                'SELECT id FROM mail_outbox WHERE ' . implode(' AND ', $where)
                . ' ORDER BY id ASC LIMIT ' . $limit
            );
            $stmt->execute($params);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            error_log('[mail_health] kuyruk okunamadi: ' . $e->getMessage());
        }

        $sent = 0;
        $failed = 0;
        foreach ($ids as $id) {
            if (resendMailOutboxEntry($pdo, (int)$id)) {
                $sent++;
            } else {
                $failed++;
            }
        }
        $attempted = count($ids);

        if ($attempted === 0) {
            setFlashMessage('Yeniden gönderilecek başarısız veya atlanmış e-posta yok.', 'info');
        } else {
            setFlashMessage(
                $sent . ' e-posta yeniden gönderildi, ' . $failed . ' başarısız.',
                $failed > 0 ? 'warning' : 'success'
            );
        }
        redirect($backUrl);
    }

    redirect($backUrl);
}

// --- Filters ---
$statusFilter = trim((string)($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'failed', 'skipped'], true)) {
    $statusFilter = '';
}
$contextFilter = trim((string)($_GET['context'] ?? ''));

$where = ["status IN ('failed', 'skipped')"];
$params = [];
if ($statusFilter !== '') {
    $where = ['status = ?'];
    $params[] = $statusFilter;
}
if ($contextFilter !== '') {
    $where[] = 'context = ?';
    $params[] = $contextFilter;
}

$rows = [];
try {
    $stmt = $pdo->prepare(
        "SELECT id, created_at, status, to_emails, cc_emails, subject, error_message,
                context, related_type, related_id
         FROM mail_outbox
         WHERE " . implode(' AND ', $where) . "
         ORDER BY id DESC
         LIMIT 200"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[mail_health] kayitlar okunamadi: ' . $e->getMessage());
}

$counts = ['failed' => 0, 'skipped' => 0];
$contextCounts = [];
try {
    foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM mail_outbox WHERE status IN ('failed', 'skipped') GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $counts[(string)$row['status']] = (int)$row['cnt'];
    }
    foreach ($pdo->query("SELECT COALESCE(NULLIF(context, ''), '(boş)') AS ctx, COUNT(*) AS cnt FROM mail_outbox WHERE status IN ('failed', 'skipped') GROUP BY ctx ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $contextCounts[(string)$row['ctx']] = (int)$row['cnt'];
    }
} catch (Throwable $e) {
    // tablo yoksa ekran yine çizilir
}
$pendingCount = $counts['failed'] + $counts['skipped'];

$summary = mailHealthSummary($pdo, 168);
$env = mailHealthEnvironment($pdo, 1.0);
$phpmailerOk = class_exists('PHPMailer\\PHPMailer\\PHPMailer');

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-heart-pulse me-2"></i>Mail Sağlığı</h1>
        <div class="page-subtitle">Gönderim hatalarını izleyin ve başarısız ya da atlanmış e-postaları yeniden gönderin</div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>modules/settings/mail.php" class="btn btn-outline-secondary"><i class="bi bi-envelope-at me-1"></i>Mail Ayarları</a>
        <a href="<?= BASE_URL ?>modules/settings/mail_log.php" class="btn btn-outline-secondary"><i class="bi bi-list me-1"></i>Mail Log</a>
    </div>
</div>

<?= renderMailHealthWarning($pdo) ?>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Başarısız</div>
                <div class="fs-3 fw-bold <?= $counts['failed'] > 0 ? 'text-danger' : 'text-success' ?>"><?= (int)$counts['failed'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Atlanmış</div>
                <div class="fs-3 fw-bold <?= $counts['skipped'] > 0 ? 'text-warning text-dark' : 'text-success' ?>"><?= (int)$counts['skipped'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">SMTP bağlantısı</div>
                <div class="fw-semibold <?= $env['smtp_ok'] ? 'text-success' : 'text-danger' ?>">
                    <?= $env['smtp_ok'] ? 'Bağlantı OK' : 'Bağlanamadı' ?>
                </div>
                <div class="small text-muted text-break"><?= e($env['smtp_message']) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">PHPMailer / OpenSSL</div>
                <div class="fw-semibold <?= $phpmailerOk ? 'text-success' : 'text-danger' ?>">PHPMailer: <?= $phpmailerOk ? 'Yüklü' : 'Eksik' ?></div>
                <div class="fw-semibold <?= $env['openssl_ok'] ? 'text-success' : 'text-warning text-dark' ?>">OpenSSL: <?= $env['openssl_ok'] ? 'Yüklü' : 'Eksik' ?></div>
            </div>
        </div>
    </div>
</div>

<?php if (!empty($contextCounts)): ?>
<div class="card mb-3">
    <div class="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
        <span class="small text-muted">Bağlama göre bekleyen:</span>
        <?php foreach ($contextCounts as $ctx => $cnt): ?>
            <a href="mail_health.php?context=<?= urlencode($ctx) ?>" class="badge text-decoration-none bg-<?= $contextFilter === $ctx ? 'primary' : 'secondary' ?>">
                <?= e($ctx) ?> (<?= (int)$cnt ?>)
            </a>
        <?php endforeach; ?>
        <?php if ($contextFilter !== ''): ?>
            <a href="mail_health.php" class="small">Filtreyi temizle</a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <form method="GET" class="d-flex gap-2 align-items-center">
        <select name="status" class="form-select form-select-sm" style="width:auto">
            <option value="">Tümü (failed + skipped)</option>
            <option value="failed" <?= $statusFilter === 'failed' ? 'selected' : '' ?>>Failed</option>
            <option value="skipped" <?= $statusFilter === 'skipped' ? 'selected' : '' ?>>Skipped</option>
        </select>
        <?php if ($contextFilter !== ''): ?>
            <input type="hidden" name="context" value="<?= e($contextFilter) ?>">
        <?php endif; ?>
        <button type="submit" class="btn btn-sm btn-outline-secondary">Filtrele</button>
    </form>

    <?php if ($pendingCount > 0): ?>
    <form method="POST" onsubmit="return confirm('Başarısız ve atlanmış tüm e-postalar yeniden gönderilsin mi?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="retry_failed">
        <input type="hidden" name="back_status" value="<?= e($statusFilter) ?>">
        <input type="hidden" name="back_context" value="<?= e($contextFilter) ?>">
        <?php if ($contextFilter !== ''): ?>
            <input type="hidden" name="context" value="<?= e($contextFilter) ?>">
        <?php endif; ?>
        <button type="submit" class="btn btn-app">
            <i class="bi bi-arrow-repeat me-1"></i>Başarısızları Yeniden Gönder (<?= (int)$pendingCount ?>)
        </button>
    </form>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Tarih</th>
                        <th>Durum</th>
                        <th>Bağlam</th>
                        <th>İlişkili Kayıt</th>
                        <th>Alıcı</th>
                        <th>Konu</th>
                        <th>Hata</th>
                        <th class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="9" class="text-center text-muted py-4">Bekleyen başarısız veya atlanmış e-posta yok.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><?= (int)$r['id'] ?></td>
                            <td class="text-nowrap"><?= e((string)($r['created_at'] ?? '')) ?></td>
                            <td>
                                <span class="badge bg-<?= ($r['status'] ?? '') === 'failed' ? 'danger' : 'warning text-dark' ?>">
                                    <?= e((string)($r['status'] ?? '')) ?>
                                </span>
                            </td>
                            <td class="small"><?= e((string)($r['context'] ?? '-')) ?></td>
                            <td class="small text-muted">
                                <?php if (!empty($r['related_type']) || !empty($r['related_id'])): ?>
                                    <?= e((string)($r['related_type'] ?? '')) ?> #<?= (int)($r['related_id'] ?? 0) ?>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <td class="small"><?= e((string)($r['to_emails'] ?? '-')) ?></td>
                            <td title="<?= e((string)($r['subject'] ?? '')) ?>"><?= e(mb_substr((string)($r['subject'] ?? ''), 0, 45)) ?></td>
                            <td class="small text-danger" title="<?= e((string)($r['error_message'] ?? '')) ?>">
                                <?= e(mb_substr((string)($r['error_message'] ?? ''), 0, 70)) ?>
                            </td>
                            <td class="text-end">
                                <form method="POST" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="retry">
                                    <input type="hidden" name="outbox_id" value="<?= (int)$r['id'] ?>">
                                    <input type="hidden" name="back_status" value="<?= e($statusFilter) ?>">
                                    <input type="hidden" name="back_context" value="<?= e($contextFilter) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-arrow-repeat me-1"></i>Yeniden Gönder
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<p class="small text-muted mt-3 mb-0">
    Tekil veya toplu yeniden gönderimde teklif PDF'i ve bağlı belgeler, fatura PDF'i yeniden üretilir.
    Parola sıfırlama e-postaları güvenlik nedeniyle yeniden gönderilmez.
</p>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

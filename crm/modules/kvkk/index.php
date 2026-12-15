<?php
/**
 * Proars CRM - KVKK başvuruları
 *
 * Veri sahibi başvuruları, 30 günlük yasal yanıt süresi ve durum takibi.
 * Rıza kayıtları consents.php, yedekler backups.php altındadır.
 */
$pageTitle = 'KVKK Başvuruları';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'kvkk.php';

$pdo = getDBConnection();
$canManage = canAccessModule('crm.kvkk', 'manage');
$types = kvkkRequestTypes();
$statuses = kvkkRequestStatuses();
$channels = kvkkChannels();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }

    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM kvkk_requests WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($request && $action === 'status') {
        $newStatus = (string)($_POST['status'] ?? '');
        if (!array_key_exists($newStatus, $statuses)) {
            setFlashMessage('Geçersiz durum.', 'danger');
            redirect(BASE_URL . 'modules/kvkk/index.php');
        }
        $closedAt = kvkkIsOpen($newStatus) ? null : date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE kvkk_requests SET status = ?, closed_at = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$newStatus, $closedAt, $id]);
        auditLog('crm.kvkk', 'kvkk_requests', $id, 'status',
            ['status' => $newStatus],
            ['status' => $request['status']]);
        setFlashMessage('Başvuru durumu güncellendi.', 'success');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }

    if ($request && $action === 'delete') {
        $pdo->prepare('DELETE FROM kvkk_requests WHERE id = ?')->execute([$id]);
        auditLog('crm.kvkk', 'kvkk_requests', $id, 'delete', null, [
            'subject_name' => $request['subject_name'],
            'request_type' => $request['request_type'],
            'status' => $request['status'],
        ]);
        setFlashMessage('Başvuru kaydı silindi.', 'success');
        redirect(BASE_URL . 'modules/kvkk/index.php');
    }

    setFlashMessage('İşlem uygulanamadı.', 'danger');
    redirect(BASE_URL . 'modules/kvkk/index.php');
}

$statusFilter = (string)($_GET['status'] ?? '');
if ($statusFilter !== '' && !array_key_exists($statusFilter, $statuses)) {
    $statusFilter = '';
}
$search = trim((string)($_GET['q'] ?? ''));

$where = [];
$params = [];
if ($statusFilter !== '') {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
}
if ($search !== '') {
    $where[] = '(subject_name LIKE ? OR subject_email LIKE ? OR resolution LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}

$sql = 'SELECT * FROM kvkk_requests';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY (status IN ("open","in_progress")) DESC, due_at ASC, id DESC LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$summary = $pdo->query("SELECT
        SUM(status IN ('open','in_progress')) AS open_count,
        SUM(status IN ('open','in_progress') AND due_at < CURDATE()) AS overdue_count,
        SUM(status IN ('open','in_progress') AND due_at >= CURDATE() AND due_at <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)) AS soon_count,
        SUM(status = 'done') AS done_count
    FROM kvkk_requests")->fetch(PDO::FETCH_ASSOC);

$consentCount = (int)$pdo->query("SELECT COUNT(*) FROM kvkk_consents WHERE status = 'active'")->fetchColumn();
$lastBackup = $pdo->query("SELECT * FROM backups WHERE status = 'success' ORDER BY created_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-shield-check me-2"></i>KVKK Başvuruları</h1>
        <p class="text-muted mb-0">Veri sahibi başvuruları 30 gün içinde yanıtlanmalıdır (KVKK md.13).</p>
    </div>
    <div class="d-flex gap-2">
        <a href="consents.php" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-check me-1"></i>Rıza kayıtları</a>
        <a href="backups.php" class="btn btn-outline-secondary"><i class="bi bi-hdd me-1"></i>Yedekler</a>
        <?php if ($canManage): ?>
            <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i>Yeni başvuru</a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Açık başvuru</div>
            <div class="fs-4 fw-bold"><?= (int)$summary['open_count'] ?></div>
        </div></div>
    </div>
    <div class="col-md-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Süresi geçen</div>
            <div class="fs-4 fw-bold <?= (int)$summary['overdue_count'] > 0 ? 'text-danger' : '' ?>"><?= (int)$summary['overdue_count'] ?></div>
            <div class="small text-muted"><?= (int)$summary['soon_count'] ?> başvuru 7 gün içinde doluyor</div>
        </div></div>
    </div>
    <div class="col-md-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tamamlanan</div>
            <div class="fs-4 fw-bold text-success"><?= (int)$summary['done_count'] ?></div>
            <div class="small text-muted"><?= $consentCount ?> aktif rıza kaydı</div>
        </div></div>
    </div>
    <div class="col-md-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Son yedek</div>
            <div class="fs-6 fw-bold"><?= $lastBackup ? formatDate($lastBackup['created_at'], 'd.m.Y H:i') : 'Henüz yok' ?></div>
            <div class="small text-muted">
                <?php if ($lastBackup): ?>
                    <?= number_format((int)$lastBackup['size_bytes'] / 1024, 0, ',', '.') ?> KB ·
                    <?= (int)kvkkDaysLeft(date('Y-m-d', strtotime($lastBackup['created_at'] . ' +' . kvkkRetentionDays($pdo) . ' days'))) ?> gün sonra silinir
                <?php else: ?>
                    <a href="backups.php">Yedek al</a>
                <?php endif; ?>
            </div>
        </div></div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">Durum</label>
                <select name="status" class="form-select">
                    <option value="">Tümü</option>
                    <?php foreach ($statuses as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= $statusFilter === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Arama</label>
                <input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Ad, e-posta veya yanıt notu">
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-app"><i class="bi bi-search me-1"></i>Filtrele</button>
                <a href="index.php" class="btn btn-outline-secondary">Temizle</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$requests): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-shield-check display-5 d-block mb-2 opacity-50"></i>
                Bu filtrelerle başvuru bulunamadı.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Veri sahibi</th>
                            <th>Tür</th>
                            <th>Kanal</th>
                            <th>Alındı</th>
                            <th>Son tarih</th>
                            <th>Durum</th>
                            <th class="text-end">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($requests as $row): ?>
                        <?php $daysLeft = kvkkDaysLeft($row['due_at']); $open = kvkkIsOpen($row['status']); ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($row['subject_name']) ?></div>
                                <?php if ($row['subject_email']): ?><small class="text-muted"><?= e($row['subject_email']) ?></small><?php endif; ?>
                            </td>
                            <td class="small"><?= e($types[$row['request_type']] ?? $row['request_type']) ?></td>
                            <td class="small"><?= e($channels[$row['channel']] ?? $row['channel']) ?></td>
                            <td class="small text-nowrap"><?= formatDate($row['received_at']) ?></td>
                            <td class="small text-nowrap">
                                <?= formatDate($row['due_at']) ?>
                                <?php if ($open): ?>
                                    <?php if ($daysLeft < 0): ?>
                                        <span class="badge bg-danger ms-1"><?= abs($daysLeft) ?> gün gecikti</span>
                                    <?php elseif ($daysLeft <= 7): ?>
                                        <span class="badge bg-warning text-dark ms-1"><?= $daysLeft ?> gün kaldı</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-<?= e(kvkkStatusBadge($row['status'])) ?>"><?= e($statuses[$row['status']] ?? $row['status']) ?></span>
                                <?php if ($row['closed_at']): ?><div class="small text-muted"><?= formatDate($row['closed_at'], 'd.m.Y') ?></div><?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($canManage): ?>
                                    <form method="POST" class="d-inline-flex gap-1 align-items-center">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="status">
                                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                        <select name="status" class="form-select form-select-sm" style="width:auto;">
                                            <?php foreach ($statuses as $code => $label): ?>
                                                <option value="<?= e($code) ?>" <?= $row['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="btn btn-sm btn-outline-secondary" title="Durumu kaydet"><i class="bi bi-check-lg"></i></button>
                                    </form>
                                    <a href="form.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Başvuru kaydı silinsin mi?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

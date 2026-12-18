<?php
/**
 * Proars CRM - Aktivite Formu
 * Yeni aktivite oluşturma / var olanı düzenleme
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';

requireModuleAccess('crm.activities', 'manage');

$pdo = getDBConnection();

$id = intval($_GET['id'] ?? 0);
$action = ($_GET['action'] ?? 'create') === 'edit' ? 'edit' : 'create';
if ($action === 'edit' && $id <= 0) {
    $action = 'create';
}

$activity = null;
$userName = '';
$pageTitle = 'Yeni Aktivite';

if ($id > 0 && $action === 'edit') {
    $stmt = $pdo->prepare("
        SELECT a.id, a.activity_type, a.title, a.description, a.linked_type, a.linked_id,
               a.due_date, a.start_time, a.end_time, a.reminder_date, a.status, a.notes,
               a.created_at, u.full_name as user_name
        FROM activities a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.id = ?
        AND a.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $activity = $stmt->fetch();

    if (!$activity) {
        setFlashMessage('Aktivite bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/activities/index.php');
    }

    $pageTitle = 'Aktivite Düzenle - ' . ($activity['title'] ?? '');
    $userName = $activity['user_name'] ?? '';
}

$activityTypes = activityTypes();
$statusLabels = activityStatusLabels();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-card-text me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle"><?= $id > 0 && $action === 'edit' ? 'Aktivite bilgilerini güncelleyin' : 'Yeni bir aktivite oluşturun' ?></div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>modules/activities/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Aktiviteler
        </a>
    </div>
</div>

<?php if ($id > 0 && $action === 'edit' && $activity): ?>
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-info-circle me-2"></i>Aktivite Bilgileri</div>
    <div class="card-body">
        <dl class="row mb-0 g-2">
            <dt class="col-sm-3 text-muted fw-normal">Başlık</dt>
            <dd class="col-sm-9 fw-semibold text-break"><?= e($activity['title'] ?? '—') ?></dd>

            <dt class="col-sm-3 text-muted fw-normal">Tür</dt>
            <dd class="col-sm-9"><?= e(activityTypeLabel($activity['activity_type'] ?? '')) ?></dd>

            <dt class="col-sm-3 text-muted fw-normal">Sorumlu</dt>
            <dd class="col-sm-9"><?= e($userName ?: '—') ?></dd>

            <dt class="col-sm-3 text-muted fw-normal">Durum</dt>
            <dd class="col-sm-9">
                <span class="badge badge-status bg-<?= e(activityStatusBadge($activity['status'] ?? '')) ?>">
                    <?= e(activityStatusLabel($activity['status'] ?? '')) ?>
                </span>
            </dd>

            <dt class="col-sm-3 text-muted fw-normal">Teslim Tarihi</dt>
            <dd class="col-sm-9">
                <?= !empty($activity['due_date']) ? e(date('d.m.Y', strtotime($activity['due_date']))) : '—' ?>
            </dd>

            <dt class="col-sm-3 text-muted fw-normal">Bağlantı Türü</dt>
            <dd class="col-sm-9">
                <?= e(activityLinkedTypeLabel($activity['linked_type'] ?? '')) ?>
                <?php if ((int)($activity['linked_id'] ?? 0) > 0): ?>
                    <span class="text-muted">/ #<?= (int)$activity['linked_id'] ?></span>
                <?php endif; ?>
            </dd>

            <dt class="col-sm-3 text-muted fw-normal">Oluşturma</dt>
            <dd class="col-sm-9">
                <?= !empty($activity['created_at']) ? e(date('d.m.Y H:i', strtotime($activity['created_at']))) : '—' ?>
            </dd>

            <dt class="col-sm-3 text-muted fw-normal">Açıklama</dt>
            <dd class="col-sm-9 text-break"><?= nl2br(e($activity['description'] ?: '—')) ?></dd>

            <dt class="col-sm-3 text-muted fw-normal">Notlar</dt>
            <dd class="col-sm-9 text-break"><?= nl2br(e($activity['notes'] ?: '—')) ?></dd>
        </dl>
    </div>
</div>
<?php endif; ?>

<form method="POST" action="<?= BASE_URL ?>modules/activities/save.php" class="card">
    <?= csrfField() ?>
    <input type="hidden" name="module" value="activities">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="id" value="<?= e($id) ?>">

    <div class="card-header"><i class="bi bi-pencil-square me-2"></i><?= $id > 0 && $action === 'edit' ? 'Aktiviteyi Düzenle' : 'Yeni Aktivite Bilgileri' ?></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-6">
                <label for="activity_type" class="form-label">Tür</label>
                <select name="activity_type" id="activity_type" class="form-select">
                    <?php foreach ($activityTypes as $type): ?>
                        <option value="<?= e($type) ?>" <?= (($activity['activity_type'] ?? 'call') === $type) ? 'selected' : '' ?>>
                            <?= e(activityTypeLabel($type)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-6">
                <label for="status" class="form-label">Durum</label>
                <select name="status" id="status" class="form-select">
                    <?php foreach ($statusLabels as $statusKey => $statusLabel): ?>
                        <option value="<?= e($statusKey) ?>" <?= (($activity['status'] ?? 'pending') === $statusKey) ? 'selected' : '' ?>>
                            <?= e($statusLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-12">
                <label for="title" class="form-label">Başlık <span class="text-danger">*</span></label>
                <input type="text" name="title" id="title" class="form-control" value="<?= e($activity ? $activity['title'] : '') ?>" required>
            </div>

            <div class="col-12">
                <label for="description" class="form-label">Açıklama</label>
                <textarea name="description" id="description" class="form-control" rows="3"><?= e($activity ? $activity['description'] : '') ?></textarea>
            </div>

            <div class="col-md-6">
                <label for="due_date" class="form-label">Teslim Tarihi</label>
                <input type="date" name="due_date" id="due_date" class="form-control" value="<?= e($activity ? $activity['due_date'] : date('Y-m-d')) ?>">
            </div>

            <div class="col-md-3">
                <label for="start_time" class="form-label">Başlangıç Saati</label>
                <input type="time" name="start_time" id="start_time" class="form-control" value="<?= e($activity && $activity['start_time'] ? substr($activity['start_time'], 0, 5) : '') ?>">
            </div>

            <div class="col-md-3">
                <label for="end_time" class="form-label">Bitiş Saati</label>
                <input type="time" name="end_time" id="end_time" class="form-control" value="<?= e($activity && $activity['end_time'] ? substr($activity['end_time'], 0, 5) : '') ?>">
            </div>

            <div class="col-12">
                <label for="notes" class="form-label">Notlar</label>
                <textarea name="notes" id="notes" class="form-control" rows="3"><?= e($activity ? $activity['notes'] : '') ?></textarea>
            </div>
        </div>

        <div class="d-flex flex-wrap gap-2 mt-4">
            <button type="submit" name="save" class="btn btn-app"><i class="bi bi-check-lg me-1"></i>Kaydet</button>
            <a href="<?= BASE_URL ?>modules/activities/index.php" class="btn btn-outline-secondary">İptal</a>
        </div>
    </div>
</form>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

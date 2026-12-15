<?php
/** -----------------------------------------------------------
 * Proars CRM – Aktivite Formu
 * Yeni aktivite oluşturma / varolanını düzenleme
 * ---------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

// ------- CSRF token -------
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$pdo = getDBConnection();

// Activity state
$id = intval($_GET['id'] ?? 0);
$action = $_GET['action'] ?? 'create'; // 'create' or 'edit'

$activity = null;
$userName = '';
$typeOptions = [];
$linkedTypeOptions = [];

$pageTitle = 'Yeni Aktivite';

// Load existing activity if editing
if ($id > 0 && $action === 'edit') {
    $stmt = $pdo->prepare("
        SELECT a.id, a.activity_type, a.title, a.description, a.linked_type, a.linked_id,
               a.due_date, a.reminder_date, a.status, a.notes,
               u.full_name as user_name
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

    $pageTitle = 'Aktivite Düzenle - ' . e($activity['title'] ?? '');
    $userName = $activity['user_name'] ?? '';
}

// Load activity types from config or defaults
// For now, use common activity types
$activityTypes = ['call', 'meeting', 'follow-up', 'visit', 'email'];
$linkedTypes = ['customer', 'product', 'order', 'quote', 'demo'];

// Form submitted -> dispatch to save.php (canonical handler)
?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="utf-8">
<title>Aktivite Formu</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head>
<body>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-card-text me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="modules/activities/index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Aktivite Listesi</a>
</div>

<?php if ($id > 0 && $action === 'edit'): ?>
    <!-- Activity info card -->
    <div class="card mb-4">
        <div class="card-header"><i class="bi bi-info-circle me-2"></i>Aktivite Bilgileri</div>
        <div class="card-body">
            <dl class="row">
                <dt class="col-sm-3"><strong>Başlık:</strong></dt>
                <dd class="col-sm-9"><?= e($activity['title'] ?? '') ?></dd>

                <dt class="col-sm-3"><strong>Tip:</strong></dt>
                <dd class="col-sm-9">
                    <?= e($activity['activity_type'] ?? '') ?>
                </dd>

                <dt class="col-sm-3"><strong>Sorumlu:</strong></dt>
                <dd class="col-sm-9"><?= e($userName) ?></dd>

                <dt class="col-sm-3"><strong>Durum:</strong></dt>
                <dd class="col-sm-9">
                    <span class="status-<?= e($activity['status'] ?? '') ?>">
                        <?= e($activity['status'] ?? '') ?>
                    </span>
                </dd>

                <dt class="col-sm-3"><strong>Due Date:</strong></dt>
                <dd class="col-sm-9">
                    <?= $activity['due_date'] ? date('d.m.Y', strtotime($activity['due_date'])) : '—' ?>
                </dd>

                <dt class="col-sm-3"><strong>Bağlı Típ:</strong></dt>
                <dd class="col-sm-9">
                    <?= e($activity['linked_type'] ?? '') ?> / <?= e($activity['linked_id'] ?? '') ?>
                </dd>

                <dt class="col-sm-3"><strong>Tarih:</strong></dt>
                <dd class="col-sm-9">
                    <?= $activity['create_date'] ? date('d.m.Y H:i', strtotime($activity['create_date'])) : date('d.m.Y H:i') ?>
                </dd>

                <dt class="col-sm-3"><strong>Açıklama:</strong></dt>
                <dd class="col-sm-9">
                    <?= nl2br(e($activity['description'] ?? '')) ?>
                </dd>

                <dt class="col-sm-3"><strong>Notlar:</strong></dt>
                <dd class="col-sm-9">
                    <?= nl2br(e($activity['notes'] ?? '')) ?>
                </dd>
            </dl>
        </div>
    </div>
<?php endif; ?>

<!-- Form for creating/editing would go here -->
<form method="POST" action="<?= BASE_URL ?>modules/activities/save.php" class="card shadow-sm">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="module" value="activities">
    <input type="hidden" name="action" value="<?= e($action) ?>">
    <input type="hidden" name="id" value="<?= e($id) ?>">

    <div class="card-body">
        <div class="mb-3">
            <label for="activity_type" class="form-label">Tip</label>
            <select name="activity_type" id="activity_type" class="form-select">
                <?php foreach ($activityTypes as $type): ?>
                    <option value="<?= e($type) ?>" <?= ($activity && $activity['activity_type'] === $type) ? 'selected' : '' ?>>
                        <?= e(ucfirst($type)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mb-3">
            <label for="title" class="form-label">Başlık <span class="text-danger">*</span></label>
            <input type="text" name="title" id="title" class="form-control" value="<?= e($activity ? $activity['title'] : '') ?>" required>
        </div>

        <div class="mb-3">
            <label for="description" class="form-label">Açıklama</label>
            <textarea name="description" id="description" class="form-control"><?= e($activity ? $activity['description'] : '') ?></textarea>
        </div>

        <div class="mb-3">
            <label for="status" class="form-label">Durum</label>
            <select name="status" id="status" class="form-select">
                <option value="pending">Beklemede</option>
                <option value="completed">Tamamlandı</option>
                <option value="cancelled">İptal</option>
            </select>
        </div>

        <div class="mb-3">
            <label for="due_date" class="form-label">Due Date</label>
            <input type="date" name="due_date" id="due_date" class="form-control" value="<?= e($activity ? $activity['due_date'] : date('Y-m-d')) ?>">
        </div>

        <div class="mb-3">
            <label for="notes" class="form-label">Notlar</label>
            <textarea name="notes" id="notes" class="form-control"><?= e($activity ? $activity['notes'] : '') ?></textarea>
        </div>

        <input type="submit" name="save" class="btn btn-primary" value="Kaydet">
        <a href="modules/activities/index.php" class="btn btn-secondary">İptal</a>
    </form>

<?php include INCLUDES_PATH . 'footer.php'; ?>
</body>
</html>
<?php
/**
 * Proars CRM - Aktivite Detayı
 */
$pageTitle = 'Aktivite Detayı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';

$canManage = canAccessModule('crm.activities', 'manage');
$pdo = getDBConnection();
$activityId = intval($_GET['id'] ?? 0);

if ($activityId <= 0) {
    setFlashMessage('Aktivite bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

$stmt = $pdo->prepare("
    SELECT a.id, a.activity_type, a.title, a.description, a.linked_type, a.linked_id,
           a.due_date, a.start_time, a.end_time, a.reminder_date, a.status, a.notes,
           a.created_at, a.completed_at,
           u.full_name as user_name
    FROM activities a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.id = ?
    AND a.deleted_at IS NULL
    LIMIT 1
");
$stmt->execute([$activityId]);
$activity = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$activity) {
    setFlashMessage('Aktivite bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/activities/index.php');
}

function formatDateTR($date, string $format = 'd.m.Y H:i'): string
{
    return $date ? date($format, strtotime((string)$date)) : '—';
}


require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-check2-square me-2"></i>Aktivite Detayı</h1>
        <div class="page-subtitle"><?= e($activity['title'] ?? '') ?></div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>modules/activities/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Aktiviteler
        </a>
        <?php if ($canManage): ?>
        <a href="<?= BASE_URL ?>modules/activities/form.php?id=<?= (int)$activity['id'] ?>&action=edit" class="btn btn-app">
            <i class="bi bi-pencil me-1"></i>Düzenle
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Aktivite Bilgileri</div>
            <div class="card-body">
                <dl class="row mb-0 g-2">
                    <dt class="col-sm-3 text-muted fw-normal">Başlık</dt>
                    <dd class="col-sm-9 fw-semibold text-break"><?= e($activity['title'] ?? '—') ?></dd>

                    <dt class="col-sm-3 text-muted fw-normal">Tür</dt>
                    <dd class="col-sm-9"><?= e(activityTypeLabel($activity['activity_type'] ?? '')) ?></dd>

                    <dt class="col-sm-3 text-muted fw-normal">Sorumlu</dt>
                    <dd class="col-sm-9"><?= e($activity['user_name'] ?? 'Bilinmiyor') ?></dd>

                    <dt class="col-sm-3 text-muted fw-normal">Bağlantı Türü</dt>
                    <dd class="col-sm-9">
                        <?= e(activityLinkedTypeLabel($activity['linked_type'] ?? '')) ?>
                        <?php if ((int)($activity['linked_id'] ?? 0) > 0): ?>
                            <span class="text-muted">/ #<?= (int)$activity['linked_id'] ?></span>
                        <?php endif; ?>
                    </dd>

                    <dt class="col-sm-3 text-muted fw-normal">Açıklama</dt>
                    <dd class="col-sm-9 text-break"><?= nl2br(e($activity['description'] ?: '—')) ?></dd>

                    <dt class="col-sm-3 text-muted fw-normal">Notlar</dt>
                    <dd class="col-sm-9 text-break"><?= nl2br(e($activity['notes'] ?: '—')) ?></dd>
                </dl>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-calendar-event me-2"></i>Planlama</div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="text-muted small mb-1">Durum</div>
                    <span class="badge badge-status bg-<?= e(activityStatusBadge($activity['status'] ?? '')) ?>">
                        <?= e(activityStatusLabel($activity['status'] ?? '')) ?>
                    </span>
                </div>
                <div class="mb-3">
                    <div class="text-muted small mb-1">Teslim Tarihi</div>
                    <div class="fw-semibold"><?= e(formatDateTR($activity['due_date'], 'd.m.Y')) ?></div>
                </div>
                <div class="mb-3">
                    <div class="text-muted small mb-1">Saat</div>
                    <div class="fw-semibold">
                        <?= ($activity['start_time'] ?? '') ? e(substr($activity['start_time'], 0, 5) . (!empty($activity['end_time']) ? ' – ' . substr($activity['end_time'], 0, 5) : '')) : '—' ?>
                    </div>
                </div>
                <div class="mb-3">
                    <div class="text-muted small mb-1">Hatırlatma Tarihi</div>
                    <div class="fw-semibold"><?= e(formatDateTR($activity['reminder_date'] ?? null)) ?></div>
                </div>
                <div class="mb-3">
                    <div class="text-muted small mb-1">Tamamlanma</div>
                    <div class="fw-semibold"><?= e(formatDateTR($activity['completed_at'] ?? null)) ?></div>
                </div>
                <div>
                    <div class="text-muted small mb-1">Döngü Süresi</div>
                    <div class="fw-semibold"><?= e(formatActivityDuration($activity['created_at'] ?? null, $activity['completed_at'] ?? null)) ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

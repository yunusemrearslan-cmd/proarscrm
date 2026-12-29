<?php
/**
 * Proars CRM - Aktiviteler Listesi
 */
$pageTitle = 'Aktiviteler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'activities.php';

$canManage = canAccessModule('crm.activities', 'manage');
$pdo = getDBConnection();
$bulkOwners = $canManage
    ? $pdo->query("SELECT id, full_name FROM users WHERE is_active = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC)
    : [];

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));

$total = (int)$pdo->query("SELECT COUNT(*) FROM activities WHERE deleted_at IS NULL")->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// LIMIT/OFFSET are integers built from validated values, not user strings.
$stmt = $pdo->query("
    SELECT a.id, a.activity_type, a.title, a.due_date, a.start_time, a.end_time, a.status,
           a.created_at, a.completed_at,
           u.full_name as user_name
    FROM activities a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.deleted_at IS NULL
    ORDER BY a.due_date ASC, a.id ASC
    LIMIT $perPage OFFSET $offset
");
$activities = $stmt->fetchAll(PDO::FETCH_ASSOC);

$completionStats = $pdo->query("
    SELECT COUNT(*) AS completed_count,
           COALESCE(SUM(CASE WHEN due_date IS NOT NULL THEN 1 ELSE 0 END), 0) AS due_count,
           COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND DATE(completed_at) <= due_date THEN 1 ELSE 0 END), 0) AS on_time_count
    FROM activities
    WHERE deleted_at IS NULL
      AND status = 'completed'
      AND completed_at IS NOT NULL
")->fetch(PDO::FETCH_ASSOC);

$dueCount = (int)($completionStats['due_count'] ?? 0);
$onTimeCount = (int)($completionStats['on_time_count'] ?? 0);
$onTimePct = $dueCount > 0 ? (int)round($onTimeCount / $dueCount * 100) : null;


require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-check2-square me-2"></i>Aktiviteler</h1>
        <div class="page-subtitle">
            Toplam <?= (int)$total ?> aktivite<?= $onTimePct !== null ? ' · Zamanında tamamlama %' . (int)$onTimePct : '' ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($canManage): ?>
        <a href="<?= BASE_URL ?>modules/activities/form.php" class="btn btn-app">
            <i class="bi bi-plus-lg me-1"></i>Yeni Aktivite
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body py-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
        <?php if ($onTimePct !== null): ?>
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-speedometer2 text-primary fs-5"></i>
                <div>
                    <div class="fw-semibold">Zamanında tamamlama</div>
                    <div class="small text-muted"><?= (int)$onTimeCount ?>/<?= (int)$dueCount ?> · teslim tarihi olan</div>
                </div>
            </div>
            <div class="fs-4 fw-bold text-success">%<?= (int)$onTimePct ?></div>
        <?php else: ?>
            <div class="text-muted small">
                <i class="bi bi-info-circle me-1"></i>Zamanında tamamlama için henüz tamamlanma kaydı yok.
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$activities): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-check2-square"></i></div>
                <h5>Aktivite bulunamadı</h5>
                <p>Yeni bir aktivite ekleyerek takibe başlayın.</p>
            </div>
        <?php else: ?>
            <?php if ($canManage): ?>
            <form method="post" action="<?= BASE_URL ?>modules/activities/save.php" id="activitiesBulkForm" class="px-3 py-3 border-bottom d-flex flex-wrap align-items-center gap-2">
                <input type="hidden" name="module" value="activities">
                <input type="hidden" name="action" value="bulk">
                <?= csrfField() ?>
                <label for="bulk_status" class="form-label mb-0 small text-muted">Toplu işlem</label>
                <select name="bulk_status" id="bulk_status" class="form-select form-select-sm w-auto" required>
                    <option value="completed">Tamamla</option>
                    <option value="pending">Bekliyor</option>
                </select>
                <button type="submit" class="btn btn-sm btn-app">
                    <i class="bi bi-check2-all me-1"></i>Seçilenlere uygula
                </button>
                <label for="bulk_user_id" class="form-label mb-0 small text-muted ms-sm-2">Sorumlu</label>
                <select name="bulk_user_id" id="bulk_user_id" class="form-select form-select-sm w-auto" aria-label="Yeni sorumlu">
                    <option value="">Sorumlu seçin</option>
                    <?php foreach ($bulkOwners as $owner): ?>
                        <option value="<?= (int)$owner['id'] ?>"><?= e($owner['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" name="bulk_action" value="reassign" id="activitiesBulkReassign" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-person-check me-1"></i>Sorumlu ata
                </button>
                <label for="bulk_due_date" class="form-label mb-0 small text-muted">Teslim tarihi</label>
                <input type="date" name="bulk_due_date" id="bulk_due_date" class="form-control form-control-sm w-auto" aria-label="Yeni teslim tarihi">
                <button type="submit" name="bulk_action" value="reschedule" id="activitiesBulkReschedule" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-calendar-event me-1"></i>Tarihi güncelle
                </button>
                <button type="submit" name="bulk_action" value="cancel" id="activitiesBulkCancel" class="btn btn-sm btn-outline-danger">
                    <i class="bi bi-x-circle me-1"></i>İptal et ve arşivle
                </button>
                <span id="activitiesSelectionCount" class="small text-muted ms-auto" aria-live="polite">0 seçili</span>
            </form>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-app table-mobile-cards align-middle mb-0">
                    <thead>
                        <tr>
                            <?php if ($canManage): ?>
                            <th class="text-center" style="width: 40px;">
                                <input type="checkbox" id="activitiesSelectAll" class="form-check-input" aria-label="Tümünü seç">
                            </th>
                            <?php endif; ?>
                            <th>Başlık</th>
                            <th>Tür</th>
                            <th>Sorumlu</th>
                            <th>Teslim Tarihi</th>
                            <th>Saat</th>
                            <th>Durum</th>
                            <th>Süre</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($activities as $act): ?>
                        <tr>
                            <?php if ($canManage): ?>
                            <td class="text-center" data-label="Seç">
                                <input type="checkbox" name="ids[]" value="<?= (int)$act['id'] ?>" form="activitiesBulkForm" class="form-check-input activity-select" aria-label="Aktivite seç">
                            </td>
                            <?php endif; ?>
                            <td data-label="Başlık">
                                <a href="<?= BASE_URL ?>modules/activities/detail.php?id=<?= (int)$act['id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= e($act['title'] ?: '—') ?>
                                </a>
                            </td>
                            <td data-label="Tür"><?= e(activityTypeLabel($act['activity_type'] ?? '')) ?></td>
                            <td data-label="Sorumlu"><?= e($act['user_name'] ?: '—') ?></td>
                            <td data-label="Teslim Tarihi" class="text-nowrap">
                                <?= !empty($act['due_date']) ? e(formatDate($act['due_date'])) : '—' ?>
                            </td>
                            <td data-label="Saat" class="text-nowrap">
                                <?= e(activityTimeLabel($act['start_time'] ?? null, $act['end_time'] ?? null)) ?>
                            </td>
                            <td data-label="Durum">
                                <span class="badge badge-status bg-<?= e(activityStatusBadge($act['status'] ?? '')) ?>">
                                    <?= e(activityStatusLabel($act['status'] ?? '')) ?>
                                </span>
                            </td>
                            <td data-label="Süre">
                                <?= e(formatActivityDuration($act['created_at'] ?? null, $act['completed_at'] ?? null)) ?>
                            </td>
                            <td class="text-center text-nowrap cell-actions" data-label="İşlem">
                                <div class="d-inline-flex flex-wrap gap-1 justify-content-center">
                                    <a href="<?= BASE_URL ?>modules/activities/detail.php?id=<?= (int)$act['id'] ?>" class="btn btn-sm btn-outline-info" title="Detay">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    <?php if ($canManage): ?>
                                    <a href="<?= BASE_URL ?>modules/activities/form.php?id=<?= (int)$act['id'] ?>&action=edit" class="btn btn-sm btn-outline-secondary" title="Düzenle">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="small text-muted">Sayfa <?= (int)$page ?> / <?= (int)$totalPages ?> · <?= (int)$total ?> aktivite</span>
            <nav aria-label="Aktivite sayfaları">
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                        <a class="page-link" href="?page=<?= max(1, $page - 1) ?>">Önceki</a>
                    </li>
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                        <a class="page-link" href="?page=<?= (int)$i ?>"><?= (int)$i ?></a>
                    </li>
                    <?php endfor; ?>
                    <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                        <a class="page-link" href="?page=<?= min($totalPages, $page + 1) ?>">Sonraki</a>
                    </li>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php if ($canManage && $activities): ?>
<script>
(function () {
    var form = document.getElementById('activitiesBulkForm');
    var selectAll = document.getElementById('activitiesSelectAll');
    if (!form || !selectAll) {
        return;
    }
    var count = document.getElementById('activitiesSelectionCount');
    var boxes = function () {
        return Array.prototype.slice.call(document.querySelectorAll('.activity-select'));
    };
    var updateSelection = function () {
        var all = boxes();
        var selected = all.filter(function (box) {
            return box.checked;
        });
        if (count) {
            count.textContent = selected.length + ' seçili';
        }
        selectAll.checked = all.length > 0 && selected.length === all.length;
        selectAll.indeterminate = selected.length > 0 && selected.length < all.length;
        return selected;
    };
    selectAll.addEventListener('change', function () {
        boxes().forEach(function (box) {
            box.checked = selectAll.checked;
        });
        updateSelection();
    });
    document.addEventListener('change', function (event) {
        if (!event.target || !event.target.classList || !event.target.classList.contains('activity-select')) {
            return;
        }
        updateSelection();
    });
    form.addEventListener('submit', function (event) {
        var selected = updateSelection();
        if (selected.length === 0) {
            event.preventDefault();
            window.alert('Lütfen en az bir aktivite seçin.');
            return;
        }
        var submitter = event.submitter || null;
        var isCancel = submitter && submitter.name === 'bulk_action' && submitter.value === 'cancel';
        if (isCancel && !window.confirm('Seçilen ' + selected.length + ' aktivite iptal edilip arşivlensin mi?')) {
            event.preventDefault();
        }
    });
    updateSelection();
})();
</script>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

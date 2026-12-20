<?php
/**
 * Proars IT SM - Değişiklik (Change) Listesi
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.changes', 'view');

$pdo = getDBConnection();
$pageTitle = 'Değişiklikler';

$statusFilter = $_GET['status'] ?? 'open';
$typeFilter = $_GET['type'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];
if ($statusFilter === 'open') {
    $where[] = "c.status NOT IN ('done','cancelled')";
} elseif ($statusFilter !== 'all' && array_key_exists($statusFilter, itsmChangeStatuses())) {
    $where[] = "c.status = ?";
    $params[] = $statusFilter;
}
if ($typeFilter !== '' && array_key_exists($typeFilter, itsmChangeTypes())) {
    $where[] = "c.change_type = ?";
    $params[] = $typeFilter;
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(c.change_no LIKE ? OR c.title LIKE ? OR c.description LIKE ?)";
    array_push($params, $like, $like, $like);
}

$sql = "SELECT c.*, u.full_name AS assignee, p.problem_no,
               (SELECT COUNT(*) FROM change_cmdb_items x WHERE x.change_id = c.id) AS ci_count
        FROM changes c
        LEFT JOIN users u ON u.id = c.assigned_user_id
        LEFT JOIN problems p ON p.id = c.problem_id";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(c.status,'implementing','approval','assessment','review','draft','done','cancelled'), c.scheduled_start IS NULL, c.scheduled_start ASC, c.created_at DESC LIMIT 200";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$changes = $stmt->fetchAll();

$statusLabels = itsmChangeStatuses();
$statusBadges = itsmChangeBadges();
$typeLabels = itsmChangeTypes();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-arrow-left-right me-2"></i>Değişiklikler</h1>
        <p class="text-muted mb-0"><?= count($changes) ?> değişiklik kaydı · Planlı değişiklik ve risk takibi</p>
    </div>
    <?php if (canAccessModule('itsm.changes', 'manage')): ?>
    <a href="<?= ITSM_URL ?>change_form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Değişiklik</a>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="statusFilter">Durum</label>
                <select name="status" class="form-select form-select-sm" id="statusFilter">
                    <option value="open" <?= $statusFilter === 'open' ? 'selected' : '' ?>>Açık değişiklikler</option>
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                    <?php foreach ($statusLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="typeFilter">Tür</label>
                <select name="type" class="form-select form-select-sm" id="typeFilter">
                    <option value="">Tümü</option>
                    <?php foreach ($typeLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $typeFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label small" for="q">Ara</label>
                <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Değişiklik no, başlık, açıklama...">
            </div>
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-search me-1"></i> Filtrele</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($changes)): ?>
            <div class="p-5 text-center text-muted">Bu filtreyle değişiklik kaydı bulunamadı.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-app table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Değişiklik</th>
                        <th scope="col">Tür</th>
                        <th scope="col">Risk</th>
                        <th scope="col">Durum</th>
                        <th scope="col">Uygulayıcı</th>
                        <th scope="col" class="text-center">CMDB</th>
                        <th scope="col" class="text-end">Planlanan</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($changes as $c): ?>
                    <tr>
                        <td>
                            <a href="<?= ITSM_URL ?>change_view.php?id=<?= (int)$c['id'] ?>" class="fw-semibold text-decoration-none"><?= e($c['title']) ?></a>
                            <div class="small text-muted"><?= e($c['change_no']) ?><?= !empty($c['problem_no']) ? ' · ' . e($c['problem_no']) : '' ?></div>
                        </td>
                        <td><span class="badge bg-light text-dark"><?= e($typeLabels[$c['change_type']] ?? $c['change_type']) ?></span></td>
                        <td><span class="badge bg-<?= itsmCiCriticalityBadges()[$c['risk']] ?? 'secondary' ?>-subtle text-<?= itsmCiCriticalityBadges()[$c['risk']] ?? 'secondary' ?>-emphasis border border-<?= itsmCiCriticalityBadges()[$c['risk']] ?? 'secondary' ?>-subtle"><?= e(itsmRiskLabels()[$c['risk']] ?? $c['risk']) ?></span></td>
                        <td><span class="badge bg-<?= $statusBadges[$c['status']] ?? 'secondary' ?>"><?= e($statusLabels[$c['status']] ?? $c['status']) ?></span></td>
                        <td class="small"><?= e($c['assignee'] ?? '—') ?></td>
                        <td class="text-center"><?= (int)$c['ci_count'] ?></td>
                        <td class="text-end small text-muted"><?= $c['scheduled_start'] ? formatDate($c['scheduled_start'], 'd.m.Y H:i') : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

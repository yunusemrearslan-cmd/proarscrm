<?php
/**
 * Proars IT SM - Saha Servisi İşleri (liste)
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.field', 'view');

$pdo = getDBConnection();
$pageTitle = 'Saha Servisi';

$statusFilter = $_GET['status'] ?? 'open';
$techFilter = (int)($_GET['tech'] ?? 0);
$dateFrom = $_GET['from'] ?? date('Y-m-d', strtotime('-7 days'));
$dateTo = $_GET['to'] ?? date('Y-m-d', strtotime('+30 days'));

$where = [];
$params = [];

if ($statusFilter === 'open') {
    $where[] = "j.status IN ('planned','en_route','on_site')";
} elseif ($statusFilter !== 'all' && array_key_exists($statusFilter, itsmJobStatuses())) {
    $where[] = 'j.status = ?';
    $params[] = $statusFilter;
}
if ($techFilter > 0) {
    $where[] = 'j.assigned_user_id = ?';
    $params[] = $techFilter;
}
if ($dateFrom !== '') {
    $where[] = 'DATE(COALESCE(j.planned_start, j.created_at)) >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'DATE(COALESCE(j.planned_start, j.created_at)) <= ?';
    $params[] = $dateTo;
}

$sql = "SELECT j.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name AS assignee,
               d.brand AS device_brand, d.model AS device_model, d.serial_no AS device_serial,
               (SELECT COUNT(*) FROM service_forms sf WHERE sf.field_job_id = j.id) form_count
        FROM field_jobs j
        JOIN customers c ON c.id = j.customer_id
        LEFT JOIN users u ON u.id = j.assigned_user_id
        LEFT JOIN customer_devices d ON d.id = j.device_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY j.planned_start ASC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$jobs = $stmt->fetchAll();

$stats = $pdo->query("SELECT
        SUM(status IN ('planned','en_route','on_site')) open_jobs,
        SUM(DATE(planned_start) = CURDATE() AND status IN ('planned','en_route','on_site')) today,
        SUM(status = 'on_site') on_site,
        SUM(status = 'planned' AND planned_start < NOW()) late
    FROM field_jobs")->fetch() ?: [];

$techs = itsmAssignableUsers();
$jobStatuses = itsmJobStatuses();
$jobBadges = itsmJobStatusBadges();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-geo-alt me-2"></i>Saha Servisi</h1>
        <p class="text-muted mb-0">Yerinde destek işleri, teknisyen planı ve servis formları</p>
    </div>
    <?php if (canAccessModule('itsm.field', 'manage')): ?>
    <a href="<?= ITSM_URL ?>job_new.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Saha İşi</a>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Açık iş</div><div class="fs-3 fw-bold"><?= (int)($stats['open_jobs'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Bugün planlanan</div><div class="fs-3 fw-bold"><?= (int)($stats['today'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Şu anda sahada</div><div class="fs-3 fw-bold text-warning"><?= (int)($stats['on_site'] ?? 0) ?></div>
    </div></div></div>
    <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Geciken randevu</div><div class="fs-3 fw-bold <?= (int)($stats['late'] ?? 0) > 0 ? 'text-danger' : '' ?>"><?= (int)($stats['late'] ?? 0) ?></div>
    </div></div></div>
</div>

<div class="card mb-4"><div class="card-body">
    <form method="GET" class="row g-2 align-items-end">
        <div class="col-md-2">
            <label class="form-label small">Durum</label>
            <select name="status" class="form-select form-select-sm">
                <option value="open" <?= $statusFilter === 'open' ? 'selected' : '' ?>>Açık işler</option>
                <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                <?php foreach ($jobStatuses as $key => $label): ?>
                <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small">Teknisyen</label>
            <select name="tech" class="form-select form-select-sm">
                <option value="0">Tümü</option>
                <?php foreach ($techs as $u): ?>
                <option value="<?= (int)$u['id'] ?>" <?= $techFilter === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small">Başlangıç</label>
            <input type="date" name="from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small">Bitiş</label>
            <input type="date" name="to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-md-2 d-grid">
            <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Filtrele</button>
        </div>
    </form>
</div></div>

<div class="card"><div class="card-body p-0">
    <?php if (empty($jobs)): ?>
        <div class="p-5 text-center text-muted">Bu aralıkta saha işi yok.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>İş</th><th>Müşteri</th><th>Cihaz</th><th>Teknisyen</th><th>Planlanan</th><th>Durum</th><th class="text-end">Form</th></tr></thead>
            <tbody>
            <?php foreach ($jobs as $j): ?>
                <tr>
                    <td>
                        <a href="<?= ITSM_URL ?>job.php?id=<?= (int)$j['id'] ?>" class="fw-semibold text-decoration-none"><?= e($j['job_no']) ?></a>
                        <?php if ($j['ticket_id']): ?><div class="small text-muted">Çağrı #<?= (int)$j['ticket_id'] ?></div><?php endif; ?>
                    </td>
                    <td class="small"><?= e(getCustomerDisplayName($j)) ?></td>
                    <td class="small"><?= e(trim(($j['device_brand'] ?? '') . ' ' . ($j['device_model'] ?? ''))) ?: '—' ?>
                        <?php if (!empty($j['device_serial'])): ?><div class="text-muted"><code><?= e($j['device_serial']) ?></code></div><?php endif; ?>
                    </td>
                    <td class="small"><?= e($j['assignee'] ?? '—') ?></td>
                    <td class="small"><?= formatDate($j['planned_start'], 'd.m.Y H:i') ?></td>
                    <td><span class="badge bg-<?= $jobBadges[$j['status']] ?? 'secondary' ?>"><?= e($jobStatuses[$j['status']] ?? $j['status']) ?></span></td>
                    <td class="text-end small"><?= (int)$j['form_count'] > 0 ? '<span class="badge bg-success">' . (int)$j['form_count'] . '</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div></div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

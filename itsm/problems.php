<?php
/**
 * Proars IT SM - Sorun (Problem) Listesi
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.problems', 'view');

$pdo = getDBConnection();
$pageTitle = 'Sorunlar';

$statusFilter = $_GET['status'] ?? 'open';
$priorityFilter = $_GET['priority'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];
if ($statusFilter === 'open') {
    $where[] = "p.status NOT IN ('resolved','closed')";
} elseif ($statusFilter === 'known_error') {
    $where[] = "p.is_known_error = 1 AND p.status NOT IN ('closed')";
} elseif ($statusFilter !== 'all' && array_key_exists($statusFilter, itsmProblemStatuses())) {
    $where[] = "p.status = ?";
    $params[] = $statusFilter;
}
if ($priorityFilter !== '' && array_key_exists($priorityFilter, itsmPriorityLabels())) {
    $where[] = "p.priority = ?";
    $params[] = $priorityFilter;
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(p.problem_no LIKE ? OR p.title LIKE ? OR p.description LIKE ?)";
    array_push($params, $like, $like, $like);
}

$sql = "SELECT p.*, u.full_name AS assignee, c.customer_type, c.company_name, c.first_name, c.last_name,
               (SELECT COUNT(*) FROM problem_tickets pt WHERE pt.problem_id = p.id) AS ticket_count,
               (SELECT COUNT(*) FROM tickets t WHERE t.problem_id = p.id AND t.deleted_at IS NULL) AS direct_ticket_count,
               (SELECT COUNT(*) FROM changes ch WHERE ch.problem_id = p.id) AS change_count
        FROM problems p
        LEFT JOIN users u ON u.id = p.assigned_user_id
        LEFT JOIN customers c ON c.id = p.customer_id";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(p.status,'open','investigating','known_error','resolved','closed'), FIELD(p.priority,'critical','high','normal','low'), p.updated_at DESC LIMIT 200";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$problems = $stmt->fetchAll();

$statusLabels = itsmProblemStatuses();
$statusBadges = itsmProblemBadges();
$priorityLabels = itsmPriorityLabels();
$priorityBadges = itsmPriorityBadges();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-bug me-2"></i>Sorunlar</h1>
        <p class="text-muted mb-0"><?= count($problems) ?> sorun kaydı · Bilinen hatalar ve kök neden takibi</p>
    </div>
    <?php if (canAccessModule('itsm.problems', 'manage')): ?>
    <a href="<?= ITSM_URL ?>problem_form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Sorun</a>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="statusFilter">Durum</label>
                <select name="status" class="form-select form-select-sm" id="statusFilter">
                    <option value="open" <?= $statusFilter === 'open' ? 'selected' : '' ?>>Açık sorunlar</option>
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                    <option value="known_error" <?= $statusFilter === 'known_error' ? 'selected' : '' ?>>Bilinen hatalar</option>
                    <?php foreach ($statusLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="priorityFilter">Öncelik</label>
                <select name="priority" class="form-select form-select-sm" id="priorityFilter">
                    <option value="">Tümü</option>
                    <?php foreach ($priorityLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $priorityFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label small" for="q">Ara</label>
                <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Sorun no, başlık, açıklama...">
            </div>
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-search me-1"></i> Filtrele</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($problems)): ?>
            <div class="p-5 text-center text-muted">Bu filtreyle sorun kaydı bulunamadı.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-app table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Sorun</th>
                        <th scope="col">Durum</th>
                        <th scope="col">Öncelik</th>
                        <th scope="col">Sorumlu</th>
                        <th scope="col" class="text-center">Çağrı</th>
                        <th scope="col" class="text-center">Değişiklik</th>
                        <th scope="col" class="text-end">Güncelleme</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($problems as $p):
                    $ticketsTotal = max((int)$p['ticket_count'], (int)$p['direct_ticket_count']);
                ?>
                    <tr>
                        <td>
                            <a href="<?= ITSM_URL ?>problem_view.php?id=<?= (int)$p['id'] ?>" class="fw-semibold text-decoration-none"><?= e($p['title']) ?></a>
                            <div class="small text-muted">
                                <?= e($p['problem_no']) ?>
                                <?php if (!empty($p['is_known_error'])): ?> · <span class="badge bg-danger">Bilinen Hata</span><?php endif; ?>
                            </div>
                        </td>
                        <td><span class="badge bg-<?= $statusBadges[$p['status']] ?? 'secondary' ?>"><?= e($statusLabels[$p['status']] ?? $p['status']) ?></span></td>
                        <td><span class="badge bg-<?= $priorityBadges[$p['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$p['priority']] ?? $p['priority']) ?></span></td>
                        <td class="small"><?= e($p['assignee'] ?? '—') ?></td>
                        <td class="text-center"><?= $ticketsTotal ?></td>
                        <td class="text-center"><?= (int)$p['change_count'] ?></td>
                        <td class="text-end small text-muted"><?= formatDate($p['updated_at'], 'd.m.Y H:i') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

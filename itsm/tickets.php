<?php
/**
 * Proars IT SM - Çağrı Listesi
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.tickets', 'view');

$pdo = getDBConnection();
$pageTitle = 'Çağrılar';

$showDeleted = (string)($_GET['deleted'] ?? '') === '1';
$statusFilter = $_GET['status'] ?? ($showDeleted ? 'all' : 'open');
$priorityFilter = $_GET['priority'] ?? '';
$assigneeFilter = (int)($_GET['assigned'] ?? 0);
$search = trim($_GET['q'] ?? '');

$where = [$showDeleted ? 't.deleted_at IS NOT NULL' : 't.deleted_at IS NULL'];
$params = [];

if ($statusFilter === 'open') {
    $where[] = "t.status NOT IN ('resolved','closed','cancelled')";
} elseif ($statusFilter !== 'all' && array_key_exists($statusFilter, itsmStatusLabels())) {
    $where[] = "t.status = ?";
    $params[] = $statusFilter;
}

if ($priorityFilter !== '' && array_key_exists($priorityFilter, itsmPriorityLabels())) {
    $where[] = "t.priority = ?";
    $params[] = $priorityFilter;
}

if ($assigneeFilter > 0) {
    $where[] = "t.assigned_user_id = ?";
    $params[] = $assigneeFilter;
}

if ($search !== '') {
    $where[] = "(t.subject LIKE ? OR t.ticket_no LIKE ? OR t.description LIKE ? OR c.company_name LIKE ? OR CONCAT(c.first_name, ' ', c.last_name) LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}

$sql = "SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name AS assignee
        FROM tickets t
        JOIN customers c ON c.id = t.customer_id
        LEFT JOIN users u ON u.id = t.assigned_user_id";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(t.priority, 'critical','high','normal','low'), t.created_at DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tickets = $stmt->fetchAll();

$assignableUsers = itsmAssignableUsers();
$statusLabels = itsmStatusLabels();
$statusBadges = itsmStatusBadges();
$priorityLabels = itsmPriorityLabels();
$priorityBadges = itsmPriorityBadges();
$counts = [];
foreach ($pdo->query("SELECT status, COUNT(*) cnt FROM tickets WHERE deleted_at IS NULL GROUP BY status")->fetchAll() as $row) {
    $counts[$row['status']] = (int)$row['cnt'];
}
$deletedTotal = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE deleted_at IS NOT NULL")->fetchColumn();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-headset me-2"></i>Çağrılar</h1>
        <p class="text-muted mb-0"><?= count($tickets) ?> kayıt listeleniyor<?= $showDeleted ? ' · silinenler' : '' ?></p>
    </div>
    <div class="d-flex gap-2">
        <a href="tickets.php<?= $showDeleted ? '' : '?deleted=1' ?>" class="btn btn-outline-secondary"><i class="bi bi-archive me-1"></i> Silinenler (<?= (int)$deletedTotal ?>)</a>
        <?php if (canAccessModule('itsm.tickets', 'manage') && !$showDeleted): ?>
        <a href="<?= ITSM_URL ?>ticket_new.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Çağrı</a>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <?php if ($showDeleted): ?><input type="hidden" name="deleted" value="1"><?php endif; ?>
            <div class="col-md-3">
                <label class="form-label small" for="statusFilter">Durum</label>
                <select name="status" class="form-select form-select-sm" id="statusFilter">
                    <option value="open" <?= $statusFilter === 'open' ? 'selected' : '' ?>>Açık çağrılar</option>
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                    <?php foreach ($statusLabels as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="priorityFilter">Öncelik</label>
                <select name="priority" class="form-select form-select-sm" id="priorityFilter">
                    <option value="">Tümü</option>
                    <?php foreach ($priorityLabels as $key => $label): ?>
                    <option value="<?= $key ?>" <?= $priorityFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="assigneeFilter">Atanan</label>
                <select name="assigned" class="form-select form-select-sm" id="assigneeFilter">
                    <option value="0">Tümü</option>
                    <?php foreach ($assignableUsers as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= $assigneeFilter === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="q">Ara</label>
                <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Çağrı no, müşteri, konu...">
            </div>
            <div class="col-md-1 d-grid">
                <button class="btn btn-sm btn-primary" type="submit" aria-label="Ara"><i class="bi bi-search"></i></button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($tickets)): ?>
            <div class="p-5 text-center text-muted"><?= $showDeleted ? 'Silinen çağrı yok.' : 'Bu filtreyle çağrı bulunamadı.' ?></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Çağrı</th>
                        <th scope="col">Müşteri</th>
                        <th scope="col">Öncelik</th>
                        <th scope="col">Durum</th>
                        <th scope="col">Atanan</th>
                        <th scope="col">SLA</th>
                        <th scope="col" class="text-end">Tarih</th>
                        <?php if ($showDeleted || canAccessModule('itsm.tickets', 'manage')): ?><th scope="col" class="text-end">İşlem</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($tickets as $t): [$slaLabel, $slaColor] = itsmSlaStateV2($t); ?>
                    <tr>
                        <td>
                            <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$t['id'] ?>" class="fw-semibold text-decoration-none"><?= e($t['subject']) ?></a>
                            <div class="small text-muted"><?= e($t['ticket_no']) ?></div>
                        </td>
                        <td class="small"><?= e(getCustomerDisplayName($t)) ?></td>
                        <td><span class="badge bg-<?= $priorityBadges[$t['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$t['priority']] ?? $t['priority']) ?></span></td>
                        <td><span class="badge bg-<?= $statusBadges[$t['status']] ?? 'secondary' ?>"><?= e($statusLabels[$t['status']] ?? $t['status']) ?></span></td>
                        <td class="small"><?= e($t['assignee'] ?? '—') ?></td>
                        <td><span class="badge bg-<?= $slaColor ?>-subtle text-<?= $slaColor ?>-emphasis border border-<?= $slaColor ?>-subtle"><?= e($slaLabel) ?></span></td>
                        <td class="text-end small text-muted"><?= formatDate($t['created_at'], 'd.m.Y H:i') ?></td>
                        <?php if ($showDeleted || canAccessModule('itsm.tickets', 'manage')): ?>
                        <td class="text-end">
                            <?php if ($showDeleted): ?>
                            <form method="POST" action="restore.php" class="d-inline" onsubmit="return confirm('Bu talep geri yüklenecek. Emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-success" title="Geri Yükle"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </form>
                            <?php elseif (canAccessModule('itsm.tickets', 'manage')): ?>
                            <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu talep silinecek. Silinenler listesinden geri yükleyebilirsiniz. Emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                            </form>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

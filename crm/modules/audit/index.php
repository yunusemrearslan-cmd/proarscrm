<?php
/**
 * Proars CRM - Yetki & Denetim İzi · Kayıtlar
 */
$pageTitle = 'Yetki & Denetim İzi';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';

$pdo = getDBConnection();
$actionLabels = auditActionLabels();

$filters = [
    'user_id' => (int)($_GET['user_id'] ?? 0),
    'module_key' => trim((string)($_GET['module_key'] ?? '')),
    'action' => trim((string)($_GET['action'] ?? '')),
    'table_name' => trim((string)($_GET['table_name'] ?? '')),
    'q' => trim((string)($_GET['q'] ?? '')),
    'date_from' => trim((string)($_GET['date_from'] ?? '')),
    'date_to' => trim((string)($_GET['date_to'] ?? '')),
];
$page = max(1, (int)($_GET['page'] ?? 1));

$where = [];
$params = [];

if ($filters['user_id'] > 0) {
    $where[] = 'a.user_id = ?';
    $params[] = $filters['user_id'];
}
if ($filters['module_key'] !== '') {
    $where[] = 'a.module_key = ?';
    $params[] = $filters['module_key'];
}
if ($filters['action'] !== '' && array_key_exists($filters['action'], $actionLabels)) {
    $where[] = 'a.action = ?';
    $params[] = $filters['action'];
}
if ($filters['table_name'] !== '') {
    $where[] = 'a.table_name = ?';
    $params[] = $filters['table_name'];
}
if ($filters['q'] !== '') {
    $where[] = '(a.new_values LIKE ? OR a.old_values LIKE ? OR a.table_name LIKE ?)';
    $like = '%' . $filters['q'] . '%';
    array_push($params, $like, $like, $like);
}
if ($filters['date_from'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['date_from'])) {
    $where[] = 'a.created_at >= ?';
    $params[] = $filters['date_from'] . ' 00:00:00';
}
if ($filters['date_to'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['date_to'])) {
    $where[] = 'a.created_at <= ?';
    $params[] = $filters['date_to'] . ' 23:59:59';
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare('SELECT COUNT(*) FROM audit_log a' . $whereSql);
$stmt->execute($params);
$pagination = paginate((int)$stmt->fetchColumn(), 25, $page);

$stmt = $pdo->prepare("SELECT a.*, u.full_name AS user_name, u.username
                       FROM audit_log a
                       LEFT JOIN users u ON u.id = a.user_id" . $whereSql . '
                       ORDER BY a.id DESC
                       LIMIT ' . (int)$pagination['per_page'] . ' OFFSET ' . (int)$pagination['offset']);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$users = $pdo->query('SELECT id, full_name, username FROM users ORDER BY full_name')->fetchAll();
$modules = appModules();
$tables = $pdo->query('SELECT table_name, COUNT(*) c FROM audit_log GROUP BY table_name ORDER BY c DESC LIMIT 30')->fetchAll();

$queryString = static function (array $overrides = []) use ($filters): string {
    $base = array_filter(array_merge($filters, ['user_id' => $filters['user_id'] ?: null]), static fn($v) => $v !== '' && $v !== null);
    $query = array_merge($base, $overrides);

    return $query ? '?' . http_build_query($query) : '';
};

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-shield-check me-2"></i>Yetki &amp; Denetim İzi</h1>
        <p class="text-muted mb-0">Kim, hangi modülde, hangi kaydı, hangi IP'den değiştirdi?</p>
    </div>
    <a href="<?= BASE_URL ?>modules/audit/permissions.php" class="btn btn-outline-secondary">
        <i class="bi bi-diagram-3 me-1"></i>Yetki Matrisi
    </a>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small">Kullanıcı</label>
                <select name="user_id" class="form-select form-select-sm">
                    <option value="0">Tümü</option>
                    <?php foreach ($users as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $filters['user_id'] === (int)$u['id'] ? 'selected' : '' ?>>
                            <?= e($u['full_name']) ?> (@<?= e($u['username']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small">Modül</label>
                <select name="module_key" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($modules as $key => $module): ?>
                        <option value="<?= e($key) ?>" <?= $filters['module_key'] === $key ? 'selected' : '' ?>><?= e($module['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">İşlem</label>
                <select name="action" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($actionLabels as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $filters['action'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Tablo</label>
                <select name="table_name" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($tables as $t): ?>
                        <option value="<?= e($t['table_name']) ?>" <?= $filters['table_name'] === $t['table_name'] ? 'selected' : '' ?>><?= e($t['table_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Ara</label>
                <input type="text" class="form-control form-control-sm" name="q" value="<?= e($filters['q']) ?>" placeholder="Değer içinde">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Başlangıç</label>
                <input type="date" class="form-control form-control-sm" name="date_from" value="<?= e($filters['date_from']) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Bitiş</label>
                <input type="date" class="form-control form-control-sm" name="date_to" value="<?= e($filters['date_to']) ?>">
            </div>
            <div class="col-md-6 d-flex gap-2">
                <button type="submit" class="btn btn-sm btn-app"><i class="bi bi-funnel me-1"></i>Filtrele</button>
                <a href="index.php" class="btn btn-sm btn-outline-secondary">Temizle</a>
                <span class="ms-auto small text-muted align-self-center"><?= number_format($pagination['total_records'], 0, ',', '.') ?> kayıt</span>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$rows): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-clock-history display-5 d-block mb-2 opacity-50"></i>
                Bu filtrelerle denetim kaydı bulunamadı.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th style="width:150px;">Zaman</th>
                            <th>Kullanıcı</th>
                            <th>Modül</th>
                            <th>İşlem</th>
                            <th>Kayıt</th>
                            <th>IP</th>
                            <th style="width:40px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td class="small text-nowrap"><?= formatDate($row['created_at'], 'd.m.Y H:i:s') ?></td>
                            <td class="small">
                                <?php if ($row['user_id']): ?>
                                    <strong><?= e($row['user_name'] ?? 'Silinmiş kullanıcı') ?></strong>
                                    <?php if ($row['username']): ?><div class="text-muted">@<?= e($row['username']) ?></div><?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted">Sistem</span>
                                <?php endif; ?>
                            </td>
                            <td class="small"><?= e(auditModuleLabel($row['module_key'])) ?></td>
                            <td>
                                <span class="badge bg-<?= e(auditActionBadge((string)$row['action'])) ?>">
                                    <?= e($actionLabels[$row['action']] ?? $row['action']) ?>
                                </span>
                            </td>
                            <td class="small">
                                <code><?= e($row['table_name']) ?></code>
                                <?php if ((int)$row['record_id'] > 0): ?>#<?= (int)$row['record_id'] ?><?php endif; ?>
                            </td>
                            <td class="small text-muted text-nowrap"><?= e($row['ip_address'] ?? '-') ?></td>
                            <td>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#auditDetail<?= (int)$row['id'] ?>" aria-expanded="false" title="Detay">
                                    <i class="bi bi-chevron-down"></i>
                                </button>
                                <button class="btn btn-sm btn-outline-primary revert-btn" type="button"
                                    data-id="<?= (int)$row['id'] ?>"
                                    data-table="<?= e($row['table_name']) ?>"
                                    data-record="<?= (int)$row['record_id'] ?>"
                                    data-old="<?= json_encode(auditDecode($row['old_values'])) ?>"
                                    title="Kayıt geri yükle"><i class="bi bi-arrow-counter-clockwise"></i> Geri Yükle


                            </td>
                        </tr>
                        <tr class="collapse" id="auditDetail<?= (int)$row['id'] ?>">
                            <td colspan="7" class="bg-light">
                                <div class="row g-3 small">
                                    <div class="col-md-6">
                                        <div class="fw-semibold mb-1">Yeni değerler</div>
                                        <?php $new = auditDecode($row['new_values']); ?>
                                        <?php if ($new): ?>
                                            <table class="table table-sm table-borderless mb-0">
                                                <?php foreach ($new as $key => $value): ?>
                                                    <tr>
                                                        <td class="text-muted" style="width:38%;"><?= e((string)$key) ?></td>
                                                        <td><code><?= e(is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE)) ?></code></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </table>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="fw-semibold mb-1">Önceki değerler</div>
                                        <?php $old = auditDecode($row['old_values']); ?>
                                        <?php if ($old): ?>
                                            <table class="table table-sm table-borderless mb-0">
                                                <?php foreach ($old as $key => $value): ?>
                                                    <tr>
                                                        <td class="text-muted" style="width:38%;"><?= e((string)$key) ?></td>
                                                        <td><code><?= e(is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE)) ?></code></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </table>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-12 text-muted">
                                        Tarayıcı: <?= e($row['user_agent'] ?? '-') ?>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="card-footer">
            <nav>
                <ul class="pagination pagination-sm mb-0 justify-content-center">
                    <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                        <?php if ($i === 1 || $i === $pagination['total_pages'] || abs($i - $pagination['current_page']) <= 2): ?>
                            <li class="page-item <?= $i === $pagination['current_page'] ? 'active' : '' ?>">
                                <a class="page-link" href="index.php<?= e($queryString(['page' => $i])) ?>"><?= $i ?></a>
                            </li>
                        <?php elseif (abs($i - $pagination['current_page']) === 3): ?>
                            <li class="page-item disabled"><span class="page-link">…</span></li>
                        <?php endif; ?>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

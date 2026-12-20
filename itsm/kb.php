<?php
/**
 * Proars IT SM - Bilgi Bankası Listesi
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.knowledge', 'view');

$pdo = getDBConnection();
$pageTitle = 'Bilgi Bankası';

$statusFilter = $_GET['status'] ?? 'published';
$scopeFilter = $_GET['scope'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];
if ($statusFilter === 'all') {
    // tümü
} elseif ($statusFilter !== '' && array_key_exists($statusFilter, itsmKbStatuses())) {
    $where[] = "a.status = ?";
    $params[] = $statusFilter;
}
if ($scopeFilter !== '' && array_key_exists($scopeFilter, itsmKbScopes())) {
    $where[] = "a.module_scope = ?";
    $params[] = $scopeFilter;
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(a.article_no LIKE ? OR a.title LIKE ? OR a.summary LIKE ? OR a.content LIKE ? OR a.tags LIKE ? OR a.category LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like);
}
$sql = "SELECT a.*, u.full_name AS author FROM kb_articles a LEFT JOIN users u ON u.id = a.author_id";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(a.status,'published','review','draft','archived'), a.updated_at DESC LIMIT 200";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$articles = $stmt->fetchAll();

$statusLabels = itsmKbStatuses();
$statusBadges = itsmKbBadges();
$scopes = itsmKbScopes();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-journal-bookmark me-2"></i>Bilgi Bankası</h1>
        <p class="text-muted mb-0"><?= count($articles) ?> makale · Çözüm ve bilinen hata dokümantasyonu</p>
    </div>
    <?php if (canAccessModule('itsm.knowledge', 'manage')): ?>
    <a href="<?= ITSM_URL ?>kb_form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Makale</a>
    <?php endif; ?>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small" for="statusFilter">Durum</label>
                <select name="status" id="statusFilter" class="form-select form-select-sm">
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Tümü</option>
                    <?php foreach ($statusLabels as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="scopeFilter">Kapsam</label>
                <select name="scope" id="scopeFilter" class="form-select form-select-sm">
                    <option value="">Tümü</option>
                    <?php foreach ($scopes as $k => $l): ?>
                    <option value="<?= $k ?>" <?= $scopeFilter === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label small" for="q">Ara</label>
                <input type="text" name="q" id="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Başlık, içerik, etiket, kategori...">
            </div>
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-search me-1"></i> Filtrele</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($articles)): ?>
            <div class="p-5 text-center text-muted">Bu filtreyle makale bulunamadı.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-app table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Makale</th>
                        <th scope="col">Kategori</th>
                        <th scope="col">Kapsam</th>
                        <th scope="col">Durum</th>
                        <th scope="col" class="text-center">Görüntülenme</th>
                        <th scope="col" class="text-end">Güncelleme</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($articles as $a): ?>
                    <tr>
                        <td>
                            <a href="<?= ITSM_URL ?>kb_view.php?id=<?= (int)$a['id'] ?>" class="fw-semibold text-decoration-none"><?= e($a['title']) ?></a>
                            <div class="small text-muted"><?= e($a['article_no']) ?><?= !empty($a['tags']) ? ' · ' . e($a['tags']) : '' ?></div>
                        </td>
                        <td class="small"><?= e($a['category'] ?: '—') ?></td>
                        <td class="small"><?= e($scopes[$a['module_scope']] ?? $a['module_scope']) ?></td>
                        <td><span class="badge bg-<?= $statusBadges[$a['status']] ?? 'secondary' ?>"><?= e($statusLabels[$a['status']] ?? $a['status']) ?></span></td>
                        <td class="text-center"><?= (int)$a['view_count'] ?></td>
                        <td class="text-end small text-muted"><?= formatDate($a['updated_at'], 'd.m.Y H:i') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

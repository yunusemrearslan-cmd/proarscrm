<?php
/**
 * Proars CRM - Belgelerim Listesi
 */
$pageTitle = 'Belgelerim';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

$search = trim($_GET['q'] ?? '');
$where = "WHERE 1=1";
$params = [];

if ($search) {
    $where .= " AND (title LIKE ? OR description LIKE ? OR file_name LIKE ?)";
    $s = "%{$search}%";
    $params = [$s, $s, $s];
}

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM documents $where");
$stmt->execute($params);
$totalRecords = $stmt->fetch()['cnt'];

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, 20, $page);

$stmt = $pdo->prepare("SELECT * FROM documents $where ORDER BY created_at DESC LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$documents = $stmt->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark me-2"></i>Belgelerim</h1>
        <div class="page-subtitle">Toplam <?= $totalRecords ?> belge</div>
    </div>
    <a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Belge</a>
</div>

<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <div class="col-md-8">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Belge başlığı, açıklama ile arayın...">
                </div>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-app flex-fill">Ara</button>
                <?php if ($search): ?><a href="index.php" class="btn btn-outline-secondary">Temizle</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($documents)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-file-earmark"></i></div>
                <h5>Belge bulunamadı</h5>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-app mb-0">
                    <thead>
                        <tr>
                            <th>Başlık</th>
                            <th>Açıklama</th>
                            <th>Dosya Adı</th>
                            <th>Eklenme Tarihi</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $doc): ?>
                        <tr>
                            <td><strong><?= e($doc['title']) ?></strong></td>
                            <td><span class="text-muted"><?= e(mb_strimwidth($doc['description'], 0, 50, '...')) ?></span></td>
                            <td><code><?= e($doc['file_name']) ?></code></td>
                            <td><?= date('d.m.Y H:i', strtotime($doc['created_at'])) ?></td>
                            <td class="text-center">
                                <a href="<?= BASE_URL ?>download.php?type=document&id=<?= (int)$doc['id'] ?>" target="_blank" class="btn btn-sm btn-outline-primary me-1" title="Görüntüle"><i class="bi bi-eye"></i></a>
                                <a href="form.php?id=<?= $doc['id'] ?>" class="btn btn-sm btn-outline-secondary me-1" title="Düzenle"><i class="bi bi-pencil"></i></a>
                                <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu belgeyi silmek istediğinize emin misiniz?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= $doc['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                            </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pagination['total_pages'] > 1): ?>
            <div class="d-flex justify-content-center py-3">
                <nav>
                    <ul class="pagination pagination-sm mb-0">
                        <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                        <li class="page-item <?= $i === $pagination['current_page'] ? 'active' : '' ?>">
                            <a class="page-link" href="?page=<?= $i ?><?= $search ? '&q=' . urlencode($search) : '' ?>"><?= $i ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

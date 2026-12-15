<?php
/**
 * Proars CRM - Önsayfalar Yönetimi
 */
$pageTitle = 'Önsayfalar';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (($_SESSION['user_role'] ?? '') !== 'admin') {
    setFlashMessage('Bu sayfaya erişim yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'dashboard.php');
}

$pdo = getDBConnection();

// Silme işlemi (yalnızca POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/frontpages.php');
    }
    $id = (int) $_POST['delete_id'];
    $stmt = $pdo->prepare("DELETE FROM frontpages WHERE id = ?");
    $stmt->execute([$id]);
    setFlashMessage('Önsayfa silindi.', 'success');
    redirect(BASE_URL . 'modules/settings/frontpages.php');
}

// Ekleme / Güncelleme
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/frontpages.php');
    }

    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $is_default = isset($_POST['is_default']) ? 1 : 0;
    $sort_order = intval($_POST['sort_order'] ?? 0);
    $edit_id = intval($_POST['edit_id'] ?? 0);

    if (empty($title)) {
        setFlashMessage('Önsayfa başlığı gereklidir.', 'danger');
    } else {
        if ($is_default) {
            $pdo->exec("UPDATE frontpages SET is_default = 0");
        }

        if ($edit_id > 0) {
            $stmt = $pdo->prepare("UPDATE frontpages SET title = ?, content = ?, is_active = ?, is_default = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$title, $content, $is_active, $is_default, $sort_order, $edit_id]);
            setFlashMessage('Önsayfa güncellendi.', 'success');
        } else {
            $stmt = $pdo->prepare("INSERT INTO frontpages (title, content, is_active, is_default, sort_order) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$title, $content, $is_active, $is_default, $sort_order]);
            setFlashMessage('Yeni önsayfa eklendi.', 'success');
        }
    }
    redirect(BASE_URL . 'modules/settings/frontpages.php');
}

$frontpages = $pdo->query("SELECT * FROM frontpages ORDER BY sort_order ASC, id DESC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-font me-2"></i>Önsayfalar</h1>
        <div class="page-subtitle">Tekliflerde kullanılabilecek kapak sayfalarını (önsayfaları) yönetin</div>
    </div>
    <button class="btn btn-app" data-bs-toggle="modal" data-bs-target="#frontpageModal" onclick="resetFrontpageForm()">
        <i class="bi bi-plus-lg me-1"></i> Yeni Önsayfa Ekle
    </button>
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-app mb-0">
                <thead>
                    <tr>
                        <th style="width: 80px;">Sıra</th>
                        <th>Başlık</th>
                        <th>İçerik</th>
                        <th style="width: 100px;">Durum</th>
                        <th class="text-center" style="width: 120px;">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($frontpages)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">Kayıt bulunamadı</td></tr>
                    <?php else: ?>
                        <?php foreach ($frontpages as $frontpage): ?>
                        <tr>
                            <td><?= $frontpage['sort_order'] ?></td>
                            <td><strong><?= e($frontpage['title']) ?></strong></td>
                            <td>
                                <div class="text-truncate" style="max-width: 300px;" title="<?= e($frontpage['content']) ?>">
                                    <?= nl2br(e($frontpage['content'])) ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($frontpage['is_active']): ?>
                                    <span class="badge bg-success badge-status">Aktif</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary badge-status">Pasif</span>
                                <?php endif; ?>
                                <?php if ($frontpage['is_default']): ?>
                                    <span class="badge bg-primary ms-1">Varsayılan</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <button class="btn btn-sm btn-outline-secondary me-1" onclick="editFrontpage(<?= htmlspecialchars(json_encode($frontpage)) ?>)">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu önsayfayı silmek istediğinize emin misiniz?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="delete_id" value="<?= $frontpage['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="frontpageModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="edit_id" id="editId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title" id="frontpageModalTitle"><i class="bi bi-plus-lg me-2"></i>Yeni Önsayfa</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Başlık <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="title" id="frontpageTitle" required placeholder="Örn: Kurumsal Tanıtım">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">İçerik</label>
                        <textarea class="form-control" name="content" id="frontpageContent" rows="15" placeholder="Önsayfa metnini buraya yazın..."></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Sıra No</label>
                            <input type="number" class="form-control" name="sort_order" id="frontpageSort" value="0">
                        </div>
                        <div class="col-md-6 mb-3 d-flex align-items-end gap-3">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="frontpageActive" checked>
                                <label class="form-check-label" for="frontpageActive">Aktif</label>
                            </div>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="is_default" id="frontpageDefault">
                                <label class="form-check-label" for="frontpageDefault">Varsayılan</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">İptal</button>
                    <button type="submit" class="btn btn-app">Kaydet</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$pageScripts = <<<'JS'
<script>
function editFrontpage(frontpage) {
    document.getElementById('editId').value = frontpage.id;
    document.getElementById('frontpageTitle').value = frontpage.title;
    document.getElementById('frontpageContent').value = frontpage.content;
    document.getElementById('frontpageSort').value = frontpage.sort_order;
    document.getElementById('frontpageActive').checked = frontpage.is_active == 1;
    document.getElementById('frontpageDefault').checked = frontpage.is_default == 1;
    document.getElementById('frontpageModalTitle').innerHTML = '<i class="bi bi-pencil me-2"></i>Önsayfa Düzenle';
    new bootstrap.Modal(document.getElementById('frontpageModal')).show();
}
function resetFrontpageForm() {
    document.getElementById('editId').value = 0;
    document.getElementById('frontpageTitle').value = '';
    document.getElementById('frontpageContent').value = '';
    document.getElementById('frontpageSort').value = 0;
    document.getElementById('frontpageActive').checked = true;
    document.getElementById('frontpageDefault').checked = false;
    document.getElementById('frontpageModalTitle').innerHTML = '<i class="bi bi-plus-lg me-2"></i>Yeni Önsayfa Ekle';
}
</script>
JS;

require_once INCLUDES_PATH . 'footer.php';
?>

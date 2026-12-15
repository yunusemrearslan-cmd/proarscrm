<?php
/**
 * Proars CRM - Dipnotlar Yönetimi
 */
$pageTitle = 'Dipnotlar';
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
        redirect(BASE_URL . 'modules/settings/footnotes.php');
    }
    $id = (int) $_POST['delete_id'];
    $stmt = $pdo->prepare("DELETE FROM footnotes WHERE id = ?");
    $stmt->execute([$id]);
    setFlashMessage('Dipnot silindi.', 'success');
    redirect(BASE_URL . 'modules/settings/footnotes.php');
}

// Ekleme / Güncelleme
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/settings/footnotes.php');
    }

    $title = trim($_POST['title'] ?? '');
    $content = trim($_POST['content'] ?? '');
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    $sort_order = intval($_POST['sort_order'] ?? 0);
    $edit_id = intval($_POST['edit_id'] ?? 0);

    if (empty($title)) {
        setFlashMessage('Dipnot başlığı gereklidir.', 'danger');
    } else {
        if ($edit_id > 0) {
            $stmt = $pdo->prepare("UPDATE footnotes SET title = ?, content = ?, is_active = ?, sort_order = ? WHERE id = ?");
            $stmt->execute([$title, $content, $is_active, $sort_order, $edit_id]);
            setFlashMessage('Dipnot güncellendi.', 'success');
        } else {
            $stmt = $pdo->prepare("INSERT INTO footnotes (title, content, is_active, sort_order) VALUES (?, ?, ?, ?)");
            $stmt->execute([$title, $content, $is_active, $sort_order]);
            setFlashMessage('Yeni dipnot eklendi.', 'success');
        }
    }
    redirect(BASE_URL . 'modules/settings/footnotes.php');
}

$footnotes = $pdo->query("SELECT * FROM footnotes ORDER BY sort_order ASC, id DESC")->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-card-text me-2"></i>Dipnotlar</h1>
        <div class="page-subtitle">Tekliflerde kullanılabilecek hazır dipnotları yönetin</div>
    </div>
    <button class="btn btn-app" data-bs-toggle="modal" data-bs-target="#footnoteModal" onclick="resetFootnoteForm()">
        <i class="bi bi-plus-lg me-1"></i> Yeni Dipnot Ekle
    </button>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($footnotes)): ?>
            <div class="text-center text-muted py-4">Kayıt bulunamadı</div>
        <?php else: ?>
            <ul class="list-clean">
                <?php foreach ($footnotes as $footnote): ?>
                <?php $excerpt = mb_substr(trim($footnote['content'] ?? ''), 0, 120, 'UTF-8'); ?>
                <li class="list-row flex-wrap">
                    <span class="avatar-soft"><i class="bi bi-card-text"></i></span>
                    <div class="list-main" style="min-width: 220px;">
                        <div class="list-title"><strong><?= e($footnote['title']) ?></strong></div>
                        <div class="list-meta text-truncate" title="<?= e($footnote['content']) ?>">Sıra: <?= (int)$footnote['sort_order'] ?> · <?= e($excerpt !== '' ? $excerpt : '—') ?><?= mb_strlen(trim($footnote['content'] ?? ''), 'UTF-8') > 120 ? '…' : '' ?></div>
                    </div>
                    <?php if ($footnote['is_active']): ?>
                        <span class="chip" style="background:#ecfdf5;color:#047857;border-color:rgba(5,150,105,0.16);">Aktif</span>
                    <?php else: ?>
                        <span class="chip muted">Pasif</span>
                    <?php endif; ?>
                    <div class="btn-group btn-group-sm ms-auto">
                        <button class="btn btn-outline-secondary" title="Düzenle" onclick="editFootnote(<?= htmlspecialchars(json_encode($footnote)) ?>)">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Bu dipnotu silmek istediğinize emin misiniz?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="delete_id" value="<?= $footnote['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<!-- Modal -->
<div class="modal fade" id="footnoteModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="edit_id" id="editId" value="0">
                <div class="modal-header">
                    <h5 class="modal-title" id="footnoteModalTitle"><i class="bi bi-plus-lg me-2"></i>Yeni Dipnot</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Başlık <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="title" id="footnoteTitle" required placeholder="Örn: Banka Hesap Bilgileri">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">İçerik</label>
                        <textarea class="form-control" name="content" id="footnoteContent" rows="5" placeholder="Dipnot metnini buraya yazın..."></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Sıra No</label>
                            <input type="number" class="form-control" name="sort_order" id="footnoteSort" value="0">
                        </div>
                        <div class="col-md-6 mb-3 d-flex align-items-end">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" name="is_active" id="footnoteActive" checked>
                                <label class="form-check-label" for="footnoteActive">Aktif</label>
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
function editFootnote(footnote) {
    document.getElementById('editId').value = footnote.id;
    document.getElementById('footnoteTitle').value = footnote.title;
    document.getElementById('footnoteContent').value = footnote.content;
    document.getElementById('footnoteSort').value = footnote.sort_order;
    document.getElementById('footnoteActive').checked = footnote.is_active == 1;
    document.getElementById('footnoteModalTitle').innerHTML = '<i class="bi bi-pencil me-2"></i>Dipnot Düzenle';
    new bootstrap.Modal(document.getElementById('footnoteModal')).show();
}
function resetFootnoteForm() {
    document.getElementById('editId').value = 0;
    document.getElementById('footnoteTitle').value = '';
    document.getElementById('footnoteContent').value = '';
    document.getElementById('footnoteSort').value = 0;
    document.getElementById('footnoteActive').checked = true;
    document.getElementById('footnoteModalTitle').innerHTML = '<i class="bi bi-plus-lg me-2"></i>Yeni Dipnot Ekle';
}
</script>
JS;

require_once INCLUDES_PATH . 'footer.php';
?>

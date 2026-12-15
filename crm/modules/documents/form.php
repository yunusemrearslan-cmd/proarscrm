<?php
/**
 * Proars CRM - Belge Ekle/Düzenle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$document = null;
$pageTitle = 'Yeni Belge';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM documents WHERE id = ?");
    $stmt->execute([$editId]);
    $document = $stmt->fetch();
    if (!$document) {
        setFlashMessage('Belge bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/documents/index.php');
    }
    $pageTitle = 'Belge Düzenle';
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <form method="POST" action="save.php" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $editId ?>">

            <div class="card">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Belge Bilgileri</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label">Belge Başlığı <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="title" value="<?= e($document['title'] ?? '') ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Açıklama</label>
                            <textarea class="form-control" name="description" rows="4"><?= e($document['description'] ?? '') ?></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label">Belge Dosyası <?= !$document ? '<span class="text-danger">*</span>' : '' ?></label>
                            <?php if ($document && $document['file_name']): ?>
                                <div class="mb-2">
                                    <span class="badge bg-primary">Mevcut Dosya: <?= e($document['file_name']) ?></span>
                                    <a href="<?= BASE_URL ?>download.php?type=document&id=<?= (int)$document['id'] ?>" target="_blank" class="btn btn-sm btn-outline-secondary ms-2">Görüntüle</a>
                                </div>
                            <?php endif; ?>
                            <input type="file" class="form-control" name="document_file" accept=".pdf,.doc,.docx,.xls,.xlsx" <?= !$document ? 'required' : '' ?>>
                            <div class="form-text">PDF, Word (.doc, .docx) veya Excel (.xls, .xlsx) dosyaları yüklenebilir. Mevcut dosyayı değiştirmek istemiyorsanız boş bırakın.</div>
                        </div>
                    </div>
                </div>
                <div class="card-footer text-end">
                    <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
                    <button type="submit" class="btn btn-app"><i class="bi bi-check-lg me-2"></i>Kaydet</button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

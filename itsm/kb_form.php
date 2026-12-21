<?php
/**
 * Proars IT SM - Bilgi Bankası Makalesi Oluştur / Düzenle
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.knowledge', 'manage');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$article = null;
if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM kb_articles WHERE id = ?");
    $st->execute([$id]);
    $article = $st->fetch();
    if (!$article) {
        setFlashMessage('Makale bulunamadı.', 'danger');
        redirect(ITSM_URL . 'kb.php');
    }
}
$form = [
    'title' => $article['title'] ?? ($_GET['title'] ?? ''),
    'summary' => $article['summary'] ?? '',
    'content' => $article['content'] ?? '',
    'category' => $article['category'] ?? '',
    'tags' => $article['tags'] ?? '',
    'status' => $article['status'] ?? 'draft',
    'visibility' => $article['visibility'] ?? 'internal',
    'module_scope' => $article['module_scope'] ?? 'general',
];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $errors[] = 'Güvenlik doğrulaması başarısız. Lütfen tekrar deneyin.';
    }
    foreach (['title', 'summary', 'content', 'category', 'tags'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    foreach (['status', 'visibility', 'module_scope'] as $f) {
        $form[$f] = (string)($_POST[$f] ?? '');
    }
    if ($form['title'] === '') {
        $errors[] = 'Başlık zorunludur.';
    }
    if (!array_key_exists($form['status'], itsmKbStatuses())) {
        $form['status'] = 'draft';
    }
    if (!in_array($form['visibility'], ['internal', 'public'], true)) {
        $form['visibility'] = 'internal';
    }
    if (!array_key_exists($form['module_scope'], itsmKbScopes())) {
        $form['module_scope'] = 'general';
    }
    if (empty($errors)) {
        if ($article) {
            $pdo->prepare("UPDATE kb_articles SET title=?, summary=?, content=?, category=?, tags=?, status=?, visibility=?, module_scope=?,
                                  published_at = CASE WHEN ? = 'published' THEN COALESCE(published_at, NOW()) ELSE published_at END
                            WHERE id = ?")
                ->execute([
                    $form['title'], $form['summary'] ?: null, $form['content'] ?: null, $form['category'] ?: null, $form['tags'] ?: null,
                    $form['status'], $form['visibility'], $form['module_scope'], $form['status'], $id,
                ]);
            setFlashMessage('Makale güncellendi.', 'success');
            auditLog('itsm.knowledge', 'kb_articles', $id, 'update');
            redirect(ITSM_URL . 'kb_view.php?id=' . $id);
        }
        $no = itsmNextModuleNo('kb_articles', 'KB');
        $pdo->prepare("INSERT INTO kb_articles (article_no, title, summary, content, category, tags, status, visibility, module_scope, author_id, published_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ? = 'published' THEN NOW() ELSE NULL END)")
            ->execute([
                $no, $form['title'], $form['summary'] ?: null, $form['content'] ?: null, $form['category'] ?: null, $form['tags'] ?: null,
                $form['status'], $form['visibility'], $form['module_scope'], (int)$_SESSION['user_id'], $form['status'],
            ]);
        setFlashMessage('Makale oluşturuldu: ' . $no, 'success');
        auditLog('itsm.knowledge', 'kb_articles', (int)$pdo->lastInsertId(), 'create');
        redirect(ITSM_URL . 'kb_view.php?id=' . (int)$pdo->lastInsertId());
    }
}

$pageTitle = $article ? 'Makaleyi Düzenle · ' . $article['article_no'] : 'Yeni Makale';
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-journal-plus me-2"></i><?= $article ? 'Makaleyi Düzenle' : 'Yeni Makale' ?></h1>
        <p class="text-muted mb-0"><?= $article ? e($article['article_no']) : 'Çözüm adımlarını ve bilinen hataları belgeleyin' ?></p>
    </div>
    <a href="<?= $article ? ITSM_URL . 'kb_view.php?id=' . (int)$article['id'] : ITSM_URL . 'kb.php' ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="POST" class="row g-4">
    <?= csrfField() ?>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-journal-text me-2"></i>Makale İçeriği</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="title">Başlık <span class="text-danger">*</span></label>
                    <input type="text" name="title" id="title" class="form-control" maxlength="255" value="<?= e($form['title']) ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="summary">Kısa özet</label>
                    <textarea name="summary" id="summary" class="form-control" rows="2" maxlength="500"><?= e($form['summary']) ?></textarea>
                </div>
                <div class="mb-0">
                    <label class="form-label" for="content">İçerik / çözüm adımları</label>
                    <textarea name="content" id="content" class="form-control" rows="14" placeholder="1. Adım...&#10;2. Adım..."><?= e($form['content']) ?></textarea>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-sliders me-2"></i>Yayın Ayarları</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="status">Durum</label>
                    <select name="status" id="status" class="form-select">
                        <?php foreach (itsmKbStatuses() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="module_scope">Kapsam</label>
                    <select name="module_scope" id="module_scope" class="form-select">
                        <?php foreach (itsmKbScopes() as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $form['module_scope'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="visibility">Görünürlük</label>
                    <select name="visibility" id="visibility" class="form-select">
                        <option value="internal" <?= $form['visibility'] === 'internal' ? 'selected' : '' ?>>İç kullanım</option>
                        <option value="public" <?= $form['visibility'] === 'public' ? 'selected' : '' ?>>Müşteriye açık</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="category">Kategori</label>
                    <input type="text" name="category" id="category" class="form-control" value="<?= e($form['category']) ?>" placeholder="Ağ, E-posta, Yazıcı...">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="tags">Etiketler</label>
                    <input type="text" name="tags" id="tags" class="form-control" value="<?= e($form['tags']) ?>" placeholder="vpn, dns, yazıcı (virgülle)">
                </div>
                <button type="submit" class="btn btn-app w-100"><i class="bi bi-check-lg me-1"></i> <?= $article ? 'Güncelle' : 'Makaleyi Kaydet' ?></button>
            </div>
        </div>
    </div>
</form>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<?php
/**
 * Proars IT SM - Bilgi Bankası Makale Görüntüleme
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.knowledge', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("SELECT a.*, u.full_name AS author FROM kb_articles a LEFT JOIN users u ON u.id = a.author_id WHERE a.id = ?");
$st->execute([$id]);
$article = $st->fetch();
if (!$article) {
    setFlashMessage('Makale bulunamadı.', 'danger');
    redirect(ITSM_URL . 'kb.php');
}
$canManage = canAccessModule('itsm.knowledge', 'manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'kb_view.php?id=' . $id);
    }
    if ($canManage && ($_POST['action'] ?? '') === 'link_ticket') {
        $ref = trim((string)($_POST['ticket_ref'] ?? ''));
        $tid = (int)$ref;
        if ($tid <= 0 && $ref !== '') {
            $q = $pdo->prepare("SELECT id FROM tickets WHERE ticket_no = ? AND deleted_at IS NULL LIMIT 1");
            $q->execute([$ref]);
            $tid = (int)$q->fetchColumn();
        }
        if ($tid > 0 && itsmKbLinkArticle($pdo, $id, 'ticket', $tid, 'related')) {
            setFlashMessage('Makale çağrıya bağlandı.', 'success');
        } else {
            setFlashMessage('Çağrı bulunamadı.', 'warning');
        }
    }
    redirect(ITSM_URL . 'kb_view.php?id=' . $id);
}

try {
    $pdo->prepare("UPDATE kb_articles SET view_count = view_count + 1 WHERE id = ?")->execute([$id]);
} catch (Throwable $e) {
}

$linksStmt = $pdo->prepare("SELECT l.entity_type, l.entity_id, l.link_type,
                                   CASE l.entity_type
                                        WHEN 'ticket' THEN (SELECT CONCAT(t.ticket_no, ' · ', t.subject) FROM tickets t WHERE t.id = l.entity_id AND t.deleted_at IS NULL)
                                        WHEN 'problem' THEN (SELECT CONCAT(p.problem_no, ' · ', p.title) FROM problems p WHERE p.id = l.entity_id)
                                        WHEN 'change' THEN (SELECT CONCAT(c.change_no, ' · ', c.title) FROM changes c WHERE c.id = l.entity_id)
                                        WHEN 'cmdb' THEN (SELECT CONCAT(ci.ci_no, ' · ', ci.name) FROM cmdb_items ci WHERE ci.id = l.entity_id)
                                   END AS label
                            FROM kb_links l WHERE l.article_id = ? ORDER BY l.created_at DESC");
$linksStmt->execute([$id]);
$links = $linksStmt->fetchAll();
$urlMap = ['ticket' => 'ticket.php?id=', 'problem' => 'problem_view.php?id=', 'change' => 'change_view.php?id=', 'cmdb' => 'cmdb_view.php?id='];

$pageTitle = $article['article_no'] . ' · ' . $article['title'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>kb.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Bilgi Bankası</a>
            · <?= e($article['article_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e($article['title']) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-<?= itsmKbBadges()[$article['status']] ?? 'secondary' ?>"><?= e(itsmKbStatuses()[$article['status']] ?? $article['status']) ?></span>
            <span class="badge bg-light text-dark border"><?= e(itsmKbScopes()[$article['module_scope']] ?? $article['module_scope']) ?></span>
            <?php if (!empty($article['category'])): ?><span class="badge bg-light text-dark border"><?= e($article['category']) ?></span><?php endif; ?>
        </div>
    </div>
    <?php if ($canManage): ?>
    <a href="<?= ITSM_URL ?>kb_form.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i> Düzenle</a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-journal-text me-2"></i>Makale</div>
            <div class="card-body">
                <?php if (!empty($article['summary'])): ?>
                <p class="text-muted"><?= e($article['summary']) ?></p>
                <hr>
                <?php endif; ?>
                <?php if (!empty($article['content'])): ?>
                    <div style="white-space:pre-line;"><?= e($article['content']) ?></div>
                <?php else: ?>
                    <p class="text-muted mb-0">İçerik girilmemiş.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Makale Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Yazar</span><span><?= e($article['author'] ?? '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Görünürlük</span><span><?= $article['visibility'] === 'public' ? 'Müşteriye açık' : 'İç kullanım' ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Görüntülenme</span><span><?= (int)$article['view_count'] + 1 ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Oluşturma</span><span><?= formatDate($article['created_at'], 'd.m.Y H:i') ?></span></div>
                <?php if (!empty($article['published_at'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Yayın</span><span><?= formatDate($article['published_at'], 'd.m.Y H:i') ?></span></div>
                <?php endif; ?>
                <?php if (!empty($article['tags'])): ?>
                <hr>
                <div class="text-muted mb-1">Etiketler</div>
                <div><?= e($article['tags']) ?></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-link-45deg me-2"></i>Bağlı Kayıtlar</div>
            <div class="card-body">
                <?php if (empty($links)): ?>
                    <p class="text-muted mb-0">Bu makaleye bağlı çağrı, sorun, değişiklik veya CMDB öğesi yok.</p>
                <?php else: ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($links as $l): ?>
                        <li class="d-flex justify-content-between align-items-center py-1 gap-2">
                            <a href="<?= ITSM_URL . ($urlMap[$l['entity_type']] ?? '') . (int)$l['entity_id'] ?>" class="text-decoration-none">
                                <span class="badge bg-light text-dark border me-1"><?= e(['ticket' => 'Çağrı', 'problem' => 'Sorun', 'change' => 'Değişiklik', 'cmdb' => 'CMDB'][$l['entity_type']] ?? $l['entity_type']) ?></span>
                                <?= e($l['label'] ?: ('#' . $l['entity_id'])) ?>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canManage): ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-link-45deg me-2"></i>Çağrıya Bağla</div>
            <div class="card-body">
                <form method="POST" class="d-flex gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="link_ticket">
                    <input type="text" name="ticket_ref" class="form-control" placeholder="Çağrı no (SRV-...)" required>
                    <button class="btn btn-outline-primary" type="submit">Bağla</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

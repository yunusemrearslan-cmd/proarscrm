<?php
/**
 * Proars IT SM - CMDB Öğesi Detayı
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.cmdb', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("SELECT ci.*, c.customer_type, c.company_name, c.first_name, c.last_name
                     FROM cmdb_items ci LEFT JOIN customers c ON c.id = ci.customer_id WHERE ci.id = ?");
$st->execute([$id]);
$item = $st->fetch();
if (!$item) {
    setFlashMessage('CMDB öğesi bulunamadı.', 'danger');
    redirect(ITSM_URL . 'cmdb.php');
}
$canManage = canAccessModule('itsm.cmdb', 'manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'cmdb_view.php?id=' . $id);
    }
    if ($canManage && ($_POST['action'] ?? '') === 'link_kb') {
        $aid = (int)($_POST['article_id'] ?? 0);
        if ($aid > 0 && itsmKbLinkArticle($pdo, $aid, 'cmdb', $id, 'related')) {
            setFlashMessage('Bilgi Bankası makalesi bağlandı.', 'success');
        } else {
            setFlashMessage('Makale bağlanamadı.', 'warning');
        }
    }
    redirect(ITSM_URL . 'cmdb_view.php?id=' . $id);
}

$ticketsStmt = $pdo->prepare("SELECT id, ticket_no, subject, status, priority, created_at FROM tickets WHERE cmdb_item_id = ? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 30");
$ticketsStmt->execute([$id]);
$tickets = $ticketsStmt->fetchAll();

$probStmt = $pdo->prepare("SELECT id, problem_no, title, status, priority FROM problems WHERE cmdb_item_id = ? ORDER BY created_at DESC LIMIT 30");
$probStmt->execute([$id]);
$problems = $probStmt->fetchAll();

$chgStmt = $pdo->prepare("SELECT c.id, c.change_no, c.title, c.status, c.change_type, c.scheduled_start
                          FROM changes c JOIN change_cmdb_items x ON x.change_id = c.id
                          WHERE x.cmdb_item_id = ? ORDER BY c.created_at DESC LIMIT 30");
$chgStmt->execute([$id]);
$changes = $chgStmt->fetchAll();

$kbStmt = $pdo->prepare("SELECT a.id, a.article_no, a.title FROM kb_links l JOIN kb_articles a ON a.id = l.article_id
                         WHERE l.entity_type = 'cmdb' AND l.entity_id = ? ORDER BY a.title");
$kbStmt->execute([$id]);
$kbLinks = $kbStmt->fetchAll();
$allKb = $pdo->query("SELECT id, article_no, title FROM kb_articles WHERE status = 'published' ORDER BY title")->fetchAll();

$pageTitle = $item['ci_no'] . ' · ' . $item['name'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>cmdb.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>CMDB</a>
            · <?= e($item['ci_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e($item['name']) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-light text-dark border"><?= e(itsmCiTypes()[$item['ci_type']] ?? $item['ci_type']) ?></span>
            <span class="badge bg-<?= $item['status'] === 'in_use' ? 'success' : ($item['status'] === 'maintenance' ? 'warning' : 'secondary') ?>"><?= e(itsmCiStatuses()[$item['status']] ?? $item['status']) ?></span>
            <span class="badge bg-light text-dark border"><?= e(itsmCiEnvironments()[$item['environment']] ?? $item['environment']) ?></span>
            <span class="badge bg-<?= itsmCiCriticalityBadges()[$item['criticality']] ?? 'secondary' ?>">Kritiklik: <?= e(itsmRiskLabels()[$item['criticality']] ?? $item['criticality']) ?></span>
        </div>
    </div>
    <?php if ($canManage): ?>
    <a href="<?= ITSM_URL ?>cmdb_form.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i> Düzenle</a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-headset me-2"></i>İlişkili Çağrılar</div>
            <div class="card-body p-0">
                <?php if (empty($tickets)): ?>
                    <div class="p-4 text-muted">Bu öğeye bağlı çağrı yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Çağrı</th><th>Durum</th><th>Öncelik</th><th class="text-end">Tarih</th></tr></thead>
                        <tbody>
                        <?php foreach ($tickets as $t): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$t['id'] ?>" class="fw-semibold text-decoration-none"><?= e($t['subject']) ?></a>
                                <div class="small text-muted"><?= e($t['ticket_no']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= itsmStatusBadges()[$t['status']] ?? 'secondary' ?>"><?= e(itsmStatusLabels()[$t['status']] ?? $t['status']) ?></span></td>
                            <td><span class="badge bg-<?= itsmPriorityBadges()[$t['priority']] ?? 'secondary' ?>"><?= e(itsmPriorityLabels()[$t['priority']] ?? $t['priority']) ?></span></td>
                            <td class="text-end small text-muted"><?= formatDate($t['created_at'], 'd.m.Y H:i') ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-bug me-2"></i>İlişkili Sorunlar</div>
            <div class="card-body p-0">
                <?php if (empty($problems)): ?>
                    <div class="p-4 text-muted">Bu öğeye bağlı sorun yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Sorun</th><th>Durum</th><th>Öncelik</th></tr></thead>
                        <tbody>
                        <?php foreach ($problems as $p): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>problem_view.php?id=<?= (int)$p['id'] ?>" class="fw-semibold text-decoration-none"><?= e($p['title']) ?></a>
                                <div class="small text-muted"><?= e($p['problem_no']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= itsmProblemBadges()[$p['status']] ?? 'secondary' ?>"><?= e(itsmProblemStatuses()[$p['status']] ?? $p['status']) ?></span></td>
                            <td><span class="badge bg-<?= itsmPriorityBadges()[$p['priority']] ?? 'secondary' ?>"><?= e(itsmPriorityLabels()[$p['priority']] ?? $p['priority']) ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-arrow-left-right me-2"></i>İlişkili Değişiklikler</div>
            <div class="card-body p-0">
                <?php if (empty($changes)): ?>
                    <div class="p-4 text-muted">Bu öğeyi etkileyen değişiklik yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Değişiklik</th><th>Durum</th><th class="text-end">Planlanan</th></tr></thead>
                        <tbody>
                        <?php foreach ($changes as $c): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>change_view.php?id=<?= (int)$c['id'] ?>" class="fw-semibold text-decoration-none"><?= e($c['title']) ?></a>
                                <div class="small text-muted"><?= e($c['change_no']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= itsmChangeBadges()[$c['status']] ?? 'secondary' ?>"><?= e(itsmChangeStatuses()[$c['status']] ?? $c['status']) ?></span></td>
                            <td class="text-end small text-muted"><?= $c['scheduled_start'] ? formatDate($c['scheduled_start'], 'd.m.Y H:i') : '—' ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="bi bi-journal-bookmark me-2"></i>Bilgi Bankası Makaleleri</div>
            <div class="card-body">
                <?php if (empty($kbLinks)): ?>
                    <p class="text-muted mb-0">Bağlı makale yok.</p>
                <?php else: ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($kbLinks as $a): ?>
                        <li class="d-flex justify-content-between align-items-center py-1">
                            <a href="<?= ITSM_URL ?>kb_view.php?id=<?= (int)$a['id'] ?>" class="text-decoration-none"><i class="bi bi-journal-text me-2"></i><?= e($a['title']) ?></a>
                            <span class="small text-muted"><?= e($a['article_no']) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Öğe Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Müşteri</span><strong><?= e($item['customer_id'] ? getCustomerDisplayName($item) : '—') ?></strong></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Konum</span><span><?= e($item['location'] ?: '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Üretici / Model</span><span><?= e(trim(($item['manufacturer'] ?: '—') . ' ' . ($item['model'] ?: ''))) ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Seri No</span><span><?= e($item['serial_no'] ?: '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">IP Adresi</span><span><?= e($item['ip_address'] ?: '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Destek grubu</span><span><?= e($item['support_group'] ?: '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Kayıt</span><span><?= formatDate($item['created_at'], 'd.m.Y H:i') ?></span></div>
                <?php if (!empty($item['notes'])): ?>
                <hr>
                <div class="text-muted mb-1">Notlar</div>
                <div style="white-space:pre-line;"><?= e($item['notes']) ?></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canManage): ?>
        <div class="card">
            <div class="card-header"><i class="bi bi-journal-plus me-2"></i>KB Makalesi Bağla</div>
            <div class="card-body">
                <form method="POST" class="d-flex gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="link_kb">
                    <select name="article_id" class="form-select" required>
                        <option value="">Makale seçin...</option>
                        <?php foreach ($allKb as $a): ?>
                        <option value="<?= (int)$a['id'] ?>"><?= e($a['article_no'] . ' · ' . $a['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-primary" type="submit">Bağla</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

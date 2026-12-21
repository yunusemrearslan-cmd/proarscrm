<?php
/**
 * Proars IT SM - Değişiklik (Change) Detayı ve Durum Akışı
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.changes', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("SELECT c.*, u.full_name AS assignee, p.problem_no, p.title AS problem_title
                     FROM changes c
                     LEFT JOIN users u ON u.id = c.assigned_user_id
                     LEFT JOIN problems p ON p.id = c.problem_id
                     WHERE c.id = ?");
$st->execute([$id]);
$change = $st->fetch();
if (!$change) {
    setFlashMessage('Değişiklik kaydı bulunamadı.', 'danger');
    redirect(ITSM_URL . 'changes.php');
}
$canManage = canAccessModule('itsm.changes', 'manage');

$transitions = [
    'draft' => ['assessment', 'cancelled'],
    'assessment' => ['approval', 'draft', 'cancelled'],
    'approval' => ['implementing', 'assessment', 'cancelled'],
    'implementing' => ['review', 'cancelled'],
    'review' => ['done', 'implementing', 'cancelled'],
    'done' => [],
    'cancelled' => ['draft'],
];
$statusLabels = itsmChangeStatuses();
$statusBadges = itsmChangeBadges();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'change_view.php?id=' . $id);
    }
    if (!$canManage) {
        requireModuleAccess('itsm.changes', 'manage');
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'status') {
        $newStatus = (string)($_POST['status'] ?? '');
        $allowed = $transitions[$change['status']] ?? [];
        if (!in_array($newStatus, $allowed, true)) {
            setFlashMessage('Bu durum geçişine izin verilmiyor.', 'warning');
            redirect(ITSM_URL . 'change_view.php?id=' . $id);
        }
        $pdo->prepare("UPDATE changes SET status = ?,
                              implemented_at = CASE WHEN ? IN ('review','done') THEN COALESCE(implemented_at, NOW()) ELSE implemented_at END
                        WHERE id = ?")->execute([$newStatus, $newStatus, $id]);
        auditLog('itsm.changes', 'changes', $id, 'status', ['status' => $newStatus]);
        if (!empty($change['ticket_id'])) {
            try {
                itsmLogEvent((int)$change['ticket_id'], 'relation', 'Değişiklik durumu güncellendi: ' . $change['change_no'] . ' → ' . ($statusLabels[$newStatus] ?? $newStatus));
            } catch (Throwable $e) {
            }
        }
        setFlashMessage('Değişiklik durumu güncellendi: ' . ($statusLabels[$newStatus] ?? $newStatus), 'success');
        redirect(ITSM_URL . 'change_view.php?id=' . $id);
    }

    if ($action === 'link_kb') {
        $aid = (int)($_POST['article_id'] ?? 0);
        if ($aid > 0 && itsmKbLinkArticle($pdo, $aid, 'change', $id, 'related')) {
            setFlashMessage('Bilgi Bankası makalesi bağlandı.', 'success');
        } else {
            setFlashMessage('Makale bağlanamadı.', 'warning');
        }
        redirect(ITSM_URL . 'change_view.php?id=' . $id);
    }
}

$ciStmt = $pdo->prepare("SELECT ci.*, cci.impact_level FROM change_cmdb_items cci JOIN cmdb_items ci ON ci.id = cci.cmdb_item_id
                         WHERE cci.change_id = ? ORDER BY ci.name");
$ciStmt->execute([$id]);
$ciItems = $ciStmt->fetchAll();

$tickets = [];
if (!empty($change['ticket_id'])) {
    $q = $pdo->prepare("SELECT id, ticket_no, subject, status FROM tickets WHERE id = ? AND deleted_at IS NULL");
    $q->execute([(int)$change['ticket_id']]);
    if ($t = $q->fetch()) {
        $tickets[] = $t;
    }
}
$q = $pdo->prepare("SELECT id, ticket_no, subject, status FROM tickets WHERE change_id = ? AND deleted_at IS NULL ORDER BY created_at DESC");
$q->execute([$id]);
foreach ($q->fetchAll() as $t) {
    $tickets[$t['id']] = $t;
}

$kbStmt = $pdo->prepare("SELECT a.id, a.article_no, a.title FROM kb_links l JOIN kb_articles a ON a.id = l.article_id
                         WHERE l.entity_type = 'change' AND l.entity_id = ? ORDER BY a.title");
$kbStmt->execute([$id]);
$kbLinks = $kbStmt->fetchAll();
$allKb = $pdo->query("SELECT id, article_no, title FROM kb_articles WHERE status = 'published' ORDER BY title")->fetchAll();

$pageTitle = $change['change_no'] . ' · ' . $change['title'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>changes.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Değişiklikler</a>
            · <?= e($change['change_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e($change['title']) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-<?= $statusBadges[$change['status']] ?? 'secondary' ?>"><?= e($statusLabels[$change['status']] ?? $change['status']) ?></span>
            <span class="badge bg-light text-dark border"><?= e(itsmChangeTypes()[$change['change_type']] ?? $change['change_type']) ?></span>
            <span class="badge bg-light text-dark border">Risk: <?= e(itsmRiskLabels()[$change['risk']] ?? $change['risk']) ?></span>
            <span class="badge bg-<?= itsmPriorityBadges()[$change['priority']] ?? 'secondary' ?>"><?= e(itsmPriorityLabels()[$change['priority']] ?? $change['priority']) ?></span>
        </div>
    </div>
    <?php if ($canManage): ?>
    <a href="<?= ITSM_URL ?>change_form.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i> Düzenle</a>
    <?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-card-text me-2"></i>Açıklama</div>
            <div class="card-body">
                <?php if (!empty($change['description'])): ?>
                    <p style="white-space:pre-line;" class="mb-0"><?= e($change['description']) ?></p>
                <?php else: ?><p class="text-muted mb-0">Açıklama girilmemiş.</p><?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-list-check me-2"></i>Uygulama / Geri Alma / Test Planı</div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="fw-semibold mb-1">Uygulama planı</div>
                    <div style="white-space:pre-line;" class="<?= empty($change['implementation_plan']) ? 'text-muted' : '' ?>"><?= e($change['implementation_plan'] ?: 'Girilmedi.') ?></div>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="fw-semibold mb-1">Geri alma planı</div>
                        <div style="white-space:pre-line;" class="<?= empty($change['rollback_plan']) ? 'text-muted' : '' ?>"><?= e($change['rollback_plan'] ?: 'Girilmedi.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <div class="fw-semibold mb-1">Test planı</div>
                        <div style="white-space:pre-line;" class="<?= empty($change['test_plan']) ? 'text-muted' : '' ?>"><?= e($change['test_plan'] ?: 'Girilmedi.') ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-hdd-network me-2"></i>Etkilenen CMDB Öğeleri</span>
                <span class="badge bg-light text-dark"><?= count($ciItems) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($ciItems)): ?>
                    <div class="p-4 text-muted">Bu değişikliğe bağlı CMDB öğesi yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Öğe</th><th>Tür</th><th>Ortam</th><th>Kritiklik</th><th>Etki</th></tr></thead>
                        <tbody>
                        <?php foreach ($ciItems as $ci): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>cmdb_view.php?id=<?= (int)$ci['id'] ?>" class="fw-semibold text-decoration-none"><?= e($ci['name']) ?></a>
                                <div class="small text-muted"><?= e($ci['ci_no']) ?></div>
                            </td>
                            <td class="small"><?= e(itsmCiTypes()[$ci['ci_type']] ?? $ci['ci_type']) ?></td>
                            <td class="small"><?= e(itsmCiEnvironments()[$ci['environment']] ?? $ci['environment']) ?></td>
                            <td><span class="badge bg-<?= itsmCiCriticalityBadges()[$ci['criticality']] ?? 'secondary' ?>"><?= e(itsmRiskLabels()[$ci['criticality']] ?? $ci['criticality']) ?></span></td>
                            <td class="small"><?= e(itsmRiskLabels()[$ci['impact_level']] ?? $ci['impact_level']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-headset me-2"></i>İlişkili Çağrılar</span>
                <span class="badge bg-light text-dark"><?= count($tickets) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($tickets)): ?>
                    <div class="p-4 text-muted">Bağlı çağrı yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Çağrı</th><th>Durum</th></tr></thead>
                        <tbody>
                        <?php foreach ($tickets as $t): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$t['id'] ?>" class="fw-semibold text-decoration-none"><?= e($t['subject']) ?></a>
                                <div class="small text-muted"><?= e($t['ticket_no']) ?></div>
                            </td>
                            <td><span class="badge bg-<?= itsmStatusBadges()[$t['status']] ?? 'secondary' ?>"><?= e(itsmStatusLabels()[$t['status']] ?? $t['status']) ?></span></td>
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
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Değişiklik Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Uygulayıcı</span><strong><?= e($change['assignee'] ?? '—') ?></strong></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Planlanan</span><span>
                    <?= $change['scheduled_start'] ? formatDate($change['scheduled_start'], 'd.m.Y H:i') : '—' ?> – <?= $change['scheduled_end'] ? formatDate($change['scheduled_end'], 'd.m.Y H:i') : '—' ?>
                </span></div>
                <?php if (!empty($change['implemented_at'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Uygulandı</span><span><?= formatDate($change['implemented_at'], 'd.m.Y H:i') ?></span></div>
                <?php endif; ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">İlgili sorun</span><span>
                    <?php if (!empty($change['problem_id'])): ?><a href="<?= ITSM_URL ?>problem_view.php?id=<?= (int)$change['problem_id'] ?>" class="text-decoration-none"><?= e($change['problem_no']) ?></a>
                    <?php else: ?>—<?php endif; ?>
                </span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Etki / Aciliyet</span><span><?= e(itsmMatrixImpactLabels()[(int)$change['impact']] ?? 'Orta') ?> / <?= e(itsmMatrixUrgencyLabels()[(int)$change['urgency']] ?? 'Orta') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Oluşturma</span><span><?= formatDate($change['created_at'], 'd.m.Y H:i') ?></span></div>
            </div>
        </div>

        <?php if ($canManage && !empty($transitions[$change['status']])): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-arrow-right-circle me-2"></i>Durum Akışı</div>
            <div class="card-body">
                <p class="small text-muted">Mevcut durum: <strong><?= e($statusLabels[$change['status']] ?? $change['status']) ?></strong></p>
                <form method="POST" class="d-grid gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="status">
                    <?php foreach ($transitions[$change['status']] as $next): ?>
                    <button type="submit" name="status" value="<?= $next ?>" class="btn btn-<?= $next === 'cancelled' ? 'outline-danger' : 'primary' ?>">
                        <?= e($statusLabels[$next] ?? $next) ?> durumuna geçir
                    </button>
                    <?php endforeach; ?>
                </form>
            </div>
        </div>
        <?php endif; ?>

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

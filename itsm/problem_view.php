<?php
/**
 * Proars IT SM - Sorun (Problem) Detayı
 */
require_once __DIR__ . '/includes/auth.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('itsm.problems', 'view');

$pdo = getDBConnection();
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("SELECT p.*, u.full_name AS assignee, c.customer_type, c.company_name, c.first_name, c.last_name,
                            ci.ci_no, ci.name AS ci_name
                     FROM problems p
                     LEFT JOIN users u ON u.id = p.assigned_user_id
                     LEFT JOIN customers c ON c.id = p.customer_id
                     LEFT JOIN cmdb_items ci ON ci.id = p.cmdb_item_id
                     WHERE p.id = ?");
$st->execute([$id]);
$problem = $st->fetch();
if (!$problem) {
    setFlashMessage('Sorun kaydı bulunamadı.', 'danger');
    redirect(ITSM_URL . 'problems.php');
}
$canManage = canAccessModule('itsm.problems', 'manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(ITSM_URL . 'problem_view.php?id=' . $id);
    }
    if (!$canManage) {
        requireModuleAccess('itsm.problems', 'manage');
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'status') {
        $newStatus = (string)($_POST['status'] ?? '');
        if (!array_key_exists($newStatus, itsmProblemStatuses())) {
            setFlashMessage('Geçersiz durum.', 'danger');
            redirect(ITSM_URL . 'problem_view.php?id=' . $id);
        }
        $resolution = trim((string)($_POST['resolution'] ?? ''));
        $pdo->prepare("UPDATE problems SET status = ?, resolution = COALESCE(NULLIF(?, ''), resolution),
                              resolved_at = CASE WHEN ? IN ('resolved','closed') THEN COALESCE(resolved_at, NOW()) ELSE NULL END
                        WHERE id = ?")
            ->execute([$newStatus, $resolution, $newStatus, $id]);
        auditLog('itsm.problems', 'problems', $id, 'status', ['status' => $newStatus]);
        setFlashMessage('Sorun durumu güncellendi: ' . itsmProblemStatuses()[$newStatus], 'success');
        redirect(ITSM_URL . 'problem_view.php?id=' . $id);
    }

    if ($action === 'link_ticket') {
        $ref = trim((string)($_POST['ticket_ref'] ?? ''));
        $tid = (int)$ref;
        if ($tid <= 0 && $ref !== '') {
            $q = $pdo->prepare("SELECT id FROM tickets WHERE ticket_no = ? AND deleted_at IS NULL LIMIT 1");
            $q->execute([$ref]);
            $tid = (int)$q->fetchColumn();
        }
        if ($tid > 0) {
            $pdo->prepare("INSERT IGNORE INTO problem_tickets (problem_id, ticket_id, link_type) VALUES (?, ?, 'related')")->execute([$id, $tid]);
            try {
                itsmLogEvent($tid, 'relation', 'Sorun kaydına bağlandı: ' . $problem['problem_no'], null, $problem['problem_no']);
            } catch (Throwable $e) {
            }
            setFlashMessage('Çağrı soruna bağlandı.', 'success');
        } else {
            setFlashMessage('Çağrı bulunamadı. Çağrı numarasını veya ID girin.', 'warning');
        }
        redirect(ITSM_URL . 'problem_view.php?id=' . $id);
    }

    if ($action === 'link_kb') {
        $aid = (int)($_POST['article_id'] ?? 0);
        if ($aid > 0 && itsmKbLinkArticle($pdo, $aid, 'problem', $id, 'related')) {
            setFlashMessage('Bilgi Bankası makalesi bağlandı.', 'success');
        } else {
            setFlashMessage('Makale bağlanamadı.', 'warning');
        }
        redirect(ITSM_URL . 'problem_view.php?id=' . $id);
    }
}

$statusLabels = itsmProblemStatuses();
$statusBadges = itsmProblemBadges();
$priorityLabels = itsmPriorityLabels();
$priorityBadges = itsmPriorityBadges();

$tickets = $pdo->prepare("SELECT DISTINCT t.id, t.ticket_no, t.subject, t.status, t.priority, t.created_at
                          FROM tickets t
                          LEFT JOIN problem_tickets pt ON pt.ticket_id = t.id
                          WHERE (pt.problem_id = ? OR t.problem_id = ?) AND t.deleted_at IS NULL
                          ORDER BY t.created_at DESC");
$tickets->execute([$id, $id]);
$tickets = $tickets->fetchAll();

$changesStmt = $pdo->prepare("SELECT c.id, c.change_no, c.title, c.status, c.change_type, c.scheduled_start
                              FROM changes c WHERE c.problem_id = ? ORDER BY c.created_at DESC");
$changesStmt->execute([$id]);
$changes = $changesStmt->fetchAll();

$kbStmt = $pdo->prepare("SELECT a.id, a.article_no, a.title, a.status FROM kb_links l JOIN kb_articles a ON a.id = l.article_id
                         WHERE l.entity_type = 'problem' AND l.entity_id = ? ORDER BY a.title");
$kbStmt->execute([$id]);
$kbLinks = $kbStmt->fetchAll();
$allKb = $pdo->query("SELECT id, article_no, title FROM kb_articles WHERE status = 'published' ORDER BY title")->fetchAll();

$pageTitle = $problem['problem_no'] . ' · ' . $problem['title'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div class="small text-muted mb-1">
            <a href="<?= ITSM_URL ?>problems.php" class="text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Sorunlar</a>
            · <?= e($problem['problem_no']) ?>
        </div>
        <h1 class="h3 mb-1"><?= e($problem['title']) ?></h1>
        <div class="d-flex gap-2 flex-wrap">
            <span class="badge bg-<?= $statusBadges[$problem['status']] ?? 'secondary' ?>"><?= e($statusLabels[$problem['status']] ?? $problem['status']) ?></span>
            <span class="badge bg-<?= $priorityBadges[$problem['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$problem['priority']] ?? $problem['priority']) ?></span>
            <?php if (!empty($problem['is_known_error'])): ?><span class="badge bg-danger">Bilinen Hata</span><?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (canAccessModule('itsm.changes', 'manage')): ?>
        <a href="<?= ITSM_URL ?>change_form.php?problem_id=<?= $id ?>" class="btn btn-app"><i class="bi bi-arrow-left-right me-1"></i> Değişiklik Oluştur</a>
        <?php endif; ?>
        <?php if ($canManage): ?>
        <a href="<?= ITSM_URL ?>problem_form.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i> Düzenle</a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-card-text me-2"></i>Açıklama</div>
            <div class="card-body">
                <?php if (!empty($problem['description'])): ?>
                    <p class="mb-0" style="white-space:pre-line;"><?= e($problem['description']) ?></p>
                <?php else: ?><p class="text-muted mb-0">Açıklama girilmemiş.</p><?php endif; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-search me-2"></i>Kök Neden ve Çözüm</div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="fw-semibold mb-1">Kök neden</div>
                    <div style="white-space:pre-line;" class="<?= empty($problem['root_cause']) ? 'text-muted' : '' ?>"><?= e($problem['root_cause'] ?: 'Henüz belirlenmedi.') ?></div>
                </div>
                <div class="mb-3">
                    <div class="fw-semibold mb-1">Geçici çözüm (workaround)</div>
                    <div style="white-space:pre-line;" class="<?= empty($problem['workaround']) ? 'text-muted' : '' ?>"><?= e($problem['workaround'] ?: 'Tanımlanmadı.') ?></div>
                </div>
                <div>
                    <div class="fw-semibold mb-1">Kalıcı çözüm</div>
                    <div style="white-space:pre-line;" class="<?= empty($problem['resolution']) ? 'text-muted' : '' ?>"><?= e($problem['resolution'] ?: 'Henüz yok.') ?></div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-headset me-2"></i>İlişkili Çağrılar</span>
                <span class="badge bg-light text-dark"><?= count($tickets) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($tickets)): ?>
                    <div class="p-4 text-muted">Bu soruna bağlı çağrı yok.</div>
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
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-arrow-left-right me-2"></i>İlişkili Değişiklikler</span>
                <span class="badge bg-light text-dark"><?= count($changes) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($changes)): ?>
                    <div class="p-4 text-muted">Bu sorundan türetilmiş değişiklik yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-app align-middle mb-0">
                        <thead><tr><th>Değişiklik</th><th>Durum</th><th class="text-end">Planlanan</th></tr></thead>
                        <tbody>
                        <?php foreach ($changes as $c): ?>
                        <tr>
                            <td>
                                <a href="<?= ITSM_URL ?>change_view.php?id=<?= (int)$c['id'] ?>" class="fw-semibold text-decoration-none"><?= e($c['title']) ?></a>
                                <div class="small text-muted"><?= e($c['change_no']) ?> · <?= e(itsmChangeTypes()[$c['change_type']] ?? $c['change_type']) ?></div>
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
            <div class="card-header"><i class="bi bi-info-circle me-2"></i>Sorun Bilgileri</div>
            <div class="card-body small">
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Sorumlu</span><strong><?= e($problem['assignee'] ?? '—') ?></strong></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Müşteri</span><span><?= e($problem['customer_id'] ? getCustomerDisplayName($problem) : '—') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Etki / Aciliyet</span><span><?= e(itsmMatrixImpactLabels()[(int)$problem['impact']] ?? 'Orta') ?> / <?= e(itsmMatrixUrgencyLabels()[(int)$problem['urgency']] ?? 'Orta') ?></span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">CMDB Öğesi</span><span>
                    <?php if (!empty($problem['cmdb_item_id'])): ?><a href="<?= ITSM_URL ?>cmdb_view.php?id=<?= (int)$problem['cmdb_item_id'] ?>" class="text-decoration-none"><?= e($problem['ci_no'] . ' · ' . $problem['ci_name']) ?></a>
                    <?php else: ?>—<?php endif; ?>
                </span></div>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Açılış</span><span><?= formatDate($problem['created_at'], 'd.m.Y H:i') ?></span></div>
                <?php if (!empty($problem['resolved_at'])): ?>
                <div class="d-flex justify-content-between mb-2"><span class="text-muted">Çözüldü</span><span><?= formatDate($problem['resolved_at'], 'd.m.Y H:i') ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canManage): ?>
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-arrow-repeat me-2"></i>Durum Güncelle</div>
            <div class="card-body">
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="status">
                    <select name="status" class="form-select mb-2">
                        <?php foreach ($statusLabels as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $problem['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <textarea name="resolution" class="form-control mb-2" rows="2" placeholder="Çözüm notu (çözüldü/kapatıldı)"><?= e($problem['resolution'] ?? '') ?></textarea>
                    <button class="btn btn-primary w-100" type="submit"><i class="bi bi-check2-circle me-1"></i>Kaydet</button>
                </form>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-link-45deg me-2"></i>Çağrı Bağla</div>
            <div class="card-body">
                <form method="POST" class="d-flex gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="link_ticket">
                    <input type="text" name="ticket_ref" class="form-control" placeholder="Çağrı no (SRV-...)" required>
                    <button class="btn btn-outline-primary" type="submit">Bağla</button>
                </form>
            </div>
        </div>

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
                <?php if (empty($allKb)): ?><div class="form-text">Yayında makale yok. Önce Bilgi Bankası'ndan makale ekleyin.</div><?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

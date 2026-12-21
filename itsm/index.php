<?php
/**
 * Proars IT SM - Servis Paneli
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.dashboard', 'view');

$pdo = getDBConnection();
$pageTitle = 'Servis Paneli';

// SLA eskalasyonları: oturum açıkken en fazla 10 dakikada bir çalışır
require_once INCLUDES_PATH . 'sla_escalation.php';
itsmEscalationRun($pdo);

$openCount = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL")->fetchColumn();
$breachCount = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE sla_breached = 1 AND status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL")->fetchColumn();
$unassigned = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE assigned_user_id IS NULL AND status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL")->fetchColumn();
$todayResolved = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE DATE(resolved_at) = CURDATE() AND deleted_at IS NULL")->fetchColumn();
$dueSoon = (int)$pdo->query("SELECT COUNT(*) FROM tickets WHERE status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL
                             AND sla_paused_at IS NULL
                             AND resolve_due_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 2 HOUR)")->fetchColumn();

$recent = $pdo->query("SELECT t.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name AS assignee
                       FROM tickets t
                       JOIN customers c ON c.id = t.customer_id
                       LEFT JOIN users u ON u.id = t.assigned_user_id
                       WHERE t.deleted_at IS NULL ORDER BY t.created_at DESC LIMIT 8")->fetchAll();

$byPriority = $pdo->query("SELECT priority, COUNT(*) cnt FROM tickets WHERE status NOT IN ('resolved','closed','cancelled') AND deleted_at IS NULL GROUP BY priority")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-speedometer2 me-2"></i>Servis Paneli</h1>
        <p class="text-muted mb-0">Helpdesk ve destek operasyonunun güncel durumu</p>
    </div>
    <?php if (canAccessModule('itsm.tickets', 'manage')): ?>
    <a href="<?= ITSM_URL ?>ticket_new.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Çağrı</a>
    <?php endif; ?>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Açık çağrı</div>
            <div class="fs-3 fw-bold"><?= $openCount ?></div>
            <div class="small text-muted"><?= $unassigned ?> atanmamış</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">SLA ihlali</div>
            <div class="fs-3 fw-bold <?= $breachCount > 0 ? 'text-danger' : '' ?>"><?= $breachCount ?></div>
            <div class="small text-muted">Süresi geçen açık çağrı</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">2 saat içinde dolacak</div>
            <div class="fs-3 fw-bold <?= $dueSoon > 0 ? 'text-warning' : '' ?>"><?= $dueSoon ?></div>
            <div class="small text-muted">SLA riski</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Bugün çözülen</div>
            <div class="fs-3 fw-bold text-success"><?= $todayResolved ?></div>
            <div class="small text-muted">Kapanan çağrı</div>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-clock-history me-2"></i>Son çağrılar</span>
                <?php if (canAccessModule('itsm.tickets')): ?>
                <a href="<?= ITSM_URL ?>tickets.php" class="btn btn-sm btn-outline-secondary">Tümü</a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recent)): ?>
                    <div class="p-4 text-center text-muted">Henüz çağrı kaydı yok.</div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead>
                            <tr><th>No</th><th>Müşteri / Konu</th><th>Öncelik</th><th>Durum</th><th>Atanan</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recent as $t):
                            [$slaLabel, $slaColor] = itsmSlaStateV2($t);
                            $statusLabels = itsmStatusLabels(); $statusBadges = itsmStatusBadges();
                            $priorityLabels = itsmPriorityLabels(); $priorityBadges = itsmPriorityBadges();
                        ?>
                            <tr>
                                <td class="small text-muted"><?= e($t['ticket_no']) ?></td>
                                <td>
                                    <a href="<?= ITSM_URL ?>ticket.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none fw-semibold"><?= e($t['subject']) ?></a>
                                    <div class="small text-muted"><?= e(getCustomerDisplayName($t)) ?> · <?= formatDate($t['created_at'], 'd.m.Y H:i') ?></div>
                                </td>
                                <td><span class="badge bg-<?= $priorityBadges[$t['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$t['priority']] ?? $t['priority']) ?></span></td>
                                <td><span class="badge bg-<?= $statusBadges[$t['status']] ?? 'secondary' ?>"><?= e($statusLabels[$t['status']] ?? $t['status']) ?></span></td>
                                <td class="small"><?= e($t['assignee'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-flag me-2"></i>Açık çağrı önceliği</div>
            <div class="card-body">
                <?php $priorityLabels = itsmPriorityLabels(); $priorityBadges = itsmPriorityBadges(); ?>
                <?php if (empty($byPriority)): ?>
                    <div class="text-muted small">Kayıt yok</div>
                <?php else: foreach ($byPriority as $row): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="badge bg-<?= $priorityBadges[$row['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$row['priority']] ?? $row['priority']) ?></span>
                        <strong><?= (int)$row['cnt'] ?></strong>
                    </div>
                <?php endforeach; endif; ?>
                <?php if (canAccessModule('itsm.reports')): ?>
                <hr>
                <a href="<?= ITSM_URL ?>reports.php" class="btn btn-sm btn-outline-primary w-100">
                    <i class="bi bi-graph-up me-1"></i> Servis raporları
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

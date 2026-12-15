<?php
/**
 * Proars CRM - Hedef / Prim & Komisyon
 *
 * Dönem bazında satış hedefleri, onaylanmış tekliflerden gerçekleşme,
 * prim + hedef aşım bonusu ve ödeme durumu.
 */
$pageTitle = 'Hedef & Prim';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'commission.php';

$pdo = getDBConnection();
$canManage = canAccessModule('crm.commission', 'manage');

$period = (string)($_GET['period'] ?? '');
if (!commissionValidPeriod($period)) {
    $period = date('Y-m');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        setFlashMessage('Bu işlem için yetkiniz yok.', 'danger');
        redirect(BASE_URL . 'modules/commission/index.php?period=' . $period);
    }
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/commission/index.php?period=' . $period);
    }

    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    $stmt = $pdo->prepare('SELECT * FROM sales_targets WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($target && $action === 'payout') {
        $markPaid = $target['payout_status'] !== 'paid';
        $pdo->prepare('UPDATE sales_targets SET payout_status = ?, paid_at = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$markPaid ? 'paid' : 'pending', $markPaid ? date('Y-m-d H:i:s') : null, $id]);
        auditLog('crm.commission', 'sales_targets', $id, 'payout',
            ['payout_status' => $markPaid ? 'paid' : 'pending'],
            ['payout_status' => $target['payout_status']]);
        setFlashMessage($markPaid ? 'Prim ödendi olarak işaretlendi.' : 'Ödeme işareti kaldırıldı.', 'success');
        redirect(BASE_URL . 'modules/commission/index.php?period=' . $period);
    }

    if ($target && $action === 'delete') {
        $pdo->prepare('DELETE FROM sales_targets WHERE id = ?')->execute([$id]);
        auditLog('crm.commission', 'sales_targets', $id, 'delete', null, [
            'user_id' => (int)$target['user_id'],
            'period' => $target['period'],
            'target_amount' => (float)$target['target_amount'],
        ]);
        setFlashMessage('Hedef silindi.', 'success');
        redirect(BASE_URL . 'modules/commission/index.php?period=' . $period);
    }

    setFlashMessage('İşlem uygulanamadı.', 'danger');
    redirect(BASE_URL . 'modules/commission/index.php?period=' . $period);
}

$rows = commissionOverview($pdo, $period);
$totals = commissionTotals($rows);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-bullseye me-2"></i>Hedef &amp; Prim</h1>
        <p class="text-muted mb-0">
            <?= e(commissionPeriodLabel($period)) ?> · onaylanmış teklifler üzerinden canlı hesaplanır.
        </p>
    </div>
    <form method="GET" class="d-flex gap-2 align-items-end">
        <div>
            <label class="form-label small mb-1">Dönem</label>
            <input type="month" class="form-control" name="period" value="<?= e($period) ?>">
        </div>
        <button class="btn btn-outline-secondary" title="Dönemi uygula"><i class="bi bi-arrow-repeat"></i></button>
    </form>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Toplam hedef</div>
                <div class="fs-4 fw-bold"><?= formatMoney($totals['target']) ?></div>
                <div class="small text-muted"><?= (int)$totals['targeted_users'] ?> hedefli kullanıcı</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Gerçekleşen</div>
                <div class="fs-4 fw-bold"><?= formatMoney($totals['achieved']) ?></div>
                <div class="small text-muted">Hedefin %<?= number_format($totals['achievement_pct'], 1, ',', '.') ?>'i</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Prim + bonus</div>
                <div class="fs-4 fw-bold text-success"><?= formatMoney($totals['payout']) ?></div>
                <div class="small text-muted">Prim <?= formatMoney($totals['commission']) ?> · bonus <?= formatMoney($totals['bonus']) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-muted small">Ödenen</div>
                <div class="fs-4 fw-bold"><?= formatMoney($totals['paid']) ?></div>
                <div class="small text-muted">Kalan: <?= formatMoney($totals['payout'] - $totals['paid']) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-people me-2"></i>Kullanıcı bazında hedef ve prim</span>
        <?php if ($canManage): ?>
            <a href="form.php?period=<?= e($period) ?>" class="btn btn-sm btn-app"><i class="bi bi-plus-lg me-1"></i>Hedef tanımla</a>
        <?php endif; ?>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Kullanıcı</th>
                        <th class="text-end">Hedef</th>
                        <th class="text-end">Gerçekleşen</th>
                        <th style="min-width:140px;">Gerçekleşme</th>
                        <th class="text-end">Prim</th>
                        <th class="text-end">Bonus</th>
                        <th class="text-end">Toplam</th>
                        <th>Ödeme</th>
                        <th class="text-end">İşlem</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $calc = $row['calc']; ?>
                    <tr>
                        <td>
                            <div class="fw-semibold"><?= e($row['full_name']) ?></div>
                            <div class="small text-muted">
                                <?= e($row['role']) ?> · <?= (int)$row['quote_count'] ?> onaylı teklif
                                <?php if ($row['foreign_count'] > 0): ?>
                                    · <span title="Diğer para birimli teklifler hedefe sayılmaz"><?= (int)$row['foreign_count'] ?> dövizli hariç</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td class="text-end text-nowrap"><?= $row['has_target'] ? formatMoney($calc['target']) : '<span class="text-muted">—</span>' ?></td>
                        <td class="text-end text-nowrap"><?= formatMoney($calc['achieved']) ?></td>
                        <td>
                            <?php if ($row['has_target']): ?>
                                <div class="progress" style="height:6px;">
                                    <div class="progress-bar <?= $calc['reached'] ? 'bg-success' : '' ?>" style="width:<?= min(100, (int)round($calc['achievement_pct'])) ?>%;"></div>
                                </div>
                                <div class="small <?= $calc['reached'] ? 'text-success' : 'text-muted' ?>">%<?= number_format($calc['achievement_pct'], 1, ',', '.') ?></div>
                            <?php else: ?>
                                <span class="text-muted small">Hedef yok</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap"><?= formatMoney($calc['commission']) ?></td>
                        <td class="text-end text-nowrap"><?= $calc['bonus'] > 0 ? formatMoney($calc['bonus']) : '<span class="text-muted">—</span>' ?></td>
                        <td class="text-end text-nowrap fw-semibold"><?= formatMoney($calc['total']) ?></td>
                        <td>
                            <?php if (!$row['has_target']): ?>
                                <span class="text-muted small">—</span>
                            <?php elseif ($row['payout_status'] === 'paid'): ?>
                                <span class="badge bg-success">Ödendi</span>
                                <div class="small text-muted"><?= formatDate($row['paid_at'], 'd.m.Y') ?></div>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark">Bekliyor</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($canManage && $row['has_target']): ?>
                                <form method="POST" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="payout">
                                    <input type="hidden" name="id" value="<?= (int)$row['target_id'] ?>">
                                    <button class="btn btn-sm btn-outline-secondary" title="<?= $row['payout_status'] === 'paid' ? 'Ödeme işaretini kaldır' : 'Prim ödendi olarak işaretle' ?>">
                                        <i class="bi bi-<?= $row['payout_status'] === 'paid' ? 'arrow-counterclockwise' : 'cash-coin' ?>"></i>
                                    </button>
                                </form>
                                <a href="form.php?period=<?= e($period) ?>&user_id=<?= (int)$row['user_id'] ?>" class="btn btn-sm btn-outline-secondary" title="Düzenle">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                <form method="POST" class="d-inline" onsubmit="return confirm('Bu hedef silinsin mi?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$row['target_id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                                </form>
                            <?php elseif ($canManage): ?>
                                <a href="form.php?period=<?= e($period) ?>&user_id=<?= (int)$row['user_id'] ?>" class="btn btn-sm btn-outline-secondary" title="Hedef tanımla">
                                    <i class="bi bi-plus-lg"></i>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer small text-muted">
        Gerçekleşen ciro = dönem içinde onaylanan tekliflerin KDV dahil TRY toplamı (<?= e(commissionPeriodBounds($period)[0]) ?> – <?= e(commissionPeriodBounds($period)[1]) ?>).
        Prim = gerçekleşen × prim oranı; bonus yalnızca hedef aşıldığında ödenir.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

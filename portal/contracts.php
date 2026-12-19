<?php
/**
 * Proars CRM - Portal sözleşmeleri
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('contracts', 'view');
$pdo = getDBConnection();
$contracts = portalContractList($pdo, (int)$user['customer_id']);
$warnDays = contractWarningDays();
$typeLabels = contractTypeLabels();
$expiring = 0;

foreach ($contracts as $contract) {
    if (contractStatus($contract, $warnDays)['key'] === 'expiring') {
        $expiring++;
    }
}

portalHeader('Sözleşmeler', 'contracts');
?>

<div class="d-flex flex-wrap justify-content-between align-items-end mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1">Sözleşmeler</h1>
        <div class="text-muted small"><?= count($contracts) ?> sözleşme</div>
    </div>
    <?php if ($expiring > 0): ?>
        <div class="alert alert-warning py-2 px-3 mb-0 small">
            <i class="bi bi-exclamation-triangle me-1"></i>
            <?= $expiring ?> sözleşmenizin süresi <?= $warnDays ?> gün içinde doluyor — yenileme için bizimle iletişime geçin.
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($contracts)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-file-earmark-check display-5 d-block mb-2 opacity-50"></i>
                Henüz sözleşme bulunmuyor.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Sözleşme</th>
                            <th>Tür</th>
                            <th>Dönem</th>
                            <th class="text-center">Kalan</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($contracts as $contract): ?>
                        <?php $status = contractStatus($contract, $warnDays); ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($contract['title']) ?></div>
                                <div class="text-muted small"><?= e($contract['contract_no']) ?></div>
                            </td>
                            <td><span class="badge bg-light text-dark"><?= e($typeLabels[$contract['contract_type']] ?? $contract['contract_type']) ?></span></td>
                            <td class="small text-nowrap">
                                <?= date('d.m.Y', strtotime($contract['start_date'])) ?> – <?= date('d.m.Y', strtotime($contract['end_date'])) ?>
                            </td>
                            <td class="text-center text-nowrap">
                                <?php if ($status['days_left'] < 0): ?>
                                    <span class="text-danger fw-semibold"><?= abs($status['days_left']) ?> gün önce</span>
                                <?php else: ?>
                                    <span class="<?= $status['key'] === 'expiring' ? 'text-warning fw-semibold' : '' ?>"><?= $status['days_left'] ?> gün</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap"><?= formatMoney((float)$contract['amount'], (string)$contract['currency']) ?></td>
                            <td><span class="badge bg-<?= e($status['badge']) ?>"><?= e($status['label']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php portalFooter(); ?>

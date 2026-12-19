<?php
/**
 * Proars CRM - Portal paneli
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('dashboard', 'view');
$pdo = getDBConnection();
$customerId = (int)$user['customer_id'];
$canQuotes = portalCan('quotes', 'view');
$canOrders = portalCan('orders', 'view');
$canContracts = portalCan('contracts', 'view');

$summary = portalSummary($pdo, $customerId);
$quotes = $canQuotes ? array_slice(portalQuoteList($pdo, $customerId), 0, 5) : [];
$contracts = $canContracts ? array_slice(portalContractList($pdo, $customerId), 0, 5) : [];
$warnDays = contractWarningDays();

portalHeader('Panel', 'dashboard');
?>

<div class="d-flex flex-wrap justify-content-between align-items-end mb-4 gap-2">
    <div>
        <h1 class="h3 mb-1">Hoş geldiniz, <?= e(portalDisplayName($user)) ?></h1>
        <div class="text-muted small">Teklif, sipariş ve sözleşmelerinizin özeti</div>
    </div>
</div>

<div class="row g-3 mb-4">
    <?php if ($canQuotes): ?>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small text-uppercase">Onay bekleyen teklif</div>
            <div class="kpi-value text-warning"><?= $summary['open_quotes'] ?></div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small text-uppercase">Onaylanan teklif</div>
            <div class="kpi-value text-success"><?= $summary['approved_quotes'] ?></div>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if ($canOrders): ?>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small text-uppercase">Sipariş</div>
            <div class="kpi-value"><?= $summary['orders'] ?></div>
        </div></div>
    </div>
    <?php endif; ?>
    <?php if ($canContracts): ?>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small text-uppercase">Yürürlükteki sözleşme</div>
            <div class="kpi-value"><?= $summary['active_contracts'] ?></div>
            <?php if ($summary['expiring_contracts'] > 0): ?>
                <div class="small text-warning mt-1"><i class="bi bi-exclamation-triangle me-1"></i><?= $summary['expiring_contracts'] ?> sözleşme <?= $warnDays ?> gün içinde yenilenmeli</div>
            <?php endif; ?>
        </div></div>
    </div>
    <?php endif; ?>
</div>

<div class="row g-3">
    <?php if ($canQuotes): ?>
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-file-earmark-text me-2"></i>Son teklifler</span>
                <a href="quotes.php" class="small text-decoration-none">Tümü</a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($quotes)): ?>
                    <div class="p-4 text-center text-muted small">Henüz teklif yok.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table mb-0 align-middle">
                            <thead><tr><th>Teklif</th><th>Tarih</th><th class="text-end">Tutar</th><th>Durum</th></tr></thead>
                            <tbody>
                            <?php foreach ($quotes as $quote): ?>
                                <?php [$label, $badge] = portalQuoteStatus((string)$quote['status']); ?>
                                <tr>
                                    <td><a href="quote.php?id=<?= (int)$quote['id'] ?>" class="text-decoration-none fw-semibold"><?= e($quote['quote_no']) ?></a></td>
                                    <td class="small text-nowrap"><?= date('d.m.Y', strtotime($quote['quote_date'])) ?></td>
                                    <td class="text-end text-nowrap"><?= formatMoney((float)$quote['grand_total'], (string)$quote['currency']) ?></td>
                                    <td><span class="badge bg-<?= e($badge) ?>"><?= e($label) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($canContracts): ?>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-file-earmark-check me-2"></i>Sözleşmeler</span>
                <a href="contracts.php" class="small text-decoration-none">Tümü</a>
            </div>
            <div class="card-body p-0">
                <?php if (empty($contracts)): ?>
                    <div class="p-4 text-center text-muted small">Henüz sözleşme yok.</div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($contracts as $contract): ?>
                            <?php $status = contractStatus($contract, $warnDays); ?>
                            <li class="list-group-item d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <div class="fw-semibold small"><?= e($contract['title']) ?></div>
                                    <div class="text-muted small">
                                        <?= e($contract['contract_no']) ?> · bitiş <?= date('d.m.Y', strtotime($contract['end_date'])) ?>
                                    </div>
                                </div>
                                <span class="badge bg-<?= e($status['badge']) ?>"><?= e($status['label']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php portalFooter(); ?>

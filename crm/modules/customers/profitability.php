<?php
/** --------------------------------------------------------------
 *  Proars CRM - Müşteri Kârlılığı
 *
 *  Müşteri başına gelir, maliyet, destek ve kredi riski karşılığını tek
 *  tabloda gösterir. Hesaplama crm/includes/profitability.php içindedir.
 *  CSV dışa aktarma butonu eklendi.
 * -------------------------------------------------------------- */
$pageTitle = 'Müşteri Kârlılığı';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

if (!canViewCosts()) {
    setFlashMessage('Kârlılık verilerini görüntüleme yetkiniz yok.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php');
}

require_once INCLUDES_PATH . 'report_data.php';
require_once INCLUDES_PATH . 'profitability.php';

$pdo = getDBConnection();
$data = customerProfitability($pdo, ...profitDateRange($_GET));
$rows = $data['rows'];
$totals = $data['totals'];
$currency = getSetting('default_currency', 'TRY');
$ticketCost = profitTicketCost();

$money = static fn(?float $value): string => number_format((float)$value, 2, ',', '.') . ' ' . $currency;
$marginBadge = static function (?float $margin): string {
    if ($margin === null) {
        return 'bg-secondary';
    }
    if ($margin >= 20) {
        return 'bg-success';
    }
    return $margin >= 0 ? 'bg-warning text-dark' : 'bg-danger';
};

$exportQuery = http_build_query([
    'date_from' => $_GET['date_from'] ?? $data['from'],
    'date_to' => $_GET['date_to'] ?? $data['to'],
    'customer' => (int)($_GET['customer'] ?? 0),
    'user' => (int)($_GET['user'] ?? 0),
]);

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-graph-up-arrow me-2"></i>Müşteri Kârlılığı</h1>
        <div class="page-subtitle">
            <?= e(date('d.m.Y', strtotime($data['from']))) ?> – <?= e(date('d.m.Y', strtotime($data['to']))) ?>
            · gelir − maliyet − destek − risk karşılığı
        </div>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Müşteriler</a>
</div>

<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-1">Başlangıç</label>
                <input type="date" class="form-control" name="date_from" value="<?= e($data['from']) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1">Bitiş</label>
                <input type="date" class="form-control" name="date_to" value="<?= e($data['to']) ?>">
            </div>
            <div class="col-md-6 d-flex gap-2">
                <button type="submit" class="btn btn-app"><i class="bi bi-funnel me-1"></i> Uygula</button>
                <a href="profitability.php" class="btn btn-outline-secondary">Bu yıl</a>
            </div>
        </form>

        <a href="profitability_export.php?<?= e($exportQuery) ?>" class="btn btn-outline-success" title="CSV olarak indir">
            <i class="bi bi-download me-1"></i> CSV
        </a>

<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));">
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-cash-stack"></i></span>
            <span class="chip muted"><?= (int)$totals['customers'] ?> müşteri</span>
        </div>
        <div class="kpi-label">Net Kâr</div>
        <div class="kpi-value"><?= e($money($totals['net'])) ?></div>
        <div class="kpi-foot"><span>Marj: <?= $totals['margin'] === null ? '-' : '%' . number_format($totals['margin'], 1, ',', '.') ?></span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-violet"><i class="bi bi-receipt"></i></span>
            <span class="chip muted">Gelir</span>
        </div>
        <div class="kpi-label">Toplam Gelir</div>
        <div class="kpi-value"><?= e($money($totals['revenue'])) ?></div>
        <div class="kpi-foot"><span>Fatura / sipariş / onaylı teklif</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-box-seam"></i></span>
            <span class="chip muted">S&amp;O + destek</span>
        </div>
        <div class="kpi-label">Toplam Maliyet</div>
        <div class="kpi-value"><?= e($money($totals['cogs'] + $totals['support'])) ?></div>
        <div class="kpi-foot"><span><?= e($money($totals['cogs'])) ?> tedarik · <?= e($money($totals['support'])) ?> destek</span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon is-danger"><i class="bi bi-shield-exclamation"></i></span>
            <span class="chip muted">Risk</span>
        </div>
        <div class="kpi-label">Risk Karşılığı</div>
        <div class="kpi-value"><?= e($money($totals['risk'])) ?></div>
        <div class="kpi-foot"><span>Açık alacak: <?= e($money($totals['outstanding'])) ?></span></div>
    </div>
    <div class="kpi-card">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-clock-history"></i></span>
            <span class="chip muted">Destek</span>
        </div>
        <div class="kpi-label">Destek Yükü</div>
        <div class="kpi-value"><?= number_format($totals['hours'], 1, ',', '.') ?> sa</div>
        <div class="kpi-foot"><span><?= (int)$totals['tickets'] ?> çağrı · çağrı başı <?= e($money($ticketCost)) ?></span></div>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($rows)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-graph-up-arrow"></i></div>
                <h5>Seçilen dönemde veri yok</h5>
                <p>Bu aralıkta onaylı teklif, sipariş, fatura veya satın alma kaydı bulunmuyor.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Müşteri</th>
                            <th class="text-end">Gelir</th>
                            <th>Kaynak</th>
                            <th class="text-end">S&amp;O Maliyeti</th>
                            <th class="text-end">Destek</th>
                            <th class="text-end">Risk Karşılığı</th>
                            <th class="text-end">Net Kâr</th>
                            <th class="text-end">Marj</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td>
                                <a href="view.php?id=<?= (int)$row['id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= e(reportCustomerLabel($row['customer'])) ?>
                                </a>
                                <?php if (!(int)$row['customer']['is_active']): ?>
                                    <span class="badge bg-secondary ms-1">pasif</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end"><?= e($money($row['revenue'])) ?></td>
                            <td><span class="chip muted"><?= e($row['source']) ?></span></td>
                            <td class="text-end">
                                <?= e($money($row['cogs'])) ?>
                                <?php if ($row['po_count'] > 0): ?>
                                    <div class="small text-muted"><?= (int)$row['po_count'] ?> PO</div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?= e($money($row['support'])) ?>
                                <?php if ($row['tickets'] > 0 || $row['hours'] > 0): ?>
                                    <div class="small text-muted">
                                        <?= (int)$row['tickets'] ?> çağrı · <?= number_format($row['hours'], 1, ',', '.') ?> sa
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?= e($money($row['provision'])) ?>
                                <?php if ($row['outstanding'] > 0): ?>
                                    <div class="small text-muted">açık <?= e($money($row['outstanding'])) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end fw-bold <?= $row['net'] < 0 ? 'text-danger' : 'text-success' ?>">
                                <?= e($money($row['net'])) ?>
                            </td>
                            <td class="text-end">
                                <span class="badge <?= $marginBadge($row['margin']) ?>">
                                    <?= $row['margin'] === null ? '-' : '%' . number_format($row['margin'], 1, ',', '.') ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td>TOPLAM (<?= (int)$totals['customers'] ?> müşteri)</td>
                            <td class="text-end"><?= e($money($totals['revenue'])) ?></td>
                            <td></td>
                            <td class="text-end"><?= e($money($totals['cogs'])) ?></td>
                            <td class="text-end"><?= e($money($totals['support'])) ?></td>
                            <td class="text-end"><?= e($money($totals['risk'])) ?></td>
                            <td class="text-end"><?= e($money($totals['net'])) ?></td>
                            <td class="text-end">
                                <?= $totals['margin'] === null ? '-' : '%' . number_format($totals['margin'], 1, ',', '.') ?>
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mt-3">
    <div class="card-body small text-muted">
        <strong>Hesaplama:</strong> Net kâr = Gelir − S&amp;O maliyeti − destek maliyeti − kredi riski karşılığı.
        Gelir, müşteride bulunan en kesin kaynaktan alınır (fatura → sipariş → onaylı teklif) ve KDV hariçtir.
        S&amp;O maliyeti müşteriye bağlı satın alma siparişlerinin <code>total_amount</code> toplamıdır.
        Destek maliyeti, müşteri projelerine girilen sürenin saat ücretiyle çarpımı ile çağrı başına
        <?= e($money($ticketCost)) ?> sabit maliyetin toplamıdır.
        Risk karşılığı, vadesi geçen açık alacağa yaş bazlı oran uygulanır
        (1–30 gün %5, 31–60 gün %15, 61–90 gün %25, 90+ gün %40).
        Tüm tutarlar <?= e($currency) ?> kabul edilir; faturalar <code>exchange_rate</code> ile çevrilir.
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
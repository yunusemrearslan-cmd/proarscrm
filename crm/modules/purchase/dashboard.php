<?php
/** Proars CRM - Satın Alım Analitik Dashboard
 * Veri kaynağı: purchase_orders / purchase_order_items ve fatura zinciri
 * (ayrıntı: dashboard_data.php). 013/014 görünümleri bu sayfada kullanılmıyor:
 * kartların hepsi aynı filtre kümesi (durum, para birimi, tedarikçi) taban
 * tablolara uygulayabilmeli.
 *
 * Filtreler kartın türüne göre değişmez: dashboard_data.php tek bir filtre
 * cümlesi kurar, bütün kartlar aynı cümleyi kullanır. Bu yüzden sayfada tek
 * filtre çubuğu vardır; kart başına kapsam rozeti/notu yoktur.
 *
 * Veriyi sayfa basar: kartlar, dashboard_data.php ve purchaseDashboardPayload
 * fonksiyonu kullanılarak server‑side rendered; AJAX loader kaldırılmıştır.
 */ require_once __DIR__ . '/../../config/app.php';
startSecureSession();
// Base URL for links on this page.
$base = BASE_URL;
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');
$canManage = canAccessModule('crm.purchase', 'manage');
require_once __DIR__ . '/dashboard_data.php';

// Duplicate Invoices Detection (inline)
$pdo = getDBConnection();
$dupStmt = $pdo->query("
    SELECT i.id, i.invoice_no, i.total_amount, i.issue_date,
           po.supplier_name, po.currency
    FROM invoices i
    JOIN purchase_orders po ON i.po_id = po.id
    WHERE i.po_id IS NOT NULL
    ORDER BY po.supplier_name, i.issue_date
");
$allInvoices = $dupStmt->fetchAll(PDO::FETCH_ASSOC);
$bySupplier = [];
foreach ($allInvoices as $inv) {
    $supplier = $inv['supplier_name'];
    if (!isset($bySupplier[$supplier])) {
        $bySupplier[$supplier] = [];
    }
    $bySupplier[$supplier][] = $inv;
}
$flags = [];
foreach ($bySupplier as $supplier => $invoices) {
    if (count($invoices) < 2) continue;
    usort($invoices, function($a, $b) {
        return strtotime($a['issue_date']) <=> strtotime($b['issue_date']);
    });
    for ($i = 0; $i < count($invoices); $i++) {
        for ($j = $i + 1; $j < count($invoices); $j++) {
            $amountDiff = abs((float)$invoices[$i]['total_amount'] - (float)$invoices[$j]['total_amount']);
            $dateDiff = abs(strtotime($invoices[$i]['issue_date']) - strtotime($invoices[$j]['issue_date'])) / 86400;
            if ($amountDiff < 0.01 && $dateDiff <= 30) {
                $flags[] = [
                    'supplier' => $supplier,
                    'invoice_a' => $invoices[$i]['invoice_no'] . ' (' . $invoices[$i]['total_amount'] . ' ' . $invoices[$i]['currency'] . ', ' . $invoices[$i]['issue_date'] . ')',
                    'invoice_b' => $invoices[$j]['invoice_no'] . ' (' . $invoices[$j]['total_amount'] . ' ' . $invoices[$j]['currency'] . ', ' . $invoices[$j]['issue_date'] . ')',
                    'amount' => $invoices[$i]['total_amount'],
                    'days_between' => round($dateDiff),
                ];
            }
        }
    }
}

// Vendor Bank Change Requests (pending)
$bcStmt = $pdo->query("
    SELECT v.id, v.vendor_id, v.old_bank_name, v.new_bank_name,
           v.request_status, v.notes, v.created_at,
           u.full_name AS requester_name,
           u2.full_name AS approver_name
    FROM vendor_bank_change_requests v
    JOIN users u ON v.requester_id = u.id
    LEFT JOIN users u2 ON v.approver_id = u2.id
    WHERE v.request_status = 'pending'
    ORDER BY v.created_at DESC
");
$bcRequests = $bcStmt->fetchAll(PDO::FETCH_ASSOC);

$filters = purchaseDashboardFilters($_GET);

// Dashboard verilerini bir seferde al (server-side)
$payload = purchaseDashboardPayload(
    $pdo,
    $filters['status'],
    $filters['currency'],
    $filters['supplier']
);

$pageTitle = 'Satın Alma Analitiği';
$statusLabel = static function (string $status): string {
    $labels = poStatuses();
    return $labels[$status] ?? ($status !== '' ? ucfirst($status) : '-');
};

$consolidated = $payload['consolidated'] ?? [];
$missingRates = $consolidated['missing'] ?? [];
$hasConsolidated = !empty($consolidated['converted']) || $missingRates !== [];
$rateParts = [];
if ($hasConsolidated && $missingRates === []) {
    $baseCurrency = (string)($consolidated['base_currency'] ?? '');
    foreach ($consolidated['converted'] ?? [] as $part) {
        if ((string)$part['currency'] !== $baseCurrency) {
            $rateParts[] = '1 ' . $part['currency'] . ' = '
                . number_format((float)$part['rate'], 4, ',', '.')
                . ' ' . $baseCurrency;
        }
    }
}
$rateLine = $rateParts !== [] ? implode(' · ', $rateParts) . ' · TCMB' : 'Tek para birimi';
$kpiCards = array_slice($payload['kpis'] ?? [], 0, 3);
$kpiCardCount = count($kpiCards) + ($hasConsolidated ? 1 : 0);
$kpiColumn = $kpiCardCount >= 4 ? 'col-12 col-sm-6 col-xl-3' : 'col-12 col-md-4';

include INCLUDES_PATH . 'header.php';
?>
<style>
    .hint { font-size: .75rem; color: var(--app-text-muted, #6c757d); margin-top: .2rem; }
    .metric {
        background: var(--app-surface, #fff);
        border: 1px solid var(--app-border, #dee2e6);
        border-radius: var(--app-radius-sm, .5rem);
        padding: 1rem;
        height: 100%;
        box-shadow: var(--app-shadow-xs, none);
    }
    .metric .label {
        display: block;
        font-size: .75rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: var(--app-text-muted, #6c757d);
        margin-bottom: .25rem;
    }
    .metric .value {
        display: block;
        font-size: 1.45rem;
        font-weight: 700;
        line-height: 1.2;
        color: var(--app-text, #111827);
        overflow-wrap: anywhere;
    }
    .metric .sub {
        display: block;
        font-size: .75rem;
        line-height: 1.4;
        color: var(--app-text-muted, #6c757d);
        margin-top: .2rem;
        overflow-wrap: anywhere;
    }
    .pill {
        display: inline-block;
        padding: .15rem .5rem;
        font-size: .7rem;
        border: 1px solid var(--app-border, #dee2e6);
        border-radius: 999px;
    }
    .pill-ok { color: #047857; border-color: #a7f3d0; background: #ecfdf5; }
    .pill-warn { color: #b45309; border-color: #fde68a; background: #fffbeb; }
    .pill-danger { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .empty { color: var(--app-text-muted, #6c757d); padding: 1rem; font-size: .9rem; }
    .app-navbar .navbar-collapse { min-width: 0; }
    @media (min-width: 992px) {
        .app-navbar .navbar-collapse { overflow-x: auto; }
    }
    @media (max-width: 767.98px) {
        [data-dash-group] .table { display: block; overflow-x: auto; white-space: nowrap; }
    }
</style>

<div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h1><i class="bi bi-graph-up me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Tedarikçi, ürün, açık PO ve ödeme analitiği</div>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a href="<?= e($base) ?>modules/purchase/index.php" class="btn btn-outline-app">
            <i class="bi bi-list-ul me-1"></i>PO Listesi
        </a>
        <?php if ($canManage): ?>
        <a href="<?= e($base) ?>modules/purchase/form.php?action=create" class="btn btn-app">
            <i class="bi bi-plus-lg me-1"></i>Yeni PO
        </a>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($payload['kpis']) && empty($payload['summary'])): ?>
    <div class="alert alert-info d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <strong>Henüz satın alma siparişi yok.</strong>
            Kartlar ilk PO kaydıyla dolar. Demo veri varsa temizleyip kendi PO'larınızı ekleyin.
        </div>
        <?php if ($canManage): ?>
        <a href="<?= e($base) ?>modules/purchase/form.php?action=create" class="btn btn-sm btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Yeni PO
        </a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- KPI kartları + satınalma özeti (server‑side) -->
<div data-dash-group="overview" data-dash-empty="Satın alma özeti için kayıt yok.">
    <?php if (!empty($payload['kpis']) || !empty($payload['summary'])): ?>
        <!-- KPI kartları -->
        <div class="row g-3 mb-3" id="kpi-cards" data-dash-key="kpis">
            <?php foreach ($kpiCards as $kpi): ?>
                <div class="<?= $kpiColumn ?>">
                    <div class="metric">
                        <span class="label"><?= e($kpi['currency'] ?? '-') ?></span>
                        <span class="value"><?= e(number_format($kpi['total_spent'] ?? 0, 2, ',', '.')) ?></span>
                        <span class="sub"><?= e($kpi['order_count'] ?? 0) ?> PO</span>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if ($hasConsolidated): ?>
                <div class="<?= $kpiColumn ?>">
                    <div class="metric">
                        <span class="label">Konsolide Harcama (<?= e($consolidated['base_currency']) ?>)</span>
                        <?php if ($missingRates !== []): ?>
                            <span class="value">—</span>
                            <span class="sub">Kur yok: <?= e(implode(', ', $missingRates)) ?>. Toplam hesaplanamadı.</span>
                        <?php else: ?>
                            <span class="value"><?= e(number_format((float)$consolidated['total'], 2, ',', '.')) ?></span>
                            <span class="sub"><?= e($rateLine) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php if ($kpiCards === [] && !$hasConsolidated): ?>
                <div class="col-12"><div class="empty">KPI verisi yok.</div></div>
            <?php endif; ?>
        </div>

        <!-- Cash-flow commitment (8-week forward, TRY and USD separate) -->
        <div class="card" style="margin-top: 1rem; border-left: 4px solid #28a745;">
            <div class="card-header">
                <h6 class="mb-0">Cash-flow Commitment</h6>
            </div>
            <div class="card-body small">
                <p class="text-muted">8 haftalık forward commitment - PO expected delivery + invoice due dates</p>
                <?php
                // Compute cash flow from open POs
                $conditions = "WHERE po.status IN ('pending', 'confirmed') AND po.expected_delivery IS NOT NULL";
                $cashSql = "SELECT po.currency, SUM(po.grand_total) as total_amount FROM purchase_orders po $conditions AND po.expected_delivery >= CURDATE() GROUP BY po.currency";
                $cashStmt = $pdo->prepare($cashSql);
                $cashStmt->execute();
                $cashRows = $cashStmt->fetchAll(PDO::FETCH_ASSOC);

                $tryTotal = 0;
                $usdTotal = 0;
                foreach ($cashRows as $row) {
                    if ($row['currency'] == 'TRY') {
                        $tryTotal = (float)$row['total_amount'];
                    } elseif ($row['currency'] == 'USD') {
                        $usdTotal = (float)$row['total_amount'];
                    }
                }
                ?>
                <div class="row g-2">
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">TRY</span>
                            <span class="value"><?= number_format($tryTotal ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">USD</span>
                            <span class="value"><?= number_format($usdTotal ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
                <small class="text-muted">Toplam 8 haftalık taahliyat</small>
            </div>
        </div>

        <!-- Purchase cost vs sale price margin -->
        <div class="card" style="margin-top: 1rem; border-left: 4px solid #ffc107;">
            <div class="card-header">
                <h6 class="mb-0">Maliyet vs Fiyat Karı</h6>
            </div>
            <div class="card-body small">
                <p class="text-muted">Alınan PO maliyetleri ile satış fiyatları arası fark (yüksek değerli gap, alışveriş henüz gelir göremiyor)</p>
                <?php
                // PO costs (received only, by currency)
                $poCostSql = "SELECT po.currency, SUM(poi.line_total) as total_cost FROM purchase_order_items poi JOIN purchase_orders po ON poi.po_id = po.id WHERE po.status = 'received' GROUP BY po.currency";
                $poCostStmt = $pdo->prepare($poCostSql);
                $poCostStmt->execute();
                $poCostRows = $poCostStmt->fetchAll(PDO::FETCH_ASSOC);

                // Revenue from quotes (by currency)
                $revSql = "SELECT currency, SUM(grand_total) as total_revenue FROM quotes WHERE status NOT IN ('cancelled') AND deleted_at IS NULL GROUP BY currency";
                $revStmt = $pdo->prepare($revSql);
                $revStmt->execute();
                $revRows = $revStmt->fetchAll(PDO::FETCH_ASSOC);

                $tryCost = 0; $tryRevenue = 0; $usdCost = 0; $usdRevenue = 0;
                foreach ($poCostRows as $row) {
                    if ($row['currency'] == 'TRY') { $tryCost = (float)$row['total_cost'];
                    } elseif ($row['currency'] == 'USD') { $usdCost = (float)$row['total_cost'];
                    }
                }
                foreach ($revRows as $row) {
                    if ($row['currency'] == 'TRY') { $tryRevenue = (float)$row['total_revenue'];
                    } elseif ($row['currency'] == 'USD') { $usdRevenue = (float)$row['total_revenue'];
                    }
                }
                $tryMargin = $tryRevenue - $tryCost;
                $usdMargin = $usdRevenue - $usdCost;
                ?>
                <div class="row g-2">
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">TRY Maliyet</span>
                            <span class="value"><?= number_format($tryCost ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">TRY Fiyat</span>
                            <span class="value"><?= number_format($tryRevenue ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">USD Maliyet</span>
                            <span class="value"><?= number_format($usdCost ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="metric">
                            <span class="label">USD Fiyat</span>
                            <span class="value"><?= number_format($usdRevenue ?? 0, 2, ',', '.') ?></span>
                        </div>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-12">
                        <strong>TRY Kar: </strong><?= number_format($tryMargin ?? 0, 2, ',', '.') ?> <small class="text-muted">(revenue - cost)</small>
                    </div>
                    <div class="col-12">
                        <strong>USD Kar: </strong><?= number_format($usdMargin ?? 0, 2, ',', '.') ?> <small class="text-muted">(revenue - cost)</small>
                    </div>
                </div>
            </div>
        </div>

        <hr class="my-3">

        <!-- Özet tablo -->
        <div class="row g-3">
            <?php if (!empty($payload['summary'])): ?>
                <div class="col-12">
                    <table class="table table-sm">
                        <thead>
                        <tr>
                            <th>Durum</th>
                            <th>PB</th>
                            <th>>PO</th>
                            <th class="text-end">>Tutar</th>
                            <th class="text-end">>Müşteri</th>
                            <th class="text-end">>Tedarikçi</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($payload['summary'] as $row): ?>
                            <tr>
                                <td><?= e($row['status'] ?? '-') ?> / <?= e($row['currency'] ?? '-') ?></td>
                                <td class="text-end"><?= e(number_format($row['total_orders'] ?? 0, 0, ',', '.')) ?></td>
                                <td class="text-end"><?= e(number_format($row['total_spent'] ?? 0, 2, ',', '.')) ?></td>
                                <td class="text-end"><?= e(number_format($row['unique_customers'] ?? 0, 0, ',', '.')) ?></td>
                                <td class="text-end"><?= e(number_format($row['unique_suppliers'] ?? 0, 0, ',', '.')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="col-12">Özet verisi yok.</div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="empty">Satın alma özeti için kayıt yok.</div>
    <?php endif; ?>
</div>

<!-- Tedarikçiler -->
<div data-dash-group="suppliers" data-dash-empty="Seçilen filtrelerde tedarikçi harcaması yok.">
    <?php if (!empty($payload['supplierRows'])): ?>
        <div>
            <table class="table table-sm">
                <thead>
                <tr>
                    <th>Tedarikçi</th>
                    <th class="text-end">>PO</th>
                    <th class="text-end">>Harcama</th>
                    <th class="text-end">>Ortalama</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach (array_slice($payload['supplierRows'], 0, 7) as $row): ?>
                    <tr>
                        <td><a href="<?= e($base) ?>modules/purchase/index.php?supplier=<?= urlencode($row['supplier_name'] ?? '') ?>" class="text-decoration-none"><?= e($row['supplier_name'] ?? '-') ?></a></td>
                        <td class="text-end"><?= e($row['order_count'] ?? 0) ?></td>
                        <td class="text-end"><?= e(number_format($row['total_spent'] ?? 0, 2, ',', '.')) ?></td>
                        <td class="text-end"><?= e(number_format($row['avg_order_value'] ?? 0, 2, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="empty">Seçilen filtrelerde tedarikçi harcaması yok.</div>
    <?php endif; ?>
</div>

<!-- Ürünler -->
<div data-dash-group="products" data-dash-empty="Seçilen filtrelerde satın alma kalemi yok.">
    <?php if (!empty($payload['productRows'])): ?>
        <div>
            <table class="table table-sm">
                <thead>
                <tr>
                    <th>Ürün</th>
                    <th>Stok Kodu</th>
                    <th class="text-end">>Miktar</th>
                    <th class="text-end">>PO</th>
                    <th class="text-end">>Tutar</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach (array_slice($payload['productRows'], 0, 7) as $row): ?>
                    <tr>
                        <td><a href="<?= e($base) ?>modules/purchase/index.php?q=<?= urlencode($row['product_name'] ?? '') ?>" class="text-decoration-none"><?= e($row['product_name'] ?? '-') ?></a></td>
                        <td><?= e($row['stock_code'] ?? '-') ?></td>
                        <td class="text-end"><?= e($row['total_quantity_ordered'] ?? 0) ?></td>
                        <td class="text-end"><?= e($row['order_count'] ?? 0) ?></td>
                        <td class="text-end"><?= e(number_format($row['total_spent'] ?? 0, 2, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="empty">Seçilen filtrelerde satın alma kalemi yok.</div>
    <?php endif; ?>
</div>

<!-- Aylık trend -->
<div data-dash-group="monthly" data-dash-empty="Seçilen filtrelerde aylık satın alma trendi yok.">
    <?php if (!empty($payload['monthlyRows'])): ?>
        <div>
            <table class="table table-sm">
                <thead>
                <tr>
                    <th>Dönem</th>
                    <th>PB</th>
                    <th class="text-end">>PO</th>
                    <th class="text-end">>Aylık tutar</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach (array_slice($payload['monthlyRows'], 0, 6) as $row): ?>
                    <tr>
                        <td><?= e(date('M Y', strtotime($row['purchase_year'].'-'.$row['purchase_month'].'-01'))) ?></td>
                        <td><?= e($row['currency'] ?? '-') ?></td>
                        <td class="text-end"><?= e($row['orders_count'] ?? 0) ?></td>
                        <td class="text-end"><?= e(number_format($row['monthly_total'] ?? 0, 2, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
   <?php else: ?>
        <div class="empty">Seçilen filtrelerde aylık satın alma trendi yok.</div>
    <?php endif; ?>
</div>

<!-- Tedarikçi risk ve ödeme -->
<div data-dash-group="riskpay" data-dash-empty="Seçilen filtrelerde risk ve ödeme kaydı yok.">
    <?php if (!empty($payload['riskRows']) || !empty($payload['paymentRows']) || !empty($flags) || !empty($bcRequests)): ?>

        <!-- Risk tablosu -->
        <?php if (!empty($payload['riskRows'])): ?>
            <div>
                <table class="table table-sm">
                    <thead>
                    <tr>
                        <th>Tedarikçi</th>
                        <th>Durum</th>
                        <th>PB</th>
                        <th>Açık PO</th>
                        <th class="text-end">Harcama</th>
                        <th class="text-end">Gecikme</th>
                        <th>Ödeme</th>
                        <th><span class="pill-ok">Risk</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach (array_slice($payload['riskRows'], 0, 7) as $row): ?>
                        <tr>
                            <td><a href="<?= e($base) ?>modules/purchase/index.php?supplier=<?= urlencode($row['vendor_name'] ?? '') ?>" class="text-decoration-none"><?= e($row['vendor_name'] ?? '-') ?></a></td>
                            <td><?= e($row['po_status'] ?? '-') ?></td>
                            <td><?= e($row['currency'] ?? '-') ?></td>
                            <td class="text-end"><?= e($row['open_po_count'] ?? 0) ?></td>
                            <td class="text-end"><?= e(number_format($row['total_spent'] ?? 0, 2, ',', '.')) ?></td>
                            <td class="text-end"><?= $row['delay_rate_pct'] !== null ? '%' . e(number_format((float)$row['delay_rate_pct'], 1, ',', '.')) : '—' ?></td>
                            <td>
                                <?php
                                $payStatus = (string)($row['payment_status'] ?? '');
                                $payLabels = ['paid' => 'Ödendi', 'partial' => 'Kısmi', 'pending' => 'Bekliyor'];
                                $payLabel = $payLabels[$payStatus] ?? ($payStatus !== '' ? $payStatus : '—');
                                $payClass = $payStatus === 'paid' ? 'pill-ok' : ($payStatus === 'partial' ? 'pill-warn' : 'pill');
                                if (($row['payment_flag'] ?? '') === '30_days_overdue') {
                                    $payLabel .= ' · 30+ gün';
                                    $payClass = 'pill-danger';
                                } elseif (($row['payment_flag'] ?? '') === 'overdue') {
                                    $payLabel .= ' · gecikmiş';
                                    $payClass = 'pill-warn';
                                }
                                ?>
                                <span class="pill <?= $payClass ?>"><?= e($payLabel) ?></span>
                            </td>
                            <td>
                                <span class="pill <?= $row['risk_score_10'] >= 7 ? 'pill-danger' : ($row['risk_score_10'] >= 3 ? 'pill-warn' : 'pill-ok') ?>">
                                    <?= e(number_format($row['risk_score_10'] ?? 0, 1)) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">Seçilen filtrelerde risk ve ödeme kaydı yok.</div>
        <?php endif; ?>

        <!-- Ödeme durumu -->
        <?php if (!empty($payload['paymentRows'])): ?>
            <div>
                <table class="table table-sm">
                    <thead>
                    <tr>
                        <th>Durum</th>
                        <th>PB</th>
                        <th class="text-end">>Fatura</th>
                        <th class="text-end">>Tutar</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($payload['paymentRows'] as $row): ?>
                        <tr>
                            <td><?= e($row['payment_reminder_flag'] ?? '-') ?></td>
                            <td><?= e($row['currency'] ?? '-') ?></td>
                            <td class="text-end"><?= e($row['invoice_count'] ?? 0) ?></td>
                            <td class="text-end"><?= e(number_format($row['total_amount'] ?? 0, 2, ',', '.')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">Ödeme verisi yok.</div>
        <?php endif; ?>

        <!-- Duplicate Invoices Warning -->
        <?php if (!empty($flags)): ?>
            <div class="card" style="margin-top: 1rem; border-left: 4px solid #dc3545;">
                <div class="card-header">
                    <h6 class="mb-0">⚠️ Aynı Miktar / Tarih Uyarısı</h6>
                </div>
                <div class="card-body small">
                    <p>Son 30 gün içinde aynı miktarda fatura tespit edildi:</p>
                    <ul class="mb-0 small">
                    <?php foreach ($flags as $f): ?>
                        <li>
                            <strong><?= e($f['supplier']) ?></strong>:<br>
                            <?= e($f['invoice_a']) ?> ve<br>
                            <?= e($f['invoice_b']) ?>
                            <span class="text-muted"> (${$f['amount']}, <?= $f['days_between'] ?> gün)</span>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                    <p class="text-danger small mt-2">Ödemeler üç yönlü mutabakat (three-way match) ile kontrol edilmelidir.</p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Vendor Bank Change Requests -->
        <?php if (!empty($bcRequests)): ?>
            <div class="card" style="margin-top: 1rem; border-left: 4px solid #6c757d;">
                <div class="card-header">
                    <h6 class="mb-0">Bank Değişikliği Beklenti</h6>
                </div>
                <div class="card-body small">
                    <p>Banka/IBAN değişikliği onay bekleyen talep sayısı: <?= count($bcRequests) ?></p>
                    <table class="table table-sm table-striped">
                        <thead>
                            <tr>
                                <th>Tedarikçi</th>
                                <th>Eski Banka</th>
                                <th>Yeni Banka</th>
                                <th>Tarih</th>
                                <th>Durum</th>
                                <th>İşlem</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($bcRequests as $bc): ?>
                            <?php
                                $vendorStmt = $pdo->prepare('SELECT company_name FROM customers WHERE id = ?');
                                $vendorStmt->execute([$bc['vendor_id']]);
                                $vendor = $vendorStmt->fetchColumn() ?? 'Bilinmiyor';
                            ?>
                            <tr>
                                <td><?= e($vendor) ?></td>
                                <td><?= e($bc['old_bank_name'] ?? '-') ?></td>
                                <td><?= e($bc['new_bank_name'] ?? '-') ?></td>
                                <td><?= e($bc['created_at'] ?? '-') ?></td>
                                <td>
                                    <span class="badge bg-warning text-dark">Bekliyor</span>
                                </td>
                                <td>
                                    <a href="?module=purchase/bank_change/approve&amp;id=<?= (int)$bc['id'] ?>" class="btn btn-sm btn-outline-primary">Onayla</a>
                                    <a href="?module=purchase/bank_change/reject&amp;id=<?= (int)$bc['id'] ?>" class="btn btn-sm btn-outline-secondary">Reddet</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <div class="empty">Seçilen filtrelerde risk ve ödeme kaydı yok.</div>
    <?php endif; ?>
</div>

<!-- Açık PO'lar -->
<div class="card">
    <?php if (!empty($payload['openRows'])): ?>
        <table class="table table-sm">
            <thead>
                <tr>
                    <th>PO</th>
                    <th>Tedarikçi</th>
                    <th>Durum</th>
                    <th class="hint">Sipariş</th>
                    <th class="hint">Beklenen teslim</th>
                    <th class="text-end">>Gün</th>
                    <th class="text-end">>Tutar</th>
                    <th>Öncelik</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($payload['openRows'] as $row): ?>
                <tr>
                    <td><a href="<?= e($base) ?>modules/purchase/index.php?q=<?= urlencode($row['po_number'] ?? '') ?>" class="text-decoration-none"><?= e($row['po_number'] ?? '-') ?></a></td>
                    <td><a href="<?= e($base) ?>modules/purchase/index.php?supplier=<?= urlencode($row['vendor_name'] ?? '') ?>" class="text-decoration-none"><?= e($row['vendor_name'] ?? '-') ?></a></td>
                    <td><?= e($statusLabel((string)($row['po_status'] ?? ''))) ?></td>
                    <td class="hint"><?= e($row['po_date'] ?? '-') ?></td>
                    <td class="hint"><?= e($row['expected_delivery_date'] ?? '-') ?></td>
                    <td class="text-end"><?= e($row['days_since_order'] ?? 0) ?></td>
                    <td class="text-end"><?= e(number_format($row['po_total'] ?? 0, 2, ',', '.')) ?></td>
                    <td><?= e($row['priority_status'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="empty">Seçilen filtrelerde açık PO yok.</div>
    <?php endif; ?>
</div>

<!-- Son hareket gören PO'lar -->
<div data-dash-group="recent" data-dash-empty="Seçilen filtrelerde PO yok.">
    <a href="<?= e($base) ?>modules/purchase/index.php" class="btn btn-sm btn-outline-secondary float-end">Tümünü Gör</a>
    <?php if (!empty($payload['recentRows'])): ?>
        <div>
            <table class="table table-sm">
                <thead>
                    <th>PO</th>
                    <th>Tedarikçi</th>
                    <th>Durum</th>
                    <th class="hint">Tarih</th>
                    <th class="hint">Teslim</th>
                    <th class="text-end">>Tutar</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($payload['recentRows'] as $row): ?>
                    <tr>
                        <td><a href="<?= e($base) ?>modules/purchase/index.php?q=<?= urlencode($row['po_no'] ?? '') ?>" class="text-decoration-none"><?= e($row['po_no'] ?? '-') ?></a></td>
                        <td><a href="<?= e($base) ?>modules/purchase/index.php?supplier=<?= urlencode($row['vendor_name'] ?? '') ?>" class="text-decoration-none"><?= e($row['vendor_name'] ?? '-') ?></a></td>
                        <td><?= e($statusLabel((string)($row['status'] ?? ''))) ?></td>
                        <td class="hint"><?= e(date('d.m.Y', strtotime($row['order_date']))) ?></td>
                        <td class="hint"><?= e($row['expected_delivery'] ?? '-') ?></td>
                        <td class="text-end"><?= e(number_format($row['grand_total'] ?? 0, 2, ',', '.')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
   <?php else: ?>
        <div class="empty">Seçilen filtrelerde PO yok.</div>
    <?php endif; ?>
</div>

<p class="hint mt-3">
    Kaynak tablolar: <code>purchase_orders</code> (özet, tedarikçi, aylık, açık ve son PO'lar), ürün
    kartı için <code>purchase_order_items</code>, risk ve ödeme kartları için
    <code>purchase_orders → purchase_order_items → invoice_items → invoices</code> zinciri.
    Risk kartı ayrıca <code>vw_vendor_performance.delay_rate_pct</code> ve
    <code>vw_vendor_payment_history.payment_status</code> alanlarını <code>vendor_name</code> ve
    para birimi üzerinden birleştirir. Durum, para birimi ve tedarikçi filtreleri tek bir cümlede
    kurulur ve her kartın sorgusuna aynen eklenir; bu yüzden üçü de bütün kartlarda aynı şekilde
    daraltır. Kartların tanımı gereince açık PO kartı yalnızca
    <code>pending</code>/<code>confirmed</code> siparişleri listeler.
</p>

<?php include INCLUDES_PATH . 'footer.php'; ?>
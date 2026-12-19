<?php
/**
 * Proars CRM - Birleşik Raporlar (CRM + IT SM)
 * Tarih aralığı, müşteri ve kullanıcı filtreleri; tüm özet kartlar
 * ve tablolar seçilen filtreye göre hesaplanır. PDF/Excel dışa aktarma
 * aynı filtreleri ve aynı veri katmanını kullanır.
 */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';

$pdo = getDBConnection();
$pageTitle = 'Raporlar (CRM + IT SM)';

// ---------------- Filtreler ve veri ----------------
$f = reportFilters($_GET);
$from = $f['from'];
$to = $f['to'];
$customerFilter = $f['customer'];
$userFilter = $f['user'];

$crmData = buildCrmReportData($pdo, $f);
$customers = $crmData['customers'];
$users = $crmData['users'];
$quoteStats = $crmData['quoteStats'];
$quoteCurrencies = $crmData['quoteCurrencies'];
$topCustomers = $crmData['topCustomers'];
$monthlyQuotes = $crmData['monthlyQuotes'];
$quoteOwners = $crmData['quoteOwners'];
$customerCount = $crmData['customerCount'];
$productCount = $crmData['productCount'];
$canViewCosts = canViewCosts();
$marginData = $canViewCosts
    ? buildMarginReportData($pdo, $f)
    : ['products' => [], 'customers' => [], 'fallback_lines' => 0];
$productMargins = $marginData['products'];
$customerMargins = $marginData['customers'];
$marginFallbackLines = (int)$marginData['fallback_lines'];

$itsmData = buildItsmReportData($pdo, $f);
// VAT Summary Report Data
$vatData = buildVatSummaryReportData($pdo, $f);
$vatBuckets = $vatData["buckets"];
$vatTotals = $vatData["totals"];
$vatLabels = $vatData["labels"];
$itsm = [
    'open' => $itsmData['open'],
    'breached' => $itsmData['breached'],
    'resolved' => $itsmData['resolved'],
    'avg_hours' => $itsmData['avg_hours'],
    'by_status' => $itsmData['by_status'],
    'by_priority' => $itsmData['by_priority'],
    'top_customers' => $itsmData['open_by_customer'],
    'workload' => $itsmData['open_workload'],
];

$ticketStatusLabels = reportTicketStatusLabels();
$priorityLabels = reportTicketPriorityLabels();
$priorityBadges = ['low' => 'secondary', 'normal' => 'info', 'high' => 'warning', 'critical' => 'danger'];

$filterQuery = reportFilterQuery($f);
$hasFilter = $customerFilter > 0 || $userFilter > 0;

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-graph-up-arrow me-2"></i>Raporlar</h1>
        <p class="text-muted mb-0">
            CRM satış ve IT SM servis göstergeleri · <?= formatDate($from) ?> – <?= formatDate($to) ?>
            <?= $hasFilter ? ' · filtrelenmiş' : '' ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="reports_export.php?format=pdf&amp;<?= e($filterQuery) ?>" class="btn btn-outline-danger" title="Seçili filtrelerle PDF indir">
            <i class="bi bi-filetype-pdf me-1"></i> PDF
        </a>
        <a href="reports_export.php?format=csv&amp;<?= e($filterQuery) ?>" class="btn btn-outline-success" title="Seçili filtrelerle Excel (CSV) indir">
            <i class="bi bi-filetype-csv me-1"></i> Excel
        </a>
        <a href="<?= ITSM_URL ?>reports.php?<?= e($filterQuery) ?>" target="_blank" rel="noopener" class="btn btn-outline-primary">
            <i class="bi bi-tools me-1"></i> IT SM raporları <i class="bi bi-box-arrow-up-right ms-1 small"></i>
        </a>
    </div>
</div>

<!-- Filtreler -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label small">Başlangıç</label>
                <input type="date" name="from" class="form-control form-control-sm" value="<?= e($from) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small">Bitiş</label>
                <input type="date" name="to" class="form-control form-control-sm" value="<?= e($to) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small">Müşteri</label>
                <select name="customer" class="form-select form-select-sm">
                    <option value="0">Tüm müşteriler</option>
                    <?php foreach ($customers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $customerFilter === (int)$c['id'] ? 'selected' : '' ?>><?= e(getCustomerDisplayName($c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Kullanıcı</label>
                <select name="user" class="form-select form-select-sm">
                    <option value="0">Tümü</option>
                    <?php foreach ($users as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= $userFilter === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-fill" type="submit"><i class="bi bi-funnel me-1"></i>Uygula</button>
                <a href="reports.php" class="btn btn-sm btn-outline-secondary" title="Filtreleri sıfırla"><i class="bi bi-x-lg"></i></a>
            </div>
            <div class="col-12">
                <div class="form-text mb-0">
                    Tekliflerde <strong>kullanıcı</strong> = teklifi hazırlayan, IT SM'de atanan teknisyen. Teklif tarihi / çağrı açılış tarihi bu aralıkta olan kayıtlar hesaplanır.
                    <strong>PDF</strong> ve <strong>Excel</strong> düğmeleri seçili filtreleri korur.
                </div>
            </div>
        </form>
    </div>
</div>

<!-- KPI kartları -->
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Teklif (aralık)</div>
            <div class="fs-4 fw-bold"><?= (int)$quoteStats['cnt'] ?></div>
            <div class="small text-success"><?= (int)$quoteStats['approved'] ?> onaylı</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Açık çağrı (aralık)</div>
            <div class="fs-4 fw-bold"><?= $itsm['open'] ?></div>
            <div class="small <?= $itsm['breached'] > 0 ? 'text-danger' : 'text-muted' ?>"><?= $itsm['breached'] ?> SLA ihlali</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Çözülen çağrı (aralık)</div>
            <div class="fs-4 fw-bold"><?= $itsm['resolved'] ?></div>
            <div class="small text-muted">Ort. çözüm: <?= $itsm['avg_hours'] !== null ? $itsm['avg_hours'] . ' saat' : '-' ?></div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Müşteri / Aktif ürün</div>
            <div class="fs-4 fw-bold"><?= $customerCount ?> / <?= $productCount ?></div>
            <div class="small text-muted">Portföy (filtresiz)</div>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <!-- CRM: para birimine göre teklif hacmi -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-cash-stack me-2"></i>Teklif hacmi (filtreli aralık, para birimi bazında)</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Para Birimi</th><th class="text-end">Teklif</th><th class="text-end">Toplam</th></tr></thead>
                    <tbody>
                    <?php if (empty($quoteCurrencies)): ?>
                        <tr><td colspan="3" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($quoteCurrencies as $row): ?>
                        <tr>
                            <td><strong><?= e($row['currency']) ?></strong></td>
                            <td class="text-end"><?= (int)$row['cnt'] ?></td>
                            <td class="text-end fw-bold"><?= formatMoney((float)$row['total'], $row['currency']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- CRM: aylık teklif trendi -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-calendar3 me-2"></i>Aylık teklif trendi (filtreli aralık)</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Ay</th><th class="text-end">Teklif</th><th class="text-end">Onaylı</th><th class="text-end">Dönüşüm</th></tr></thead>
                    <tbody>
                    <?php if (empty($monthlyQuotes)): ?>
                        <tr><td colspan="4" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($monthlyQuotes as $row):
                        $rate = (int)$row['cnt'] > 0 ? round((int)$row['approved'] / (int)$row['cnt'] * 100) : 0; ?>
                        <tr>
                            <td><?= e(date('m.Y', strtotime($row['ym'] . '-01'))) ?></td>
                            <td class="text-end"><?= (int)$row['cnt'] ?></td>
                            <td class="text-end"><?= (int)$row['approved'] ?></td>
                            <td class="text-end fw-bold"><?= $rate ?>%</td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>


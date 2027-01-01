<?php
/**
 * Proars CRM - Dashboard (Kontrol Paneli)
 */
$pageTitle = 'Panel';
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'stock_settings.php';
require_once INCLUDES_PATH . 'quotes.php';

$canSeeCost = canViewCosts();

$pdo = getDBConnection();

// ------------------------------------------------------------
// İstatistikler
// ------------------------------------------------------------
$stats = [];

$stmt = $pdo->query("SELECT COUNT(*) FROM quotes WHERE deleted_at IS NULL");
$stats['total_quotes'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query("SELECT COUNT(*) FROM quotes WHERE status = 'pending' AND deleted_at IS NULL");
$stats['pending_quotes'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query("SELECT COUNT(*) FROM quotes WHERE status = 'approved' AND deleted_at IS NULL");
$stats['approved_quotes'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query("SELECT COUNT(*) FROM quotes WHERE validity_date IS NOT NULL AND validity_date < CURRENT_DATE AND status NOT IN ('approved', 'rejected', 'cancelled') AND deleted_at IS NULL");
$stats['expired_quotes'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query("SELECT COUNT(*) FROM customers WHERE is_active = 1 AND deleted_at IS NULL");
$stats['total_customers'] = (int)$stmt->fetchColumn();

$stmt = $pdo->query("SELECT COUNT(*) FROM products WHERE is_active = 1");
$stats['total_products'] = (int)$stmt->fetchColumn();

// Bu ayki ciro (onaylanan teklifler) — para birimi bazında
$stmt = $pdo->query("SELECT currency, COALESCE(SUM(grand_total), 0) AS total
                     FROM quotes
                     WHERE status = 'approved'
                       AND deleted_at IS NULL
                       AND MONTH(quote_date) = MONTH(CURRENT_DATE())
                       AND YEAR(quote_date) = YEAR(CURRENT_DATE())
                     GROUP BY currency");
$stats['monthly_revenue'] = $stmt->fetchAll();

// Bu yılki onaylanan ciro
$stmt = $pdo->query("SELECT currency, COALESCE(SUM(grand_total), 0) AS total
                     FROM quotes
                     WHERE status = 'approved' AND deleted_at IS NULL AND YEAR(quote_date) = YEAR(CURRENT_DATE())
                     GROUP BY currency");
$yearRevenue = $stmt->fetchAll();

$defaultCurrency = getSetting('default_currency', 'TRY');

// Durum dağılımı
$stmt = $pdo->query("SELECT status, COUNT(*) AS cnt FROM quotes WHERE deleted_at IS NULL GROUP BY status");
$rawStatusCounts = [];
foreach ($stmt->fetchAll() as $row) {
    $rawStatusCounts[$row['status']] = (int)$row['cnt'];
}
$statusCounts = [];
foreach (QUOTE_STATUSES as $code => $info) {
    $statusCounts[$code] = $rawStatusCounts[$code] ?? 0;
}

// Kazanma oranı (onaylanan / onaylanan + reddedilen)
$decided = $stats['approved_quotes'] + ($rawStatusCounts['rejected'] ?? 0);
$stats['win_rate'] = $decided > 0 ? round($stats['approved_quotes'] / $decided * 100) : 0;

// Ortalama teklif tutarı (varsayılan para birimi)
$stmt = $pdo->prepare("SELECT COALESCE(AVG(grand_total), 0) FROM quotes WHERE currency = ? AND grand_total > 0 AND deleted_at IS NULL");
$stmt->execute([$defaultCurrency]);
$stats['avg_quote'] = (float)$stmt->fetchColumn();

// Bu ay / geçen ay teklif adedi (trend)
$stmt = $pdo->query("SELECT
        SUM(MONTH(quote_date) = MONTH(CURRENT_DATE()) AND YEAR(quote_date) = YEAR(CURRENT_DATE())) AS this_month,
        SUM(MONTH(quote_date) = MONTH(CURRENT_DATE() - INTERVAL 1 MONTH) AND YEAR(quote_date) = YEAR(CURRENT_DATE() - INTERVAL 1 MONTH)) AS prev_month
    FROM quotes WHERE deleted_at IS NULL");
$trendRow = $stmt->fetch();
$thisMonth = (int)($trendRow['this_month'] ?? 0);
$prevMonth = (int)($trendRow['prev_month'] ?? 0);
$monthTrend = $prevMonth > 0 ? round((($thisMonth - $prevMonth) / $prevMonth) * 100) : null;

// Son 10 teklif
$profitSelect = $canSeeCost ? ', COALESCE(profit.total_profit, 0) AS total_profit' : '';
$profitJoin = $canSeeCost ? getQuoteProfitJoinSql() : '';
$stmt = $pdo->query("SELECT q.*, c.company_name, c.first_name, c.last_name, c.customer_type
                      {$profitSelect}
                      FROM quotes q
                      LEFT JOIN customers c ON q.customer_id = c.id
                      {$profitJoin}
                      WHERE q.deleted_at IS NULL
                      ORDER BY q.created_at DESC
                      LIMIT 8");
$recentQuotes = $stmt->fetchAll();

// Grafik Verileri (Mevcut Yıl)
$chartQuery = $pdo->query("SELECT MONTH(quote_date) as month, status, COUNT(*) as count, SUM(grand_total) as total_amount
                           FROM quotes
                           WHERE deleted_at IS NULL AND YEAR(quote_date) = YEAR(CURRENT_DATE())
                           GROUP BY month, status");
$chartDataRaw = $chartQuery->fetchAll();

$months = ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
$chartCounts = ['total' => array_fill(0, 12, 0)];
$chartAmounts = ['total' => array_fill(0, 12, 0)];

foreach (QUOTE_STATUSES as $code => $info) {
    $chartCounts[$code] = array_fill(0, 12, 0);
    $chartAmounts[$code] = array_fill(0, 12, 0);
}

foreach ($chartDataRaw as $row) {
    $mIndex = intval($row['month']) - 1;
    $status = $row['status'];
    $cnt = intval($row['count']);
    $amt = floatval($row['total_amount']);

    if (!isset($chartCounts[$status])) {
        $chartCounts[$status] = array_fill(0, 12, 0);
        $chartAmounts[$status] = array_fill(0, 12, 0);
    }

    $chartCounts[$status][$mIndex] += $cnt;
    $chartCounts['total'][$mIndex] += $cnt;
    $chartAmounts[$status][$mIndex] += $amt;
    $chartAmounts['total'][$mIndex] += $amt;
}

// En iyi müşteriler (onaylanan teklifler)
$stmt = $pdo->prepare("SELECT c.id, c.customer_type, c.company_name, c.first_name, c.last_name,
                              SUM(q.grand_total) AS total, COUNT(*) AS quote_count
                       FROM quotes q
                       JOIN customers c ON q.customer_id = c.id
                       WHERE q.status = 'approved' AND q.currency = ? AND q.deleted_at IS NULL
                       GROUP BY c.id, c.customer_type, c.company_name, c.first_name, c.last_name
                       ORDER BY total DESC
                       LIMIT 5");
$stmt->execute([$defaultCurrency]);
$topCustomers = $stmt->fetchAll();
$topMax = 0;
foreach ($topCustomers as $tc) {
    $topMax = max($topMax, (float)$tc['total']);
}

// Geçerliliği yaklaşan teklifler (7 gün)
$stmt = $pdo->query("SELECT q.id, q.quote_no, q.validity_date, q.grand_total, q.currency, q.status,
                            c.company_name, c.first_name, c.last_name, c.customer_type
                     FROM quotes q
                     LEFT JOIN customers c ON q.customer_id = c.id
                     WHERE q.status NOT IN ('approved', 'rejected', 'cancelled')
                       AND q.deleted_at IS NULL
                       AND q.validity_date IS NOT NULL
                       AND q.validity_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                     ORDER BY q.validity_date ASC
                     LIMIT 4");
$expiringQuotes = $stmt->fetchAll();

// Geciken demolarlar
$stmt = $pdo->query("SELECT dt.id, dt.demo_end_date, q.quote_no,
                            c.company_name, c.first_name, c.last_name, c.customer_type
                     FROM demo_tracking dt
                     JOIN quotes q ON dt.quote_id = q.id
                     LEFT JOIN customers c ON q.customer_id = c.id
                     WHERE dt.status = 'teslim_edildi' AND dt.demo_end_date < CURDATE() AND q.deleted_at IS NULL
                     ORDER BY dt.demo_end_date ASC
                     LIMIT 3");
$overdueDemos = $stmt->fetchAll();

$stmt = $pdo->query("SELECT COUNT(*) FROM demo_tracking WHERE status = 'teslim_edildi' AND demo_end_date < CURDATE()");
$overdueDemoTotal = (int)$stmt->fetchColumn();

// Düşük stok: ürün reorder_point, yoksa stock_settings.min_stock_alert
$minimumAlert = stockMinimumAlert($pdo);
$stockThresholdExpr = 'COALESCE(NULLIF(p.reorder_point, 0), ?)';
$stmt = $pdo->prepare("SELECT COUNT(*) FROM products p
    WHERE p.is_active = 1
      AND p.stock_quantity <= {$stockThresholdExpr}");
$stmt->execute([$minimumAlert]);
$lowStockCount = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT p.id, p.name, p.stock_code, p.stock_quantity, p.reorder_point,
                              {$stockThresholdExpr} AS threshold
                       FROM products p
                       WHERE p.is_active = 1
                         AND p.stock_quantity <= {$stockThresholdExpr}
                       ORDER BY (p.stock_quantity - {$stockThresholdExpr}) ASC, p.name ASC
                       LIMIT 5");
$stmt->execute([$minimumAlert, $minimumAlert, $minimumAlert]);
$lowStockProducts = $stmt->fetchAll();

// Durum rozet renkleri -> grafik paleti
$badgeColorMap = [
    'primary' => '#2563eb', 'success' => '#10b981', 'warning' => '#f59e0b',
    'danger' => '#ef4444', 'secondary' => '#94a3b8', 'info' => '#0ea5e9',
    'dark' => '#334155'
];

$hour = (int)date('G');
$greeting = $hour < 6 ? 'İyi geceler' : ($hour < 12 ? 'Günaydın' : ($hour < 18 ? 'İyi günler' : 'İyi akşamlar'));

require_once INCLUDES_PATH . 'header.php';
?>

<!-- Karşılama / hızlı işlemler -->
<div class="page-header">
    <div>
        <h1><i class="bi bi-grid-1x2-fill"></i>Kontrol Paneli</h1>
        <div class="page-subtitle">
            <strong><?= e(APP_NAME) ?></strong> &middot; <?= e(APP_SUBTITLE) ?>
            <span class="text-muted mx-1">&middot;</span>
            <?= e($greeting) ?>, <strong><?= e($_SESSION['full_name']) ?></strong> · <?= formatDate(date('Y-m-d')) ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-outline-app" id="dashEditToggle" aria-pressed="false">
            <i class="bi bi-sliders me-1"></i> Düzenle
        </button>
        <button type="button" class="btn btn-outline-app d-none" id="dashReset">
            <i class="bi bi-arrow-counterclockwise me-1"></i> Sıfırla
        </button>
        <a href="<?= BASE_URL ?>modules/quotes/index.php" class="btn btn-outline-app">
            <i class="bi bi-list-ul me-1"></i> Teklifler
        </a>
        <a href="<?= BASE_URL ?>modules/purchase/dashboard.php" class="btn btn-outline-app">
            <i class="bi bi-graph-up me-1"></i> Satın Alma Analizi
        </a>
        <a href="<?= BASE_URL ?>modules/quotes/form.php" class="btn btn-app">
            <i class="bi bi-plus-lg me-1"></i> Yeni Teklif
        </a>
    </div>
</div>

<!-- Analiz Kartları -->
<div id="dashCards" data-user-id="<?= (int)($_SESSION['user_id'] ?? 0) ?>">
<div class="kpi-grid" data-dash-container="kpi">
    <div class="kpi-card dash-unit" data-dash-card="kpi-total">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-file-earmark-text"></i></span>
            <span class="chip muted"><i class="bi bi-calendar3"></i> Bu ay <?= $thisMonth ?></span>
        </div>
        <div class="kpi-label">Toplam Teklif</div>
        <div class="kpi-value"><?= number_format($stats['total_quotes'], 0, ',', '.') ?></div>
        <div class="kpi-foot">
            <?php if ($monthTrend === null): ?>
                <span class="trend flat"><i class="bi bi-dash"></i> trend yok</span>
            <?php else: ?>
                <span class="trend <?= $monthTrend >= 0 ? 'up' : 'down' ?>">
                    <i class="bi bi-arrow-<?= $monthTrend >= 0 ? 'up' : 'down' ?>-right"></i> <?= abs($monthTrend) ?>%
                </span>
            <?php endif; ?>
            <span>geçen aya göre</span>
        </div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-pending">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-hourglass-split"></i></span>
        </div>
        <div class="kpi-label">Bekleyen Teklif</div>
        <div class="kpi-value"><?= number_format($stats['pending_quotes'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><a href="<?= BASE_URL ?>modules/quotes/index.php?status=pending" class="text-decoration-none text-muted">Yanıt bekleyenleri gör <i class="bi bi-arrow-right"></i></a></div>
</div>
    <div class="kpi-card dash-unit" data-dash-card="kpi-expired">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-exclamation-triangle"></i></span>
        </div>
        <div class="kpi-label">Süresi Dolmuş</div>
        <div class="kpi-value"><?= number_format($stats['expired_quotes'], 0, ',', '.') ?></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-approved">
        <div class="kpi-top">
            <span class="kpi-icon is-green"><i class="bi bi-check2-circle"></i></span>
            <span class="chip" style="background:#ecfdf5;color:#047857;border-color:rgba(5,150,105,0.16);">
                <i class="bi bi-trophy"></i> %<?= $stats['win_rate'] ?>
            </span>
        </div>
        <div class="kpi-label">Onaylanan Teklif</div>
        <div class="kpi-value"><?= number_format($stats['approved_quotes'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>kazanma oranı %<?= $stats['win_rate'] ?></span></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-revenue">
        <div class="kpi-top">
            <span class="kpi-icon is-violet"><i class="bi bi-graph-up-arrow"></i></span>
        </div>
        <div class="kpi-label">Aylık Ciro</div>
        <div class="kpi-value is-money">
            <?php if (empty($stats['monthly_revenue'])): ?>
                <?= formatMoney(0, $defaultCurrency) ?>
            <?php else: ?>
                <?php $firstRev = $stats['monthly_revenue'][0]; ?>
                <?= formatMoney((float)$firstRev['total'], $firstRev['currency']) ?>
                <?php if (count($stats['monthly_revenue']) > 1): ?>
                    <span class="text-muted" style="font-size:0.78rem;">+<?= count($stats['monthly_revenue']) - 1 ?> döviz</span>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div class="kpi-foot">
            <?php $yearTotal = array_sum(array_map(fn($r) => (float)$r['total'], array_filter($yearRevenue, fn($r) => $r['currency'] === $defaultCurrency))); ?>
            <span>yıl içi <?= formatMoney($yearTotal, $defaultCurrency) ?></span>
        </div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-customers">
        <div class="kpi-top">
            <span class="kpi-icon is-rose"><i class="bi bi-people"></i></span>
        </div>
        <div class="kpi-label">Aktif Müşteri</div>
        <div class="kpi-value"><?= number_format($stats['total_customers'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><a href="<?= BASE_URL ?>modules/customers/index.php" class="text-decoration-none text-muted">Müşteri listesi <i class="bi bi-arrow-right"></i></a></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-products">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-box-seam"></i></span>
        </div>
        <div class="kpi-label">Ürün / Hizmet</div>
        <div class="kpi-value"><?= number_format($stats['total_products'], 0, ',', '.') ?></div>
        <div class="kpi-foot"><a href="<?= BASE_URL ?>modules/products/index.php" class="text-decoration-none text-muted">Ürün kataloğu <i class="bi bi-arrow-right"></i></a></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-low-stock">
        <div class="kpi-top">
            <span class="kpi-icon is-rose"><i class="bi bi-exclamation-triangle"></i></span>
            <span class="chip muted">Stok</span>
        </div>
        <div class="kpi-label">Düşük Stok</div>
        <div class="kpi-value"><?= number_format($lowStockCount, 0, ',', '.') ?></div>
        <div class="kpi-foot"><a href="<?= BASE_URL ?>modules/products/index.php?low=1" class="text-decoration-none text-muted">Ürünleri gör <i class="bi bi-arrow-right"></i></a></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-avg">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-calculator"></i></span>
        </div>
        <div class="kpi-label">Ortalama Teklif</div>
        <div class="kpi-value is-money"><?= formatMoney($stats['avg_quote'], $defaultCurrency) ?></div>
        <div class="kpi-foot"><span>teklif başına ortalama</span></div>
    </div>

    <div class="kpi-card dash-unit" data-dash-card="kpi-demo">
        <div class="kpi-top">
            <span class="kpi-icon is-rose"><i class="bi bi-exclamation-triangle"></i></span>
        </div>
        <div class="kpi-label">Geciken Demo</div>
        <div class="kpi-value"><?= number_format($overdueDemoTotal, 0, ',', '.') ?></div>
        <div class="kpi-foot"><a href="<?= BASE_URL ?>modules/demo/index.php" class="text-decoration-none text-muted">İade takibi <i class="bi bi-arrow-right"></i></a></div>
    </div>
</div>

<!-- Grafikler -->
<div class="row g-3 mb-3" data-dash-container="main">
    <div class="col-lg-8 dash-unit" data-dash-card="chart-volume">
        <div class="card chart-card">
            <div class="chart-head">
                <div>
                    <h2 class="chart-title">Satış ve Teklif Analizi</h2>
                    <div class="chart-sub"><?= date('Y') ?> · aylık teklif tutarı ve adedi</div>
                </div>
                <span class="chip"><i class="bi bi-activity"></i> Canlı veri</span>
            </div>
            <div class="chart-body">
                <div style="position: relative; height: 320px; width: 100%;">
                    <canvas id="volumeChart" aria-label="Aylık teklif tutarı ve adedi grafiği" role="img"></canvas>
                </div>
            </div>
            <div class="chart-legend">
                <span><span class="legend-dot" style="background:linear-gradient(135deg,#60a5fa,#2563eb);"></span>Teklif tutarı (<?= e($defaultCurrency) ?>)</span>
                <span><span class="legend-dot" style="background:#0ea5e9;border-radius:50%;"></span>Teklif adedi</span>
            </div>
        </div>
    </div>

    <div class="col-lg-4 dash-unit" data-dash-card="chart-status">
        <div class="card chart-card">
            <div class="chart-head">
                <div>
                    <h2 class="chart-title">Durum Dağılımı</h2>
                    <div class="chart-sub">Tüm teklifler</div>
                </div>
            </div>
            <div class="chart-body">
                <div style="position: relative; height: 240px; width: 100%;">
                    <canvas id="statusChart" aria-label="Teklif durum dağılımı" role="img"></canvas>
                    <div id="statusChartCenter" style="position:absolute; inset:0; display:flex; flex-direction:column; align-items:center; justify-content:center; pointer-events:none;">
                        <div style="font-size:1.45rem; font-weight:700; letter-spacing:-0.04em; color:#0f172a;"><?= number_format($stats['total_quotes'], 0, ',', '.') ?></div>
                        <div style="font-size:12px; color:#64748b; text-transform:uppercase; letter-spacing:0.06em;">teklif</div>
                    </div>
                </div>
            </div>
            <div class="chart-legend flex-column gap-2" style="padding-top:0;">
                <?php foreach (QUOTE_STATUSES as $code => $info): ?>
                    <span class="d-flex align-items-center w-100">
                        <span class="legend-dot" style="background: var(--status-<?= $code ?>);"></span>
                        <?= e($info['label']) ?>
                        <strong class="ms-auto" style="font-variant-numeric:tabular-nums;"><?= (int)($statusCounts[$code] ?? 0) ?></strong>
                    </span>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3" data-dash-container="details">
    <!-- En iyi müşteriler -->
    <div class="col-lg-5 dash-unit" data-dash-card="top-customers">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-award me-2"></i>En İyi Müşteriler</span>
                <span class="chip muted"><?= e($defaultCurrency) ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($topCustomers)): ?>
                    <div class="empty-state py-4">
                        <div class="empty-state-icon"><i class="bi bi-award"></i></div>
                        <h5>Henüz onaylanmış teklif yok</h5>
                        <p>Onaylanan teklifler burada müşteri bazında listelenir.</p>
                    </div>
                <?php else: ?>
                    <ul class="list-clean">
                        <?php foreach ($topCustomers as $i => $tc): ?>
                        <li class="list-row">
                            <span class="avatar-soft" style="font-weight:700;"><?= $i + 1 ?></span>
                            <div class="list-main">
                                <div class="list-title"><?= e(getCustomerDisplayName($tc)) ?></div>
                                <div class="list-meta"><?= (int)$tc['quote_count'] ?> onaylı teklif</div>
                                <div class="progress-thin">
                                    <span style="width: <?= $topMax > 0 ? max(6, round((float)$tc['total'] / $topMax * 100)) : 0 ?>%"></span>
                                </div>
                            </div>
                            <div class="list-value"><?= formatMoney((float)$tc['total'], $defaultCurrency) ?></div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Dikkat gerektirenler -->
    <div class="col-lg-7 dash-unit" data-dash-card="attention">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-bell me-2"></i>Dikkat Gerektirenler</span>
                <span class="chip muted"><?= count($expiringQuotes) + count($overdueDemos) + count($lowStockProducts) ?> kayıt</span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($expiringQuotes) && empty($overdueDemos) && empty($lowStockProducts)): ?>
                    <div class="empty-state py-4">
                        <div class="empty-state-icon"><i class="bi bi-check2-all"></i></div>
                        <h5>Her şey yolunda</h5>
                        <p>Yaklaşan vade veya geciken demo bulunmuyor.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($lowStockProducts as $ls): ?>
                        <a class="alert-row text-decoration-none text-reset" href="<?= BASE_URL ?>modules/products/view.php?id=<?= (int)$ls['id'] ?>">
                            <span class="alert-dot danger"></span>
                            <div class="flex-grow-1">
                                <div class="fw-semibold"><?= e($ls['name']) ?></div>
                                <div class="list-meta"><?= e($ls['stock_code']) ?> · Stok: <?= (int)$ls['stock_quantity'] ?> · Eşik: <?= number_format((float)$ls['threshold'], 2, ',', '.') ?></div>
                            </div>
                            <span class="badge bg-danger badge-status">Düşük stok</span>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>
                    <?php endforeach; ?>
                    <?php foreach ($expiringQuotes as $eq): ?>
                        <a class="alert-row text-decoration-none text-reset" href="<?= BASE_URL ?>modules/quotes/view.php?id=<?= $eq['id'] ?>">
                            <span class="alert-dot"></span>
                            <div class="flex-grow-1">
                                <div class="fw-semibold"><?= e($eq['quote_no']) ?> · <?= e(getCustomerDisplayName($eq)) ?></div>
                                <div class="list-meta">Geçerlilik bitiyor: <?= formatDate($eq['validity_date']) ?></div>
                            </div>
                            <span class="list-value"><?= formatMoney((float)$eq['grand_total'], $eq['currency']) ?></span>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>
                    <?php endforeach; ?>
                    <?php foreach ($overdueDemos as $od): ?>
                        <a class="alert-row text-decoration-none text-reset" href="<?= BASE_URL ?>modules/demo/view.php?id=<?= $od['id'] ?>">
                            <span class="alert-dot danger"></span>
                            <div class="flex-grow-1">
                                <div class="fw-semibold">Demo iadesi gecikti · <?= e(getCustomerDisplayName($od)) ?></div>
                                <div class="list-meta">Bitiş: <?= formatDate($od['demo_end_date']) ?> · <?= e($od['quote_no']) ?></div>
                            </div>
                            <span class="badge bg-danger badge-status">Gecikme</span>
                            <i class="bi bi-chevron-right text-muted"></i>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Son Teklifler -->
<div data-dash-container="last">
    <div class="card dash-unit" data-dash-card="recent-quotes">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-clock-history me-2"></i>Son Teklifler</span>
        <a href="<?= BASE_URL ?>modules/quotes/index.php" class="btn btn-sm btn-outline-app">Tümünü Gör</a>
    </div>
    <div class="card-body p-0">
        <?php if (empty($recentQuotes)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-file-earmark-text"></i></div>
                <h5>Henüz teklif bulunmuyor</h5>
                <p>İlk teklifinizi oluşturmak için "Yeni Teklif" butonuna tıklayın.</p>
            </div>
        <?php else: ?>
            <style>
                #recentQuotesTable th, #recentQuotesTable td { font-size: 0.8rem; }
            </style>
            <div class="table-responsive">
                <table class="table table-app mb-0" id="recentQuotesTable">
                    <thead>
                        <tr>
                            <th>Teklif No</th>
                            <th>Müşteri</th>
                            <th>Tarih</th>
                            <th class="text-nowrap text-end">Toplam</th>
                            <?php if ($canSeeCost): ?>
                            <th class="text-nowrap text-end">Kâr</th>
                            <?php endif; ?>
                            <th>Durum</th>
                            <th class="text-center">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentQuotes as $q): ?>
                        <tr>
                            <td><strong><?= e($q['quote_no']) ?></strong></td>
                            <td><?= e(getCustomerDisplayName($q)) ?></td>
                            <td><?= formatDate($q['quote_date']) ?></td>
                            <td class="text-nowrap text-end"><strong><?= formatMoney($q['grand_total'], $q['currency']) ?></strong></td>
                            <?php if ($canSeeCost): ?>
                            <td class="text-nowrap text-end"><span class="text-success fw-semibold"><?= formatMoney($q['total_profit'], $q['currency']) ?></span></td>
                            <?php endif; ?>
                            <td>
                                <?php $st = QUOTE_STATUSES[$q['status']] ?? QUOTE_STATUSES['pending']; ?>
                                <span class="badge badge-status bg-<?= $st['badge'] ?>">
                                    <i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?>
                                </span>
                            </td>
                            <td class="text-center">
                                <a href="<?= BASE_URL ?>modules/quotes/view.php?id=<?= $q['id'] ?>" class="btn btn-sm btn-outline-secondary" title="Görüntüle">
                                    <i class="bi bi-arrow-up-right"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    </div>
</div>

<?php
require_once INCLUDES_PATH . 'footer.php';
?>

<script src="<?= ASSETS_URL ?>js/dashboard-layout.js?v=<?= APP_VERSION ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const statusPalette = <?= json_encode(array_map(fn($code) => $badgeColorMap[QUOTE_STATUSES[$code]['badge']] ?? '#94a3b8', array_keys(QUOTE_STATUSES))) ?>;
    const statusCodes = <?= json_encode(array_keys(QUOTE_STATUSES)) ?>;

    // Durum renklerini CSS değişkeni olarak yaz (legend için)
    statusCodes.forEach(function (code, i) {
        document.documentElement.style.setProperty('--status-' + code, statusPalette[i]);
    });

    if (typeof Chart === 'undefined') return;

    Chart.defaults.font.family = "'Inter', -apple-system, sans-serif";
    Chart.defaults.font.size = 11.5;
    Chart.defaults.color = '#64748b';
    Chart.defaults.animation.duration = 900;
    Chart.defaults.animation.easing = 'easeOutQuart';

    const months = <?= json_encode($months) ?>;
    const counts = <?= json_encode($chartCounts) ?>;
    const amounts = <?= json_encode($chartAmounts) ?>;

    // ---- Ana grafik: tutar (bar) + adet (line) ----
    const volumeCanvas = document.getElementById('volumeChart');
    const vCtx = volumeCanvas.getContext('2d');
    const barGradient = vCtx.createLinearGradient(0, 0, 0, 320);
    barGradient.addColorStop(0, 'rgba(37, 99, 235, 0.85)');
    barGradient.addColorStop(1, 'rgba(147, 197, 253, 0.35)');

    const lineGradient = vCtx.createLinearGradient(0, 0, 0, 320);
    lineGradient.addColorStop(0, 'rgba(14, 165, 233, 0.30)');
    lineGradient.addColorStop(1, 'rgba(14, 165, 233, 0)');

    new Chart(vCtx, {
        type: 'bar',
        data: {
            labels: months,
            datasets: [
                {
                    type: 'bar',
                    label: 'Teklif tutarı',
                    data: amounts.total,
                    backgroundColor: barGradient,
                    hoverBackgroundColor: 'rgba(37, 99, 235, 0.95)',
                    borderRadius: 8,
                    borderSkipped: false,
                    maxBarThickness: 26,
                    yAxisID: 'y'
                },
                {
                    type: 'line',
                    label: 'Teklif adedi',
                    data: counts.total,
                    borderColor: '#0ea5e9',
                    backgroundColor: lineGradient,
                    borderWidth: 2.5,
                    fill: true,
                    tension: 0.42,
                    pointRadius: 3,
                    pointHoverRadius: 6,
                    pointBackgroundColor: '#fff',
                    pointBorderColor: '#0ea5e9',
                    pointBorderWidth: 2,
                    yAxisID: 'y1'
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(15, 23, 42, 0.92)',
                    padding: 12,
                    cornerRadius: 10,
                    titleFont: { size: 12, weight: '600' },
                    bodyFont: { size: 12 },
                    displayColors: true,
                    boxPadding: 4,
                    callbacks: {
                        label: function (ctx) {
                            if (ctx.dataset.label === 'Teklif tutarı') {
                                return ' ' + ctx.dataset.label + ': ' + new Intl.NumberFormat('tr-TR', {
                                    style: 'currency', currency: '<?= e($defaultCurrency) ?>', maximumFractionDigits: 0
                                }).format(ctx.parsed.y);
                            }
                            return ' ' + ctx.dataset.label + ': ' + ctx.parsed.y;
                        }
                    }
                }
            },
            scales: {
                x: {
                    grid: { display: false },
                    border: { display: false },
                    ticks: { color: '#94a3b8' }
                },
                y: {
                    position: 'left',
                    beginAtZero: true,
                    grid: { color: '#eef2f9', drawTicks: false },
                    border: { display: false },
                    ticks: {
                        padding: 8,
                        callback: function (value) {
                            if (Math.abs(value) >= 1000) return (value / 1000) + 'b';
                            return value;
                        }
                    }
                },
                y1: {
                    position: 'right',
                    beginAtZero: true,
                    grid: { display: false },
                    border: { display: false },
                    ticks: { precision: 0, color: '#94a3b8', padding: 8 }
                }
            }
        }
    });

    // ---- Durum dağılımı ----
    const statusData = <?= json_encode(array_values($statusCounts)) ?>;

    new Chart(document.getElementById('statusChart'), {
        type: 'doughnut',
        data: {
            labels: <?= json_encode(array_map(fn($s) => $s['label'], QUOTE_STATUSES), JSON_UNESCAPED_UNICODE) ?>,
            datasets: [{
                data: statusData,
                backgroundColor: statusPalette,
                borderColor: '#ffffff',
                borderWidth: 3,
                hoverOffset: 8,
                borderRadius: 6,
                spacing: 2
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '70%',
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(15, 23, 42, 0.92)',
                    padding: 10,
                    cornerRadius: 10,
                    bodyFont: { size: 12 }
                }
            }
        }
    });
});
</script>

<?php
/**
 * Proars CRM - Teklif Listesi
 */
$pageTitle = 'Teklifler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'quotes.php';

$canSeeCost = canViewCosts();

require_once INCLUDES_PATH . 'commission.php';

$period = date('Y-m');
$overview = commissionOverview($pdo, $period);

$totalTarget = 0;
$totalAchieved = 0;
$unpaidCommission = 0;
foreach ($overview as $user) {
    $totalTarget += ($user['target_amount'] ?? 0);
    $totalAchieved += ($user['calc']['achieved'] ?? 0);
    $rate = ($user['commission_rate'] ?? 0);
    $commission = $user['target_amount'] ? $user['target_amount'] * $rate / 100 : 0;
    if (($user['payout_status'] ?? 'pending') !== 'paid') {
        $unpaidCommission += $commission;
    }
}
$percent = $totalTarget ? round($totalAchieved / $totalTarget * 100) : 0;

$pdo = getDBConnection();

// İstatistikler
$statsStmt = $pdo->query("SELECT status, COUNT(*) as cnt FROM quotes WHERE deleted_at IS NULL GROUP BY status");
$statusCounts = [];
$totalQuotesStats = 0;
while ($row = $statsStmt->fetch()) {
    $statusCounts[$row['status']] = $row['cnt'];
    $totalQuotesStats += $row['cnt'];
}
$pendingQuotes = $statusCounts['pending'] ?? 0;
// Kullanıcı atanmamış onaylı teklif uyarısı eklenecek.
$verbalQuotes = $statusCounts['sözlü_onay_alındı'] ?? 0;

// Kullanıcı atanmamış onaylı teklifler
$unassignedStmt = $pdo->prepare(
    "SELECT COUNT(*) as cnt, COALESCE(SUM(grand_total),0) as total
     FROM quotes q
     LEFT JOIN users u ON q.user_id = u.id
     WHERE q.status = 'approved' AND u.id IS NULL AND q.deleted_at IS NULL"
);
$unassignedStmt->execute();
$unassigned = $unassignedStmt->fetch();
$unassignedCount = $unassigned['cnt'];
$unassignedTotal = $unassigned['total'];
$approvedQuotes = $statusCounts['approved'] ?? 0;
$rejectedQuotes = $statusCounts['rejected'] ?? 0;
$cancelledQuotes = $statusCounts['cancelled'] ?? 0;

$filters = buildQuoteListFilters($_GET);
$showDeleted = $filters['deleted'];
$deletedTotal = (int)$pdo->query("SELECT COUNT(*) FROM quotes WHERE deleted_at IS NOT NULL")->fetchColumn();

$search = $filters['search'];
$statusFilter = $filters['status'];
$where = $filters['where'];
$params = $filters['params'];

$stmt = $pdo->prepare("SELECT COUNT(*) as cnt FROM quotes q LEFT JOIN customers c ON q.customer_id = c.id $where");
$stmt->execute($params);
$totalRecords = $stmt->fetch()['cnt'];

$allowedPerPage = [10, 20, 50, 100];
$perPage = intval($_GET['per_page'] ?? 10);
if (!in_array($perPage, $allowedPerPage)) {
    $perPage = 10;
}

$page = max(1, intval($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, $perPage, $page);

$profitSelect = $canSeeCost ? ', COALESCE(profit.total_profit, 0) AS total_profit' : '';
$profitJoin = $canSeeCost ? getQuoteProfitJoinSql() : '';
$stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name as user_name
                        {$profitSelect}
                        FROM quotes q
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON q.user_id = u.id
                        {$profitJoin}
                        $where ORDER BY q.created_at DESC
                        LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}");
$stmt->execute($params);
$quotes = $stmt->fetchAll();

$exportParams = [];
if ($search !== '') {
    $exportParams['q'] = $search;
}
if ($statusFilter !== '') {
    $exportParams['status'] = $statusFilter;
}
if ($showDeleted) {
    $exportParams['deleted'] = '1';
}
$exportUrl = 'export.php' . ($exportParams ? '?' . http_build_query($exportParams) : '');

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-file-earmark-text me-2"></i>Teklifler</h1>
        <div class="page-subtitle"><?= $showDeleted ? 'Silinen teklifler' : 'Toplam' ?> · <?= $totalRecords ?> kayıt</div>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e($exportUrl) ?>" class="btn btn-outline-success"><i class="bi bi-filetype-csv me-1"></i> CSV</a>
        <a href="index.php<?= $showDeleted ? '' : '?deleted=1' ?>" class="btn btn-outline-secondary"><i class="bi bi-archive me-1"></i> Silinenler (<?= $deletedTotal ?>)</a>
        <?php if (!$showDeleted): ?><a href="form.php" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i> Yeni Teklif</a><?php endif; ?>
    </div>
</div>

<!-- Durum Kartları (dashboard KPI görünümü) -->
<div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));">
    <a href="index.php" class="kpi-card<?= $statusFilter === '' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-list-ul"></i></span>
            <span class="chip muted">%100</span>
        </div>
        <div class="kpi-label">Tüm Teklifler</div>
        <div class="kpi-value"><?= number_format($totalQuotesStats, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span><?= $totalRecords ?> kayıt listeleniyor</span></div>
    </a>
    <a href="?status=pending" class="kpi-card<?= $statusFilter === 'pending' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon is-amber"><i class="bi bi-hourglass-split"></i></span>
            <span class="chip muted">%<?= $totalQuotesStats > 0 ? round($pendingQuotes / $totalQuotesStats * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Bekleyen</div>
        <div class="kpi-value"><?= number_format($pendingQuotes, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Yanıt bekleyen teklifler</span></div>
    </a>
    <a href="?status=sözlü_onay_alındı" class="kpi-card<?= $statusFilter === 'sözlü_onay_alındı' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon"><i class="bi bi-telephone-inbound"></i></span>
            <span class="chip muted">%<?= $totalQuotesStats > 0 ? round($verbalQuotes / $totalQuotesStats * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Sözlü Onay</div>
        <div class="kpi-value"><?= number_format($verbalQuotes, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Sözlü onay alınanlar</span></div>
    </a>
    <a href="?status=approved" class="kpi-card<?= $statusFilter === 'approved' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon is-green"><i class="bi bi-check-circle"></i></span>
            <span class="chip muted">%<?= $totalQuotesStats > 0 ? round($approvedQuotes / $totalQuotesStats * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Onaylanan</div>
        <div class="kpi-value"><?= number_format($approvedQuotes, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Satışa dönüşen teklifler</span></div>
    </a>
    <a href="?status=rejected" class="kpi-card<?= $statusFilter === 'rejected' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon is-rose"><i class="bi bi-x-circle"></i></span>
            <span class="chip muted">%<?= $totalQuotesStats > 0 ? round($rejectedQuotes / $totalQuotesStats * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">Reddedilen</div>
        <div class="kpi-value"><?= number_format($rejectedQuotes, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>Kaybedilen teklifler</span></div>
    </a>
    <a href="?status=cancelled" class="kpi-card<?= $statusFilter === 'cancelled' ? ' active' : '' ?>">
        <div class="kpi-top">
            <span class="kpi-icon" style="background:#f1f5f9;color:#64748b;border-color:#e2e8f0;"><i class="bi bi-slash-circle"></i></span>
            <span class="chip muted">%<?= $totalQuotesStats > 0 ? round($cancelledQuotes / $totalQuotesStats * 100) : 0 ?></span>
        </div>
        <div class="kpi-label">İptal</div>
        <div class="kpi-value"><?= number_format($cancelledQuotes, 0, ',', '.') ?></div>
        <div class="kpi-foot"><span>İptal edilen teklifler</span></div>
    </a>
</div>

<?php if (in_array($_SESSION['role'] ?? '', ['admin', 'manager'])): ?>
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-percent me-2"></i>Ayın Komisyonu</div>
    <div class="card-body">
        <div class="row">
            <div class="col-6">
                <h5>Hedef</h5>
                <p class="mb-0"><strong><?= formatMoney($totalTarget, 'TRY') ?></strong></p>
            </div>
            <div class="col-6">
                <h5>Gerçekleşme</h5>
                <p class="mb-0"><strong><?= formatMoney($totalAchieved, 'TRY') ?></strong> (<?= $percent ?>%)</p>
            </div>
        </div>
        <div class="mt-3">
            <h5>Ödenmemiş Komisyon</h5>
            <p class="mb-0"><strong><?= formatMoney($unpaidCommission, 'TRY') ?></strong></p>
        </div>
    </div>
</div>
<?php endif; ?>
<!-- Filtre -->
<div class="card mb-4">
    <div class="card-body py-3">
        <form method="GET" class="row g-2 align-items-center">
            <?php if ($showDeleted): ?><input type="hidden" name="deleted" value="1"><?php endif; ?>
            <div class="col-md-5">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Teklif no veya müşteri adı...">
                </div>
            </div>
            <div class="col-md-3">
                <select class="form-select" name="status">
                    <option value="">Tüm Durumlar</option>
                    <?php foreach (QUOTE_STATUSES as $key => $st): ?>
                    <option value="<?= $key ?>" <?= $statusFilter === $key ? 'selected' : '' ?>><?= $st['label'] ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="per_page" onchange="this.form.submit()">
                    <?php foreach ($allowedPerPage as $pp): ?>
                    <option value="<?= $pp ?>" <?= $perPage === $pp ? 'selected' : '' ?>><?= $pp ?> kayıt/sayfa</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-app flex-fill">Filtrele</button>
                <?php if ($search || $statusFilter): ?><a href="index.php" class="btn btn-outline-secondary">Temizle</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($quotes)): ?>
            <div class="empty-state">
                <div class="empty-state-icon"><i class="bi bi-file-earmark-text"></i></div>
                <h5><?= $showDeleted ? 'Silinen teklif yok' : 'Teklif bulunamadı' ?></h5>
            </div>
        <?php else: ?>
            <ul class="list-clean">
                <?php foreach ($quotes as $q): ?>
                <?php $st = QUOTE_STATUSES[$q['status']] ?? QUOTE_STATUSES['pending']; ?>
                <li class="list-row flex-wrap">
                    <span class="avatar-soft"><i class="bi bi-file-earmark-text"></i></span>
                    <div class="list-main" style="min-width: 220px;">
                        <div class="list-title"><strong><?= e($q['quote_no']) ?></strong> · <?= e(getCustomerDisplayName($q)) ?></div>
                        <div class="list-meta">
                            <span class="badge badge-status bg-<?= $st['badge'] ?> me-1"><i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?></span>
                            <?= formatDate($q['quote_date']) ?> → <?= formatDate($q['validity_date']) ?>
                            · <?= e($q['user_name'] ?? '-') ?>
                            <?php if (!empty($q['reminder_sent_at'])): ?>
                                · <span class="chip" style="background:#ecfdf5;color:#047857;border-color:rgba(5,150,105,0.16);" title="<?= e($q['reminder_sent_at']) ?>">Hatırlatma: <?= formatDate($q['reminder_sent_at']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="text-end ms-auto">
                        <div class="list-value"><?= formatMoney($q['grand_total'], $q['currency']) ?></div>
                        <?php if (($dualTotal = quoteDualTotal($q)) !== null): ?>
                        <div class="small text-muted">≈ <?= formatMoney($dualTotal, $q['second_currency']) ?></div>
                        <?php endif; ?>
                        <?php if ($canSeeCost): ?>
                        <div class="small text-success fw-semibold">+<?= formatMoney($q['total_profit'], $q['currency']) ?> kâr</div>
                        <?php endif; ?>
                    </div>
                    <div class="btn-group btn-group-sm">
                        <?php if ($showDeleted): ?>
                        <form method="POST" action="restore.php" class="d-inline" onsubmit="return confirm('Bu teklif geri yüklenecek. Emin misiniz?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= $q['id'] ?>">
                            <button type="submit" class="btn btn-outline-success" title="Geri Yükle"><i class="bi bi-arrow-counterclockwise"></i></button>
                        </form>
                        <?php else: ?>
                        <a href="#" onclick="showMailLogs(<?= $q['id'] ?>); return false;" class="btn btn-outline-info" title="Mail Geçmişi"><i class="bi bi-envelope-paper"></i></a>
                        <a href="view.php?id=<?= $q['id'] ?>" class="btn btn-outline-secondary" title="Görüntüle"><i class="bi bi-eye"></i></a>
                        <a href="form.php?id=<?= $q['id'] ?>" class="btn btn-outline-secondary" title="Düzenle"><i class="bi bi-pencil"></i></a>
                        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Bu teklif silinecek. Silinenler listesinden geri yükleyebilirsiniz. Emin misiniz?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= $q['id'] ?>">
                            <button type="submit" class="btn btn-outline-danger" title="Sil"><i class="bi bi-trash"></i></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>

            <?php if ($pagination['total_pages'] > 1): ?>
            <div class="d-flex justify-content-center py-3">
                <nav>
                    <ul class="pagination pagination-sm mb-0">
                        <?php for ($i = 1; $i <= $pagination['total_pages']; $i++): ?>
                        <li class="page-item <?= $i === $pagination['current_page'] ? 'active' : '' ?>">
                            <a class="page-link" href="?page=<?= $i ?>&q=<?= urlencode($search) ?>&status=<?= urlencode($statusFilter) ?>&per_page=<?= $perPage ?><?= $showDeleted ? '&deleted=1' : '' ?>"><?= $i ?></a>
                        </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- Mail Geçmişi Modalı -->
<div class="modal fade" id="mailLogsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-envelope-paper me-2"></i>Mail Geçmişi</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body" id="mailLogsBody">
                <div class="text-center py-4 text-muted">
                    <div class="spinner-border text-primary mb-2" role="status"></div>
                    <div>Kayıtlar yükleniyor...</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Kapat</button>
            </div>
        </div>
    </div>
</div>

<script>
function showMailLogs(quoteId) {
    var modal = new bootstrap.Modal(document.getElementById('mailLogsModal'));
    modal.show();
    
    document.getElementById('mailLogsBody').innerHTML = `
        <div class="text-center py-4 text-muted">
            <div class="spinner-border text-primary mb-2" role="status"></div>
            <div>Kayıtlar yükleniyor...</div>
        </div>`;
        
    fetch('get_mail_logs.php?quote_id=' + quoteId)
        .then(response => response.text())
        .then(html => {
            document.getElementById('mailLogsBody').innerHTML = html;
        })
        .catch(err => {
            document.getElementById('mailLogsBody').innerHTML = '<div class="alert alert-danger">Kayıtlar yüklenirken bir hata oluştu.</div>';
        });
}
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

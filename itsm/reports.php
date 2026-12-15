<?php
/**
 * Proars IT SM - Servis Raporları
 * Tarih aralığı, müşteri ve teknisyen filtreleri; tüm göstergeler
 * seçilen filtreye göre hesaplanır. PDF/Excel dışa aktarma aynı
 * filtreleri ve aynı veri katmanını kullanır.
 */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';

$pdo = getDBConnection();
$pageTitle = 'Servis Raporları';
itsmMarkBreaches();

$f = reportFilters($_GET);
$from = $f['from'];
$to = $f['to'];
$customerFilter = $f['customer'];
$userFilter = $f['user'];

$data = buildItsmReportData($pdo, $f);
$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$techs = itsmAssignableUsers();

$byStatus = $data['by_status'];
$byPriority = $data['by_priority'];
$byCategory = $data['by_category'];
$byChannel = $data['by_channel'];
$byCustomer = $data['by_customer'];
$byAssignee = $data['by_assignee'];
$monthly = $data['monthly'];

$total = $data['total'];
$resolved = $data['resolved'];
$breached = $data['breached'];
$openNow = $data['open'];
$slaRate = $data['sla_rate'];
$avgResolve = $data['avg_hours'];
$avgResponse = $data['avg_response_hours'];

$statusLabels = reportTicketStatusLabels();
$statusBadges = itsmStatusBadges();
$priorityLabels = reportTicketPriorityLabels();
$priorityBadges = itsmPriorityBadges();
$channelLabels = reportTicketChannelLabels();

$filterQuery = reportFilterQuery($f);
$hasFilter = $customerFilter > 0 || $userFilter > 0;

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-graph-up me-2"></i>Servis Raporları</h1>
        <p class="text-muted mb-0">
            <?= formatDate($from) ?> – <?= formatDate($to) ?> · SLA ve operasyon göstergeleri<?= $hasFilter ? ' · filtrelenmiş' : '' ?>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="reports_export.php?format=pdf&amp;<?= e($filterQuery) ?>" class="btn btn-outline-danger" title="Seçili filtrelerle PDF indir">
            <i class="bi bi-filetype-pdf me-1"></i> PDF
        </a>
        <a href="reports_export.php?format=csv&amp;<?= e($filterQuery) ?>" class="btn btn-outline-success" title="Seçili filtrelerle Excel (CSV) indir">
            <i class="bi bi-filetype-csv me-1"></i> Excel
        </a>
        <a href="<?= CRM_URL ?>reports.php?<?= e($filterQuery) ?>" class="btn btn-outline-secondary"><i class="bi bi-bar-chart me-1"></i> CRM raporları</a>
        <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer me-1"></i> Yazdır</button>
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
                    <?php foreach ($techs as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= $userFilter === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-fill" type="submit"><i class="bi bi-funnel me-1"></i>Uygula</button>
                <a href="reports.php" class="btn btn-sm btn-outline-secondary" title="Filtreleri sıfırla"><i class="bi bi-x-lg"></i></a>
            </div>
            <div class="col-12">
                <div class="form-text mb-0">Çağrı açılış tarihi aralığa giren kayıtlar hesaplanır; kullanıcı filtresi atanan kişiyi seçer. <strong>PDF</strong> ve <strong>Excel</strong> düğmeleri seçili filtreleri korur.</div>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Çağrı (aralık)</div>
            <div class="fs-3 fw-bold"><?= $total ?></div>
            <div class="small text-muted"><?= $openNow ?> hâlâ açık</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">SLA uyumu</div>
            <div class="fs-3 fw-bold <?= $slaRate !== null && $slaRate < 90 ? 'text-warning' : 'text-success' ?>"><?= $slaRate !== null ? $slaRate . '%' : '-' ?></div>
            <div class="small text-muted"><?= $breached ?> ihlal</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Ort. çözüm süresi</div>
            <div class="fs-3 fw-bold"><?= $avgResolve !== null ? $avgResolve . ' sa' : '-' ?></div>
            <div class="small text-muted"><?= $resolved ?> çözülen çağrı</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Ort. ilk yanıt</div>
            <div class="fs-3 fw-bold"><?= $avgResponse !== null ? $avgResponse . ' sa' : '-' ?></div>
            <div class="small text-muted">Yanıt SLA takibi</div>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-list-check me-2"></i>Durum dağılımı</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Durum</th><th class="text-end">Çağrı</th></tr></thead>
                    <tbody>
                    <?php if (empty($byStatus)): ?>
                        <tr><td colspan="2" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($byStatus as $row): ?>
                        <tr>
                            <td><span class="badge bg-<?= $statusBadges[$row['status']] ?? 'secondary' ?>"><?= e($statusLabels[$row['status']] ?? $row['status']) ?></span></td>
                            <td class="text-end fw-bold"><?= (int)$row['cnt'] ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-flag me-2"></i>Açık çağrı önceliği</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Öncelik</th><th class="text-end">Açık</th></tr></thead>
                    <tbody>
                    <?php if (empty($byPriority)): ?>
                        <tr><td colspan="2" class="text-muted text-center py-4">Açık çağrı yok</td></tr>
                    <?php else: foreach ($byPriority as $row): ?>
                        <tr>
                            <td><span class="badge bg-<?= $priorityBadges[$row['priority']] ?? 'secondary' ?>"><?= e($priorityLabels[$row['priority']] ?? $row['priority']) ?></span></td>
                            <td class="text-end fw-bold"><?= (int)$row['cnt'] ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-tags me-2"></i>Kategori dağılımı</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Kategori</th><th class="text-end">Çağrı</th></tr></thead>
                    <tbody>
                    <?php if (empty($byCategory)): ?>
                        <tr><td colspan="2" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($byCategory as $row): ?>
                        <tr><td><?= e($row['name']) ?></td><td class="text-end fw-bold"><?= (int)$row['cnt'] ?></td></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-building me-2"></i>Müşteri bazlı çağrılar</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Müşteri</th><th class="text-end">Çağrı</th><th class="text-end">İhlal</th></tr></thead>
                    <tbody>
                    <?php if (empty($byCustomer)): ?>
                        <tr><td colspan="3" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($byCustomer as $row): ?>
                        <tr>
                            <td><?= e(getCustomerDisplayName($row)) ?></td>
                            <td class="text-end fw-bold"><?= (int)$row['cnt'] ?></td>
                            <td class="text-end <?= (int)$row['breached'] > 0 ? 'text-danger' : '' ?>"><?= (int)$row['breached'] ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-person-workspace me-2"></i>Kullanıcı / teknisyen performansı</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Kişi</th><th class="text-end">Çağrı</th><th class="text-end">Çözülen</th></tr></thead>
                    <tbody>
                    <?php if (empty($byAssignee)): ?>
                        <tr><td colspan="3" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($byAssignee as $row): ?>
                        <tr><td><?= e($row['name']) ?></td><td class="text-end"><?= (int)$row['cnt'] ?></td><td class="text-end fw-bold"><?= (int)$row['resolved'] ?></td></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-calendar3 me-2"></i>Aylık çağrı hacmi</div>
            <div class="card-body p-0">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Ay</th><th class="text-end">Çağrı</th><th class="text-end">Çözülen</th><th class="text-end">İhlal</th></tr></thead>
                    <tbody>
                    <?php if (empty($monthly)): ?>
                        <tr><td colspan="4" class="text-muted text-center py-4">Kayıt yok</td></tr>
                    <?php else: foreach ($monthly as $row): ?>
                        <tr>
                            <td><?= e(date('m.Y', strtotime($row['ym'] . '-01'))) ?></td>
                            <td class="text-end"><?= (int)$row['cnt'] ?></td>
                            <td class="text-end"><?= (int)$row['resolved'] ?></td>
                            <td class="text-end <?= (int)$row['breached'] > 0 ? 'text-danger' : '' ?>"><?= (int)$row['breached'] ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header"><i class="bi bi-broadcast me-2"></i>Kanal dağılımı</div>
    <div class="card-body">
        <div class="row g-2">
            <?php foreach ($byChannel as $row): ?>
            <div class="col-6 col-md-3">
                <div class="border rounded p-3">
                    <div class="text-muted small"><?= e($channelLabels[$row['channel']] ?? $row['channel']) ?></div>
                    <div class="fs-5 fw-bold"><?= (int)$row['cnt'] ?></div>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (empty($byChannel)): ?><div class="col-12 text-muted small">Kayıt yok</div><?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

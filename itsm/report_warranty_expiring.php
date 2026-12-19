<?php
/** --------------------------------------------------------------
 *  Proars IT SM - Garanti Yakında Bitecek Cihazlar Rapporu
 *  customer_devices.warranty_end üzerinden önümüzdeki 30/60 günde
 *  bitecek cihazları müşteri ve cihaz bilgisiyle listeler.
 *  Bakım anlaşması yenileme fırsatı görünür olur.
 * -------------------------------------------------------------- */
require_once __DIR__ . '/includes/auth.php';
requireModuleAccess('itsm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';

$pdo = getDBConnection();
$pageTitle = 'Garanti Yakında Bitecek Cihazlar';

itsmMarkBreaches();

$f = reportFilters($_GET);
$from = $f['from'];
$to = $f['to'];

$data = buildItsmReportData($pdo, $f);

// Warranty expiring data
$warranty30 = $pdo->query("
    SELECT cd.id, cd.customer_id, c.company_name, c.first_name, c.last_name,
           cd.brand, cd.model, cd.serial_no, cd.warranty_end,
           DATEDIFF(cd.warranty_end, CURDATE()) AS days_left
    FROM customer_devices cd
    JOIN customers c ON cd.customer_id = c.id
    WHERE cd.warranty_end IS NOT NULL
      AND cd.warranty_end BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)
    ORDER BY cd.warranty_end ASC
")->fetchAll();

$warranty60 = $pdo->query("
    SELECT cd.id, cd.customer_id, c.company_name, c.first_name, c.last_name,
           cd.brand, cd.model, cd.serial_no, cd.warranty_end,
           DATEDIFF(cd.warranty_end, CURDATE()) AS days_left
    FROM customer_devices cd
    JOIN customers c ON cd.customer_id = c.id
    WHERE cd.warranty_end IS NOT NULL
      AND cd.warranty_end BETWEEN DATE_ADD(CURDATE(), INTERVAL 31 DAY)
                         AND DATE_ADD(CURDATE(), INTERVAL 60 DAY)
    ORDER BY cd.warranty_end ASC
")->fetchAll();

$customers = $pdo->query("SELECT id, customer_type, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name")->fetchAll();
$techs = itsmAssignableUsers();

require_once __DIR__ . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-exclamation-triangle me-2"></i>Garanti Yakında Bitecek Cihazlar</h1>
        <p class="text-muted mb-0">
            <?= formatDate($from) ?> – <?= formatDate($to) ?> ·
            <?= count($warranty30) ?> cihaz 30 gün, <?= count($warranty60) ?> cihaz 60 gün içinde bitiyor
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="report_warranty_expiring_export.php?format=pdf&from=<?= e($from) ?>&to=<?= e($to) ?>" class="btn btn-outline-danger" title="PDF dışa aktar">
            <i class="bi bi-filetype-pdf me-1"></i> PDF
        </a>
        <a href="report_warranty_expiring_export.php?format=csv&from=<?= e($from) ?>&to=<?= e($to) ?>" class="btn btn-outline-success" title="CSV dışa aktar">
            <i class="bi bi-filetype-csv me-1"></i> Excel
        </a>
        <a href="reports.php?<?= e(reportFilterQuery($f)) ?>" class="btn btn-outline-secondary"><i class="bi bi-bar-chart me-1"></i> Diğer raporlar</a>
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
                    <option value="<?= (int)$c['id'] ?>" <?= $f['customer'] === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e(getCustomerDisplayName($c)) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-fill" type="submit"><i class="bi bi-funnel me-1"></i> Uygula</button>
                <a href="report_warranty_expiring.php" class="btn btn-sm btn-outline-secondary" title="Filtreleri sıfırla"><i class="bi bi-x-lg"></i></a>
            </div>
            <div class="col-12">
                <div class="form-text small">
                    Cihaz garanti bitiş tarihleri seçili aralıkta olan kayıtlar gösterilir.
                    <strong>PDF</strong> ve <strong>Excel</strong> düğmeleri seçili filtreleri korur.
                </div>
            </div>
        </form>
    </div>
</div>

<!-- 30 gün içinde biten -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-clock me-2"></i>30 Gün İçinde Bitiyor</div>
    <div class="card-body">
        <?php if (empty($warranty30)): ?>
            <div class="text-center small text-muted">Seçili aralıkta 30 gün içinde biten cihaz yok.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Müşteri</th>
                            <th>Cihaz</th>
                            <th>Garanti Bitiş</th>
                            <th class="text-end">Kalan Gün</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($warranty30 as $d): ?>
                        <tr>
                            <td>
                                <a href="<?= CRM_URL ?>customers/view.php?id=<?= (int)$d['customer_id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= e(getCustomerDisplayName(['id'=>$d['customer_id'], 'company_name'=>$d['company_name'], 'first_name'=>$d['first_name'], 'last_name'=>$d['last_name']])) ?>
                                </a>
                            </td>
                            <td><?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?><?= $d['serial_no'] ? ' · ' . e($d['serial_no']) : '' ?></td>
                            <td><?= formatDate($d['warranty_end']) ?></td>
                            <td class="text-end fw-bold">
                                <?= $d['days_left'] ?> gün
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- 31-60 gün içinde biten -->
<div class="card mb-4">
    <div class="card-header"><i class="bi bi-clock me-2"></i>31-60 Gün İçinde Bitiyor</div>
    <div class="card-body">
        <?php if (empty($warranty60)): ?>
            <div class="text-center small text-muted">Seçili aralıkta 31-60 gün içinde biten cihaz yok.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Müşteri</th>
                            <th>Cihaz</th>
                            <th>Garanti Bitiş</th>
                            <th class="text-end">Kalan Gün</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($warranty60 as $d): ?>
                        <tr>
                            <td>
                                <a href="<?= CRM_URL ?>customers/view.php?id=<?= (int)$d['customer_id'] ?>" class="fw-semibold text-decoration-none">
                                    <?= e(getCustomerDisplayName(['id'=>$d['customer_id'], 'company_name'=>$d['company_name'], 'first_name'=>$d['first_name'], 'last_name'=>$d['last_name']])) ?>
                                </a>
                            </td>
                            <td><?= e(trim(($d['brand'] ?? '') . ' ' . ($d['model'] ?? ''))) ?><?= $d['serial_no'] ? ' · ' . e($d['serial_no']) : '' ?></td>
                            <td><?= formatDate($d['warranty_end']) ?></td>
                            <td class="text-end fw-bold">
                                <?= $d['days_left'] ?> gün
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
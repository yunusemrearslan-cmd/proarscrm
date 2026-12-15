<?php
/** --------------------------------------------------------------
 *  Proars IT SM - Garanti Yakında Bitecek Cihazlar Dışa Aktarma
 *  PDF / CSV dışa aktarımı: ekrandaki filtreler (from, to, customer) korunur.
 * -------------------------------------------------------------- */
require_once __DIR__ . '/config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('itsm.reports', 'view');
require_once INCLUDES_PATH . 'report_data.php';
require_once INCLUDES_PATH . 'report_export.php';

$pdo = getDBConnection();
$f = reportFilters($_GET);
$format = ($_GET['format'] ?? 'pdf') === 'csv' ? 'csv' : 'pdf';

// Warranty data same as report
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

$currency = getSetting('default_currency', 'TRY');
$money = static fn(?float $value): string => number_format((float)$value, 2, ',', '.') . ' ' . $currency;

$suffix = $f['from'] . '_' . $f['to'];
$meta = [
    'title' => 'Garanti Yakında Bitecek Cihazlar',
    'subtitle' => 'Aralık: ' . formatDate($f['from']) . ' – ' . formatDate($f['to']),
    'brand' => APP_BRAND,
    'filename' => 'Proars-WarrantyExpiring_' . $suffix . ($format === 'csv' ? '.csv' : '.pdf'),
];

$sections = [];

// 30 gün içeri
$sections[] = [
    'title' => '30 Gün İçinde Bitiyor',
    'headers' => ['Müşteri', 'Cihaz', 'Garanti Bitiş', 'Kalan Gün'],
    'data' => $warranty30,
    'money' => $currency,
];

// 31-60 gün içeri
$sections[] = [
    'title' => '31-60 Gün İçinde Bitiyor',
    'headers' => ['Müşteri', 'Cihaz', 'Garanti Bitiş', 'Kalan Gün'],
    'data' => $warranty60,
    'money' => $currency,
];

streamReportExport($format, $meta, $sections);
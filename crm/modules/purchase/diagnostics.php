<?php
/** Proars CRM – Diagnostics Page
 * Shows server info, DB connection, purchase module file checksums,
 * view/trigger existence, and applied migration files.
 * Run: php crm/modules/purchase/diagnostics.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Docroot
$docroot = $_SERVER['DOCUMENT_ROOT'] ?? 'not set';

// DB connection
$pdo = new PDO("mysql:host=127.0.0.1;port=3307;dbname=proars_crm", "root", "");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo_version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
$db_name = 'proars_crm';

// PHP version
$php_version = phpversion();

// ── Purchase module files checksum ──────────────────────────────
$module_dir = dirname(__DIR__) . '/modules/purchase';
$purchase_files = glob("$module_dir/*.php");
$checksums = [];
foreach ($purchase_files as $f) {
    $checksums[$f] = md5_file($f);
}

// ── Views existence check ─────────────────────────────────────
$views = [
    'vw_purchasing_summary',
    'vw_purchasing_by_product',
    'vw_recent_purchase_orders',
    'vw_vendor_risk',
    'vw_vendor_payment_history',
    'vw_outstanding_pos',
];
$view_status = [];
foreach ($views as $v) {
    $stmt = $pdo->query("SHOW FULL TABLES LIKE '$v'");
    $view_status[$v] = $stmt->fetchColumn() ? 'EXISTS' : 'MISSING';
}

// ── Triggers existence check ──────────────────────────────────
$triggers = [
    'tr_purchase_orders_after_update',
    'tr_purchase_orders_after_receive',
    'tr_stock_settings_after_update',
    'tr_vendor_info_after_update',
];
$trigger_status = [];
foreach ($triggers as $t) {
    $stmt = $pdo->query("SHOW TRIGGERS LIKE '$t'");
    $trigger_status[$t] = $stmt->fetchColumn() ? 'EXISTS' : 'MISSING';
}

// ── Applied migrations (files in crm/sql/) ────────────────────
$migration_dir = __DIR__ . '/../sql';
$migration_files = glob("$migration_dir/migrate_*.sql");
$applied = [];
foreach ($migration_files as $f) {
    $name = basename($f);
    $content = file_get_contents($f);
    $applied[$name] = [
        'size' => filesize($f),
        'mtime' => date('Y-m-d H:i:s', filemtime($f)),
        'md5' => md5($content),
    ];
}

// ── Summary ───────────────────────────────────────────────────
$all_views_exist = !in_array('MISSING', $view_status);
$all_triggers_exist = !in_array('MISSING', $trigger_status);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Proars CRM – Diagnostics</title>
    <style>
        body {font-family: Arial, sans-serif; margin: 2rem; background:#f8f9fa; color:#333;}
        h1 {color:#2c3e50; border-bottom:1px solid #dee2e3; padding-bottom:.5rem;}
        .section {margin-top:2rem; padding-top:1rem; border-top:1px solid #e9ecef;}
        table {width:100%; border-collapse:collapse; margin-top:.5rem;}
        th, td {padding:4px 8px; border-bottom:1px solid #dee2e3; vertical-align:top;}
        th {width:30%; color:#555;}
        .good {color:#27ae60;}
        .missing {color:#e74c3c;}
        .info {font-family: monospace; background:#f1f1f1; padding:2px 4px; border-radius:3px;}
    </style>
</head>
<body>

<h1>Proars CRM – Diagnostics</h1>

<div class="section">
    <h2>Server Information</h2>
    <table>
        <tr><th>Docroot</th><td class="info"><?= e($docroot) ?></td></tr>
        <tr><th>PHP Version</th><td class="info"><?= e($php_version) ?></td></tr>
        <tr><th>DB Name</th><td class="info"><?= e($db_name) ?></td></tr>
        <tr><th>MySQL Server</th><td class="info"><?= e($pdo_version) ?></td></tr>
    </table>
</div>

<div class="section">
    <h2>Purchase Module Files (MD5)</h2>
    <table>
        <tr><th>File</th><th>MD5</th></tr>
    <?php foreach ($checksums as $f => $h): ?>
        <tr><td class="info"><?= basename($f) ?></td><td class="info"><?= e($h) ?></td></tr>
    <?php endforeach; ?>
    </table>
</div>

<div class="section">
    <h2>Views</h2>
    <table>
        <tr><th>View</th><th>Status</th></tr>
    <?php foreach ($view_status as $v => $s): ?>
        <tr><td><?= e($v) ?></td><td class="<?= $s === 'EXISTS' ? 'good' : 'missing' ?>"><?= e($s) ?></td></tr>
    <?php endforeach; ?>
    </table>
    <p><strong>All views exist:</strong> <?= $all_views_exist ? 'YES' : 'NO' ?></p>
</div>

<div class="section">
    <h2>Triggers</h2>
    <table>
        <tr><th>Trigger</th><th>Status</th></tr>
    <?php foreach ($trigger_status as $t => $s): ?>
        <tr><td><?= e($t) ?></td><td class="<?= $s === 'EXISTS' ? 'good' : 'missing' ?>"><?= e($s) ?></td></tr>
    <?php endforeach; ?>
    </table>
    <p><strong>All triggers exist:</strong> <?= $all_triggers_exist ? 'YES' : 'NO' ?></p>
</div>

<div class="section">
    <h2>Migration Files (crm/sql/)</h2>
    <table>
        <tr><th>File</th><th>Size</th><th>MT</th><th>MD5</th></tr>
    <?php foreach ($applied as $f => $d): ?>
        <tr>
            <td class="info"><?= e($f) ?></td>
            <td class="info"><?= e($d['size']) ?> bytes</td>
            <td class="info"><?= e($d['mtime']) ?></td>
            <td class="info"><?= e($d['md5']) ?></td>
        </tr>
    <?php endforeach; ?>
    </table>
</div>

</body>
</html>
<?php
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
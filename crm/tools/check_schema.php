<?php
/** -----------------------------------------------------------
 * Proars CRM – Purchase schema diagnostic
 * Shows whether required columns / triggers exist;
 * useful when "column doesn't exist" errors appear.
 * ----------------------------------------------------------- */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase');

$pdo = getDBConnection();
$messages = [];

// 1️⃣  goods_receipt_no column on purchase_orders
$hasGoodsReceipt = false;
try {
    $col = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_orders' AND COLUMN_NAME = 'goods_receipt_no'")->fetchColumn();
    $hasGoodsReceipt = ($col !== false);
} catch (Throwable $e) {
    // ignore
}
$messages[] = ['type' => $hasGoodsReceipt ? 'ok' : 'error',
    'text' => $hasGoodsReceipt
        ? '✅ goods_receipt_no column exists in purchase_orders.'
        : '❌ goods_receipt_no column is missing from purchase_orders.'];

// 2️⃣  invoices table has po_id column
$hasPoId = false;
try {
    $col = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'invoices' AND COLUMN_NAME = 'po_id'")->fetchColumn();
    $hasPoId = ($col !== false);
} catch (Throwable $e) {
    // ignore
}
$messages[] = ['type' => $hasPoId ? 'ok' : 'error',
    'text' => $hasPoId
        ? '✅ po_id column exists in invoices.'
        : '❌ po_id column is missing from invoices.'];

// 3️⃣  purchase_orders triggers (two expected)
$triggers = [];
try {
    $stmt = $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'tr_%'")
        ->fetchAll(PDO::FETCH_COLUMN);
    // we expect at least two triggers that involve purchase_orders;
    // check names contain 'purchase_orders' or 'po_' prefix.
    $expected = ['tr_purchase_orders_after_receive', 'tr_purchase_orders_before_delete']; // common names; adjust if different
    foreach ($expected as $exp) {
        if (in_array($exp, $stmt)) {
            $triggers[$exp] = 'present';
        }
    }
} catch (Throwable $e) {
    // ignore
}
$expectedTriggers = ['tr_purchase_orders_after_receive', 'tr_purchase_orders_before_delete']; // you may edit if your names differ
$presentTriggers = array_intersect($expectedTriggers, $triggers);
$missingTriggers = array_diff($expectedTriggers, array_keys($triggers));
$triggersOk = (count($missingTriggers) === 0);
$messages[] = [
    'type' => $triggersOk ? 'ok' : 'error',
    'text' => $triggersOk
        ? '✅ Both expected purchase_orders triggers are present.'
        : '❌ Missing purchase_orders triggers: ' . implode(', ', $missingTriggers) . '.'
];

// -----------------------------------------------------------------
// Render a tiny HTML page
// -----------------------------------------------------------------
$pageTitle = 'Purchase Schema Diagnostic';
?>
<div class="page-header">
    <h1><i class="bi bi-check2-square me-2"></i><?= e($pageTitle) ?></h1>
</div>
<?php foreach ($messages as $msg): ?>
    <p class="mb-2 <?= $msg['type'] === 'ok' ? 'text-success' : 'text-danger' ?>">
        <?= e($msg['text']) ?>
    </p>
<?php endforeach; ?>
<p class="mt-3 small text-muted">
    <a href="<?= htmlspecialchars(BASE_URL . 'modules/purchase/index.php') ?>">← Back to purchase index</a>
</p>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>
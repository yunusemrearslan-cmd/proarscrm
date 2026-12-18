<?php
/** -----------------------------------------------------------
 * Proars CRM – Satın Alma Faktürası (Invoice) fragment
 * GET  : teslim alınmış PO’ları listeleyen basit sayfa
 * POST : yeni faktür kaydet + invoice_items (1 satır örnek)
 * ----------------------------------------------------------- */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');

$pdo = getDBConnection();

// -----------------------------------------------------------------
// GET – received PO list
// -----------------------------------------------------------------
$receieved = $pdo->query("SELECT id, po_no, supplier_name, order_date FROM purchase_orders WHERE status = 'received' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

$poId = (int)($_GET['po_id'] ?? 0);
$po   = null;
$poItem = null;

if ($poId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();
    if ($po) {
        $poItemStmt = $pdo->prepare("SELECT id, product_id, stock_code, product_name, quantity, received_quantity, unit_price, currency, vat_rate FROM purchase_order_items WHERE po_id = ? ORDER BY sort_order LIMIT 1");
        $poItemStmt->execute([$poId]);
        $poItems = $poItemStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($poItems) {
            $poItem = $poItems[0];
        }
    }
}

// -----------------------------------------------------------------
// POST – save invoice
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/purchase/invoice.php');
    }

    $invoiceNo = trim($_POST['invoice_no'] ?? '');
    $status    = in_array(trim($_POST['status'] ?? ''), ['draft','posted','paid','cancelled'])
                ? trim($_POST['status'])
                : 'draft';

    if ($invoiceNo === '') {
        setFlashMessage('Faktür numarası zorunludur.', 'danger');
        redirect(BASE_URL . 'modules/purchase/invoice.php');
        return;
    }

    // Use the first PO item for the invoice line (for proof‑of‑concept)
    $poItemId   = $poItem['id'] ?? 0;
    $productName = $poItem['product_name'] ?? 'Ürün';
    $quantity   = 1;
    $unitPrice  = $poItem['unit_price'] ?? 0;
    $vatRate    = $poItem['vat_rate'] ?? 0;

    $lineSubtotal = $quantity * $unitPrice;
    $lineVat      = $lineSubtotal * ($vatRate / 100);
    $lineTotal    = $lineSubtotal + $lineVat;
    $grandTotal   = $lineTotal;

    try {
        $pdo->beginTransaction();

        $invStmt = $pdo->prepare(
            "INSERT INTO invoices
                (invoice_no, po_id, customer_id, status, match_status,
                 payment_status, total_amount, total_vat, total_currency,
                 issue_date, invoice_date, due_date, notes, created_at, updated_at)
             VALUES
                (?, ?, NULL, ?, 'unmatched', 'pending',
                 ?, ?, 'TRY', CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY),
                 '', NOW(), NOW())",
            [
                $invoiceNo,
                $poId,
                $status,
                $lineSubtotal,
                $lineVat,
            ]
        );
        $invStmt->execute();

        $invoiceId = (int)$pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            "INSERT INTO invoice_items
                (invoice_id, po_item_id, product_id, stock_code, product_name,
                 ordered_quantity, ordered_unit_price, ordered_currency,
                 invoiced_quantity, invoiced_unit_price, invoiced_currency,
                 invoiced_line_total, quantity_variance, amount_variance, match_status,
                 created_at, updated_at)
             VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                $invoiceId,
                $poItemId,
                $poItem['product_id'] ?? null,
                $poItem['stock_code'] ?? null,
                $productName,
                $quantity,
                $unitPrice,
                'TRY',
                $quantity,
                $unitPrice,
                'TRY',
                $lineTotal,
                0,
                0,
                'unmatched',
            ]
        );
        $itemStmt->execute();

        $pdo->commit();
        setFlashMessage('Faktür kaydedildi (1 satır).', 'success');
    } catch (Throwable $e) {
        $pdo->inTransaction() && $pdo->rollBack();
        error_log('invoice.php: ' . $e->getMessage());
        setFlashMessage('Faktür kaydedilemedi.', 'danger');
    }

    redirect(BASE_URL . 'modules/purchase/invoice.php' . ($poId ? '?po_id=' . $poId : ''));
    return;
}

// -----------------------------------------------------------------
// Render fragment (no <html>/<body>/<head>)
// -----------------------------------------------------------------
$pageTitle = $poId > 0 ? 'Faktür – ' . ($po['po_no'] ?? '') : 'Faktür Oluştur';
?>
<div class="page-header">
    <h1><i class="bi bi-file-invoice me-2"></i><?= e($pageTitle) ?></h1>
</div>

<?php if ($poId > 0): ?>
    <p><strong>PO:</strong> <?= e($po['po_no']) ?> – <?= e($po['supplier_name'] ?? '') ?> – <?= $po['order_date'] ? date('d.m.Y', strtotime($po['order_date'])) : '' ?></p>

    <?php if ($poItem): ?>
        <p><strong>Kullanılacak kalem:</strong> <?= e($poItem['product_name']) ?> – Miktar: <?= $poItem['received_quantity'] ?? $poItem['quantity'] ?> – Birim Fiyat: <?= $poItem['unit_price'] ?></p>
    <?php endif; ?>

    <form method="POST" action="<?= htmlspecialchars($_SERVER['REQUEST_URI']) ?>" class="p-3">
        <?= csrfField() ?>
        <div class="mb-3">
            <label class="form-label">Faktür No <span class="text-danger">*</span></label>
            <input type="text" class="form-control" name="invoice_no" required value="<?= e($invoiceNo ?? '') ?>">
        </div>
        <input type="hidden" name="po_id" value="<?= $poId ?>">
        <div class="mb-3">
            <label class="form-label">Durum</label>
            <select class="form-select" name="status">
                <option value="draft" <?= ($status ?? 'draft') === 'draft' ? 'selected' : '' ?>>Taslak</option>
                <option value="posted" <?= ($status ?? 'draft') === 'posted' ? 'selected' : '' ?>>Gönderildi</option>
                <option value="paid" <?= ($status ?? 'draft') === 'paid' ? 'selected' : '' ?>>Ödendi</option>
                <option value="cancelled" <?= ($status ?? 'draft') === 'cancelled' ? 'selected' : '' ?>>İptal</option>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Kaydet</button>
        <a href="<?= htmlspecialchars(BASE_URL . 'modules/purchase/invoice.php') ?>" class="btn btn-outline-secondary">İptal</a>
    </form>

<?php else: ?>
    <p>Lütfen tablodan bir PO seçin:</p>
    <table class="table table-sm">
        <thead><tr><th>PO No</th><th>Tedarikçi</th><th>Tarih</th><th>Faktür oluştur</th></tr></thead>
        <tbody>
            <?php foreach ($receieved as $r): ?>
                <tr>
                    <td><?= e($r['po_no']) ?></td>
                    <td><?= e($r['supplier_name'] ?? '') ?></td>
                    <td><?= $r['order_date'] ? date('d.m.Y', strtotime($r['order_date'])) : '' ?></td>
                    <td><a href="<?= htmlspecialchars(BASE_URL . 'modules/purchase/invoice.php?po_id=' . $r['id']) ?>" class="btn btn-sm btn-outline-primary">Faktür</a></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<script>
/* Mini test: vw_vendor_payment_history sayısını kontrol et */
document.addEventListener('DOMContentLoaded', function() {
    var btn = document.createElement('button');
    btn.textContent = 'Payment History Check';
    btn.style.marginTop = '10px';
    btn.onclick = function() {
        var xhttp = new XMLHttpRequest();
        xhttp.open('POST', '<?= htmlspecialchars(BASE_URL) ?>modules/activities/save.php', true);
        xhttp.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhttp.onload = function() {
            alert('Activities save responded (check DB manually)');
        };
        xhttp.send('module=activities&action=create&title=Test&activity_type=call&status=pending&customer_select=1&project_select=0');
    };
    document.body.appendChild(btn);
});
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>
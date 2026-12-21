<?php
/**
 * Proars CRM – Satın Alma Faturası
 * GET  : teslim alınmış PO listesi veya seçili PO için fatura formu
 * POST : fatura kaydet + invoice_items (ilk PO kalemi, 1 satır)
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'audit.php';
requireModuleAccess('crm.purchase', 'manage');

$pdo = getDBConnection();
$listUrl = BASE_URL . 'modules/purchase/invoice.php';
$invoiceStatuses = ['draft' => 'Taslak', 'sent' => 'Gönderildi', 'paid' => 'Ödendi', 'cancelled' => 'İptal'];

$poId = (int)($_GET['po_id'] ?? 0);
$po = null;
$poItem = null;
$receivedOrders = [];

if ($poId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([$poId]);
    $po = $stmt->fetch();

    if ($po) {
        $poItemStmt = $pdo->prepare(
            'SELECT id, product_id, stock_code, product_name, quantity, received_quantity, unit_price, currency, vat_rate
             FROM purchase_order_items WHERE po_id = ? ORDER BY sort_order LIMIT 1'
        );
        $poItemStmt->execute([$poId]);
        $poItem = $poItemStmt->fetch() ?: null;
    }
} else {
    $receivedOrders = $pdo->query(
        "SELECT id, po_no, supplier_name, order_date FROM purchase_orders
         WHERE status = 'received' ORDER BY id DESC LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
}

$invoiceNo = '';
$status = 'draft';

// -----------------------------------------------------------------
// POST – save invoice
// -----------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect($listUrl);
    }

    $invoiceNo = trim($_POST['invoice_no'] ?? '');
    $statusInput = trim($_POST['status'] ?? '');
    $status = isset($invoiceStatuses[$statusInput]) ? $statusInput : 'draft';

    if ($invoiceNo === '') {
        setFlashMessage('Faktür numarası zorunludur.', 'danger');
        redirect($listUrl);
    }
    if (mb_strlen($invoiceNo) > 20) {
        setFlashMessage('Fatura numarası en fazla 20 karakter olabilir.', 'danger');
        redirect($listUrl);
    }
    if ($poId <= 0 || !$po || !$poItem) {
        setFlashMessage('Fatura oluşturmak için geçerli bir sipariş ve kalem bulunamadı.', 'danger');
        redirect($listUrl);
    }

    // Fatura satırı: PO'nun ilk kalemi
    $poItemId = $poItem['id'] ?? 0;
    $productName = $poItem['product_name'] ?? 'Ürün';
    $quantity = 1;
    $unitPrice = $poItem['unit_price'] ?? 0;
    $vatRate = $poItem['vat_rate'] ?? 0;
    $poCurrency = $po['currency'] ?: 'TRY';
    $itemCurrency = $poItem['currency'] ?: $poCurrency;

    $lineSubtotal = $quantity * $unitPrice;
    $lineVat = $lineSubtotal * ($vatRate / 100);
    $lineTotal = $lineSubtotal + $lineVat;

    try {
        $pdo->beginTransaction();

        $invStmt = $pdo->prepare(
            "INSERT INTO invoices
                (invoice_no, po_id, status, match_status,
                 payment_status, total_amount, total_vat, grand_total, total_currency,
                 issue_date, invoice_date, due_date, notes, created_at, updated_at)
             VALUES
                (?, ?, ?, 'unmatched', 'pending',
                 ?, ?, ?, ?, CURDATE(), CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY),
                 '', NOW(), NOW())"
        );
        $invStmt->execute([$invoiceNo, $poId, $status, $lineSubtotal, $lineVat, $lineTotal, $poCurrency]);

        $invoiceId = (int)$pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            "INSERT INTO invoice_items
                (invoice_id, po_item_id, product_id, stock_code, product_name,
                 ordered_quantity, ordered_unit_price, ordered_currency, ordered_line_total,
                 invoiced_quantity, invoiced_unit_price, invoiced_currency,
                 invoiced_line_total, quantity_variance, amount_variance, match_status,
                 created_at, updated_at)
             VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())"
        );
        $itemStmt->execute([
            $invoiceId,
            $poItemId,
            $poItem['product_id'] ?? null,
            $poItem['stock_code'] ?? null,
            $productName,
            $quantity,
            $unitPrice,
            $itemCurrency,
            $lineSubtotal,
            $quantity,
            $unitPrice,
            $itemCurrency,
            $lineTotal,
            0,
            0,
            'unmatched',
        ]);

        $pdo->commit();
        auditLog('crm.invoices', 'invoices', (int)$invoiceId, 'create',
            ['invoice_no' => $invoiceNo, 'po_id' => $poId, 'status' => $status],
            null,
            (int)($_SESSION['user_id'] ?? 0));
        setFlashMessage('Faktür kaydedildi (1 satır).', 'success');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('invoice.php: ' . $e->getMessage());
        setFlashMessage('Faktür kaydedilemedi.', 'danger');
    }

    redirect($listUrl . ($poId > 0 ? '?po_id=' . $poId : ''));
}

// -----------------------------------------------------------------
// Render
// -----------------------------------------------------------------
if ($poId <= 0) {
    $pageTitle = 'Faktür Oluştur';
} elseif ($po) {
    $pageTitle = 'Faktür – ' . $po['po_no'];
} else {
    $pageTitle = 'Sipariş Bulunamadı';
}

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-receipt me-2"></i><?= e($pageTitle) ?></h1>
        <div class="page-subtitle">Teslim alınan satın alma siparişi için fatura</div>
    </div>
    <?php if ($poId > 0): ?>
    <a href="<?= e($listUrl) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Fatura Listesi</a>
    <?php endif; ?>
</div>

<?php if ($poId > 0 && $po): ?>
    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header"><i class="bi bi-clipboard-check me-2"></i>Sipariş Bilgileri</div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-5 text-muted fw-normal">PO No</dt><dd class="col-7 fw-semibold"><?= e($po['po_no']) ?></dd>
                        <dt class="col-5 text-muted fw-normal">Tedarikçi</dt><dd class="col-7"><?= e($po['supplier_name'] ?? '') ?></dd>
                        <dt class="col-5 text-muted fw-normal">Sipariş Tarihi</dt><dd class="col-7"><?= $po['order_date'] ? date('d.m.Y', strtotime($po['order_date'])) : '-' ?></dd>
                    </dl>
                    <?php if ($poItem): ?>
                    <hr>
                    <div class="text-muted small mb-1">Kullanılacak kalem</div>
                    <div class="fw-semibold"><?= e($poItem['product_name']) ?></div>
                    <div class="cell-meta">Miktar: <?= (int)($poItem['received_quantity'] ?? $poItem['quantity']) ?> · Birim Fiyat: <?= formatMoney($poItem['unit_price'], $poItem['currency'] ?? 'TRY') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header"><i class="bi bi-pencil-square me-2"></i>Fatura Bilgileri</div>
                <form method="POST" action="<?= e($_SERVER['REQUEST_URI']) ?>">
                    <div class="card-body">
                        <?= csrfField() ?>
                        <div class="mb-3">
                            <label class="form-label" for="invoiceNo">Faktür No <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="invoiceNo" name="invoice_no" required value="<?= e($invoiceNo) ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="invoiceStatus">Durum</label>
                            <select class="form-select" id="invoiceStatus" name="status">
                                <?php foreach ($invoiceStatuses as $value => $label): ?>
                                <option value="<?= e($value) ?>" <?= $status === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="card-body border-top d-flex flex-wrap gap-2 justify-content-end">
                        <a href="<?= e($listUrl) ?>" class="btn btn-outline-secondary">İptal</a>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Kaydet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php elseif ($poId > 0): ?>
    <div class="card"><div class="card-body text-center text-muted py-5">Sipariş bulunamadı.</div></div>

<?php else: ?>
    <div class="card">
        <div class="card-header"><i class="bi bi-list-check me-2"></i>Teslim Alınan Siparişler</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-app align-middle mb-0">
                    <thead><tr><th>PO No</th><th>Tedarikçi</th><th>Tarih</th><th class="text-end">İşlem</th></tr></thead>
                    <tbody>
                    <?php if (empty($receivedOrders)): ?>
                        <tr><td colspan="4" class="text-muted text-center py-4">Teslim alınmış sipariş yok.</td></tr>
                    <?php else: foreach ($receivedOrders as $r): ?>
                        <tr>
                            <td class="fw-semibold"><?= e($r['po_no']) ?></td>
                            <td><?= e($r['supplier_name'] ?? '') ?></td>
                            <td><?= $r['order_date'] ? date('d.m.Y', strtotime($r['order_date'])) : '' ?></td>
                            <td class="text-end">
                                <a href="<?= e($listUrl . '?po_id=' . $r['id']) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-receipt me-1"></i>Faktür Oluştur</a>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

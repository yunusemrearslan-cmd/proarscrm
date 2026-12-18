<?php
/**
 * Proars CRM - Teslim Alma (Goods Receipt)
 *
 * Tek sayfa, iki iş:
 *   GET  (id yok) : teslim alınabilecek PO listesi
 *   GET  (id var) : o PO için irsaliye numarası + satır miktarları formu
 *   POST          : formu işler (irsaliye no, alınan miktarlar, PO durumu)
 *
 * Sütunlar: purchase_orders.goods_receipt_no (crm/sql/migrate_025_...sql).
 * Satır toplamı tek sorguda okunur; döngü içinde ek SELECT yok.
 */

require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
requireModuleAccess('crm.purchase', 'manage');
$pdo = getDBConnection();

$action = strtolower(trim((string)($_POST['action'] ?? '')));
$id     = (int)($_GET['id'] ?? $_POST['po_id'] ?? 0);

/* ================================================================== */
/*  POST — teslim alma işlemi                                         */
/* ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action !== 'receive') {
        setFlashMessage('Bilinmeyen işlem.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php');
    }

    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php?id=' . $id);
    }

    if ($id <= 0) {
        setFlashMessage('PO seçilmedi.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php');
    }

    $poStmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $poStmt->execute([$id]);
    $po = $poStmt->fetch();

    if (!$po) {
        setFlashMessage('PO bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php');
    }
    if (in_array((string)$po['status'], ['received', 'cancelled'], true)) {
        setFlashMessage('Bu PO teslim alma için uygun değil.', 'warning');
        redirect(BASE_URL . 'modules/purchase/form.php?id=' . $id . '&action=edit');
    }

    // Server‑side invoice check – no client‑side checkbox any more
    $invStmt = $pdo->prepare('SELECT id FROM invoices WHERE po_id = ? LIMIT 1');
    $invStmt->execute([$id]);
    $hasInvoice = $invStmt->fetchColumn();
    if (!$hasInvoice) {
        setFlashMessage('Bu POye ait bir fatura yok. Teslim alınamaz.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php?id=' . $id);
    }

    // Preserve existing receipt number; only generate if PO has none yet
    $existingReceiptNo = $po['goods_receipt_no'] ?? '';
    $receiptNo = trim((string)($_POST['goods_receipt_no'] ?? ''));
    if ($receiptNo === '') {
        if ($existingReceiptNo === '') {
            $receiptNo = generateGoodsReceiptNo($pdo);
        } else {
            $receiptNo = $existingReceiptNo;
        }
    }

    // Satırlar bir kez okunur: hem doğrulama hem miktar tavanı için.
    $linesStmt = $pdo->prepare('SELECT id, quantity, received_quantity FROM purchase_order_items WHERE po_id = ?');
    $linesStmt->execute([$id]);
    $lines = [];
    foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $lines[(int)$line['id']] = $line;
    }

    // Yalnızca bu PO'ya ait satırlar ve kalan miktardan fazlası kabul edilmez.
    $qtyByLine = [];
    foreach ((array)($_POST['line_qty'] ?? []) as $lineId => $qty) {
        $lineId = (int)$lineId;
        if (!isset($lines[$lineId])) {
            continue;
        }
        $qty = (int)$qty;

        if ($qty <= 0) {
            continue;
        }
        $remaining = max(0, (int)$lines[$lineId]['quantity'] - (int)$lines[$lineId]['received_quantity']);
        $qtyByLine[$lineId] = min($qty, $remaining);
    }

    $totalIn = array_sum($qtyByLine);
    if ($totalIn <= 0) {
        setFlashMessage('Teslim alınacak miktar girilmedi.', 'warning');
        redirect(BASE_URL . 'modules/purchase/receive.php?id=' . $id);
    }

    try {
        $pdo->beginTransaction();

        $qtyStmt = $pdo->prepare('UPDATE purchase_order_items
                                     SET received_quantity = received_quantity + ?
                                   WHERE id = ? AND po_id = ?');
        foreach ($qtyByLine as $lineId => $qty) {
            $qtyStmt->execute([$qty, $lineId, $id]);
        }

        // Kalan satır / kalan miktar tek sorguda. open_lines yalnızca henüz
        // tamamlanmamış satırları sayar; COUNT(*) tüm satırları sayacağı için
        // tamamen teslim alınmış PO 'received' durumuna geçmezdi.
        $sumStmt = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN quantity > received_quantity THEN 1 ELSE 0 END), 0) AS open_lines,
                                         COALESCE(SUM(GREATEST(quantity - received_quantity, 0)), 0) AS remaining_total
                                    FROM purchase_order_items
                                   WHERE po_id = ?');
        $sumStmt->execute([$id]);
        $sum = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: ['open_lines' => 0, 'remaining_total' => 0];

        $openLines = (int)$sum['open_lines'];
        $remaining = (int)$sum['remaining_total'];
        $newStatus = $openLines === 0 ? 'received' : 'confirmed';

        // Per-receipt kaydı: her teslim alım tarihi ve irsaliye no
        $pdo->prepare('INSERT INTO purchase_order_receipts (po_id, received_at, goods_receipt_no, received_by)
                          VALUES (?, NOW(), ?, ?)')
            ->execute([$id, $receiptNo, (int)($_SESSION['user_id'] ?? 0)]);

        // Geriye uyum: purchase_orders.goods_receipt_no'u son receipt no'la güncelle
        $pdo->prepare('UPDATE purchase_orders
                          SET status = ?, goods_receipt_no = ?, updated_at = CURRENT_TIMESTAMP
                        WHERE id = ? AND deleted_at IS NULL')
            ->execute([$newStatus, $receiptNo, $id]);

        // Received birim fiyatlarıyla product cost_price'i güncelle
        // MANUEL AYAR KORUMASI: cost_price NULL veya 0'dan farklı ise PO fiyatını yazmaz
        $costUpdate = $pdo->prepare('UPDATE products p
                                     JOIN purchase_order_items poi ON poi.product_id = p.id
                                    SET p.cost_price = IF(p.cost_price IS NULL, poi.unit_price, p.cost_price)
                                     WHERE poi.po_id = ?');
        $costUpdate->execute([$id]);

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[purchase/receive] Teslim alma başarısız (PO ' . $id . '): ' . $e->getMessage());
        setFlashMessage('Teslim alma kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php?id=' . $id);
    }

    setFlashMessage(
        'Teslim alma kaydedildi: ' . $receiptNo . ' — ' . $totalIn . ' adet alındı'
            . ($remaining > 0 ? ', ' . $remaining . ' adet kalan.' : ', PO tamamlandı.'),
        'success'
    );
    redirect(BASE_URL . 'modules/purchase/receive.php');
}

/* ================================================================== */
/*  GET — form ya da liste                                            */
/* ================================================================== */
$pageTitle = 'Teslim Alma';

if ($id > 0) {
    $poStmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND deleted_at IS NULL');
    $poStmt->execute([$id]);
    $po = $poStmt->fetch();
    if (!$po) {
        setFlashMessage('PO bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/purchase/receive.php');
    }

    $itemsStmt = $pdo->prepare('SELECT * FROM purchase_order_items WHERE po_id = ? ORDER BY sort_order, id');
    $itemsStmt->execute([$id]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $pageTitle = 'Teslim Al — ' . ($po['po_no'] ?? '');

    require_once INCLUDES_PATH . 'header.php';
    ?>
    <div class="page-header d-flex justify-content-between align-items-center">
        <div>
            <h1><i class="bi bi-box-seam me-2"></i>Teslim Alma</h1>
            <div class="page-subtitle">
                <?= e((string)$po['po_no']) ?> · <?= e((string)$po['supplier_name']) ?>
                · Durum: <strong><?= e(poStatuses()[$po['status']] ?? (string)$po['status']) ?></strong>
            </div>
        </div>
        <a href="<?= BASE_URL ?>modules/purchase/receive.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Liste
        </a>
    </div>

    <?php if (!empty($po['goods_receipt_no'])): ?>
        <div class="alert alert-info">
            Bu PO daha önce teslim alındı. Son irsaliye:
            <strong><?= e((string)$po['goods_receipt_no']) ?></strong>
        </div>
    <?php endif; ?>

    <?php if (empty($items)): ?>
        <div class="alert alert-warning">Bu PO'da satır yok; teslim alınacak ürün bulunmuyor.</div>
    <?php else: ?>
        <form method="POST" action="<?= BASE_URL ?>modules/purchase/receive.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="receive">
            <input type="hidden" name="po_id" value="<?= $id ?>">

            <div class="card shadow-sm mb-4">
                <div class="card-header"><strong>İrsaliye</strong></div>
                <div class="card-body">
                    <label class="form-label" for="goods_receipt_no">İrsaliye numarası</label>
                    <input type="text" class="form-control" id="goods_receipt_no" name="goods_receipt_no"
                           value="<?= e(generateGoodsReceiptNo($pdo)) ?>" maxlength="64">
                    <div class="form-text">Boş bırakılırsa kayıt sırasında otomatik üretilir.</div>
                </div>
            </div>

            <div class="card shadow-sm mb-4">
                <div class="card-header"><strong>Satırlar</strong></div>
                <div class="card-body p-0">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Ürün</th>
                                <th>Stok Kodu</th>
                                <th class="text-end">Sipariş</th>
                                <th class="text-end">Alınan</th>
                                <th class="text-end">Kalan</th>
                                <th style="width:160px;">Bu Teslimde</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($items as $item):
                            $ordered  = (int)$item['quantity'];
                            $received = (int)$item['received_quantity'];
                            $remaining = max(0, $ordered - $received);
                        ?>
                            <tr>
                                <td><?= e((string)$item['product_name']) ?></td>
                                <td><?= e((string)$item['stock_code']) ?></td>
                                <td class="text-end"><?= $ordered ?></td>
                                <td class="text-end"><?= $received ?></td>
                                <td class="text-end"><?= $remaining ?></td>
                                <td>
                                    <input type="number" class="form-control form-control-sm"
                                           name="line_qty[<?= (int)$item['id'] ?>]"
                                           value="<?= $remaining ?>"
                                           min="0" max="<?= $remaining ?>" step="1"
                                           <?= $remaining === 0 ? 'disabled' : '' ?>>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="text-end mb-4">
                <a href="<?= BASE_URL ?>modules/purchase/form.php?id=<?= $id ?>&action=edit"
                   class="btn btn-outline-secondary me-2">İptal</a>
                <button type="submit" class="btn btn-success btn-lg">
                    <i class="bi bi-check-lg me-2"></i>Teslim Al
                </button>
            </div>
        </form>
    <?php endif; ?>

    <?php require_once INCLUDES_PATH . 'footer.php'; ?>
    <?php
    return;
}

// --- Liste: teslim alınabilecek PO'lar ---
$listStmt = $pdo->query("SELECT po.id, po.po_no, po.supplier_name, po.status, po.goods_receipt_no,
                                po.grand_total, po.currency,
                                COUNT(poi.id) AS line_count,
                                COALESCE(SUM(poi.quantity - poi.received_quantity), 0) AS remaining_total
                           FROM purchase_orders po
                           LEFT JOIN purchase_order_items poi ON poi.po_id = po.id
                          WHERE po.deleted_at IS NULL
                            AND po.status IN ('pending', 'pending_approval', 'confirmed')
                          GROUP BY po.id
                         HAVING remaining_total > 0
                          ORDER BY po.order_date DESC, po.id DESC");
$receivables = $listStmt->fetchAll(PDO::FETCH_ASSOC);

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-box-seam me-2"></i>Teslim Alma</h1>
        <div class="page-subtitle">Teslim alınabilecek satın talepleri</div>
    </div>
</div>

<?php if (empty($receivables)): ?>
    <div class="alert alert-info">Teslim alınacak satın talebi yok.</div>
<?php else: ?>
    <div class="card shadow-sm">
        <div class="card-body p-0">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>PO No</th>
                        <th>Tedarikçi</th>
                        <th>Durum</th>
                        <th class="text-end">Kalem</th>
                        <th class="text-end">Kalan</th>
                        <th class="text-end">Tutar</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($receivables as $row): ?>
                    <tr>
                        <td><strong><?= e((string)$row['po_no']) ?></strong></td>
                        <td><?= e((string)$row['supplier_name']) ?></td>
                        <td><?= e(poStatuses()[$row['status']] ?? (string)$row['status']) ?></td>
                        <td class="text-end"><?= (int)$row['line_count'] ?></td>
                        <td class="text-end"><?= (int)$row['remaining_total'] ?></td>
                        <td class="text-end"><?= number_format((float)$row['grand_total'], 2, ',', '.') ?>
                            <?= e((string)$row['currency']) ?></td>
                        <td class="text-end">
                            <a href="<?= BASE_URL ?>modules/purchase/receive.php?id=<?= (int)$row['id'] ?>"
                               class="btn btn-sm btn-success">Teslim Al</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

<?php
/**
 * Proars CRM - Sipariş Teslimatı
 *
 * GET  ?id=... : sipariş satırlarını, teslim edilen ve kalan miktarları gösterir.
 * POST          : bu teslimde gelen miktarları satır bazında delivered_quantity'ye ekler.
 *
 * Kısmi teslimatta sipariş durumu 'shipped' kalır. Tüm satırlar tamamlanınca
 * sipariş 'delivered' olur.
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'orders.php';
require_once INCLUDES_PATH . 'audit.php';
require_once INCLUDES_PATH . 'notifications.php';

$pdo = getDBConnection();

$action = strtolower(trim((string)($_POST['action'] ?? '')));
$id = (int)($_GET['id'] ?? $_POST['order_id'] ?? 0);

/* ================================================================== */
/*  POST - teslimat kaydı                                              */
/* ================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action !== 'deliver') {
        setFlashMessage('Bilinmeyen işlem.', 'danger');
        redirect(BASE_URL . 'modules/orders/index.php');
    }

    if (!validateCSRFToken()) {
        setFlashMessage('Güvenlik doğrulaması başarısız.', 'danger');
        redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
    }

    if ($id <= 0) {
        setFlashMessage('Sipariş seçilmedi.', 'danger');
        redirect(BASE_URL . 'modules/orders/index.php');
    }

    $orderStmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND deleted_at IS NULL');
    $orderStmt->execute([$id]);
    $order = $orderStmt->fetch();

    if (!$order) {
        setFlashMessage('Sipariş bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/orders/index.php');
    }
    if ((string)$order['status'] === 'cancelled') {
        setFlashMessage('İptal edilmiş siparişe teslimat kaydedilemez.', 'warning');
        redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
    }

    $linesStmt = $pdo->prepare('SELECT id, quantity, delivered_quantity FROM order_items WHERE order_id = ?');
    $linesStmt->execute([$id]);
    $lines = [];
    foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $lines[(int)$line['id']] = $line;
    }

    $qtyByLine = [];
    foreach ((array)($_POST['line_qty'] ?? []) as $lineId => $qtyRaw) {
        $lineId = (int)$lineId;
        if (!isset($lines[$lineId]) || !is_numeric($qtyRaw)) {
            continue;
        }
        $qty = round((float)$qtyRaw, 2);
        if ($qty <= 0) {
            continue;
        }

        $remaining = round((float)$lines[$lineId]['quantity'] - (float)$lines[$lineId]['delivered_quantity'], 2);
        if ($remaining <= 0) {
            setFlashMessage('Bu kalem zaten tamamen teslim edildi.', 'warning');
            redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
        }
        if ($qty > $remaining + 0.0001) {
            setFlashMessage(
                'Teslim miktarı kalan miktardan fazla olamaz. Kalan: ' . number_format($remaining, 2, ',', ''),
                'danger'
            );
            redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
        }

        $qtyByLine[$lineId] = $qty;
    }

    if (!$qtyByLine) {
        setFlashMessage('Teslim edilecek miktar girilmedi.', 'warning');
        redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
    }

    $totalIn = array_sum($qtyByLine);

    try {
        $pdo->beginTransaction();

        $updateStmt = $pdo->prepare('UPDATE order_items
                                        SET delivered_quantity = delivered_quantity + ?,
                                            updated_at = CURRENT_TIMESTAMP
                                      WHERE id = ? AND order_id = ?
                                        AND delivered_quantity + ? <= quantity');
        foreach ($qtyByLine as $lineId => $qty) {
            $updateStmt->execute([$qty, $lineId, $id, $qty]);
            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException('Teslim miktarı güncellenemedi (satır ' . $lineId . ').');
            }
        }

        $sumStmt = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN quantity > delivered_quantity THEN 1 ELSE 0 END), 0) AS open_lines,
                                         COALESCE(SUM(GREATEST(quantity - delivered_quantity, 0)), 0) AS remaining_total
                                    FROM order_items
                                   WHERE order_id = ?');
        $sumStmt->execute([$id]);
        $sum = $sumStmt->fetch(PDO::FETCH_ASSOC) ?: ['open_lines' => 0, 'remaining_total' => 0];

        $openLines = (int)$sum['open_lines'];
        $remainingTotal = round((float)$sum['remaining_total'], 2);
        $newStatus = $openLines === 0 ? 'delivered' : 'shipped';

        $pdo->prepare('UPDATE orders SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$newStatus, $id]);

        if ($newStatus === 'delivered' && function_exists('resolveNotifications')) {
            resolveNotifications($pdo, 'order', $id);
        }

        $pdo->commit();
        auditLog('crm.orders', 'orders', $id, 'deliver', ['status' => $newStatus]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[orders/deliver] Teslimat kaydedilemedi (sipariş ' . $id . '): ' . $e->getMessage());
        setFlashMessage('Teslimat kaydedilemedi. Lütfen tekrar deneyin.', 'danger');
        redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
    }

    setFlashMessage(
        'Teslimat kaydedildi: ' . number_format($totalIn, 2, ',', '') . ' adet'
            . ($remainingTotal > 0
                ? ', kalan ' . number_format($remainingTotal, 2, ',', '') . ' adet.'
                : ', sipariş tamamen teslim edildi.'),
        'success'
    );
    redirect(BASE_URL . 'modules/orders/deliver.php?id=' . $id);
}

/* ================================================================== */
/*  GET - teslimat formu                                               */
/* ================================================================== */
if ($id <= 0) {
    setFlashMessage('Sipariş seçilmedi.', 'warning');
    redirect(BASE_URL . 'modules/orders/index.php');
}

$orderStmt = $pdo->prepare('SELECT o.*, c.company_name, c.first_name, c.last_name, c.city
                              FROM orders o
                              LEFT JOIN customers c ON c.id = o.customer_id
                             WHERE o.id = ?');
$orderStmt->execute([$id]);
$order = $orderStmt->fetch();

if (!$order) {
    setFlashMessage('Sipariş bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/orders/index.php');
}

$itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort_order ASC, id ASC');
$itemsStmt->execute([$id]);
$items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$totalOrdered = 0.0;
$totalDelivered = 0.0;
$openLines = 0;
foreach ($items as $item) {
    $ordered = (float)$item['quantity'];
    $delivered = (float)($item['delivered_quantity'] ?? 0);
    $totalOrdered += $ordered;
    $totalDelivered += $delivered;
    if ($ordered > $delivered) {
        $openLines++;
    }
}
$allDelivered = !empty($items) && $openLines === 0;

$pageTitle = 'Teslimat — ' . $order['order_no'];
require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header d-flex justify-content-between align-items-center">
    <div>
        <h1><i class="bi bi-box-seam me-2"></i>Sipariş Teslimatı</h1>
        <p class="text-muted mb-0">
            <?= e((string)$order['order_no']) ?>
            · <?= e(getCustomerDisplayName($order)) ?>
            · Durum: <span class="badge bg-<?= e(orderStatusBadge($order['status'])) ?>"><?= e(orderStatusLabel($order['status'])) ?></span>
        </p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>modules/orders/index.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Siparişler
        </a>
    </div>
</div>

<?php if (empty($items)): ?>
    <div class="alert alert-warning">Bu siparişte kalem yok; teslimat kaydedilemez.</div>
<?php else: ?>
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="text-muted small">Sipariş Miktarı</div>
                    <div class="fw-semibold"><?= e(number_format($totalOrdered, 2, ',', '')) ?></div>
                </div>
                <div class="col-md-4">
                    <div class="text-muted small">Teslim Edilen</div>
                    <div class="fw-semibold"><?= e(number_format($totalDelivered, 2, ',', '')) ?></div>
                </div>
                <div class="col-md-4">
                    <div class="text-muted small">Kalan</div>
                    <div class="fw-semibold"><?= e(number_format(max(0.0, $totalOrdered - $totalDelivered), 2, ',', '')) ?></div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($allDelivered): ?>
        <div class="alert alert-success">
            <i class="bi bi-check-circle me-1"></i> Bu sipariş tamamen teslim edildi.
        </div>
    <?php elseif ((string)$order['status'] === 'cancelled'): ?>
        <div class="alert alert-secondary">İptal edilmiş siparişe teslimat kaydedilemez.</div>
    <?php else: ?>
        <form method="POST" action="<?= BASE_URL ?>modules/orders/deliver.php" class="card shadow-sm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="deliver">
            <input type="hidden" name="order_id" value="<?= (int)$id ?>">

            <div class="card-header"><strong>Bu Teslimatta Gelen Miktarlar</strong></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Ürün</th>
                                <th class="text-end">Sipariş</th>
                                <th class="text-end">Teslim Edilen</th>
                                <th class="text-end">Kalan</th>
                                <th class="text-end" style="width: 180px;">Bu Teslimde</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($items as $item): ?>
                            <?php
                            $ordered = (float)$item['quantity'];
                            $delivered = (float)($item['delivered_quantity'] ?? 0);
                            $remaining = max(0.0, $ordered - $delivered);
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= e((string)$item['product_name']) ?></div>
                                    <?php if (!empty($item['product_code'])): ?>
                                        <div class="text-muted small"><?= e((string)$item['product_code']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end"><?= e(number_format($ordered, 2, ',', '')) ?></td>
                                <td class="text-end"><?= e(number_format($delivered, 2, ',', '')) ?></td>
                                <td class="text-end"><?= e(number_format($remaining, 2, ',', '')) ?></td>
                                <td class="text-end">
                                    <?php if ($remaining <= 0): ?>
                                        <span class="badge bg-success">Tamamlandı</span>
                                    <?php else: ?>
                                        <input type="number"
                                               class="form-control form-control-sm text-end"
                                               name="line_qty[<?= (int)$item['id'] ?>]"
                                               min="0"
                                               max="<?= e(number_format($remaining, 2, '.', '')) ?>"
                                               step="0.01"
                                               value="0">
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer d-flex justify-content-end">
                <button type="submit" class="btn btn-app">
                    <i class="bi bi-check2-circle me-1"></i> Teslimatı Kaydet
                </button>
            </div>
        </form>
    <?php endif; ?>
<?php endif; ?>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

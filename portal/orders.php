<?php
/**
 * Proars CRM - Portal sipariş listesi
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('orders', 'view');
$pdo = getDBConnection();
$customerId = (int)$user['customer_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $orderAction = is_string($_POST['order_action'] ?? null) ? $_POST['order_action'] : '';
    $requiredCapability = portalOrderActionMeta()[$orderAction]['capability'] ?? null;
    if (!portalGuardWriteRequest(static function () use ($requiredCapability): void {
        portalRequireAccess('orders', $requiredCapability ?? 'manage');
    })) {
        setFlashMessage('Güvenlik doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.', 'danger');
        redirect('orders.php');
    }

    $orderId = (int)($_POST['order_id'] ?? 0);
    $order = $orderId > 0 ? portalOrder($pdo, $orderId, $customerId) : null;
    $meta = portalOrderActionMeta()[$orderAction] ?? null;
    if (!$order || !$meta) {
        setFlashMessage('Sipariş bulunamadı veya işlem geçersiz.', 'danger');
        redirect('orders.php');
    }
    if (!in_array((string)$order['status'], $meta['from'], true)) {
        setFlashMessage('Bu işlem siparişin mevcut durumu için yapılamaz.', 'warning');
        redirect('orders.php');
    }

    $update = $pdo->prepare('UPDATE orders SET status = ?, updated_at = NOW()
                             WHERE id = ? AND customer_id = ? AND deleted_at IS NULL AND status = ?');
    $update->execute([$meta['to'], $orderId, $customerId, (string)$order['status']]);
    if ($update->rowCount() !== 1) {
        setFlashMessage('Sipariş durumu değişti. Lütfen sayfayı yenileyip tekrar deneyin.', 'warning');
        redirect('orders.php');
    }

    setFlashMessage('Sipariş ' . $order['order_no'] . ' güncellendi: ' . orderStatusLabel((string)$meta['to']) . '.', 'success');
    redirect('orders.php');
}

$orders = portalOrderList($pdo, $customerId);
$orderCaps = [
    'approve' => portalCan('orders', 'approve'),
    'update'  => portalCan('orders', 'update'),
    'manage'  => portalCan('orders', 'manage'),
];
$showOrderActions = $orderCaps['approve'] || $orderCaps['update'] || $orderCaps['manage'];

portalHeader('Siparişler', 'orders');
?>

<div class="mb-3">
    <h1 class="h3 mb-1">Siparişler</h1>
    <div class="text-muted small"><?= count($orders) ?> sipariş</div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (empty($orders)): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-bag display-5 d-block mb-2 opacity-50"></i>
                Henüz sipariş bulunmuyor.
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle portal-orders-stack">
                    <thead>
                        <tr>
                            <th>Sipariş No</th>
                            <th>Sipariş tarihi</th>
                            <th>Termin</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                            <?php if ($showOrderActions): ?><th class="text-end">İşlem</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php $label = orderStatusLabel((string)$order['status']); $badge = orderStatusBadge((string)$order['status']); ?>
                        <tr>
                            <td data-label="Sipariş No" class="fw-semibold"><?= e($order['order_no']) ?></td>
                            <td data-label="Sipariş tarihi" class="small text-nowrap"><?= $order['order_date'] ? date('d.m.Y', strtotime($order['order_date'])) : '-' ?></td>
                            <td data-label="Termin" class="small text-nowrap"><?= $order['due_date'] ? date('d.m.Y', strtotime($order['due_date'])) : '-' ?></td>
                            <td data-label="Tutar" class="text-end text-nowrap"><?= e(formatMoney((float)$order['total_amount'], (string)$order['total_currency'])) ?></td>
                            <td data-label="Durum"><span class="badge bg-<?= e($badge) ?>"><?= e($label) ?></span></td>
                            <?php if ($showOrderActions): ?>
                            <td data-label="İşlem" class="text-end text-nowrap portal-order-actions-cell">
                                <?= portalOrderActionButtons($order, $orderCaps) ?: '<span class="text-muted small">—</span>' ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php portalFooter(); ?>

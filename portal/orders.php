<?php
/**
 * Proars CRM - Portal sipariş listesi
 */
require_once __DIR__ . '/includes/bootstrap.php';

$user = portalRequireAccess('orders', 'view');
$pdo = getDBConnection();
$orders = portalOrderList($pdo, (int)$user['customer_id']);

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
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Sipariş No</th>
                            <th>Sipariş tarihi</th>
                            <th>Termin</th>
                            <th class="text-end">Tutar</th>
                            <th>Durum</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php $label = orderStatusLabel((string)$order['status']); $badge = orderStatusBadge((string)$order['status']); ?>
                        <tr>
                            <td class="fw-semibold"><?= e($order['order_no']) ?></td>
                            <td class="small text-nowrap"><?= $order['order_date'] ? date('d.m.Y', strtotime($order['order_date'])) : '-' ?></td>
                            <td class="small text-nowrap"><?= $order['due_date'] ? date('d.m.Y', strtotime($order['due_date'])) : '-' ?></td>
                            <td class="text-end text-nowrap"><?= formatMoney((float)$order['total_amount'], (string)$order['total_currency']) ?></td>
                            <td><span class="badge bg-<?= e($badge) ?>"><?= e($label) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php portalFooter(); ?>

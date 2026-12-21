<?php
/**
 * Global search — LIKE only
 * Proars CRM
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$query = trim($_GET['q'] ?? '');
$results = [];

if ($query !== '') {
    $like = '%' . $query . '%';

    // Customers
    if (canAccessModule('crm.customers', 'view')) {
        $s = $pdo->prepare('SELECT id, company_name, first_name, last_name, phone FROM customers WHERE company_name LIKE ? OR first_name LIKE ? OR last_name LIKE ? LIMIT 20');
        $s->execute([$like, $like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $results[] = ['module' => 'customers', 'id' => $c['id'], 'label' => $c['company_name'] ?? ($c['first_name'] . ' ' . $c['last_name'] ?? ''), 'link' => BASE_URL . 'modules/customers/form.php?id=' . $c['id']];
        }
    }

    // Quotes
    if (canAccessModule('crm.quotes', 'view')) {
        $s = $pdo->prepare('SELECT id, quote_no FROM quotes WHERE deleted_at IS NULL AND quote_no LIKE ? LIMIT 20');
        $s->execute([$like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $q) {
            $results[] = ['module' => 'quotes', 'id' => $q['id'], 'label' => $q['quote_no'] ?? 'Quote #' . $q['id'], 'link' => BASE_URL . 'modules/quotes/form.php?id=' . $q['id']];
        }
    }

    // Purchase Orders
    if (canAccessModule('crm.purchase', 'view')) {
        $s = $pdo->prepare('SELECT id, po_no FROM purchase_orders WHERE deleted_at IS NULL AND (po_no LIKE ? OR supplier_name LIKE ?) LIMIT 20');
        $s->execute([$like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $results[] = ['module' => 'purchase_orders', 'id' => $p['id'], 'label' => $p['po_no'] ?? 'PO #' . $p['id'], 'link' => BASE_URL . 'modules/purchase/form.php?id=' . $p['id'] . '&action=edit'];
        }
    }

    // Tickets
    if (canAccessModule('itsm.tickets', 'view')) {
        $s = $pdo->prepare('SELECT id, ticket_no FROM tickets WHERE (ticket_no LIKE ? OR subject LIKE ?) AND deleted_at IS NULL LIMIT 20');
        $s->execute([$like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $results[] = ['module' => 'tickets', 'id' => $t['id'], 'label' => $t['ticket_no'] ?? 'Ticket #' . $t['id'], 'link' => BASE_URL . 'itsm/ticket.php?id=' . $t['id']];
        }
    }

    // Calls
    if (canAccessModule('crm.calls', 'view')) {
        $s = $pdo->prepare('SELECT c.id, c.call_no, c.direction, cu.company_name, cu.first_name, cu.last_name FROM calls c LEFT JOIN customers cu ON cu.id = c.customer_id WHERE c.call_no LIKE ? OR c.interaction_note LIKE ? OR cu.company_name LIKE ? OR cu.first_name LIKE ? OR cu.last_name LIKE ? LIMIT 20');
        $s->execute([$like, $like, $like, $like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $cl) {
            $dir = ($cl['direction'] === 'inbound') ? 'Gelen' : 'Giden';
            $cust = trim(($cl['company_name'] ?? '') ?: (($cl['first_name'] ?? '') . ' ' . ($cl['last_name'] ?? '')));
            $results[] = ['module' => 'calls', 'id' => $cl['id'], 'label' => ($cl['call_no'] ?? 'Çağrı #' . $cl['id']) . ' (' . $dir . ')' . ($cust ? ' - ' . $cust : ''), 'link' => BASE_URL . 'modules/calls/detail.php?id=' . $cl['id']];
        }
    }

    // Emails
    if (canAccessModule('crm.email', 'view')) {
        try {
            $s = $pdo->prepare('SELECT m.id, m.subject, m.direction FROM mail_messages m WHERE m.deleted_at IS NULL AND m.folder <> ? AND (m.subject LIKE ? OR m.from_name LIKE ? OR m.from_email LIKE ? OR m.to_emails LIKE ?) ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC LIMIT 20');
            $s->execute(['trash', $like, $like, $like, $like]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $em) {
                $dir = ($em['direction'] === 'out') ? 'Gönderilen' : 'Gelen';
                $results[] = ['module' => 'emails', 'id' => $em['id'], 'label' => ($em['subject'] ?: '(konu yok)') . ' (' . $dir . ')', 'link' => BASE_URL . 'modules/email/view.php?id=' . $em['id']];
            }
        } catch (Throwable $e) {}
    }

    // Orders
    if (canAccessModule('crm.orders', 'view')) {
        $s = $pdo->prepare('SELECT o.id, o.order_no, c.company_name, c.first_name, c.last_name FROM orders o LEFT JOIN customers c ON c.id = o.customer_id WHERE o.deleted_at IS NULL AND o.order_no LIKE ? OR c.company_name LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ? LIMIT 20');
        $s->execute([$like, $like, $like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $cust = trim(($o['company_name'] ?? '') ?: (($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')));
            $results[] = ['module' => 'orders', 'id' => $o['id'], 'label' => ($o['order_no'] ?? 'Sipariş #' . $o['id']) . ($cust ? ' - ' . $cust : ''), 'link' => BASE_URL . 'modules/orders/form.php?id=' . $o['id']];
        }
    }

    // Devices (field_jobs)
    if (canAccessModule('itsm.field', 'view')) {
        $s = $pdo->prepare('SELECT j.id, j.job_no, c.company_name, d.brand, d.model, d.serial_no FROM field_jobs j JOIN customers c ON j.customer_id = c.id LEFT JOIN customer_devices d ON j.device_id = d.id WHERE j.job_no LIKE ? OR c.company_name LIKE ? OR d.serial_no LIKE ? OR d.brand LIKE ? OR d.model LIKE ? LIMIT 20');
        $s->execute([$like, $like, $like, $like, $like]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $results[] = ['module' => 'devices', 'id' => $d['id'], 'label' => $d['job_no'] ?? 'Job #' . ($d['id'] ?? ''), 'link' => BASE_URL . 'itsm/job.php?id=' . $d['id']];
        }
    }
}

?>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <h1><i class="bi bi-search me-2"></i>Global Search</h1>
</div>

<form method="GET" class="card shadow-sm mb-4">
    <div class="input-group">
        <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($query ?? '') ?>" placeholder="Ara ...">
        <button type="submit" class="btn btn-app"><i class="bi bi-search"></i> Ara</button>
    </div>
</form>

<?php if (empty($results)): ?>
    <p class="alert alert-info">Sonuç bulunamadı.</p>
<?php else: ?>
    <table class="table table-striped table-sm">
        <thead>
            <tr>
                <th>Modül</th>
                <th>İsim/No</th>
                <th>Eylem</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><?= htmlspecialchars($r['module']) ?></td>
                <td><strong><?= htmlspecialchars($r['label']) ?></strong></td>
                <td>
                    <a href="<?= htmlspecialchars($r['link']) ?>" class="btn btn-sm btn-outline-primary">Görüntüle</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
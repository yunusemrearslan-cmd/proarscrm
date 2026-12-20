<?php
/**
 * Global search across customers, quotes, orders, tickets, calls, emails and devices
 * Proars CRM
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();

$query = trim($_GET['q'] ?? '');
$results = [];

// Minimum word length for FULLTEXT search (MariaDB default is 3)
$useFulltext = (strlen($query) >= 3);

if ($query !== '') {
    $like = '%' . $query . '%';

    // Customers
    if (canAccessModule('crm.customers', 'view')) {
        if ($useFulltext) {
            $customers = $pdo->prepare(
                "SELECT id, company_name, first_name, last_name, phone
                 FROM customers
                 WHERE MATCH(company_name, first_name, last_name) AGAINST(? IN BOOLEAN MODE)
                 LIMIT 20"
            );
            $customers->execute([$query . '*']);
        } else {
            $customers = $pdo->prepare(
                "SELECT id, company_name, first_name, last_name, phone
                 FROM customers
                 WHERE company_name LIKE ?
                    OR first_name LIKE ?
                    OR last_name LIKE ?
                 LIMIT 20"
            );
            $customers->execute([$like, $like, $like]);
        }
        foreach ($customers->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $results[] = [
                'module' => 'customers',
                'id' => $c['id'],
                'label' => $c['company_name'] ?? ($c['first_name'] . ' ' . $c['last_name'] ?? ''),
                'link' => BASE_URL . 'modules/customers/form.php?id=' . $c['id']
            ];
        }
    }

    // Quotes
    if (canAccessModule('crm.quotes', 'view')) {
        if ($useFulltext) {
            $quotes = $pdo->prepare(
                "SELECT id, quote_no, customer_id, created_at
                 FROM quotes
                 WHERE deleted_at IS NULL AND MATCH(quote_no) AGAINST(? IN BOOLEAN MODE)
                 LIMIT 20"
            );
            $quotes->execute([$query . '*']);
        } else {
            $quotes = $pdo->prepare(
                "SELECT id, quote_no, customer_id, created_at
                 FROM quotes
                 WHERE deleted_at IS NULL AND quote_no LIKE ?
                 LIMIT 20"
            );
            $quotes->execute([$like]);
        }
        foreach ($quotes->fetchAll(PDO::FETCH_ASSOC) as $qrow) {
            $results[] = [
                'module' => 'quotes',
                'id' => $qrow['id'],
                'label' => $qrow['quote_no'] ?? 'Quote #' . $qrow['id'],
                'link' => BASE_URL . 'modules/quotes/form.php?id=' . $qrow['id']
            ];
        }
    }

    // Purchase Orders
    if (canAccessModule('crm.purchase', 'view')) {
        if ($useFulltext) {
            $pos = $pdo->prepare(
                "SELECT id, po_no, supplier_name, grand_total, currency
                 FROM purchase_orders
                 WHERE deleted_at IS NULL AND MATCH(po_no, supplier_name) AGAINST(? IN BOOLEAN MODE)
                 LIMIT 20"
            );
            $pos->execute([$query . '*']);
        } else {
            $pos = $pdo->prepare(
                "SELECT id, po_no, supplier_name, grand_total, currency
                 FROM purchase_orders
                 WHERE po_no LIKE ? AND deleted_at IS NULL
                 LIMIT 20"
            );
            $pos->execute([$like]);
        }
        foreach ($pos->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $results[] = [
                'module' => 'purchase_orders',
                'id' => $row['id'],
                'label' => $row['po_no'] ?? 'PO #' . $row['id'],
                'link' => BASE_URL . 'modules/purchase/form.php?id=' . $row['id'] . '&action=edit'
            ];
        }
    }

    // Tickets
    if (canAccessModule('itsm.tickets', 'view')) {
        if ($useFulltext) {
            $tickets = $pdo->prepare(
                "SELECT id, ticket_no, subject, status, assigned_user_id
                 FROM tickets
                 WHERE MATCH(ticket_no, subject) AGAINST(? IN BOOLEAN MODE)
                 LIMIT 20"
            );
            $tickets->execute([$query . '*']);
        } else {
            $tickets = $pdo->prepare(
                "SELECT id, ticket_no, subject, status, assigned_user_id
                 FROM tickets
                 WHERE ticket_no LIKE ?
                    OR subject LIKE ?
                 LIMIT 20"
            );
            $tickets->execute([$like, $like]);
        }
        foreach ($tickets->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $results[] = [
                'module' => 'tickets',
                'id' => $t['id'],
                'label' => $t['ticket_no'] ?? 'Ticket #' . $t['id'],
                'link' => BASE_URL . 'itsm/ticket.php?id=' . $t['id']
            ];
        }
    }

    // Calls
    if (canAccessModule('crm.calls', 'view')) {
        if ($useFulltext) {
            // FULLTEXT on calls base table; join customers for name filtering
            $calls = $pdo->prepare(
                "SELECT c.id, c.call_no, c.direction, c.status, c.interaction_note, cu.company_name, cu.first_name, cu.last_name
                 FROM calls c
                 LEFT JOIN customers cu ON cu.id = c.customer_id
                 WHERE MATCH(c.call_no, c.interaction_note) AGAINST(? IN BOOLEAN MODE)
                    OR cu.company_name LIKE ?
                    OR cu.first_name LIKE ?
                    OR cu.last_name LIKE ?
                 LIMIT 20"
            );
            $calls->execute([$query . '*', $like, $like, $like]);
        } else {
            $calls = $pdo->prepare(
                "SELECT c.id, c.call_no, c.direction, c.status, c.interaction_note, cu.company_name, cu.first_name, cu.last_name
                 FROM calls c
                 LEFT JOIN customers cu ON cu.id = c.customer_id
                 WHERE c.call_no LIKE ?
                    OR c.interaction_note LIKE ?
                    OR cu.company_name LIKE ?
                    OR cu.first_name LIKE ?
                    OR cu.last_name LIKE ?
                 LIMIT 20"
            );
            $calls->execute([$like, $like, $like, $like, $like]);
        }
        foreach ($calls->fetchAll(PDO::FETCH_ASSOC) as $cl) {
            $dir = ($cl['direction'] === 'inbound') ? 'Gelen' : 'Giden';
            $custName = trim(($cl['company_name'] ?? '') ?: (($cl['first_name'] ?? '') . ' ' . ($cl['last_name'] ?? '')));
            $label = ($cl['call_no'] ?? 'Çağrı #' . $cl['id']) . ' (' . $dir . ')' . ($custName ? ' - ' . $custName : '');
            $results[] = [
                'module' => 'calls',
                'id' => $cl['id'],
                'label' => $label,
                'link' => BASE_URL . 'modules/calls/detail.php?id=' . $cl['id']
            ];
        }
    }

    // Emails (via mail_links)
    if (canAccessModule('crm.email', 'view')) {
        try {
            if ($useFulltext) {
                $emails = $pdo->prepare(
                    "SELECT m.id, m.subject, m.direction, m.from_name, m.from_email, m.to_emails, m.received_at, m.sent_at, m.created_at
                     FROM mail_messages m
                     WHERE m.deleted_at IS NULL AND m.folder <> 'trash'
                       AND MATCH(m.subject, m.from_name, m.from_email, m.to_emails) AGAINST(? IN BOOLEAN MODE)
                     ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC
                     LIMIT 20"
                );
                $emails->execute([$query . '*']);
            } else {
                $emails = $pdo->prepare(
                    "SELECT m.id, m.subject, m.direction, m.from_name, m.from_email, m.to_emails, m.received_at, m.sent_at, m.created_at
                     FROM mail_messages m
                     WHERE m.deleted_at IS NULL AND m.folder <> 'trash'
                       AND (m.subject LIKE ? OR m.from_name LIKE ? OR m.from_email LIKE ? OR m.to_emails LIKE ?)
                     ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC
                     LIMIT 20"
                );
                $emails->execute([$like, $like, $like, $like]);
            }
            foreach ($emails->fetchAll(PDO::FETCH_ASSOC) as $em) {
                $dir = ($em['direction'] === 'out') ? 'Gönderilen' : 'Gelen';
                $results[] = [
                    'module' => 'emails',
                    'id' => $em['id'],
                    'label' => ($em['subject'] ?: '(konu yok)') . ' (' . $dir . ')',
                    'link' => BASE_URL . 'modules/email/view.php?id=' . $em['id']
                ];
            }
        } catch (Throwable $e) {}
    }

    // Orders
    if (canAccessModule('crm.orders', 'view')) {
        if ($useFulltext) {
            $orders = $pdo->prepare(
                "SELECT o.id, o.order_no, o.status, c.company_name, c.first_name, c.last_name
                 FROM orders o
                 LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE MATCH(o.order_no) AGAINST(? IN BOOLEAN MODE)
                    OR c.company_name LIKE ?
                    OR c.first_name LIKE ?
                    OR c.last_name LIKE ?
                 LIMIT 20"
            );
            $orders->execute([$query . '*', $like, $like, $like]);
        } else {
            $orders = $pdo->prepare(
                "SELECT o.id, o.order_no, o.status, c.company_name, c.first_name, c.last_name
                 FROM orders o
                 LEFT JOIN customers c ON c.id = o.customer_id
                 WHERE o.order_no LIKE ?
                    OR c.company_name LIKE ?
                    OR c.first_name LIKE ?
                    OR c.last_name LIKE ?
                 LIMIT 20"
            );
            $orders->execute([$like, $like, $like, $like]);
        }
        foreach ($orders->fetchAll(PDO::FETCH_ASSOC) as $ord) {
            $custName = trim(($ord['company_name'] ?? '') ?: (($ord['first_name'] ?? '') . ' ' . ($ord['last_name'] ?? '')));
            $label = ($ord['order_no'] ?? 'Sipariş #' . $ord['id']) . ($custName ? ' - ' . $custName : '');
            $results[] = [
                'module' => 'orders',
                'id' => $ord['id'],
                'label' => $label,
                'link' => BASE_URL . 'modules/orders/form.php?id=' . $ord['id']
            ];
        }
    }

    // Devices (field_jobs)
    if (canAccessModule('itsm.field', 'view')) {
        if ($useFulltext) {
            $devices = $pdo->prepare(
                "SELECT j.id, j.job_no, c.company_name, d.brand, d.model, d.serial_no
                 FROM field_jobs j
                 JOIN customers c ON j.customer_id = c.id
                 LEFT JOIN customer_devices d ON j.device_id = d.id
                 WHERE MATCH(j.job_no) AGAINST(? IN BOOLEAN MODE)
                    OR c.company_name LIKE ?
                    OR d.serial_no LIKE ?
                    OR d.brand LIKE ?
                    OR d.model LIKE ?
                 LIMIT 20"
            );
            $devices->execute([$query . '*', $like, $like, $like, $like]);
        } else {
            $devices = $pdo->prepare(
                "SELECT j.id, j.job_no, c.company_name, d.brand, d.model, d.serial_no
                 FROM field_jobs j
                 JOIN customers c ON j.customer_id = c.id
                 LEFT JOIN customer_devices d ON j.device_id = d.id
                 WHERE j.job_no LIKE ?
                    OR c.company_name LIKE ?
                    OR d.serial_no LIKE ?
                 LIMIT 20"
            );
            $devices->execute([$like, $like, $like]);
        }
        foreach ($devices->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $results[] = [
                'module' => 'devices',
                'id' => $d['id'],
                'label' => $d['job_no'] ?? 'Job #' . ($d['id'] ?? ''),
                'link' => BASE_URL . 'itsm/job.php?id=' . $d['id']
            ];
        }
    }
}
?>

<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-search me-2"></i>Global Search</h1>
        <div class="page-subtype">Search across customers, quotes, orders, tickets, calls, emails and devices</div>
    </div>
</div>

<form method="GET" class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="input-group">
            <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($query ?? '') ?>" placeholder="Ara ...">
            <button type="submit" class="btn btn-app"><i class="bi bi-search"></i> Ara</button>
        </div>
    </div>
</form>

<?php if (empty($results)): ?>
    <div class="alert alert-info">Sonuç bulunamadı.</div>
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

<?php include INCLUDES_PATH . 'footer.php'; ?>
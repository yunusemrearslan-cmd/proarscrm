<?php
/** 
 * Global search across customers, quotes, purchase orders, tickets and devices 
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
    $customers = $pdo->prepare(
        "SELECT id, company_name, first_name, last_name, phone
         FROM customers
         WHERE company_name LIKE ?
            OR first_name LIKE ?
            OR last_name LIKE ?
        LIMIT 20"
    );
    $customers->execute([$like, $like, $like]);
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
    $quotes = $pdo->prepare(
        "SELECT id, quote_no, customer_id, created_at
         FROM quotes
         WHERE deleted_at IS NULL AND quote_no LIKE ?
         LIMIT 20"
    );
    $quotes->execute([$like]);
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
    $pos = $pdo->prepare(
        "SELECT id, po_no, supplier_name, grand_total, currency
         FROM purchase_orders
         WHERE po_no LIKE ? AND deleted_at IS NULL
         LIMIT 20"
    );
    $pos->execute([$like]);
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
    $tickets = $pdo->prepare(
        "SELECT id, ticket_no, subject, status, assigned_user_id
         FROM tickets
         WHERE ticket_no LIKE ?
            OR subject LIKE ?
         LIMIT 20"
    );
    $tickets->execute([$like, $like]);
    foreach ($tickets->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $results[] = [
            'module' => 'tickets',
            'id' => $t['id'],
            'label' => $t['ticket_no'] ?? 'Ticket #' . $t['id'],
            'link' => BASE_URL . 'itsm/ticket.php?id=' . $t['id']
        ];
    }
    }

    // Devices (field_jobs)
    if (canAccessModule('itsm.field', 'view')) {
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
        <div class="page-subtype">Search across customers, quotes, orders, tickets and devices</div>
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
<?php
/**
 * Proars CRM - Müşteri 360 Görünümü
 * Bir müşteriye ait tüm ticket, çağrı, e-posta, teklif, sipariş ve servis formlarını
 * tek bir kronolojik zaman çizelgesinde birleştirir.
 */
$pageTitle = 'Müşteri 360';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$id = intval($_GET['id'] ?? 0);

if ($id <= 0) {
    setFlashMessage('Geçersiz müşteri ID.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php');
}

// Müşteriyi getir
$stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? AND deleted_at IS NULL");
$stmt->execute([$id]);
$customer = $stmt->fetch();

if (!$customer) {
    setFlashMessage('Müşteri bulunamadı.', 'danger');
    redirect(BASE_URL . 'modules/customers/index.php');
}

$customerName = trim(($customer['company_name'] ?? '') ?: (($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')));
$customerName = $customerName ?: 'Müşteri #' . $id;

$timelineItems = [];

// --- Teklifler ---
try {
    $stmt = $pdo->prepare("SELECT q.id, q.quote_no, q.quote_date, q.validity_date, q.status, q.grand_total, q.currency, q.content, q.created_at, u.full_name AS user_name FROM quotes q LEFT JOIN users u ON u.id = q.user_id WHERE q.customer_id = ? AND q.deleted_at IS NULL ORDER BY q.created_at DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $q) {
        $timelineItems[] = [
            'created_at' => $q['created_at'] ?? $q['quote_date'],
            'type'       => 'quote',
            'icon'       => 'bi-file-earmark-text',
            'color'      => 'primary',
            'title'      => 'Teklif: ' . $q['quote_no'],
            'desc'       => $q['content'] ?? '',
            'status'     => $q['status'] ?? 'pending',
            'amount'     => $q['grand_total'],
            'currency'   => $q['currency'] ?? 'TRY',
            'link'       => BASE_URL . 'modules/quotes/view.php?id=' . $q['id'],
            'meta'       => $q['user_name'] ?? '',
        ];
    }
} catch (Throwable $e) {}

// --- Siparişler ---
try {
    $stmt = $pdo->prepare("SELECT o.id, o.order_no, o.order_date, o.status, o.grand_total, o.currency, (SELECT oi.product_name FROM order_items oi WHERE oi.order_id = o.id LIMIT 1) AS product_name, (SELECT oi.quantity FROM order_items oi WHERE oi.order_id = o.id LIMIT 1) AS quantity FROM orders o WHERE o.customer_id = ? AND o.deleted_at IS NULL ORDER BY o.order_date DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $o) {
        $timelineItems[] = [
            'created_at' => $o['order_date'],
            'type'       => 'order',
            'icon'       => 'bi-cart',
            'color'      => 'success',
            'title'      => 'Sipariş: ' . $o['order_no'],
            'desc'       => trim(($o['product_name'] ?? '') . ' × ' . ($o['quantity'] ?? 1)),
            'status'     => $o['status'] ?? 'pending',
            'amount'     => $o['grand_total'] ?? 0,
            'currency'   => $o['currency'] ?? 'TRY',
            'link'       => BASE_URL . 'modules/orders/form.php?id=' . $o['id'],
            'meta'       => '',
        ];
    }
} catch (Throwable $e) {}

// --- Faturalar ---
try {
    $stmt = $pdo->prepare("SELECT i.id, i.invoice_no, i.issue_date, i.status, i.grand_total, i.currency, o.order_no FROM invoices i LEFT JOIN orders o ON o.id = i.order_id WHERE i.customer_id = ? ORDER BY i.issue_date DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $inv) {
        $timelineItems[] = [
            'created_at' => $inv['issue_date'],
            'type'       => 'invoice',
            'icon'       => 'bi-receipt',
            'color'      => 'info',
            'title'      => 'Fatura: ' . $inv['invoice_no'],
            'desc'       => 'Toplam: ' . formatMoney($inv['grand_total'], $inv['currency']),
            'status'     => $inv['status'] ?? 'draft',
            'amount'     => $inv['grand_total'],
            'currency'   => $inv['currency'] ?? 'TRY',
            'link'       => BASE_URL . 'modules/invoices/view.php?id=' . $inv['id'],
            'meta'       => $inv['order_no'] ? ('Sipariş: ' . $inv['order_no']) : '',
        ];
    }
} catch (Throwable $e) {}

// --- Ticket'lar ---
try {
    $stmt = $pdo->prepare("SELECT t.id, t.ticket_no, t.subject, t.priority, t.status, t.created_at, t.resolved_at, u.full_name AS assignee FROM tickets t LEFT JOIN users u ON u.id = t.assigned_user_id WHERE t.customer_id = ? AND t.deleted_at IS NULL ORDER BY t.created_at DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $t) {
        $timelineItems[] = [
            'created_at' => $t['created_at'],
            'type'       => 'ticket',
            'icon'       => 'bi-headset',
            'color'      => 'warning',
            'title'      => 'Ticket: ' . $t['ticket_no'],
            'desc'       => $t['subject'],
            'status'     => $t['status'] ?? 'new',
            'amount'     => null,
            'currency'   => '',
            'link'       => ITSM_URL . 'ticket.php?id=' . $t['id'],
            'meta'       => $t['assignee'] ? ('Atanan: ' . $t['assignee']) : '',
        ];
    }
} catch (Throwable $e) {}

// --- Çağrılar ---
try {
    $stmt = $pdo->prepare("SELECT c.id, c.call_no, c.direction, c.status, c.duration_seconds, c.started_at, c.created_at, c.interaction_note, u.full_name AS agent FROM calls c LEFT JOIN users u ON u.id = c.agent_user_id WHERE c.customer_id = ? AND c.deleted_at IS NULL ORDER BY c.created_at DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $c) {
        $dir = ($c['direction'] === 'inbound') ? 'Gelen' : 'Giden';
        $dur = (int)($c['duration_seconds'] ?? 0);
        $durStr = $dur > 0 ? (floor($dur / 60) . 'dk ' . ($dur % 60) . 'sn') : '';
        $timelineItems[] = [
            'created_at' => $c['created_at'] ?? $c['started_at'],
            'type'       => 'call',
            'icon'       => 'bi-telephone',
            'color'      => 'secondary',
            'title'      => 'Çağrı: ' . $c['call_no'] . ' (' . $dir . ')',
            'desc'       => $c['interaction_note'] ?: ($durStr ? ('Süre: ' . $durStr) : ''),
            'status'     => $c['status'] ?? 'ended',
            'amount'     => null,
            'currency'   => '',
            'link'       => BASE_URL . 'modules/calls/view.php?id=' . $c['id'],
            'meta'       => $c['agent'] ? ('Temsilci: ' . $c['agent']) : '',
        ];
    }
} catch (Throwable $e) {}

// --- Servis Formları ---
try {
    $stmt = $pdo->prepare("SELECT sf.id, sf.form_no, sf.type, sf.status, sf.reported_issue, sf.work_done, sf.total_amount, sf.currency, sf.created_at, u.full_name AS technician FROM service_forms sf LEFT JOIN users u ON u.id = sf.technician_id WHERE sf.customer_id = ? ORDER BY sf.created_at DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $sf) {
        $typeLabel = ['onsite' => 'Yerinde', 'remote' => 'Uzaktan', 'workshop' => 'Atölye'][$sf['type']] ?? $sf['type'];
        $timelineItems[] = [
            'created_at' => $sf['created_at'],
            'type'       => 'service_form',
            'icon'       => 'bi-wrench-adjustable',
            'color'      => 'dark',
            'title'      => 'Servis Formu: ' . $sf['form_no'] . ' (' . $typeLabel . ')',
            'desc'       => $sf['work_done'] ?: ($sf['reported_issue'] ?? ''),
            'status'     => $sf['status'] ?? 'draft',
            'amount'     => $sf['total_amount'],
            'currency'   => $sf['currency'] ?? 'TRY',
            'link'       => ITSM_URL . 'service_form.php?id=' . $sf['id'],
            'meta'       => $sf['technician'] ? ('Teknisyen: ' . $sf['technician']) : '',
        ];
    }
} catch (Throwable $e) {}

// --- E-postalar (mail_links üzerinden) ---
try {
    require_once INCLUDES_PATH . 'email_module.php';
    if (function_exists('emailVisibilitySql') && function_exists('emailCanAccessEntity') && emailCanAccessEntity('customer')) {
        [$visSql, $visParams] = emailVisibilitySql('m');
        $stmt = $pdo->prepare(
            "SELECT m.id, m.subject, m.direction, m.from_name, m.from_email, m.to_emails,
                    m.received_at, m.sent_at, m.created_at, m.is_read
             FROM mail_links l
             JOIN mail_messages m ON m.id = l.message_id
             WHERE l.entity_type = 'customer' AND l.entity_id = ? AND m.deleted_at IS NULL AND m.folder <> 'trash'
               AND $visSql
             ORDER BY COALESCE(m.received_at, m.sent_at, m.created_at) DESC, m.id DESC
             LIMIT 100"
        );
        $stmt->execute(array_merge([$id], $visParams));
        foreach ($stmt->fetchAll() as $em) {
            $dir = ($em['direction'] === 'out') ? 'Gönderilen' : 'Gelen';
            $date = $em['received_at'] ?: ($em['sent_at'] ?: $em['created_at']);
            $timelineItems[] = [
                'created_at' => $date,
                'type'       => 'email',
                'icon'       => 'bi-envelope',
                'color'      => 'danger',
                'title'      => 'E-posta: ' . ($em['subject'] ?: '(konu yok)') . ' (' . $dir . ')',
                'desc'       => 'Kimden: ' . ($em['from_name'] ?: $em['from_email']) . ' → ' . $em['to_emails'],
                'status'     => $em['is_read'] ? 'read' : 'unread',
                'amount'     => null,
                'currency'   => '',
                'link'       => BASE_URL . 'modules/email/view.php?id=' . $em['id'],
                'meta'       => '',
            ];
        }
    }
} catch (Throwable $e) {}

// --- Aktiviteler ---
try {
    $stmt = $pdo->prepare("SELECT a.id, a.title, a.description, a.type, a.status, a.created_at, u.full_name AS user_name FROM activities a LEFT JOIN users u ON u.id = a.user_id WHERE a.customer_id = ? ORDER BY a.created_at DESC LIMIT 100)");
    $stmt->execute([$id]);
    foreach ($stmt->fetchAll() as $a) {
        $timelineItems[] = [
            'created_at' => $a['created_at'],
            'type'       => 'activity',
            'icon'       => 'bi-check2-square',
            'color'      => 'muted',
            'title'      => 'Aktivite: ' . ($a['title'] ?? ''),
            'desc'       => $a['description'] ?? '',
            'status'     => $a['status'] ?? '',
            'amount'     => null,
            'currency'   => '',
            'link'       => BASE_URL . 'modules/activities/view.php?id=' . $a['id'],
            'meta'       => $a['user_name'] ?? '',
        ];
    }
} catch (Throwable $e) {}

// Tip filtresi
$typeFilter = trim($_GET['type'] ?? '');
if ($typeFilter !== '') {
    $timelineItems = array_values(array_filter($timelineItems, function ($it) use ($typeFilter) {
        return $it['type'] === $typeFilter;
    }));
}

// Kronolojik sıralama (en yeni üstte)
usort($timelineItems, function ($a, $b) {
    return strtotime($b['created_at'] ?? '0') <=> strtotime($a['created_at'] ?? '0');
});

// Sayfalama (pagination)
 $perPage = isset($_GET["per_page"]) && in_array((int)$_GET["per_page"], [10, 20, 50]) ? (int)$_GET["per_page"] : 20;
$totalItems = count($timelineItems);
$totalPages = max(1, (int)ceil($totalItems / $perPage));
$currentPage = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset = ($currentPage - 1) * $perPage;
$timelineItems = array_slice($timelineItems, $offset, $perPage);

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-circle me-2"></i>Müşteri 360</h1>
        <div class="page-subtitle"><?= e($customerName) ?> — tüm etkileşimler tek zaman çizelgesinde</div>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>modules/customers/view.php?id=<?= $id ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Müşteri Detayı</a>
        <a href="<?= BASE_URL ?>modules/customers/index.php" class="btn btn-outline-secondary"><i class="bi bi-list me-1"></i> Liste</a>
    </div>
</div>

<!-- Filtre -->
<div class="card mb-3">
    <div class="card-body py-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="text-muted small me-2">Filtrele:</span>
            <?php
            $filterTypes = [
                ''             => ['Tümü', 'bi-grid'],
                'ticket'       => ['Ticket', 'bi-headset'],
                'call'         => ['Çağrı', 'bi-telephone'],
                'email'        => ['E-posta', 'bi-envelope'],
                'quote'        => ['Teklif', 'bi-file-earmark-text'],
                'order'        => ['Sipariş', 'bi-cart'],
                'invoice'      => ['Fatura', 'bi-receipt'],
                'service_form' => ['Servis Formu', 'bi-wrench-adjustable'],
                'activity'     => ['Aktivite', 'bi-check2-square'],
            ];
            foreach ($filterTypes as $key => $info) {
                $active = ($typeFilter === $key) ? 'btn-primary' : 'btn-outline-secondary';
                $url = BASE_URL . 'modules/customers/360.php?id=' . $id . ($key !== '' ? '&type=' . $key : '');
                echo '<a href="' . e($url) . '" class="btn btn-sm ' . $active . '"><i class="bi ' . $info[1] . ' me-1"></i>' . $info[0] . '</a>';
            }
            ?>
        </div>
    </div>
</div>

<!-- Zaman Çizelgesi -->
<div class="card">
    <div class="card-body">
        <?php if (empty($timelineItems)): ?>
            <div class="text-center text-muted py-5">
                <i class="bi bi-inbox fs-1 d-block mb-2"></i>
                <?php if ($totalItems > 0): ?>
                    Bu sayfada kayıt bulunamadı.
                <?php else: ?>
                    Bu müşteriye ait kayıt bulunamadı.
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="timeline">
                <?php foreach ($timelineItems as $it): ?>
                    <div class="timeline-item d-flex mb-3">
                        <div class="timeline-icon me-3">
                            <span class="badge bg-<?= e($it['color']) ?> rounded-circle p-2">
                                <i class="bi <?= e($it['icon']) ?> text-white"></i>
                            </span>
                        </div>
                        <div class="timeline-content flex-grow-1 border rounded p-3 bg-light">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <strong><?= e($it['title']) ?></strong>
                                    <?php if ($it['status'] !== ''): ?>
                                        <span class="badge bg-secondary ms-2"><?= e($it['status']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($it['amount'] !== null && $it['amount'] !== ''): ?>
                                        <span class="badge bg-light text-dark border ms-1"><?= formatMoney($it['amount'], $it['currency'] ?: 'TRY') ?></span>
                                    <?php endif; ?>
                                </div>
                                <small class="text-muted text-nowrap ms-2"><?= formatDate($it['created_at']) ?></small>
                            </div>
                            <?php if ($it['desc'] !== ''): ?>
                                <div class="small text-muted mt-1"><?= e(mb_substr($it['desc'], 0, 200)) ?></div>
                            <?php endif; ?>
                            <?php if ($it['meta'] !== ''): ?>
                                <div class="small text-secondary mt-1"><i class="bi bi-person me-1"></i><?= e($it['meta']) ?></div>
                            <?php endif; ?>
                            <?php if ($it['link'] !== ''): ?>
                                <div class="mt-2">
                                    <a href="<?= e($it['link']) ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Görüntüle</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($totalPages > 1): ?>
            <nav class="mt-3 d-flex justify-content-center" aria-label="Sayfalama">
                <ul class="pagination pagination-sm mb-0">
                    <?php
                    $pageUrl = BASE_URL . 'modules/customers/360.php?id=' . $id . ($typeFilter !== '' ? '&type=' . urlencode($typeFilter) : '') . '&per_page=' . $perPage;
                    if ($currentPage > 1): ?>
                        <li class="page-item"><a class="page-link" href="<?= e($pageUrl . '&page=' . ($currentPage - 1)) ?>">&laquo;</a></li>
                    <?php endif; ?>
                    <?php for ($p = max(1, $currentPage - 2); $p <= min($totalPages, $currentPage + 2); $p++): ?>
                        <li class="page-item <?= $p === $currentPage ? 'active' : '' ?>"><a class="page-link" href="<?= e($pageUrl . '&page=' . $p) ?>"><?= $p ?></a></li>
                    <?php endfor; ?>
                    <?php if ($currentPage < $totalPages): ?>
                        <li class="page-item"><a class="page-link" href="<?= e($pageUrl . '&page=' . ($currentPage + 1)) ?>">&raquo;</a></li>
                    <?php endif; ?>
                </ul>
            </nav>
            <div class="d-flex justify-content-between align-items-center mt-2 px-2">
                <div class="text-muted small">
                    Sayfa <?= $currentPage ?> / <?= $totalPages ?> (Toplam <?= $totalItems ?> kayıt)
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="text-muted small">Sayfa başına:</span>
                    <?php foreach ([10, 20, 50] as $pp): ?>
                        <a href="<?= e(BASE_URL . 'modules/customers/360.php?id=' . $id . ($typeFilter !== '' ? '&type=' . urlencode($typeFilter) : '') . '&per_page=' . $pp . '&page=1') ?>" class="btn btn-sm <?= $perPage === $pp ? 'btn-primary' : 'btn-outline-secondary' ?>"><?= $pp ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

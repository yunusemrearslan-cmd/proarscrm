<?php
/**
 * Proars CRM - Müşteri Detayları ve Teklifler
 */
$pageTitle = 'Müşteri Detayı';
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

// Müşterinin tekliflerini getir
$stmt = $pdo->prepare("SELECT q.*, c.customer_type, c.company_name, c.first_name, c.last_name, u.full_name as user_name
                        FROM quotes q
                        LEFT JOIN customers c ON q.customer_id = c.id
                        LEFT JOIN users u ON q.user_id = u.id
                        WHERE q.customer_id = ? AND q.deleted_at IS NULL
                        ORDER BY q.created_at DESC");
$stmt->execute([$id]);
$quotes = $stmt->fetchAll();

// Müşterinin aktivitelerini getir
$activitiesStmt = $pdo->prepare("SELECT * FROM activities WHERE customer_id = ? ORDER BY created_at DESC");
$activitiesStmt->execute([$id]);
$activities = $activitiesStmt->fetchAll();

// Müşterinin siparişlerini getir
$stmt = $pdo->prepare("SELECT o.*, oi.product_name, oi.quantity, oi.line_total, o.order_date FROM orders o LEFT JOIN order_items oi ON oi.order_id = o.id WHERE o.customer_id = ? AND o.deleted_at IS NULL ORDER BY o.order_date DESC");
$stmt->execute([$id]);
$orders = $stmt->fetchAll();

// Müşterinin faturalarını getir
$stmt = $pdo->prepare("SELECT i.*, o.order_no FROM invoices i LEFT JOIN orders o ON o.id = i.order_id WHERE i.customer_id = ? ORDER BY i.issue_date DESC");
$stmt->execute([$id]);
$invoices = $stmt->fetchAll();

// Birleşik kronolojik timeline verisi oluştur
$timelineItems = [];

// Teklifler
foreach ($quotes as $q) {
    $timelineItems[] = [
        'created_at' => $q['created_at'],
        'type' => 'quote',
        'title' => 'Teclif: ' . $q['quote_no'],
        'description' => $q['content'] ?? '-',
        'status' => $q['status'],
        'amount' => $q['grand_total'],
        'currency' => $q['currency'],
        'link' => BASE_URL . 'modules/quotes/view.php?id=' . $q['id'],
        'icon' => 'bi-file-earmark-text',
        'badge' => QUOTE_STATUSES[$q['status']]['label'] ?? 'pending'
    ];
}

// Siparişler
foreach ($orders as $o) {
    $timelineItems[] = [
        'created_at' => $o['order_date'],
        'type' => 'order',
        'title' => 'Sipariş: ' . $o['order_no'],
        'description' => $o['product_name'] . ' × ' . $o['quantity'],
        'status' => $o['status'],
        'amount' => $o['line_total'] ?? 0,
        'currency' => 'TRY',
        'link' => BASE_URL . 'modules/orders/view.php?id=' . $o['id'],
        'icon' => 'bi-cart',
        'badge' => $o['status'] ?? 'pending'
    ];
}

// Faturalar
foreach ($invoices as $inv) {
    $timelineItems[] = [
        'created_at' => $inv['issue_date'],
        'type' => 'invoice',
        'title' => 'Fatura: ' . $inv['invoice_no'],
        'description' => 'Toplam: ' . formatMoney($inv['grand_total'], $inv['currency']),
        'status' => $inv['status'],
        'amount' => $inv['grand_total'],
        'currency' => $inv['currency'],
        'link' => BASE_URL . 'modules/invoices/view.php?id=' . $inv['id'],
        'icon' => 'bi-receipt',
        'badge' => $inv['status'] ?? 'draft'
    ];
}

// Aktiviteler
foreach ($activities as $a) {
    $timelineItems[] = [
        'created_at' => $a['created_at'],
        'type' => 'activity',
        'title' => $a['title'],
        'description' => substr($a['description'] ?? '', 0, 80) . '...',
        'status' => $a['status'],
        'amount' => 0,
        'currency' => 'TRY',
        'link' => BASE_URL . 'modules/activities/view.php?id=' . $a['id'],
        'icon' => match($a['activity_type']) {
            'call' => 'bi-telephone',
            'meeting' => 'bi-calendar',
            'email' => 'bi-envelope',
            'note' => 'bi-journal-text',
            'follow_up' => 'bi-arrow-repeat',
            'reminder' => 'bi-alarm',
            default => 'bi-info'
        },
        'badge' => $a['status'] ?? 'pending'
    ];
}

// Tarihe göre sırala (yeni en önce)
usort($timelineItems, fn($a, $b) => strtotime($b['created_at']) <=> strtotime($a['created_at']));

// Müşteri İstatistikleri
$stats = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'total_amount_usd' => 0
];

foreach ($timelineItems as $item) {
    $stats['total']++;
    if ($item['status'] === 'pending' || $item['badge'] === 'pending') $stats['pending']++;
    if ($item['badge'] === 'approved') $stats['approved']++;
    if ($item['badge'] === 'rejected') $stats['rejected']++;
    if ($item['currency'] === 'USD' || $item['currency'] === 'EUR') $stats['total_amount_usd'] += $item['amount'];
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-person-lines-fill me-2"></i>Müşteri Detayı</h1>
        <div class="page-subtitle"><?= e(getCustomerDisplayName($customer)) ?></div>
    </div>
    <div>
        <a href="portal.php?customer_id=<?= $customer['id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-person-badge me-1"></i>Portal Erişimi</a>
        <a href="form.php?id=<?= $customer['id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-pencil me-1"></i>Düzenle</a>
        <a href="360.php?id=<?= $id ?>" class="btn btn-outline-primary"><i class="bi bi-person-circle me-1"></i>360 Görünüm</a>
        <a href="index.php" class="btn btn-app"><i class="bi bi-arrow-left me-1"></i>Listeye Dön</a>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-6">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0">
                <h5 class="card-title text-primary"><i class="bi bi-info-circle me-2"></i>Genel Bilgiler</h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-0">
                    <tr>
                        <th style="width: 150px;" class="text-muted">Müşteri Tipi:</th>
                        <td>
                            <?php if ($customer['customer_type'] === 'corporate'): ?>
                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary"><i class="bi bi-building me-1"></i>Tüzel (Kurumsal)</span>
                            <?php else: ?>
                                <span class="badge bg-info bg-opacity-10 text-info border border-info"><i class="bi bi-person me-1"></i>Gerçek (Bireysel)</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th class="text-muted">Ünvan / Ad Soyad:</th>
                        <td class="fs-6 text-dark fw-bold"><?= e(getCustomerDisplayName($customer)) ?></td>
                    </tr>
                    <?php if ($customer['customer_type'] === 'corporate'): ?>
                    <tr>
                        <th class="text-muted">Vergi Dairesi:</th>
                        <td><?= e($customer['tax_office'] ?? '-') ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Vergi Numarası:</th>
                        <td><?= e($customer['tax_no'] ?? '-') ?></td>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <th class="text-muted">TC Kimlik No:</th>
                        <td><?= e($customer['tc_no'] ?? '-') ?></td>
                    </tr>
                    <?php endif; ?>
                    <tr>
                        <th class="text-muted">İlgili Kişi:</th>
                        <td><?= e($customer['contact_person'] ?? '-') ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    
    <div class="col-md-6 mt-3 mt-md-0">
        <div class="card h-100 shadow-sm border-0">
            <div class="card-header bg-white border-bottom-0 pt-4 pb-0">
                <h5 class="card-title text-success"><i class="bi bi-telephone me-2"></i>İletişim Bilgileri</h5>
            </div>
            <div class="card-body">
                <table class="table table-borderless table-sm mb-0">
                    <tr>
                        <th style="width: 100px;" class="text-muted">Telefon:</th>
                        <td>
                            <?= e($customer['phone'] ?? '-') ?>
                            <?php if (!empty($customer['phone']) && canAccessModule('crm.calls', 'manage')): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary ms-2" data-call-start="1"
                                    data-call-customer="<?= (int)$customer['id'] ?>"
                                    data-call-phone="<?= e($customer['phone']) ?>"
                                    data-call-name="<?= e(getCustomerDisplayName($customer)) ?>">
                                <i class="bi bi-telephone me-1"></i>Ara
                            </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th class="text-muted">E-Posta:</th>
                        <td><?= e($customer['email'] ?? '-') ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">İl / İlçe:</th>
                        <td><?= e($customer['city'] ?? '-') ?> / <?= e($customer['district'] ?? '-') ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Adres:</th>
                        <td><?= e($customer['address'] ?? '-') ?></td>
                    </tr>
                    <tr>
                        <th class="text-muted">Notlar:</th>
                        <td><?= nl2br(e($customer['notes'] ?? '-')) ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- İstatistik Kartları -->
<div class="row g-3 mb-4">

<!-- Müşteri Kronolojik Timeline -->
<div class="card shadow-sm border-0 mt-4">
    <div class="card-header bg-white pt-3 pb-2 border-bottom d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0 text-dark"><i class="bi bi-clock me-2 text-primary"></i>Kronolojik Aktivite Timeline</h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($timelineItems)): ?>
            <div class="empty-state py-5 text-center">
                <div class="empty-state-icon mb-3"><i class="bi bi-info-circle fs-1 text-muted opacity-50"></i></div>
                <h5 class="mt-2 text-secondary">Aktiviteler Bulunamadı</h5>
                <p class="text-muted">Bu müşteriye ait kronolojik kayıt bulunamadı.</p>
            </div>
        <?php else: ?>
            <div class="timeline-list">
                <?php foreach ($timelineItems as $item): ?>
                    <?php
                    $typeColors = ['quote' => 'primary', 'order' => 'success', 'invoice' => 'primary', 'activity' => 'secondary'];
                    $typeIcons = ['quote' => 'bi-file-earmark-text', 'order' => 'bi-cart', 'invoice' => 'bi-receipt', 'activity' => 'bi-info'];
                    $typeLabels = ['quote' => 'Teclif', 'order' => 'Sipariş', 'invoice' => 'Fatura', 'activity' => 'Aktivite'];
                    $typeBadgeClasses = ['quote' => 'bg-primary bg-opacity-10 text-primary border border-primary', 'order' => 'bg-success bg-opacity-10 text-success border border-success', 'invoice' => 'bg-primary bg-opacity-10 text-primary border border-primary', 'activity' => 'bg-secondary bg-opacity-10 text-secondary border border-secondary'];
                    $dotColors = ['quote' => 'primary', 'order' => 'success', 'invoice' => 'primary', 'activity' => 'secondary'];
                    $type = $item['type'];
                    $color = $typeColors[$type] ?? 'secondary';
                    $icon = $typeIcons[$type] ?? 'bi-info';
                    $label = $typeLabels[$type] ?? 'Aktivite';
                    $badgeClass = $typeBadgeClasses[$type] ?? 'bg-secondary bg-opacity-10 text-secondary border border-secondary';
                    $dotColor = $dotColors[$type] ?? 'secondary';
                    ?>
                    <div class="timeline-item" style="border-left: 3px solid <?= $color ?>">
                        <div class="timeline-dot" style="background: <?= $color ?>"></div>
                        <div class="timeline-content">
                            <div class="timeline-meta">
                                <span class="timeline-date"><?= formatDate($item['created_at']) ?></span>
                                <span class="timeline-type badge <?= $badgeClass ?>"><i class="bi <?= $icon ?>"></i><?= $label ?></span>
                            </div>
                            <h6 class="timeline-title"><a href="<?= $item['link'] ?>" class="text-primary"><?= $item['title'] ?></a></h6>
                            <p class="timeline-desc"><?= $item['description'] ?></p>
                            <?php if ($item['amount'] > 0): ?><p class="timeline-amount"><strong><?= formatMoney($item['amount'], $item['currency']) ?></strong> <?= $item['currency'] ?></p><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Müşterinin Teklifleri -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white pt-4 pb-3 border-bottom d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0 text-dark"><i class="bi bi-file-earmark-text me-2 text-primary"></i>Müşteriye Ait Teklifler</h5>
        <a href="<?= BASE_URL ?>modules/quotes/form.php?customer_id=<?= $customer['id'] ?>" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"><i class="bi bi-plus-lg me-1"></i>Yeni Teklif Oluştur</a>
    </div>

    <div class="col-md-2 col-6">
        <div class="card bg-light shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-secondary mb-1" style="font-size: 0.85rem;">Toplam Teklif</h6>
                <h4 class="mb-0 text-dark fw-bold"><?= $stats['total'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-warning bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-warning mb-1" style="font-size: 0.85rem;">Bekleyen</h6>
                <h4 class="mb-0 text-warning fw-bold"><?= $stats['pending'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-2 col-6">
        <div class="card bg-success bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-success mb-1" style="font-size: 0.85rem;">Onaylanan</h6>
                <h4 class="mb-0 text-success fw-bold"><?= $stats['approved'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="card bg-danger bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-danger mb-1" style="font-size: 0.85rem;">Reddedilen</h6>
                <h4 class="mb-0 text-danger fw-bold"><?= $stats['rejected'] ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-3 col-12">
        <div class="card bg-primary bg-opacity-10 shadow-sm border-0 h-100">
            <div class="card-body text-center p-3">
                <h6 class="text-primary mb-1" style="font-size: 0.85rem;">Onaylanan Tutar</h6>
                <h4 class="mb-0 text-primary fw-bold"><?= formatMoney($stats['total_amount_usd'], 'USD') ?></h4>
            </div>
        </div>
    </div>
</div>

<!-- Müşterinin Teklifleri -->
<div class="card shadow-sm border-0">
    <div class="card-header bg-white pt-4 pb-3 border-bottom d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0 text-dark"><i class="bi bi-file-earmark-text me-2 text-primary"></i>Müşteriye Ait Teklifler</h5>
        <a href="<?= BASE_URL ?>modules/quotes/form.php?customer_id=<?= $customer['id'] ?>" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm"><i class="bi bi-plus-lg me-1"></i>Yeni Teklif Oluştur</a>
    </div>
    <div class="card-body p-0">
        <?php if (empty($quotes)): ?>
            <div class="empty-state py-5 text-center">
                <div class="empty-state-icon mb-3"><i class="bi bi-file-earmark-x fs-1 text-muted opacity-50"></i></div>
                <h5 class="mt-2 text-secondary">Teklif bulunamadı</h5>
                <p class="text-muted">Bu müşteriye henüz teklif oluşturulmamış.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-app mb-0 align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-4">Teklif No</th>
                            <th>İçerik</th>
                            <th>Tarih</th>
                            <th>Geçerlilik</th>
                            <th>Toplam</th>
                            <th>Durum</th>
                            <th>Oluşturan</th>
                            <th class="text-center pe-4">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($quotes as $q): ?>
                        <tr>
                            <td class="ps-4"><strong class="text-primary"><?= e($q['quote_no']) ?></strong></td>
                            <td><?= e($q['content'] ?? '-') ?></td>
                            <td><?= formatDate($q['quote_date']) ?></td>
                            <td><span class="text-muted"><?= formatDate($q['validity_date']) ?></span></td>
                            <td><strong><?= formatMoney($q['grand_total'], $q['currency']) ?></strong></td>
                            <td>
                                <?php $st = QUOTE_STATUSES[$q['status']] ?? QUOTE_STATUSES['pending']; ?>
                                <span class="badge badge-status bg-<?= $st['badge'] ?> bg-opacity-10 text-<?= $st['badge'] ?> border border-<?= $st['badge'] ?>">
                                    <i class="bi <?= $st['icon'] ?> me-1"></i><?= $st['label'] ?>
                                </span>
                            </td>
                            <td><small class="text-secondary"><?= e($q['user_name'] ?? '-') ?></small></td>
                            <td class="text-center pe-4">
                                <div class="btn-group btn-group-sm shadow-sm">
                                    <a href="#" onclick="showMailLogs(<?= $q['id'] ?>); return false;" class="btn btn-light border" title="Mail Geçmişi"><i class="bi bi-envelope-paper text-info"></i></a>
                                    <a href="<?= BASE_URL ?>modules/quotes/view.php?id=<?= $q['id'] ?>" class="btn btn-light border" title="Görüntüle"><i class="bi bi-eye text-primary"></i></a>
                                    <a href="<?= BASE_URL ?>modules/quotes/form.php?id=<?= $q['id'] ?>" class="btn btn-light border" title="Düzenle"><i class="bi bi-pencil text-secondary"></i></a>
                                    <form method="POST" action="<?= BASE_URL ?>modules/quotes/delete.php" class="d-inline" onsubmit="return confirm('Bu teklifi silmek istediğinize emin misiniz?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="id" value="<?= $q['id'] ?>">
                                        <button type="submit" class="btn btn-light border" title="Sil"><i class="bi bi-trash text-danger"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Mail Geçmişi Modalı -->
<div class="modal fade" id="mailLogsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-light border-bottom-0">
                <h5 class="modal-title text-dark"><i class="bi bi-envelope-paper me-2 text-primary"></i>Mail Geçmişi</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Kapat"></button>
            </div>
            <div class="modal-body" id="mailLogsBody">
                <div class="text-center py-5 text-muted">
                    <div class="spinner-border text-primary mb-3" role="status"></div>
                    <div>Kayıtlar yükleniyor...</div>
                </div>
            </div>
            <div class="modal-footer bg-light border-top-0">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Kapat</button>
            </div>
        </div>
    </div>
</div>

<script>
function showMailLogs(quoteId) {
    var modal = new bootstrap.Modal(document.getElementById('mailLogsModal'));
    modal.show();
    
    document.getElementById('mailLogsBody').innerHTML = `
        <div class="text-center py-5 text-muted">
            <div class="spinner-border text-primary mb-3" role="status"></div>
            <div>Kayıtlar yükleniyor...</div>
        </div>`;
        
    fetch('<?= BASE_URL ?>modules/quotes/get_mail_logs.php?quote_id=' + quoteId)
        .then(response => response.text())
        .then(html => {
            document.getElementById('mailLogsBody').innerHTML = html;
        })
        .catch(err => {
            document.getElementById('mailLogsBody').innerHTML = '<div class="alert alert-danger shadow-sm">Kayıtlar yüklenirken bir hata oluştu.</div>';
        });
}
</script>

<?php require_once INCLUDES_PATH . 'related_mails.php'; echo renderRelatedMails($pdo, 'customer', (int)$id); ?>
<?php require_once INCLUDES_PATH . 'footer.php'; ?>

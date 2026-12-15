<?php
/** Proars CRM - Sipariş Listesi
 * Filtreler: durum, müşteri, teklif ve serbest arama.
 * AJAX filtresi: form submit'i fetch ile yerine getir; URL history.pushState korunur.
 */
$pageTitle = 'Siparişler';
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';
require_once INCLUDES_PATH . 'orders.php';

$pdo = getDBConnection();
$statuses = orderStatusLabels();

$ajax = isset($_GET['_ajax']) && $_GET['_ajax'] === '1';

$filters = buildOrderListFilters($_GET);
$statusFilter = $filters['status'];
$customerFilter = $filters['customer'];
$quoteFilter = $filters['quote_id'];
$search = $filters['search'];
$searchRaw = $filters['search_raw'];
$where = $filters['where'];
$params = $filters['params'];

$filterParams = [];
if ($statusFilter !== '') {
    $filterParams['status'] = $statusFilter;
}
if ($customerFilter > 0) {
    $filterParams['customer'] = $customerFilter;
}
if ($quoteFilter > 0) {
    $filterParams['quote_id'] = $quoteFilter;
}
if ($searchRaw !== '') {
    $filterParams['q'] = $searchRaw;
}

function ordersRowHtml(array $o): string
{
    $customer = e(getCustomerDisplayName($o));
    $city = !empty($o['city']) ? '<small class="text-muted">' . e($o['city']) . '</small>' : '';
    $quote = !empty($o['quote_no'])
        ? '<a href="' . BASE_URL . 'modules/quotes/view.php?id=' . (int)$o['quote_id'] . '" class="text-decoration-none">' . e($o['quote_no']) . '</a>'
        : '<span class="text-muted">-</span>';

    return '<tr>'
        . '<td><div class="fw-semibold">' . e($o['order_no']) . '</div></td>'
        . '<td><div>' . $customer . '</div>' . $city . '</td>'
        . '<td class="text-nowrap">' . (!empty($o['order_date']) ? formatDate($o['order_date']) : '-') . '</td>'
        . '<td>' . $quote . '</td>'
        . '<td><span class="badge bg-' . e(orderStatusBadge($o['status'])) . '">' . e(orderStatusLabel($o['status'])) . '</span></td>'
        . '<td class="text-center">' . (int)$o['item_count'] . '</td>'
        . '<td class="text-end text-nowrap">' . formatMoney((float)($o['total_amount'] ?? 0), ($o['total_currency'] ?? 'TRY')) . '</td>'
        . '<td class="text-end text-nowrap">'
        . '<a href="pdf.php?id=' . (int)$o['id'] . '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-danger" title="Sipariş PDF">'
        . '<i class="bi bi-file-earmark-pdf"></i>'
        . '</a> '
        . '<a href="deliver.php?id=' . (int)$o['id'] . '" class="btn btn-sm btn-outline-primary" title="Teslimat">'
        . '<i class="bi bi-box-seam"></i>'
        . '</a> '
        . '<a href="form.php?id=' . (int)$o['id'] . '" class="btn btn-sm btn-outline-secondary">'
        . '<i class="bi bi-pencil me-1"></i>Görüntüle / Düzenle'
        . '</a>'
        . '</td>'
        . '</tr>';
}

function ordersPaginationLinks(array $pagination, array $filterParams): string
{
    $totalPages = (int)($pagination['total_pages'] ?? 0);
    if ($totalPages <= 1) {
        return '';
    }

    $html = '<div class="d-flex justify-content-center py-3"><nav aria-label="Sipariş sayfaları"><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $totalPages; $i++) {
        $query = $filterParams;
        $query['page'] = $i;
        $url = 'index.php?' . http_build_query($query);
        $active = $i === (int)($pagination['current_page'] ?? 1) ? ' active' : '';
        $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . e($url) . '">' . $i . '</a></li>';
    }
    $html .= '</ul></nav></div>';

    return $html;
}

$countSql = "SELECT COUNT(*)
             FROM orders o
             LEFT JOIN quotes q ON q.id = o.quote_id
             LEFT JOIN customers c ON c.id = o.customer_id";
if ($where) {
    $countSql .= ' WHERE ' . implode(' AND ', $where);
}
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalRecords = (int)$countStmt->fetchColumn();

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$pagination = paginate($totalRecords, $perPage, $page);

$sql = "SELECT o.*, q.quote_no, c.company_name, c.first_name, c.last_name, c.city,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count
        FROM orders o
        LEFT JOIN quotes q ON q.id = o.quote_id
        LEFT JOIN customers c ON c.id = o.customer_id";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY o.order_date DESC, o.id DESC LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

if ($ajax) {
    echo '<tbody>';
    foreach ($orders as $o) {
        echo ordersRowHtml($o);
    }
    echo '</tbody>';
    echo '<div id="orders-pagination">' . ordersPaginationLinks($pagination, $filterParams) . '</div>';
    echo '<span id="order-count">' . $totalRecords . ' kayıt</span>';
    exit;
}

$customers = $pdo->query('SELECT id, company_name, first_name, last_name FROM customers ORDER BY company_name, first_name')->fetchAll();

require_once INCLUDES_PATH . 'header.php';
?>
<div class="page-header">
    <div>
        <h1><i class="bi bi-cart me-2"></i>Siparişler</h1>
        <p class="text-muted mb-0" id="order-count"><?= (int)$totalRecords ?> kayıt</p>
    </div>
    <div class="d-flex gap-2">
        <a id="orders-export-link" href="export.php<?= $filterParams ? '?' . e(http_build_query($filterParams)) : '' ?>" class="btn btn-outline-success"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
        <a href="form.php<?= $quoteFilter > 0 ? '?quote_id=' . $quoteFilter : '' ?>" class="btn btn-app"><i class="bi bi-plus-lg me-1"></i>Yeni Sipariş</a>
        <a href="<?= BASE_URL ?>dashboard.php" class="btn btn-outline-secondary"><i class="bi bi-house me-1"></i>Panel</a>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-funnel me-2"></i>Filtreler</div>
    <div class="card-body">
        <form method="GET" class="row g-3 align-items-end" id="filter-order-form">
            <?php if ($quoteFilter > 0): ?>
                <input type="hidden" name="quote_id" value="<?= (int)$quoteFilter ?>">
            <?php endif; ?>
            <div class="col-md-3">
                <label class="form-label">Durum</label>
                <select name="status" class="form-select">
                    <option value="">Tümü</option>
                    <?php foreach ($statuses as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= $statusFilter === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Müşteri</label>
                <select name="customer" class="form-select">
                    <option value="0">Tümü</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $customerFilter === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= e(getCustomerDisplayName($c)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label">Arama</label>
                <input type="text" name="q" class="form-control" value="<?= e($searchRaw) ?>" placeholder="Sipariş No / Müşteri / Teklif No">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn btn-app"><i class="bi bi-search me-1"></i>Filtrele</button>
                <a href="index.php" class="btn btn-outline-secondary">Temizle</a>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body p-0">
        <?php if (!$orders): ?>
            <div class="p-5 text-center text-muted">
                <i class="bi bi-cart4 display-5 d-block mb-2 opacity-50"></i>
                <?php if ($quoteFilter > 0): ?>
                    Bu teklife bağlı sipariş bulunmuyor. Teklifin durumu "Onaylandı" ise tek tıkla sipariş oluşturabilirsiniz.
                <?php else: ?>
                    Bu filtrelerle sipariş bulunamadı.
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle" id="orders-table">
                    <thead>
                        <tr>
                            <th>Sipariş No</th>
                            <th>Müşteri</th>
                            <th>Tarih</th>
                            <th>Teklif</th>
                            <th>Durum</th>
                            <th class="text-center">Kalem</th>
                            <th class="text-end">Toplam</th>
                            <th class="text-end">İşlem</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($orders as $o): ?>
                        <?= ordersRowHtml($o) ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="orders-pagination"><?= ordersPaginationLinks($pagination, $filterParams) ?></div>
        <?php endif; ?>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var form = document.getElementById('filter-order-form');
    if (!form) return;
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        var params = new URLSearchParams();
        var status = form.elements.status.value;
        var customer = form.elements.customer.value;
        var q = form.elements.q.value;
        var quote = form.elements.quote_id ? form.elements.quote_id.value : '';
        if (status) params.set('status', status);
        if (customer && customer !== '0') params.set('customer', customer);
        if (q) params.set('q', q);
        if (quote) params.set('quote_id', quote);

        var url = 'index.php?' + params.toString() + '&_ajax=1';
        var exportLink = document.getElementById('orders-export-link');
        if (exportLink) {
            exportLink.href = 'export.php' + (params.toString() ? '?' + params.toString() : '');
        }
        fetch(url).then(r => r.text()).then(data => {
            var parser = new DOMParser();
            var doc = parser.parseFromString(data, 'text/html');
            var newTbody = doc.querySelector('tbody');
            if (newTbody) {
                document.querySelector('#orders-table tbody').innerHTML = newTbody.innerHTML;
            }
            var newPagination = doc.querySelector('#orders-pagination');
            if (newPagination) {
                document.getElementById('orders-pagination').innerHTML = newPagination.innerHTML;
            }
            var newCount = doc.querySelector('#order-count');
            if (newCount) {
                document.getElementById('order-count').textContent = newCount.textContent;
            }
        });

        history.pushState({}, document.title, 'index.php?' + params.toString());
    });
});
</script>

<?php require_once INCLUDES_PATH . 'footer.php'; ?>

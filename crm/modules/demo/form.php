<?php
/**
 * Proars CRM - Demo Takibi Ekle/Düzenle
 */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

$pdo = getDBConnection();
$editId = intval($_GET['id'] ?? 0);
$demo = null;
$existingItems = [];
$existingSerials = [];
$pageTitle = 'Yeni Demo Takibi';

if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT dt.*, q.quote_no, c.customer_type, c.company_name, c.first_name, c.last_name
                            FROM demo_tracking dt
                            JOIN quotes q ON dt.quote_id = q.id
                            LEFT JOIN customers c ON q.customer_id = c.id
                            WHERE dt.id = ? AND q.deleted_at IS NULL");
    $stmt->execute([$editId]);
    $demo = $stmt->fetch();

    if (!$demo) {
        setFlashMessage('Demo kaydı bulunamadı.', 'danger');
        redirect(BASE_URL . 'modules/demo/index.php');
    }
    $pageTitle = 'Demo Takibi Düzenle';

    // Not: quote_item_id, teklif her kaydedildiğinde quote_items yeniden oluşturulduğu için
    // değişebilir/NULL'a düşebilir. Bu yüzden eşleştirme kalıcı ürün kimliğine (product_id,
    // yoksa product_name) göre yapılır — teklif yeniden kaydedilse de bozulmaz.
    $stmt = $pdo->prepare("SELECT id, product_id, product_name, quantity, quote_quantity_at_save FROM demo_tracking_items WHERE demo_tracking_id = ?");
    $stmt->execute([$editId]);
    $itemIdByKey = [];
    foreach ($stmt->fetchAll() as $row) {
        $key = $row['product_id'] ? 'p' . $row['product_id'] : 'n' . $row['product_name'];
        $existingItems[$key] = [
            'quantity' => (int)$row['quantity'],
            'quoteQtyAtSave' => $row['quote_quantity_at_save'] !== null ? (int)$row['quote_quantity_at_save'] : null,
        ];
        $itemIdByKey[$key] = (int)$row['id'];
    }

    if (!empty($itemIdByKey)) {
        $placeholders = implode(',', array_fill(0, count($itemIdByKey), '?'));
        $stmt = $pdo->prepare("SELECT demo_tracking_item_id, serial_no FROM demo_tracking_item_serials WHERE demo_tracking_item_id IN ($placeholders) ORDER BY id");
        $stmt->execute(array_values($itemIdByKey));
        $serialsByItemId = [];
        foreach ($stmt->fetchAll() as $row) {
            $serialsByItemId[$row['demo_tracking_item_id']][] = $row['serial_no'];
        }
        foreach ($itemIdByKey as $key => $itemId) {
            if (!empty($serialsByItemId[$itemId])) {
                $existingSerials[$key] = $serialsByItemId[$itemId];
            }
        }
    }
}

require_once INCLUDES_PATH . 'header.php';
?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-box-arrow-up-right me-2"></i><?= e($pageTitle) ?></h1>
    </div>
    <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i> Geri</a>
</div>

<div class="row justify-content-center">
    <div class="col-lg-9">
        <form method="POST" action="save.php" id="demoForm">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= $editId ?>">
            <input type="hidden" name="quote_id" id="quoteIdInput" value="<?= $demo['quote_id'] ?? '' ?>">

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-file-earmark-text me-2"></i>Teklif Seçimi</div>
                <div class="card-body">
                    <?php if ($demo): ?>
                        <label class="form-label">Teklif</label>
                        <div class="form-control-plaintext fw-bold">
                            <?= e($demo['quote_no']) ?> — <?= e(getCustomerDisplayName($demo)) ?>
                        </div>
                        <small class="text-muted d-block">Mevcut kayıtta teklif değiştirilemez.</small>
                    <?php else: ?>
                        <label class="form-label">Teklif <span class="text-danger">*</span></label>
                        <select id="quoteSelect" class="form-select" style="width:100%"></select>
                        <small class="text-muted d-block mt-2">Teklif no veya müşteri adı ile arayabilirsiniz.</small>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card mb-4" id="itemsCard" style="display:none">
                <div class="card-header"><i class="bi bi-box-seam me-2"></i>Demo Olarak Verilecek Ürünler</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-app mb-0">
                            <thead>
                                <tr>
                                    <th style="width:40px"></th>
                                    <th>Ürün</th>
                                    <th style="width:140px">Miktar</th>
                                    <th style="width:160px">Seri No</th>
                                </tr>
                            </thead>
                            <tbody id="itemsTableBody"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-info-circle me-2"></i>Demo Bilgileri</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Demo Tarihi <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="demo_date" id="demoDateInput" value="<?= e($demo['demo_date'] ?? date('Y-m-d')) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Demo Bitiş Tarihi <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" name="demo_end_date" id="demoEndDateInput" value="<?= e($demo['demo_end_date'] ?? '') ?>" required>
                            <small class="text-muted d-block mt-1">Ürünün geri alınması gereken tarih.</small>
                        </div>
                        <?php if ($demo): ?>
                        <div class="col-md-6">
                            <label class="form-label">Durum</label>
                            <select class="form-select" name="status">
                                <?php foreach (DEMO_STATUSES as $code => $info): ?>
                                <option value="<?= e($code) ?>" <?= $demo['status'] === $code ? 'selected' : '' ?>><?= e($info['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label class="form-label">Notlar</label>
                            <textarea class="form-control" name="notes" rows="3"><?= e($demo['notes'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="text-end">
                <a href="index.php" class="btn btn-outline-secondary me-2">İptal</a>
                <button type="submit" class="btn btn-app btn-lg" id="btnSubmit" disabled><i class="bi bi-check-lg me-2"></i>Kaydet</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="serialModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-upc-scan me-2"></i>Seri No Gir — <span id="serialModalProductName"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="serialModalInputs"></div>
                <small class="text-muted d-block mt-2">Seri no girmek zorunlu değildir, dilediğiniz kadar alanı boş bırakabilirsiniz.</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Vazgeç</button>
                <button type="button" class="btn btn-app" id="btnSaveSerials">Kaydet</button>
            </div>
        </div>
    </div>
</div>

<script>
var existingDemoItems = <?= json_encode($existingItems) ?>;
var existingDemoSerials = <?= json_encode($existingSerials) ?>;
var editQuoteId = <?= $demo ? (int)$demo['quote_id'] : 0 ?>;
</script>

<?php
$pageScripts = <<<'JSBLOCK'
<script>
$(document).ready(function() {
    $('#demoDateInput').on('change', function() {
        $('#demoEndDateInput').attr('min', $(this).val());
    }).trigger('change');

    $('#quoteSelect').select2({
        theme: 'bootstrap-5',
        language: 'tr',
        width: '100%',
        placeholder: 'Teklif no veya müşteri adı ile arayın...',
        minimumInputLength: 2,
        ajax: {
            url: 'ajax_get_quote.php',
            dataType: 'json',
            delay: 300,
            data: function(params) { return { term: params.term }; },
            processResults: function(data) { return data; }
        }
    }).on('select2:select', function(e) {
        loadQuoteItems(e.params.data.id, {});
    });

    var rowSerials = {};

    function loadQuoteItems(quoteId, preselected) {
        $('#quoteIdInput').val(quoteId);
        $.getJSON('ajax_get_quote.php?id=' + quoteId, function(data) {
            var $tbody = $('#itemsTableBody');
            $tbody.empty();
            rowSerials = {};

            if (!data.items || data.items.length === 0) {
                $('#itemsCard').hide();
                $('#btnSubmit').prop('disabled', true);
                return;
            }

            $.each(data.items, function(i, item) {
                // quote_item_id teklif her kaydedildiğinde değişebildiği için eşleştirme
                // kalıcı ürün kimliğine (product_id, yoksa product_name) göre yapılır.
                var key = item.product_id ? ('p' + item.product_id) : ('n' + item.product_name);
                var saved = preselected[key];
                var isChecked = saved !== undefined;
                var qty;
                if (isChecked) {
                    // quoteQtyAtSave bilinmiyorsa (eski kayıt) ya da son kayıttan beri teklif
                    // adedi değiştiyse güncel teklif adedini göster; aksi halde kaydedilmiş
                    // (kısmi olabilecek) demo adedini koru.
                    var quoteChanged = (saved.quoteQtyAtSave === null) || (saved.quoteQtyAtSave !== item.quantity);
                    qty = quoteChanged ? item.quantity : saved.quantity;
                } else {
                    qty = item.quantity;
                }
                var productName = $('<div>').text(item.product_name).html();
                rowSerials[item.id] = (existingDemoSerials[key] || []).slice();
                var row = '<tr>' +
                    '<td><input type="checkbox" class="form-check-input item-check" name="items[' + item.id + '][checked]" value="1"' + (isChecked ? ' checked' : '') + ' onchange="toggleSubmit()"></td>' +
                    '<td>' + productName + '</td>' +
                    '<td><input type="number" class="form-control form-control-sm item-qty" name="items[' + item.id + '][quantity]" min="1" max="' + item.quantity + '" value="' + qty + '"></td>' +
                    '<td>' +
                        '<button type="button" class="btn btn-sm btn-outline-secondary btn-serial" data-item-id="' + item.id + '" data-product-name="' + productName.replace(/"/g, '&quot;') + '">' +
                            '<i class="bi bi-upc-scan"></i> <span class="serial-count-badge"></span>' +
                        '</button>' +
                        '<span class="serial-hidden-inputs" data-item-id="' + item.id + '"></span>' +
                    '</td>' +
                    '</tr>';
                $tbody.append(row);
            });

            $tbody.find('.btn-serial').each(function() {
                updateSerialHiddenInputs($(this).data('item-id'));
            });

            $('#itemsCard').show();
            toggleSubmit();
        });
    }

    function updateSerialHiddenInputs(itemId) {
        var $container = $tbodyFind(itemId);
        var serials = rowSerials[itemId] || [];
        $container.empty();
        $.each(serials, function(i, val) {
            $container.append('<input type="hidden" name="items[' + itemId + '][serials][]" value="' + $('<div>').text(val).html() + '">');
        });
        $('.btn-serial[data-item-id="' + itemId + '"] .serial-count-badge').text(serials.length > 0 ? serials.length : '');
    }

    function $tbodyFind(itemId) {
        return $('.serial-hidden-inputs[data-item-id="' + itemId + '"]');
    }

    var currentSerialItemId = null;

    $(document).on('click', '.btn-serial', function() {
        var itemId = $(this).data('item-id');
        var productName = $(this).data('product-name');
        var qty = parseInt($('input.item-qty[name="items[' + itemId + '][quantity]"]').val(), 10) || 1;
        var current = rowSerials[itemId] || [];

        currentSerialItemId = itemId;
        $('#serialModalProductName').text(productName);

        var $inputs = $('#serialModalInputs').empty();
        for (var i = 0; i < qty; i++) {
            var val = current[i] ? current[i] : '';
            $inputs.append(
                '<div class="mb-2">' +
                    '<label class="form-label small text-muted mb-1">Seri No ' + (i + 1) + '</label>' +
                    '<input type="text" class="form-control form-control-sm serial-input" value="' + $('<div>').text(val).html() + '">' +
                '</div>'
            );
        }

        new bootstrap.Modal(document.getElementById('serialModal')).show();
    });

    $('#btnSaveSerials').on('click', function() {
        if (currentSerialItemId === null) return;
        var values = [];
        $('#serialModalInputs .serial-input').each(function() {
            var val = $(this).val().trim();
            if (val !== '') values.push(val);
        });
        rowSerials[currentSerialItemId] = values;
        updateSerialHiddenInputs(currentSerialItemId);
        bootstrap.Modal.getInstance(document.getElementById('serialModal')).hide();
    });

    window.toggleSubmit = function() {
        var anyChecked = $('.item-check:checked').length > 0;
        $('#btnSubmit').prop('disabled', !anyChecked);
    };

    if (editQuoteId > 0) {
        loadQuoteItems(editQuoteId, existingDemoItems);
    }
});
</script>
JSBLOCK;

require_once INCLUDES_PATH . 'footer.php';
?>

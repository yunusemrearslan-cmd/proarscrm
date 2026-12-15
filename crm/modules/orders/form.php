<?php
/** -----------------------------------------------------------
 * Proars CRM - Sipariş Formu
 * ----------------------------------------------------------- */
require_once __DIR__ . '/../../config/app.php';
startSecureSession();
require_once INCLUDES_PATH . 'auth_check.php';

// ------- CSRF token -------------------------------------------------
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?><!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="utf-8">
<title>Sipariş Formu</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
</head>
<body>
<?php include INCLUDES_PATH . 'header.php'; ?>

<div class="page-header">
    <div>
        <h1><i class="bi bi-cart me-2"></i>Sipariş Formu</h1>
    </div>
</div>

<form method="POST" action="<?= BASE_URL ?>modules/orders/save.php" class="card shadow-sm">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">

    <div class="card-body">
        <div class="row g-3">
            <!-- Sipariş satırı örneği -->
            <div class="col-md-12">
                <div class="quote-item-row">
                    <div class="col-md-3">
                        <label class="form-label small">Miktar</label>
                        <input type="number" class="form-control form-control-sm item-qty" name="items[0][quantity]" min="1" value="1" onchange="calcRow(this)">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">B.Fiyat</label>
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control form-control-sm item-price" name="items[0][unit_price]" step="0.01" min="0" value="0" onchange="calcRow(this)">
                            <select class="form-select form-select-sm item-currency" name="items[0][currency]" style="max-width:74px;" onchange="calcRow(this)">
                                <option value="TRY">TRY</option>
                                <option value="USD">USD</option>
                                <option value="EUR">EUR</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">Miktar</label>
                        <input type="number" class="form-control form-control-sm item-qty" name="items[0][quantity]" min="1" value="1" onchange="calcRow(this)">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">İsk.%</label>
                        <input type="number" class="form-control form-control-sm item-disc" name="items[0][discount_rate]" step="0.01" min="0" max="100" value="0" onchange="calcRow(this)">
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small">İsk.B.Fyt</label>
                        <input type="number" step="0.01" min="0" class="form-control form-control-sm item-disc-price" value="0.00" onchange="calcRowFromDiscPrice(this)">
                    </div>
                    <div class="col-md-1" style="display:none;">
                        <label class="form-label small">KDV%</label>
                        <input type="number" class="form-control form-control-sm item-vat" name="items[0][vat_rate]" step="0.01" min="0" value="0" onchange="calcRow(this)">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Açıklama</label>
                        <input type="text" class="form-control" value="Test ürün">
                    </div>
                    <div class="col-md-1">
                        <a href="javascript:void(0)" class="btn btn-sm btn-danger" onclick="removeItem(this)">Kaldır</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
// calcRow, calcRowFromDiscPrice, calcAllTotals are loaded from app.js (crm/assets/js/app.js)

// Initial calculation on load
calcAllTotals();

// Remove item row
function removeItem(btn) {
    $(btn).closest('.quote-item-row').fadeOut(200, function() { $(this).remove(); calcAllTotals(); });
}
</script>

<?php include INCLUDES_PATH . 'footer.php'; ?></body></html>"
/** -----------------------------------------------------------
 * Proars CRM - Genel JavaScript Fonksiyonları
 * ----------------------------------------------------------- */

$(document).ready(function() {

    // Select2 Türkçe varsayılan ayarlar
    if ($.fn.select2) {
        $.fn.select2.defaults.set('theme', 'bootstrap-5');
        $.fn.select2.defaults.set('language', 'tr');
        $.fn.select2.defaults.set('width', '100%');
    }

    // Bildirim tercihleri sayfası - saat dilimi Select2 başlatma
    if ($.fn.select2) {
        if ($('#quietTz').length) {
            $('#quietTz').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Saat dilimi seçin', allowClear: true });
            $('#quietTz').trigger('change');
        }
        if ($('#quietTzUser').length) {
            $('#quietTzUser').select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Saat dilimi seçin' });
            $('#quietTzUser').trigger('change');
        }
    }

    // Tooltip başlat
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function(el) { return new bootstrap.Tooltip(el); });

    // Alert otomatik kapanma (5sn)
    setTimeout(function() {
        $('.alert-dismissible').fadeOut(400);
    }, 5000);

});

/** -----------------------------------------------------------
 * Para formatı (Türkçe)
 * ----------------------------------------------------------- */
function formatMoney(amount) {
    return new Intl.NumberFormat('tr-TR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    }).format(amount);
}

/** -----------------------------------------------------------
 * Silme onay dialogu
 * ----------------------------------------------------------- */
function confirmDelete(url, itemName) {
    if (confirm('"' + itemName + '" öğesini silmek istediğinize emin misiniz?\n\nBu işlem geri alınamaz.')) {
        window.location.href = url;
    }
    return false;
}

/** -----------------------------------------------------------
 * Dosya boyut kontrolü
 * ----------------------------------------------------------- */
function checkFileSize(input, maxSizeMB) {
    if (input.files && input.files[0]) {
        var fileSize = input.files[0].size / 1024 / 1024;
        // ...
    }
}

/** -----------------------------------------------------------
 * Satır toplamı hesaplama (sipariş/teklif satırı)
 * ----------------------------------------------------------- */
function calcRow(el) {
    var row = $(el).closest('.quote-item-row');
    var price = parseFloat(row.find('.item-price').val()) || 0;
    var qty = parseInt(row.find('.item-qty').val()) || 0;
    var discRate = parseFloat(row.find('.item-disc').val()) || 0;
    var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
    var cost = parseFloat(row.find('.item-cost').val()) || 0;

    var discPrice = price - (price * discRate / 100);
    var subtotal = price * qty;
    var discAmt = subtotal * discRate / 100;
    var discountedSub = subtotal - discAmt;
    var vat = discountedSub * vatRate / 100;
    var total = discountedSub + vat;
    var profit = discountedSub - (cost * qty);

    row.find('.item-disc-price').val(discPrice.toFixed(2));
    row.find('.item-total').val(discountedSub.toFixed(2));
    row.find('.item-profit').val(profit.toFixed(2));
    calcAllTotals();
}

/** -----------------------------------------------------------
 * İndirim fiyatından oran hesaplama (sipariş/teklif satırı)
 * ----------------------------------------------------------- */
function calcRowFromDiscPrice(el) {
    var row = $(el).closest('.quote-item-row');
    var price = parseFloat(row.find('.item-price').val()) || 0;
    var discPrice = parseFloat(row.find('.item-disc-price').val()) || 0;
    var qty = parseInt(row.find('.item-qty').val()) || 0;
    var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
    var cost = parseFloat(row.find('.item-cost').val()) || 0;

    var discRate = 0;
    if (price > 0 && discPrice >= 0 && discPrice <= price) {
        discRate = ((price - discPrice) / price) * 100;
    } else if (discPrice > price) {
        discPrice = price;
        discRate = 0;
        row.find('.item-disc-price').val(discPrice.toFixed(2));
    }

    row.find('.item-disc').val(discRate.toFixed(2));

    var subtotal = price * qty;
    var discAmt = subtotal * discRate / 100;
    var discountedSub = subtotal - discAmt;
    var vat = discountedSub * vatRate / 100;
    var total = discountedSub + vat;
    var profit = discountedSub - (cost * qty);

    row.find('.item-total').val(discountedSub.toFixed(2));
    row.find('.item-profit').val(profit.toFixed(2));
    calcAllTotals();
}

/** -----------------------------------------------------------
 * Genel toplam hesaplama (sipariş/teklif)
 * ----------------------------------------------------------- */
function calcAllTotals() {
    var base = 'TRY';
    var subtotal = 0, totalDiscount = 0, totalVat = 0, totalProfit = 0;

    $('.quote-item-row').each(function() {
        var price = parseFloat($(this).find('.item-price').val()) || 0;
        var qty = parseInt($(this).find('.item-qty').val()) || 0;
        var discRate = parseFloat($(this).find('.item-disc').val()) || 0;
        var vatRate = parseFloat($(this).find('.item-vat').val()) || 0;
        var cost = parseFloat($(this).find('.item-cost').val()) || 0;

        var lineSub = price * qty;
        var discAmt = lineSub * discRate / 100;
        var discountedSub = lineSub - discAmt;
        var lineVat = discountedSub * vatRate / 100;

        subtotal += lineSub;
        totalDiscount += discAmt;
        totalVat += lineVat;
        totalProfit += (discountedSub - (cost * qty));
    });

    var discountedTotal = subtotal - totalDiscount;
    var grandTotal = discountedTotal + totalVat;

    $('#subtotalDisplay').text(formatMoney(subtotal, 'TRY'));
    $('#totalDiscountDisplay').text('-' + formatMoney(totalDiscount, 'TRY'));
    $('#discountedTotalDisplay').text(formatMoney(discountedTotal, 'TRY'));
    $('#totalProfitDisplay').text(formatMoney(totalProfit, 'TRY'));
    $('#totalVatDisplay').text(formatMoney(totalVat, 'TRY'));
    $('#grandTotalDisplay').text(formatMoney(grandTotal, 'TRY'));

    $('#subtotalInput').val(subtotal.toFixed(2));
    $('#totalDiscountInput').val(totalDiscount.toFixed(2));
    $('#totalVatInput').val(totalVat.toFixed(2));
    $('#grandTotalInput').val(grandTotal.toFixed(2));
}

/** -----------------------------------------------------------
 * Resim önizleme
 * ----------------------------------------------------------- */
function previewImage(input, previewId) {
    if (input.files && input.files[0]) {
        var reader = new FileReader();
        reader.onload = function(e) {
            document.getElementById(previewId).src = e.target.result;
            document.getElementById(previewId).style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    }
}
/**
 * Purchase order form helpers.
 *
 * The shared app.js already has calcRow/calcAllTotals on most pages. These
 * definitions keep the purchase form working when that file is missing or
 * cached without those functions. The guards below only fill gaps.
 */
(function () {
    'use strict';

    function money(amount) {
        return new Intl.NumberFormat('tr-TR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }).format(amount);
    }

    if (typeof window.formatMoney !== 'function') {
        window.formatMoney = money;
    }

    if (typeof window.calcRow !== 'function') {
        window.calcRow = function (el) {
            var row = $(el).closest('.quote-item-row');
            var price = parseFloat(row.find('.item-price').val()) || 0;
            var qty = parseInt(row.find('.item-qty').val(), 10) || 0;
            var discRate = parseFloat(row.find('.item-disc').val()) || 0;
            var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
            var cost = parseFloat(row.find('.item-cost').val()) || 0;

            var subtotal = price * qty;
            var discAmt = subtotal * discRate / 100;
            var discountedSub = subtotal - discAmt;
            var vat = discountedSub * vatRate / 100;
            var profit = discountedSub - (cost * qty);

            row.find('.item-disc-price').val((price - (price * discRate / 100)).toFixed(2));
            row.find('.item-total').val(discountedSub.toFixed(2));
            row.find('.item-profit').val(profit.toFixed(2));
            window.calcAllTotals();
        };
    }

    if (typeof window.calcRowFromDiscPrice !== 'function') {
        window.calcRowFromDiscPrice = function (el) {
            var row = $(el).closest('.quote-item-row');
            var price = parseFloat(row.find('.item-price').val()) || 0;
            var discPrice = parseFloat(row.find('.item-disc-price').val()) || 0;
            var qty = parseInt(row.find('.item-qty').val(), 10) || 0;
            var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
            var cost = parseFloat(row.find('.item-cost').val()) || 0;
            var discRate = 0;

            if (price > 0 && discPrice >= 0 && discPrice <= price) {
                discRate = ((price - discPrice) / price) * 100;
            } else if (discPrice > price) {
                discPrice = price;
                row.find('.item-disc-price').val(discPrice.toFixed(2));
            }

            row.find('.item-disc').val(discRate.toFixed(2));

            var subtotal = price * qty;
            var discAmt = subtotal * discRate / 100;
            var discountedSub = subtotal - discAmt;
            row.find('.item-total').val(discountedSub.toFixed(2));
            row.find('.item-profit').val((discountedSub - (cost * qty)).toFixed(2));
            window.calcAllTotals();
        };
    }

    if (typeof window.calcAllTotals !== 'function') {
        window.calcAllTotals = function () {
            var subtotal = 0;
            var totalDiscount = 0;
            var totalVat = 0;
            var totalProfit = 0;

            $('.quote-item-row').each(function () {
                var row = $(this);
                var price = parseFloat(row.find('.item-price').val()) || 0;
                var qty = parseInt(row.find('.item-qty').val(), 10) || 0;
                var discRate = parseFloat(row.find('.item-disc').val()) || 0;
                var vatRate = parseFloat(row.find('.item-vat').val()) || 0;
                var cost = parseFloat(row.find('.item-cost').val()) || 0;

                var lineSub = price * qty;
                var discAmt = lineSub * discRate / 100;
                var discountedSub = lineSub - discAmt;
                var lineVat = discountedSub * vatRate / 100;

                subtotal += lineSub;
                totalDiscount += discAmt;
                totalVat += lineVat;
                totalProfit += discountedSub - (cost * qty);
            });

            var discountedTotal = subtotal - totalDiscount;
            var grandTotal = discountedTotal + totalVat;

            $('#subtotalDisplay').text(money(subtotal));
            $('#totalDiscountDisplay').text('-' + money(totalDiscount));
            $('#discountedTotalDisplay').text(money(discountedTotal));
            $('#totalProfitDisplay').text(money(totalProfit));
            $('#totalVatDisplay').text(money(totalVat));
            $('#grandTotalDisplay').text(money(grandTotal));

            $('#subtotalInput').val(subtotal.toFixed(2));
            $('#totalDiscountInput').val(totalDiscount.toFixed(2));
            $('#totalVatInput').val(totalVat.toFixed(2));
            $('#grandTotalInput').val(grandTotal.toFixed(2));
        };
    }

    window.removeItem = function (btn) {
        $(btn).closest('.quote-item-row').fadeOut(200, function () {
            $(this).remove();
            window.calcAllTotals();
        });
    };

    window.initProductSelect2 = function (el) {
        var $el = $(el);
        if (!$el.length || !$.fn.select2) {
            return;
        }
        if ($el.data('select2')) {
            return;
        }

        $el.select2({ theme: 'bootstrap-5', width: '100%', placeholder: 'Ürün seçin' });
        $el.on('select2:open', function () {
            window.activeProductSelect = el;
        });
        $el.on('change', function () {
            var productId = parseInt($el.val(), 10);
            var product = (window.productsData || []).find(function (p) {
                return parseInt(p.id, 10) === productId;
            });
            if (!product) {
                return;
            }

            var row = $el.closest('.quote-item-row');
            row.find('.item-cost').val(parseFloat(product.cost_price || 0).toFixed(2));
            row.find('.item-price').val(parseFloat(product.unit_price || 0).toFixed(2));
            row.find('.item-currency').val(product.currency || 'TRY');
            row.find('.item-vat').val(product.vat_rate_val || 0);
            row.find('.item-name-hidden').val(product.name || '');
            row.find('.item-stockcode-hidden').val(product.stock_code || '');
            row.find('.item-image-hidden').val(product.image || '');
            window.calcRow(el);
        });
    };

    // Keep approval buttons independent of the ready handler. A later totals
    // error must not prevent this function from being defined.
    window.workflowDecision = function (poId, decision) {
        var tokenEl = document.querySelector('[data-wf-csrf]');
        var token = tokenEl ? tokenEl.getAttribute('data-wf-csrf') : '';
        if (!token) {
            alert('Sayfayı yenileyip tekrar deneyin.');
            return;
        }

        var note = '';
        if (decision === 'reject') {
            note = prompt('Red gerekçesi:') || '';
            if (!note.trim()) {
                return;
            }
        } else if (!confirm('Bu adım onaylanacak. Devam edilsin mi?')) {
            return;
        }

        $.ajax({
            url: 'save.php',
            type: 'POST',
            data: { module: 'purchase', id: poId, action: 'workflow', decision: decision, note: note, csrf_token: token },
            dataType: 'json',
            success: function (res) {
                if (res.success) {
                    location.reload();
                } else {
                    alert('Onay hatası: ' + (res.error || 'Bilinmeyen hata'));
                }
            },
            error: function () {
                alert('Sunucu hatası, sayfayı yenileyip tekrar deneyin.');
            }
        });
    };
})();

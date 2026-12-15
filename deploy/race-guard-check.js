/**
 * Proars CRM — çift döviz "uçuştaki kur" (race) koruması doğrulayıcısı
 *
 * Neyi kanıtlar: TCMB kur isteği uçuştayken para birimi çifti değişirse,
 * eski çiftin kuru yeni çifte YAZILMAZ (form.php satır 573-574 guard'ı).
 * Bu yol gerçek ağda ancak yavaş bağlantıda tetiklendiği için deterministik
 * olarak test edilemiyordu; bu betik $.getJSON'ı geciktirerek guard'ı
 * üretim kodunu değiştirmeden tetikler.
 *
 * Kullanım (tarayıcı konsolu, teklif formu açıkken):
 *   const s = document.createElement('script');
 *   s.src = 'assets/js/race-guard-check.js'; document.head.appendChild(s);
 *   // yüklendikten sonra:
 *   raceGuardCheck().then(r => console.log(r));
 *
 * Çıktı: { pass, detail } — pass true ise guard çalışıyor.
 */
(function (window) {
    'use strict';

    function raceGuardCheck(options) {
        var opts = options || {};
        var gecikme = opts.delayMs || 2500;
        var $ = window.jQuery;
        if (!$ || !$('#btnFetchRate').length) {
            return Promise.resolve({ pass: false, detail: 'Teklif formu veya jQuery yok (doğru sayfada mıyız?)' });
        }

        return new Promise(function (resolve) {
            var oncekiKur = $('#exchangeRate').val();
            var oncekiKaynak = $('#rateSource').val();

            // Geçerli bir çift kur, isteği uçuşa al
            $('#quoteCurrency').val('TRY').trigger('change');
            $('#secondCurrency').val('USD').trigger('change');
            $('#exchangeRate').val('').trigger('change');
            $('#rateSource').val('');

            var gercekGetJSON = $.getJSON;
            var uydurmaKur = 99.5;
            $.getJSON = function () {
                var d = $.Deferred();
                setTimeout(function () { d.resolve({ rate: uydurmaKur, date: '2026-11-17' }); }, gecikme);
                return d.promise();
            };

            $('#btnFetchRate').click();

            // Yanıt gelmeden çifti değiştir → guard devreye girmeli
            $('#secondCurrency').val('EUR').trigger('change');

            setTimeout(function () {
                $.getJSON = gercekGetJSON;
                var yazilan = $('#exchangeRate').val();
                var kaynak = $('#rateSource').val();
                var pass = yazilan !== String(uydurmaKur) && yazilan !== '99.5';

                // Formu eski hâline getir
                $('#exchangeRate').val(oncekiKur).trigger('change');
                $('#rateSource').val(oncekiKaynak);

                resolve({
                    pass: pass,
                    detail: {
                        uydurmaKur: uydurmaKur,
                        yazilanKur: yazilan,
                        kaynak: kaynak,
                        durum: $('#rateStatus').text(),
                        tcmbDugmesiKapali: $('#btnFetchRate').prop('disabled'),
                        beklenti: 'uçuştaki eski çiftin kuru yazılmamalı'
                    }
                });
            }, gecikme + 500);
        });
    }

    window.raceGuardCheck = raceGuardCheck;
})(window);

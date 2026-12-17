/* ============================================================
   Proars CRM — E-posta Modülü (canlı) küçük arayüz yardımcıları
   ============================================================ */
(function () {
  'use strict';

  // Bağlantı seçici: kayıt türü + arama -> sonuç listesi
  var picker = document.getElementById('emailLinkPicker');
  if (picker) {
    var typeSel = document.getElementById('linkEntityType');
    var searchInput = document.getElementById('linkEntityQuery');
    var results = document.getElementById('linkEntityResults');
    var form = document.getElementById('emailLinkForm');
    var hiddenType = document.getElementById('linkEntityTypeHidden');
    var hiddenId = document.getElementById('linkEntityId');
    var timer = null;
    var lastSeq = 0;

    var search = function () {
      var type = typeSel.value;
      var q = (searchInput.value || '').trim();
      var seq = ++lastSeq;
      results.innerHTML = '<div class="text-muted" style="font-size:13px;padding:.35rem 0;">Aranıyor...</div>';
      fetch('ajax_entity_search.php?type=' + encodeURIComponent(type) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (seq !== lastSeq) return;
          var items = (data && data.results) || [];
          if (!items.length) {
            results.innerHTML = '<div class="text-muted" style="font-size:13px;padding:.35rem 0;">Sonuç bulunamadı.</div>';
            return;
          }
          results.innerHTML = '';
          items.forEach(function (it) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'email-link-result';
            btn.textContent = it.label || ('#' + it.id);
            if (it.sub) {
              var sub = document.createElement('span');
              sub.className = 'sub';
              sub.textContent = it.sub;
              btn.appendChild(sub);
            }
            btn.addEventListener('click', function () {
              hiddenType.value = type;
              hiddenId.value = it.id;
              form.submit();
            });
            results.appendChild(btn);
          });
        })
        .catch(function () {
          if (seq !== lastSeq) return;
          results.innerHTML = '<div class="text-danger" style="font-size:13px;padding:.35rem 0;">Arama başarısız oldu.</div>';
        });
    };

    typeSel.addEventListener('change', function () { searchInput.value = ''; search(); });
    searchInput.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(search, 250);
    });
    search();
  }

  // Compose: taslak/gönder butonları aynı formda farklı değer gönderir
  var composeForm = document.getElementById('emailComposeForm');
  if (composeForm) {
    composeForm.addEventListener('submit', function (ev) {
      var to = document.getElementById('composeTo');
      var action = document.getElementById('composeAction');
      var submitter = ev.submitter || document.activeElement;
      var value = submitter && submitter.name === 'submit_action' ? submitter.value : 'send';
      action.value = value;
      if (value === 'send') {
        var raw = (to.value || '').trim();
        if (!raw) {
          ev.preventDefault();
          to.classList.add('is-invalid');
          to.focus();
          return;
        }
        to.classList.remove('is-invalid');
      }
    });
  }
})();

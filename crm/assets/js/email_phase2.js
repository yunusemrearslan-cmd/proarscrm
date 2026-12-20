/* Proars CRM - E-posta 2. faz: konu grubu, toplu işlem, alıcı önerisi,
   zengin metin, imza, ek önizleme, gönderimi geri al, hesap rozetleri. */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function toast(msg, kind) {
    var t = document.querySelector('.mp-toast');
    if (!t) return;
    var txt = document.getElementById('mailToastText');
    t.className = 'mp-toast is-open' + (kind === 'error' ? ' is-error' : (kind === 'info' ? ' is-info' : ''));
    var ic = t.querySelector('i');
    if (ic) ic.className = kind === 'error' ? 'bi bi-exclamation-triangle-fill' : (kind === 'info' ? 'bi bi-info-circle-fill' : 'bi bi-check-circle-fill');
    if (txt) txt.textContent = msg;
    clearTimeout(t._p2Timer);
    t._p2Timer = setTimeout(function () { t.classList.remove('is-open'); }, 4500);
  }
  function postJson(url, data, csrf) {
    var body = new URLSearchParams();
    body.set('csrf_token', csrf || '');
    Object.keys(data || {}).forEach(function (k) {
      var v = data[k];
      if (v == null) return;
      if (Array.isArray(v)) v.forEach(function (x) { body.append(k + '[]', x); });
      else body.set(k, v);
    });
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı (' + r.status + ').' }; });
    }).catch(function () { return { ok: false, error: 'Bağlantı hatası.' }; });
  }

  /* ---------------- Alıcı alanı: çip + öneri + doğrulama ---------------- */
  function setupRecipientField(input, url, labels) {
    var wrap = document.createElement('div');
    wrap.className = 'rcpt';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    var chips = document.createElement('div');
    chips.className = 'rcpt-chips';
    wrap.insertBefore(chips, input);
    var menu = document.createElement('div');
    menu.className = 'rcpt-menu';
    menu.hidden = true;
    wrap.appendChild(menu);
    var err = document.createElement('div');
    err.className = 'rcpt-error';
    err.hidden = true;
    wrap.appendChild(err);

    var timer = null;
    var items = [];
    var active = -1;

    function tokens() {
      return (input.value || '').split(/[,;]+/).map(function (s) { return s.trim(); }).filter(Boolean);
    }
    function currentToken() {
      var parts = (input.value || '').split(/[,;]/);
      return (parts[parts.length - 1] || '').trim();
    }
    function valid(email) {
      return /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]+$/.test(email);
    }
    function renderChips() {
      chips.innerHTML = '';
      tokens().forEach(function (addr, idx) {
        var chip = document.createElement('span');
        chip.className = 'rcpt-chip' + (valid(addr) ? '' : ' is-invalid');
        chip.innerHTML = '<span class="rc-label">' + esc(addr) + '</span>';
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'rcpt-x';
        b.setAttribute('aria-label', addr + ' adresini kaldır');
        b.innerHTML = '<i class="bi bi-x-lg"></i>';
        b.addEventListener('click', function () {
          var list = tokens();
          list.splice(idx, 1);
          input.value = list.join(', ');
          renderChips();
          input.focus();
        });
        chip.appendChild(b);
        chips.appendChild(chip);
      });
      chips.hidden = tokens().length === 0;
      validate(false);
    }
    function validate(force) {
      var bad = tokens().filter(function (a) { return !valid(a); });
      err.hidden = bad.length === 0;
      err.textContent = bad.length ? 'Geçersiz adres: ' + bad.join(', ') : '';
      input.classList.toggle('is-invalid', bad.length > 0);
      return bad.length === 0;
    }
    function closeMenu() {
      menu.hidden = true;
      items = [];
      active = -1;
    }
    function choose(item) {
      var parts = (input.value || '').split(/[,;]/);
      parts[parts.length - 1] = ' ' + item.email;
      input.value = parts.join(',').replace(/^\s+/, '') + ', ';
      closeMenu();
      renderChips();
      input.focus();
    }
    function renderMenu() {
      menu.innerHTML = '';
      if (!items.length) { closeMenu(); return; }
      items.forEach(function (it, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'rcpt-item' + (i === active ? ' is-active' : '');
        b.innerHTML = '<span class="ri-main"><span class="ri-email">' + esc(it.email) + '</span>' +
          (it.name ? '<span class="ri-name">' + esc(it.name) + '</span>' : '') + '</span>' +
          '<span class="ri-src">' + esc(it.source || '') + '</span>';
        b.addEventListener('mousedown', function (ev) { ev.preventDefault(); choose(it); });
        menu.appendChild(b);
      });
      menu.hidden = false;
    }
    function search() {
      var token = currentToken();
      if (token.length < 2 || !url) { closeMenu(); return; }
      fetch(url + '?q=' + encodeURIComponent(token), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          items = ((d && d.results) || []).filter(function (it) {
            return !tokens().some(function (t) { return t.toLowerCase() === String(it.email).toLowerCase(); });
          });
          active = items.length ? 0 : -1;
          renderMenu();
        })
        .catch(closeMenu);
    }
    input.addEventListener('input', function () {
      renderChips();
      clearTimeout(timer);
      timer = setTimeout(search, 220);
    });
    input.addEventListener('blur', function () {
      setTimeout(function () { closeMenu(); validate(true); }, 160);
    });
    input.addEventListener('keydown', function (ev) {
      if (menu.hidden) {
        if ((ev.key === 'Enter' || ev.key === ',') && currentToken()) {
          ev.preventDefault();
          input.value = tokens().join(', ') + ', ';
          renderChips();
        }
        return;
      }
      if (ev.key === 'ArrowDown') { ev.preventDefault(); active = Math.min(items.length - 1, active + 1); renderMenu(); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); active = Math.max(0, active - 1); renderMenu(); }
      else if (ev.key === 'Enter' || ev.key === 'Tab') {
        if (active >= 0 && items[active]) { ev.preventDefault(); choose(items[active]); }
      } else if (ev.key === 'Escape') { closeMenu(); }
    });
    renderChips();
    return { validate: validate, renderChips: renderChips };
  }

  /* ---------------- Compose: editör, imza, alıcılar ---------------- */
  var composeForm = document.getElementById('emailComposeForm');
  var composeApp = document.getElementById('mailComposeApp');
  var editor = document.getElementById('composeEditor');
  var bodyHidden = document.getElementById('composeBody');

  if (composeForm && editor && bodyHidden) {
    var csrfField = composeForm.querySelector('input[name="csrf_token"]');
    var rcptUrl = composeApp ? (composeApp.getAttribute('data-recipients-url') || '') : '';
    var fields = {};
    ['composeTo', 'composeCc', 'composeBcc'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) fields[id] = setupRecipientField(el, rcptUrl, id);
    });

    function syncBody() { bodyHidden.value = editor.innerHTML; }
    editor.addEventListener('input', syncBody);
    editor.addEventListener('blur', syncBody);

    var toolbar = document.querySelector('.rte-toolbar');
    if (toolbar) {
      toolbar.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-rte]');
        if (!btn) return;
        ev.preventDefault();
        var cmd = btn.getAttribute('data-rte');
        editor.focus();
        if (cmd === 'link') {
          var url = window.prompt('Bağlantı adresi (https://...):', 'https://');
          if (!url || !/^https?:\/\//i.test(url)) return;
          document.execCommand('createLink', false, url);
        } else {
          document.execCommand(cmd, false, null);
        }
        syncBody();
      });
    }

    // Hesap değişince imzayı güncelle
    var accSelect = document.getElementById('composeAccount');
    var sigs = {};
    try { sigs = JSON.parse(composeApp.getAttribute('data-signatures') || '{}'); } catch (e) { sigs = {}; }
    var lastSig = '';
    if (accSelect) {
      lastSig = sigs[accSelect.value] || '';
      accSelect.addEventListener('change', function () {
        var next = sigs[accSelect.value] || '';
        var current = editor.innerHTML.trim();
        if (current === '' || current === lastSig.trim()) {
          editor.innerHTML = next;
          syncBody();
        }
        lastSig = next;
      });
    }

    function validateRecipients() {
      var ok = true;
      Object.keys(fields).forEach(function (k) { if (!fields[k].validate(true)) ok = false; });
      if (!ok) toast('Geçersiz e-posta adresi var. Kırmızı işaretli adresleri düzeltin.', 'error');
      var toVal = (document.getElementById('composeTo').value || '').trim();
      if (!toVal) {
        document.getElementById('composeTo').classList.add('is-invalid');
        toast('En az bir alıcı adresi girin.', 'error');
        return false;
      }
      return ok;
    }

    composeForm.addEventListener('submit', function (ev) {
      syncBody();
      var action = (ev.submitter && ev.submitter.name === 'submit_action') ? ev.submitter.value : 'send';
      if (action === 'send' && !validateRecipients()) {
        ev.preventDefault();
        ev.stopImmediatePropagation();
        return;
      }
      if (!validateRecipients() && action === 'send') { ev.preventDefault(); }
    }, true);

    // Autosave hidden alanı okur; editörü gizli alana yaz
    syncBody();
  }

  /* ---------------- Ana istemci ---------------- */
  var app = document.getElementById('mailApp');
  if (!app) return;
  var cfgEl = document.getElementById('mailConfig');
  if (!cfgEl) return;
  var cfg = JSON.parse(cfgEl.textContent);
  var list = document.getElementById('mailList');

  /* Hesap seçici */
  var accBtn = document.getElementById('accountPickerBtn');
  var accMenu = document.getElementById('accountMenu');
  if (accBtn && accMenu) {
    accBtn.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var open = accMenu.hidden;
      accMenu.hidden = !open;
      accBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      accBtn.closest('.mail-account-picker').classList.toggle('is-open', open);
    });
    document.addEventListener('click', function (ev) {
      if (!ev.target.closest('.mail-account-picker')) {
        accMenu.hidden = true;
        accBtn.setAttribute('aria-expanded', 'false');
        accBtn.closest('.mail-account-picker').classList.remove('is-open');
      }
    });
  }

  /* Konu grubu aç/kapat */
  if (list) {
    list.addEventListener('click', function (ev) {
      var tg = ev.target.closest('[data-thread-toggle]');
      if (!tg) return;
      ev.preventDefault();
      ev.stopPropagation();
      var thread = tg.closest('.mail-thread');
      if (!thread) return;
      var members = thread.querySelector('.mail-thread-members');
      var open = !thread.classList.contains('is-open');
      thread.classList.toggle('is-open', open);
      tg.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (members) members.hidden = !open;
    });
  }

  /* Toplu seçim */
  var checks = function () { return list ? Array.prototype.slice.call(list.querySelectorAll('.mail-check')) : []; };
  var selCount = document.getElementById('mailSelCount');
  var bulkBar = document.getElementById('mailBulkBar');
  var selectAll = document.getElementById('mailSelectAll');
  var lastIndex = -1;

  function selectedIds() {
    return checks().filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
  }
  function updateBulk() {
    var n = selectedIds().length;
    if (selCount) selCount.textContent = n + ' seçili';
    if (bulkBar) bulkBar.classList.toggle('has-selection', n > 0);
    if (selectAll) {
      var all = checks();
      selectAll.checked = all.length > 0 && n === all.length;
      selectAll.indeterminate = n > 0 && n < all.length;
    }
  }
  if (list) {
    list.addEventListener('click', function (ev) {
      var chk = ev.target.closest('.mail-check');
      if (!chk) return;
      ev.stopPropagation();
      var all = checks();
      var idx = all.indexOf(chk);
      if (ev.shiftKey && lastIndex >= 0 && idx >= 0) {
        var a = Math.min(lastIndex, idx), b = Math.max(lastIndex, idx);
        for (var i = a; i <= b; i++) all[i].checked = chk.checked;
      }
      lastIndex = idx;
      updateBulk();
    });
    list.addEventListener('change', function (ev) {
      if (ev.target && ev.target.classList.contains('mail-check')) updateBulk();
    });
  }
  if (selectAll) {
    selectAll.addEventListener('change', function () {
      checks().forEach(function (c) { c.checked = selectAll.checked; });
      updateBulk();
    });
  }

  function runBulk(action, target) {
    var ids = selectedIds();
    if (!ids.length) { toast('Önce mail seçin.', 'info'); return; }
    if (action === 'delete' && !window.confirm(ids.length + ' mail çöp kutusuna taşınsın mı?')) return;
    postJson(cfg.urls.bulk, { action: action, ids: ids, target_folder: target || '' }, cfg.csrf).then(function (d) {
      if (d.csrf_token) cfg.csrf = d.csrf_token;
      if (!d.ok) { toast(d.error || 'İşlem yapılamadı.', 'error'); return; }
      toast(d.message || 'İşlem tamamlandı.', 'success');
      setTimeout(function () { location.reload(); }, 600);
    });
  }
  if (bulkBar) {
    bulkBar.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-bulk]');
      if (!b) return;
      runBulk(b.getAttribute('data-bulk'));
    });
    var moveSel = document.getElementById('bulkMoveSelect');
    if (moveSel) {
      moveSel.addEventListener('change', function () {
        if (!moveSel.value) return;
        var target = moveSel.value;
        moveSel.value = '';
        runBulk('move', target);
      });
    }
  }

  /* Gönderimi geri al */
  var undoBox = document.getElementById('sendUndo');
  var params = new URLSearchParams(window.location.search);
  var queuedId = parseInt(params.get('queued') || '0', 10);
  if (undoBox && queuedId > 0) {
    var delay = Math.max(3, parseInt(cfg.sendDelay || 8, 10));
    var left = delay;
    var countEl = document.getElementById('sendUndoCount');
    var undoBtn = document.getElementById('sendUndoBtn');
    undoBox.hidden = false;
    if (countEl) countEl.textContent = String(left);
    var timer = setInterval(function () {
      left--;
      if (countEl) countEl.textContent = String(Math.max(0, left));
      if (left <= 0) {
        clearInterval(timer);
        undoBox.hidden = true;
        var clean = new URL(window.location.href);
        clean.searchParams.delete('queued');
        history.replaceState(null, '', clean.toString());
      }
    }, 1000);
    if (undoBtn) {
      undoBtn.addEventListener('click', function () {
        undoBtn.disabled = true;
        postJson(cfg.urls.undo, { message_id: queuedId }, cfg.csrf).then(function (d) {
          undoBtn.disabled = false;
          if (!d.ok) { toast(d.error || 'Geri alınamadı.', 'error'); return; }
          clearInterval(timer);
          undoBox.hidden = true;
          toast(d.message || 'Gönderim geri alındı.', 'info');
          setTimeout(function () { location.href = cfg.urls.index + '?folder=sent'; }, 600);
        });
      });
    }
  }

  /* Ek önizleme + tümünü indir */
  var preview = document.getElementById('attPreview');
  if (preview) {
    var pvBody = document.getElementById('attPreviewBody');
    var pvTitle = document.getElementById('attPreviewTitle');
    var pvDownload = document.getElementById('attPreviewDownload');
    function closePreview() {
      preview.classList.remove('is-open');
      if (pvBody) pvBody.innerHTML = '';
    }
    preview.addEventListener('click', function (ev) {
      if (ev.target === preview || ev.target.closest('[data-preview-close]')) closePreview();
    });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closePreview(); });
    document.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-preview-url]');
      if (!b) return;
      ev.preventDefault();
      ev.stopPropagation();
      var url = b.getAttribute('data-preview-url');
      var type = b.getAttribute('data-preview-type');
      var name = b.getAttribute('data-preview-name') || 'Ek';
      if (pvTitle) pvTitle.textContent = name;
      if (pvDownload) { pvDownload.href = b.getAttribute('data-download-url') || url; }
      if (pvBody) {
        pvBody.innerHTML = type === 'image'
          ? '<img alt="' + esc(name) + '" src="' + esc(url) + '">'
          : '<iframe title="' + esc(name) + '" src="' + esc(url) + '"></iframe>';
      }
      preview.classList.add('is-open');
    });
  }
})();

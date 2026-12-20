/* ============================================================
   Proars CRM - E-posta 3. faz
   Kısayol paneli, mobil araç çubuğu, hızlı satır işlemleri,
   sonsuz kaydırma, klasör modalı, compose küçültme.
   ============================================================ */
(function () {
  'use strict';

  var app = document.getElementById('mailApp');
  var cfgEl = document.getElementById('mailConfig');
  var cfg = cfgEl ? JSON.parse(cfgEl.textContent) : null;

  function icon(name) { var i = document.createElement('i'); i.className = 'bi ' + name; return i; }
  function toast(msg, type) {
    var t = document.getElementById('mailToast');
    var txt = document.getElementById('mailToastText');
    if (!t || !txt) return;
    txt.textContent = msg;
    t.classList.remove('is-error', 'is-success', 'is-info');
    t.classList.add('is-visible');
    if (type === 'error') t.classList.add('is-error');
    else if (type === 'success') t.classList.add('is-success');
    else t.classList.add('is-info');
    clearTimeout(toast._t);
    toast._t = setTimeout(function () { t.classList.remove('is-visible'); }, 3200);
  }
  function postJson(url, data) {
    var body = new URLSearchParams(data || {});
    body.append('csrf_token', cfg.csrf || '');
    body.append('ajax', '1');
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı.' }; });
    }).catch(function () {
      return { ok: false, error: 'Bağlantı hatası.' };
    });
  }

  /* ---------------- Klasör modalı (window.prompt/confirm yerine) ---------------- */
  var fmOverlay = document.getElementById('folderModal');
  var fmTitle = document.getElementById('fmTitle');
  var fmDesc = document.getElementById('fmDesc');
  var fmLabel = document.getElementById('fmLabel');
  var fmInput = document.getElementById('fmInput');
  var fmField = document.getElementById('fmField');
  var fmError = document.getElementById('fmError');
  var fmConfirm = document.getElementById('fmConfirm');
  var fmCancel = document.getElementById('fmCancel');
  var fmClose = document.getElementById('fmClose');
  var fmResolve = null;

  function closeFolderModal(value) {
    if (!fmOverlay) return;
    fmOverlay.classList.remove('is-open');
    document.body.classList.remove('modal-open');
    if (fmResolve) { var r = fmResolve; fmResolve = null; r(value); }
  }
  function openFolderModal(opts) {
    return new Promise(function (resolve) {
      if (!fmOverlay) { resolve(opts.confirmOnly ? (window.confirm(opts.desc || '') ? '' : null) : window.prompt(opts.label || '')); return; }
      fmResolve = resolve;
      fmTitle.innerHTML = '';
      fmTitle.appendChild(icon(opts.icon || 'bi-folder2'));
      fmTitle.appendChild(document.createTextNode(' ' + (opts.title || 'Klasör')));
      fmDesc.textContent = opts.desc || '';
      fmDesc.hidden = !opts.desc;
      fmField.hidden = !!opts.confirmOnly;
      fmLabel.textContent = opts.label || 'Klasör adı';
      fmInput.value = opts.value || '';
      fmConfirm.textContent = opts.confirmText || 'Kaydet';
      fmConfirm.className = 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary');
      fmError.hidden = true;
      fmError.textContent = '';
      fmOverlay.classList.add('is-open');
      document.body.classList.add('modal-open');
      setTimeout(function () { if (!opts.confirmOnly) { fmInput.focus(); fmInput.select(); } else fmConfirm.focus(); }, 30);
    });
  }
  window.mailFolderModal = openFolderModal;
  function showFolderError(msg) {
    if (!fmError) { toast(msg, 'error'); return; }
    fmError.textContent = msg;
    fmError.hidden = false;
    fmInput.focus();
  }
  if (fmOverlay) {
    fmCancel.addEventListener('click', function () { closeFolderModal(null); });
    fmClose.addEventListener('click', function () { closeFolderModal(null); });
    fmOverlay.addEventListener('click', function (ev) { if (ev.target === fmOverlay) closeFolderModal(null); });
    fmConfirm.addEventListener('click', function () {
      if (fmField.hidden) { closeFolderModal(''); return; }
      var v = (fmInput.value || '').trim().replace(/\s+/g, ' ');
      if (!v) { showFolderError('Klasör adı boş olamaz.'); return; }
      if (v.length > 60) { showFolderError('Klasör adı en fazla 60 karakter olabilir.'); return; }
      closeFolderModal(v);
    });
    fmInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); fmConfirm.click(); }
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && fmOverlay.classList.contains('is-open')) { ev.preventDefault(); closeFolderModal(null); }
    });
  }

  if (!app || !cfg) {
    /* Compose iframe tarafı: sadece küçültme ve sürükle-bırak aşağıda ele alınır. */
    initCompose();
    return;
  }

  /* ---------------- Kısayol paneli ---------------- */
  var scOverlay = document.getElementById('shortcutOverlay');
  var btnShortcuts = document.getElementById('btnShortcuts');
  function openShortcuts() {
    if (!scOverlay) return;
    scOverlay.classList.add('is-open');
    document.body.classList.add('modal-open');
    var ok = document.getElementById('shortcutOk');
    if (ok) ok.focus();
  }
  function closeShortcuts() {
    if (!scOverlay) return;
    scOverlay.classList.remove('is-open');
    document.body.classList.remove('modal-open');
  }
  if (scOverlay) {
    if (btnShortcuts) btnShortcuts.addEventListener('click', openShortcuts);
    var scClose = document.getElementById('shortcutClose');
    var scOk = document.getElementById('shortcutOk');
    if (scClose) scClose.addEventListener('click', closeShortcuts);
    if (scOk) scOk.addEventListener('click', closeShortcuts);
    scOverlay.addEventListener('click', function (ev) { if (ev.target === scOverlay) closeShortcuts(); });
  }

  /* ---------------- Mobil araç çubuğu "..." menüsü ---------------- */
  var moreBtn = document.getElementById('btnToolbarMore');
  var moreMenu = document.getElementById('toolbarMoreMenu');
  function closeMoreMenu() {
    if (!moreBtn || !moreMenu) return;
    moreMenu.hidden = true;
    moreBtn.setAttribute('aria-expanded', 'false');
    moreBtn.classList.remove('is-open');
  }
  if (moreBtn && moreMenu) {
    moreBtn.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var open = moreMenu.hidden;
      moreMenu.hidden = !open;
      moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      moreBtn.classList.toggle('is-open', open);
    });
    moreMenu.addEventListener('click', function (ev) {
      var item = ev.target.closest('[data-more]');
      if (!item) return;
      ev.preventDefault();
      var map = { reply: 'btnReply', replyall: 'btnReplyAll', forward: 'btnForward', delete: 'btnDelete', undo: 'btnUndo', sync: 'btnSync', advanced: 'btnAdvancedSearch' };
      var act = item.getAttribute('data-more');
      closeMoreMenu();
      if (act === 'shortcuts') { openShortcuts(); return; }
      var target = document.getElementById(map[act]);
      if (target && !target.disabled) target.click();
      else if (target && target.disabled) toast('Önce bir mail seçin.', 'info');
    });
    document.addEventListener('click', function (ev) {
      if (!ev.target.closest('.toolbar-more-menu') && !ev.target.closest('#btnToolbarMore')) closeMoreMenu();
    });
  }

  /* ---------------- Satır hızlı işlemleri ---------------- */
  var list = document.getElementById('mailList');
  var moveMenu = null;
  function removeRow(row) {
    if (!row) return;
    var thread = row.closest('.mail-thread');
    if (thread && thread.querySelectorAll('.mail-row').length <= 1) thread.remove();
    else row.remove();
  }
  function closeRowMoveMenu() {
    if (moveMenu && moveMenu.parentNode) moveMenu.parentNode.removeChild(moveMenu);
    moveMenu = null;
  }
  function buildRowMoveMenu(anchor, id) {
    closeRowMoveMenu();
    var menu = document.createElement('div');
    menu.className = 'mr-move-menu';
    menu.setAttribute('role', 'menu');
    menu.setAttribute('aria-label', 'Maili taşı');
    var head = document.createElement('div');
    head.className = 'mr-move-head';
    head.textContent = 'Klasöre taşı';
    menu.appendChild(head);
    var options = [{ v: '', label: 'Gelen Kutusu' }];
    var bulkSel = document.getElementById('bulkMoveSelect');
    if (bulkSel) {
      Array.prototype.forEach.call(bulkSel.options, function (o) {
        if (o.value && o.value !== '__inbox') options.push({ v: o.value, label: o.textContent });
      });
    }
    options.forEach(function (o) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'mr-move-item';
      b.setAttribute('role', 'menuitem');
      b.dataset.moveTarget = o.v;
      b.appendChild(icon(o.v ? 'bi-folder2' : 'bi-inbox'));
      b.appendChild(document.createTextNode(' ' + o.label));
      menu.appendChild(b);
    });
    document.body.appendChild(menu);
    var r = anchor.getBoundingClientRect();
    var top = r.bottom + window.scrollY + 4;
    var left = Math.min(r.left + window.scrollX, window.innerWidth - 220);
    if (r.bottom + 260 > window.innerHeight) top = r.top + window.scrollY - 8 - menu.offsetHeight;
    menu.style.top = Math.max(8, top) + 'px';
    menu.style.left = Math.max(8, left) + 'px';
    moveMenu = menu;
    menu.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-move-target]');
      if (!b) return;
      closeRowMoveMenu();
      postJson(cfg.urls.action, { action: 'move_message', message_id: String(id), target_folder: b.getAttribute('data-move-target') })
        .then(function (d) {
          if (d.csrf_token) cfg.csrf = d.csrf_token;
          if (!d.ok) { toast(d.error || 'Mail taşınamadı.', 'error'); return; }
          toast(d.message || 'Mail taşındı.', 'success');
          removeRow(list.querySelector('.mail-row[data-id="' + id + '"]'));
        });
    });
  }
  if (list) {
    list.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-quick]');
      if (!btn) return;
      ev.preventDefault();
      ev.stopPropagation();
      var act = btn.getAttribute('data-quick');
      var id = Number(btn.getAttribute('data-id')) || 0;
      if (!id) return;
      var row = btn.closest('.mail-row');
      if (act === 'move') { buildRowMoveMenu(btn, id); return; }
      if (act === 'delete') {
        openFolderModal({ title: 'Maili Sil', desc: 'Mail çöp kutusuna taşınsın mı?', confirmOnly: true, confirmText: 'Sil', danger: true, icon: 'bi-trash3' }).then(function (res) {
          if (res === null) return;
          postJson(cfg.urls.action, { action: 'delete', message_id: String(id) }).then(function (d) {
            if (d.csrf_token) cfg.csrf = d.csrf_token;
            if (!d.ok) { toast(d.error || 'Mail silinemedi.', 'error'); return; }
            toast(d.message || 'Mail çöp kutusuna taşındı.', 'success');
            removeRow(row);
          }).catch(function () { toast('Mail silinemedi.', 'error'); });
        });
        return;
      }
      if (act === 'star') {
        postJson(cfg.urls.action, { action: 'star', message_id: String(id) }).then(function (d) {
          if (d.csrf_token) cfg.csrf = d.csrf_token;
          if (!d.ok) { toast(d.error || 'Yıldız değiştirilemedi.', 'error'); return; }
          var starred = !!d.is_starred;
          row.classList.toggle('is-starred', starred);
          btn.classList.toggle('is-on', starred);
          btn.setAttribute('aria-pressed', starred ? 'true' : 'false');
          [btn.querySelector('i'), row.querySelector('.mr-flag i')].forEach(function (ic) {
            if (ic) ic.className = starred ? 'bi bi-star-fill' : 'bi bi-star';
          });
        });
        return;
      }
      if (act === 'read') {
        var makeUnread = btn.getAttribute('data-read') === '1';
        postJson(cfg.urls.action, { action: makeUnread ? 'mark_unread' : 'mark_read', message_id: String(id) }).then(function (d) {
          if (d.csrf_token) cfg.csrf = d.csrf_token;
          if (!d.ok) { toast(d.error || 'İşaretlenemedi.', 'error'); return; }
          row.classList.toggle('is-unread', makeUnread);
          btn.setAttribute('data-read', makeUnread ? '0' : '1');
          var lbl = makeUnread ? 'Okundu işaretle' : 'Okunmadı işaretle';
          btn.setAttribute('title', lbl);
          btn.setAttribute('aria-label', lbl);
          var ic = btn.querySelector('i');
          if (ic) ic.className = makeUnread ? 'bi bi-envelope-open' : 'bi bi-envelope';
          toast(d.message || 'Güncellendi.', 'info');
        });
      }
    });
    document.addEventListener('click', function (ev) {
      if (moveMenu && !ev.target.closest('.mr-move-menu') && !ev.target.closest('[data-quick="move"]')) closeRowMoveMenu();
    });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeRowMoveMenu(); });
  }

  /* ---------------- Arama kapsamı (masaüstü select + mobil düğme) ---------------- */
  function applyScope(value) {
    document.cookie = 'mail_search_scope=' + (value === 'all' ? 'all' : 'folder') + '; path=/; max-age=31536000; SameSite=Lax';
    var q = document.getElementById('mailSearch');
    var url = new URL(window.location.href);
    if (value === 'all') url.searchParams.set('scope', 'all'); else url.searchParams.delete('scope');
    url.searchParams.delete('page');
    if (q && (q.value || '').trim()) url.searchParams.set('q', q.value.trim());
    window.location.href = url.toString();
  }
  var scopeSel = document.getElementById('searchScope');
  if (scopeSel) scopeSel.addEventListener('change', function () { applyScope(scopeSel.value); });
  var scopeBtn = document.getElementById('btnScopeToggle');
  if (scopeBtn) scopeBtn.addEventListener('click', function () {
    applyScope(scopeBtn.getAttribute('data-scope') === 'all' ? 'folder' : 'all');
  });

  /* ---------------- Sonsuz kaydırma ---------------- */
  var sentinel = document.getElementById('mailListSentinel');
  var loading = false;
  function loadMore() {
    if (!list || !sentinel || loading) return;
    if (list.getAttribute('data-has-more') !== '1') return;
    var next = parseInt(list.getAttribute('data-next-page') || '0', 10);
    if (!next || next < 1) return;
    loading = true;
    var sp = sentinel.querySelector('.mls-spinner');
    var txt = sentinel.querySelector('.mls-text');
    if (sp) sp.hidden = false;
    if (txt) txt.textContent = 'Yükleniyor...';
    var url = new URL(window.location.href);
    url.searchParams.set('ajax', '1');
    url.searchParams.set('page', String(next));
    fetch(url.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error('bad');
        if (d.html) list.insertAdjacentHTML('beforeend', d.html);
        list.setAttribute('data-loaded-page', String(next));
        list.setAttribute('data-next-page', d.hasMore ? String(d.nextPage) : '0');
        list.setAttribute('data-has-more', d.hasMore ? '1' : '0');
        if (txt) txt.textContent = d.hasMore ? 'Daha fazla mail için kaydırın' : 'Tüm mailler yüklendi';
        if (window.applyMailThreads) window.applyMailThreads();
      })
      .catch(function () {
        if (txt) txt.textContent = 'Yüklenemedi. Tekrar denemek için kaydırın.';
      })
      .finally(function () { loading = false; if (sp) sp.hidden = true; });
  }
  if (sentinel && list) {
    /* Parça yükleme yalnızca listenin sonuna yaklaşınca tetiklenir. */
    var onListScroll = function () {
      if (list.scrollTop + list.clientHeight >= list.scrollHeight - 280) loadMore();
    };
    list.addEventListener('scroll', onListScroll, { passive: true });
    sentinel.addEventListener('click', loadMore);
  }

  /* ---------------- Compose küçültme (parent tarafı) ---------------- */
  var composeOverlay = document.getElementById('composeOverlay');
  function setComposeMinimized(min) {
    if (!composeOverlay) return;
    composeOverlay.classList.toggle('is-minimized', !!min);
    var f = document.getElementById('composeFrame');
    if (f && f.contentWindow) {
      try { f.contentWindow.postMessage(min ? 'mail-compose-min-state:1' : 'mail-compose-min-state:0', '*'); } catch (err) {}
    }
  }
  window.addEventListener('message', function (ev) {
    if (ev.data === 'mail-compose-toggle-min') {
      setComposeMinimized(!(composeOverlay && composeOverlay.classList.contains('is-minimized')));
    }
  });

  /* ---------------- Klavye kısayolları (yazma alanlarında değil) ---------------- */
  function isTyping(ev) {
    var t = ev.target;
    if (!t) return false;
    var tag = (t.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || t.isContentEditable;
  }
  function rowsVisible() {
    return list ? Array.prototype.slice.call(list.querySelectorAll('.mail-row:not(.is-child)')) : [];
  }
  document.addEventListener('keydown', function (ev) {
    if (isTyping(ev)) return;
    if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
    var k = ev.key;
    if (k === '?') { ev.preventDefault(); if (scOverlay && scOverlay.classList.contains('is-open')) closeShortcuts(); else openShortcuts(); return; }
    if (scOverlay && scOverlay.classList.contains('is-open')) { if (k === 'Escape') closeShortcuts(); return; }
    if (fmOverlay && fmOverlay.classList.contains('is-open')) return;
    if (composeOverlay && composeOverlay.classList.contains('is-open')) return;
    var selectedEl = document.querySelector('.mail-row.is-selected') || document.querySelector('.mail-row:focus');
    var id = selectedEl ? Number(selectedEl.dataset.id) : 0;
    if (k === '/') {
      ev.preventDefault();
      var s = document.getElementById('mailSearch');
      if (s) { s.focus(); s.select(); }
      return;
    }
    if (k === 'j' || k === 'k' || k === 'ArrowDown' || k === 'ArrowUp') {
      var rows = rowsVisible();
      if (!rows.length) return;
      ev.preventDefault();
      var cur = rows.findIndex(function (r) { return Number(r.dataset.id) === id; });
      var n = (k === 'j' || k === 'ArrowDown') ? cur + 1 : cur - 1;
      if (n < 0) n = 0;
      if (n >= rows.length) n = rows.length - 1;
      if (cur === -1) n = 0;
      var target = rows[n];
      if (target) { target.focus(); target.click(); target.scrollIntoView({ block: 'nearest' }); }
      return;
    }
    if (!id) return;
    if (k === 's') {
      ev.preventDefault();
      var starBtn = document.querySelector('.mail-row[data-id="' + id + '"] [data-quick="star"]');
      if (starBtn) starBtn.click();
    } else if (k === 'e') {
      ev.preventDefault();
      var readBtn = document.querySelector('.mail-row[data-id="' + id + '"] [data-quick="read"]');
      if (readBtn) readBtn.click();
    }
  });

  /* ---------------- Compose iframe: küçültme ve sürükle-bırak ---------------- */
  function initCompose() {
    var formEl = document.getElementById('emailComposeForm');
    var modal = document.getElementById('mailComposeApp');
    if (!formEl) return;
    var minBtn = document.getElementById('composeMinimize');
    if (minBtn) {
      minBtn.addEventListener('click', function () {
        window.parent.postMessage('mail-compose-toggle-min', '*');
      });
      window.addEventListener('message', function (ev) {
        if (typeof ev.data === 'string' && ev.data.indexOf('mail-compose-min-state:') === 0) {
          var min = ev.data.slice(-1) === '1';
          minBtn.title = min ? 'Büyüt' : 'Küçült';
          minBtn.setAttribute('aria-label', min ? 'Büyüt' : 'Küçült');
          var ic = minBtn.querySelector('i');
          if (ic) ic.className = min ? 'bi bi-arrows-fullscreen' : 'bi bi-arrows-angle-contract';
        }
      });
    }

    var fileInput = document.getElementById('composeAttachments');
    var dropHint = document.getElementById('composeDropHint');
    var errBox = document.getElementById('composeDropError');
    var MAX_FILE = 5 * 1024 * 1024;
    var MAX_TOTAL = 15 * 1024 * 1024;
    var BLOCKED = ['exe', 'bat', 'cmd', 'com', 'scr', 'msi', 'jar', 'vbs', 'js', 'ps1', 'sh'];
    if (!fileInput) return;
    var pendingFiles = [];
    var dragDepth = 0;

    function fileError(msg) {
      if (errBox) { errBox.textContent = msg; errBox.hidden = false; }
      toast(msg, 'error');
    }
    function addFiles(files) {
      var picked = Array.prototype.slice.call(files || []);
      if (!picked.length) return;
      var total = 0;
      Array.prototype.forEach.call(fileInput.files || [], function (f) { total += f.size; });
      pendingFiles.forEach(function (f) { total += f.size; });
      var accepted = [];
      for (var i = 0; i < picked.length; i++) {
        var f = picked[i];
        var ext = (f.name.split('.').pop() || '').toLowerCase();
        if (BLOCKED.indexOf(ext) !== -1) { fileError('"' + f.name + '" güvenlik nedeniyle eklenemez (.' + ext + ').'); continue; }
        if (f.size > MAX_FILE) { fileError('"' + f.name + '" 5 MB sınırını aşıyor (' + (f.size / 1048576).toFixed(1) + ' MB).'); continue; }
        if (total + f.size > MAX_TOTAL) { fileError('Toplam ek boyutu 15 MB sınırını aşıyor.'); continue; }
        total += f.size;
        accepted.push(f);
      }
      if (!accepted.length) return;
      pendingFiles = pendingFiles.concat(accepted);
      try {
        var dt = new DataTransfer();
        pendingFiles.forEach(function (f) { dt.items.add(f); });
        fileInput.files = dt.files;
      } catch (e) {}
      if (errBox) errBox.hidden = true;
      var names = document.getElementById('composeFileNames');
      if (names) {
        names.textContent = pendingFiles.map(function (f) { return f.name; }).join(', ');
      }
      toast(accepted.length + ' dosya eklendi.', 'success');
      if (window.syncComposeAttachments) window.syncComposeAttachments();
    }
    if (modal) {
      ['dragenter', 'dragover'].forEach(function (type) {
        modal.addEventListener(type, function (ev) {
          if (!ev.dataTransfer || Array.prototype.indexOf.call(ev.dataTransfer.types, 'Files') === -1) return;
          ev.preventDefault();
          ev.stopPropagation();
          if (type === 'dragenter') dragDepth++;
          modal.classList.add('is-dragover');
          if (dropHint) dropHint.hidden = false;
        });
      });
      modal.addEventListener('dragleave', function (ev) {
        if (!ev.dataTransfer) return;
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) { modal.classList.remove('is-dragover'); if (dropHint) dropHint.hidden = true; }
      });
      modal.addEventListener('drop', function (ev) {
        if (!ev.dataTransfer) return;
        ev.preventDefault();
        ev.stopPropagation();
        dragDepth = 0;
        modal.classList.remove('is-dragover');
        if (dropHint) dropHint.hidden = true;
        addFiles(ev.dataTransfer.files);
      });
    }
  }

})();

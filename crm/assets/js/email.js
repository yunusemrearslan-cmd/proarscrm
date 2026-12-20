/* ============================================================
   Proars CRM — E-posta modülü (Outlook tarzı istemci)
   Okuma bölmesi, ekler, modül bağlama, ek→modül, kopyalı silme,
   senkron, otomatik taslak kaydı, kısayollar.
   ============================================================ */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function fmtSize(n) {
    n = Number(n || 0);
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(0) + ' KB';
    return (n / 1048576).toFixed(1) + ' MB';
  }
  function fmtDate(v) {
    if (!v) return '—';
    var d = new Date(String(v).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(v);
    var p = function (x) { return (x < 10 ? '0' : '') + x; };
    var hm = p(d.getHours()) + ':' + p(d.getMinutes());
    var sameDay = function (a, b) { return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate(); };
    var today = new Date();
    if (sameDay(d, today)) return 'Bugün ' + hm;
    var yest = new Date(today.getFullYear(), today.getMonth(), today.getDate() - 1);
    if (sameDay(d, yest)) return 'Dün ' + hm;
    return p(d.getDate()) + '.' + p(d.getMonth() + 1) + '.' + d.getFullYear();
  }

  /* ---------- Eski view.php bağlantı seçici (korunur) ---------- */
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

  /* ---------- Compose: gönder/taslak + otomatik taslak kaydı ---------- */
  var composeForm = document.getElementById('emailComposeForm');
  var composeApp = document.getElementById('mailComposeApp');
  if (composeForm) {
    var getActionValue = function (ev) {
      var submitter = ev.submitter || document.activeElement;
      return submitter && submitter.name === 'submit_action' ? submitter.value : 'send';
    };
    composeForm.addEventListener('submit', function (ev) {
      var to = document.getElementById('composeTo');
      var action = document.getElementById('composeAction');
      var value = getActionValue(ev);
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

    // Ctrl+Enter ile gönder
    composeForm.addEventListener('keydown', function (ev) {
      if ((ev.ctrlKey || ev.metaKey) && ev.key === 'Enter') {
        ev.preventDefault();
        var sendBtn = document.getElementById('composeSendBtn');
        if (sendBtn) sendBtn.click();
      }
    });

    // Mevcut taslak eklerini kaldırma
    var existingAtts = document.getElementById('composeExistingAtts');
    var removedAtts = document.getElementById('composeRemovedAtts');
    if (existingAtts && removedAtts) {
      existingAtts.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-remove-att]');
        if (!btn) return;
        ev.preventDefault();
        var chip = btn.closest('[data-existing-att]');
        var id = btn.getAttribute('data-remove-att');
        if (!chip || !id) return;
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'remove_attachment[]';
        hidden.value = id;
        removedAtts.appendChild(hidden);
        chip.remove();
      });
    }

    // Dosya seçimi göstergesi
    var fileInput = document.getElementById('composeAttachments');
    var fileNames = document.getElementById('composeFileNames');
    if (fileInput && fileNames) {
      fileInput.addEventListener('change', function () {
        var names = [];
        for (var i = 0; i < fileInput.files.length; i++) names.push(fileInput.files[i].name);
        fileNames.textContent = names.length ? names.join(', ') : '';
      });
    }

    if (composeApp) {
      var note = document.getElementById('autosaveNote');
      var draftIdInput = document.getElementById('composeDraftId');
      var autoTimer = null;
      var lastSaved = '';
      var autoBusy = false;

      var collectDraft = function () {
        var fd = new FormData();
        var csrf = composeForm.querySelector('input[name="csrf_token"]');
        fd.append('csrf_token', csrf ? csrf.value : '');
        fd.append('autosave', '1');
        ['account_id', 'draft_id', 'source_id', 'to', 'cc', 'bcc', 'subject', 'body'].forEach(function (name) {
          var el = composeForm.querySelector('[name="' + name + '"]');
          fd.append(name, el ? el.value : '');
        });
        // Include selected file attachments so they are sent during autosave
        var fileInput = composeForm.querySelector('input[name="attachments[]"]');
        if (fileInput && fileInput.files) {
          Array.prototype.forEach.call(fileInput.files, function (f) {
            fd.append('attachments[]', f);
          });
        }
        if (composeApp.dataset.embed === '1') fd.append('embed', '1');
        return fd;
      };

      var autosave = function () {
        if (autoBusy) return;
        var to = document.getElementById('composeTo');
        var subj = document.getElementById('composeSubject');
        var body = document.getElementById('composeBody');
        if (!(to.value || '').trim() && !(subj.value || '').trim() && !(body.value || '').trim()) return;
        autoBusy = true;
        if (note) note.innerHTML = '<i class="bi bi-cloud-arrow-up"></i> Taslak kaydediliyor...';
        var url = composeApp.dataset.autosaveUrl + (composeApp.dataset.autosaveUrl.indexOf('?') === -1 ? '?embed=1' : '&embed=1');
        fetch(url, { method: 'POST', body: collectDraft(), credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            autoBusy = false;
            if (d && d.ok && d.draft_id) {
              draftIdInput.value = d.draft_id;
              composeApp.dataset.draftId = String(d.draft_id);
              lastSaved = d.saved_at || '';
              if (note) note.innerHTML = '<i class="bi bi-check2-circle"></i> Taslak otomatik kaydedildi' + (lastSaved ? ' · ' + esc(lastSaved) : '');
            } else if (note) {
              note.innerHTML = '<i class="bi bi-exclamation-triangle"></i> ' + esc((d && d.error) || 'Taslak kaydedilemedi');
            }
          })
          .catch(function () {
            autoBusy = false;
            if (note) note.innerHTML = '<i class="bi bi-exclamation-triangle"></i> Taslak kaydedilemedi';
          });
      };

      composeForm.addEventListener('input', function (ev) {
        if (ev.target && ev.target.type === 'file') return;
        clearTimeout(autoTimer);
        autoTimer = setTimeout(autosave, 1800);
      });
    }
  }

  /* ---------- Outlook tarzı ana istemci ---------- */
  var app = document.getElementById('mailApp');
  if (!app) return;
  var cfgEl = document.getElementById('mailConfig');
  if (!cfgEl) return;
  var cfg = JSON.parse(cfgEl.textContent);

  var state = {
    csrf: cfg.csrf,
    selected: 0,
    payload: null,
    lastDeleted: 0,
    syncing: false,
    pendingDelete: false
  };

  var shell = document.getElementById('mailShell');
  var list = document.getElementById('mailList');
  var readEmpty = document.getElementById('readEmpty');
  var syncState = document.getElementById('syncState');
  var syncText = document.getElementById('syncText');
  var toast = document.getElementById('mailToast');
  var toastText = document.getElementById('mailToastText');
  var toastTimer = null;
  var printBtn = document.getElementById('rdPrint');

  /* Yazdırma: yalnızca mail başlığı ve gövdesi yazdırılır. */
  function printMessage() {
    var p = state.payload;
    if (!p) return;
    var m = p.message;
    var body = document.getElementById('rdBody');
    var frame = document.createElement('iframe');
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
    document.body.appendChild(frame);
    var doc = frame.contentWindow.document;
    var css = 'body{font-family:Arial,Helvetica,sans-serif;color:#0f172a;font-size:13px;line-height:1.55;margin:14mm;}' +
      'h1{font-size:17px;margin:0 0 8px;} .pmeta{font-size:12px;color:#475569;margin:0 0 4px;}' +
      '.pbody{margin-top:14px;} .pbody img{max-width:100%;height:auto;} .pbody table{max-width:100%;}' +
      '.att-list{font-size:12px;color:#334155;margin-top:10px;} .att-list b{display:block;margin-bottom:3px;}' +
      '@page{margin:14mm;}';
    var atts = (p.attachments || []).map(function (a) { return esc(a.filename); }).join(', ');
    var html = '<!doctype html><html lang="tr"><head><meta charset="utf-8"><title>' + esc(m.subject || 'Mail') + '</title><style>' + css + '</style></head><body>' +
      '<h1>' + esc(m.subject || '(konu yok)') + '</h1>' +
      '<div class="pmeta">Kimden: ' + esc(m.from_name ? (m.from_name + ' <' + m.from_email + '>') : m.from_email) + '</div>' +
      '<div class="pmeta">Kime: ' + esc(m.to_emails || '—') + (m.cc_emails ? ' · Cc: ' + esc(m.cc_emails) : '') + '</div>' +
      '<div class="pmeta">Tarih: ' + esc(m.date || '—') + '</div>' +
      '<div class="pbody">' + (body ? body.innerHTML : '') + '</div>' +
      (atts ? '<div class="att-list"><b>Ekler</b>' + atts + '</div>' : '') +
      '</body></html>';
    doc.open();
    doc.write(html);
    doc.close();
    setTimeout(function () {
      try {
        frame.contentWindow.focus();
        frame.contentWindow.print();
      } catch (e) {}
      setTimeout(function () { frame.remove(); }, 1500);
    }, 200);
  }
  if (printBtn) {
    printBtn.disabled = true;
    printBtn.addEventListener('click', printMessage);
  }

  function showToast(msg, kind) {
    if (!toast || !toastText) return;
    toast.className = 'mp-toast is-open' + (kind === 'error' ? ' is-error' : (kind === 'info' ? ' is-info' : ''));
    toast.querySelector('i').className = kind === 'error' ? 'bi bi-exclamation-triangle-fill' : (kind === 'info' ? 'bi bi-info-circle-fill' : 'bi bi-check-circle-fill');
    toastText.textContent = msg;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toast.classList.remove('is-open'); }, 4500);
  }
  function setBusy(btn, on) {
    if (!btn) return;
    btn.disabled = !!on;
  }
  function rowEl(id) {
    return list ? list.querySelector('.mail-row[data-id="' + id + '"]') : null;
  }
  function selectedRow() {
    return state.selected ? rowEl(state.selected) : null;
  }
  function enableSelectionTools(on) {
    ['btnReply', 'btnReplyAll', 'btnForward', 'btnDelete', 'rdStar', 'rdUnread', 'rdDelete', 'rdMove'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.disabled = !on;
    });
  }
  function updateDeleteLabels(folder) {
    var isTrash = folder === 'trash';
    var bl = document.getElementById('btnDeleteLabel');
    var rl = document.getElementById('rdDeleteLabel');
    if (bl) bl.textContent = isTrash ? 'Kalıcı Sil' : 'Sil';
    if (rl) rl.textContent = isTrash ? 'Kalıcı Sil' : 'Sil';
    var rdRestore = document.getElementById('rdRestore');
    if (rdRestore) rdRestore.style.display = isTrash ? 'inline-flex' : 'none';
  }

  function postForm(url, data) {
    var body = new URLSearchParams();
    body.set('csrf_token', state.csrf);
    body.set('ajax', '1');
    Object.keys(data || {}).forEach(function (k) {
      if (data[k] === undefined || data[k] === null) return;
      if (Array.isArray(data[k])) {
        data[k].forEach(function (v) { body.append(k + '[]', v); });
      } else {
        body.set(k, data[k]);
      }
    });
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString()
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı (' + r.status + ').' }; });
    }).then(function (d) {
      if (d && d.csrf_token) state.csrf = d.csrf_token;
      return d || { ok: false, error: 'Boş yanıt.' };
    }).catch(function () {
      return { ok: false, error: 'Bağlantı hatası. Lütfen tekrar deneyin.' };
    });
  }

  /* ----- Okuma bölmesi: özel klasöre taşı menüsü + klasör işlemleri ----- */
  var rdMoveWrap = document.getElementById('rdMoveWrap');
  var rdMove = document.getElementById('rdMove');
  var rdMoveMenu = document.getElementById('rdMoveMenu');
  function closeMoveMenu() {
    if (!rdMoveWrap) return;
    rdMoveWrap.classList.remove('is-open');
    if (rdMove) {
      rdMove.classList.remove('is-open');
      rdMove.setAttribute('aria-expanded', 'false');
    }
  }
  function updateMoveMenuCurrent(customFolder) {
    if (!rdMoveMenu) return;
    rdMoveMenu.querySelectorAll('[data-move-folder]').forEach(function (btn) {
      var target = btn.dataset.moveFolder || '';
      var current = customFolder ? target === customFolder : (target === '' && cfg.folder === 'inbox');
      btn.classList.toggle('is-current', current);
    });
  }
  var renameCustomFolder = function (oldName) {
    if (!oldName) return;
    var ask = window.mailFolderModal ? window.mailFolderModal({ title: 'Klasörü Yeniden Adlandır', desc: '"' + oldName + '" için yeni ad', label: 'Yeni klasör adı', value: oldName, confirmText: 'Kaydet' }) : Promise.resolve(window.prompt('Klasörün yeni adı (en fazla 60 karakter):', oldName));
    ask.then(function (nn) {
    if (nn === null) return;
    nn = String(nn).trim().replace(/\s+/g, ' ');
    if (!nn || nn === oldName) return;
    postForm(cfg.urls.action, { action: 'folder_rename', old_name: oldName, new_name: nn }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Klasör adı değiştirilemedi.', 'error'); return; }
      showToast(d.message || 'Klasör yeniden adlandırıldı.', 'success');
      var newName = d.folder || nn;
      if (cfg.cf && cfg.cf === oldName) {
        location.href = cfg.urls.index + '?cf=' + encodeURIComponent(newName) + (cfg.accountId ? '&account=' + encodeURIComponent(cfg.accountId) : '');
      } else {
        setTimeout(function () { location.reload(); }, 450);
      }
    });
    });
  };
  var deleteCustomFolder = function (oldName) {
    if (!oldName) return;
    var ask = window.mailFolderModal ? window.mailFolderModal({ title: 'Klasörü Sil', desc: '"' + oldName + '" klasörü silinsin mi? İçindeki mailler Gelen Kutusu\'na döner.', confirmOnly: true, confirmText: 'Sil', danger: true, icon: 'bi-trash3' }) : Promise.resolve(window.confirm('"' + oldName + '" klasörü silinsin mi?'));
    ask.then(function (res) {
    if (res === null) return;
    postForm(cfg.urls.action, { action: 'folder_delete', name: oldName }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Klasör silinemedi.', 'error'); return; }
      showToast(d.message || 'Klasör silindi.', 'success');
      if (cfg.cf && cfg.cf === oldName) {
        setTimeout(function () { location.href = cfg.urls.index + (cfg.accountId ? '?account=' + encodeURIComponent(cfg.accountId) : ''); }, 450);
      } else {
        setTimeout(function () { location.reload(); }, 450);
      }
    });
    });
  };
  var moveSelectedMessage = function (target) {
    if (!state.selected) return;
    var id = state.selected;
    target = target || '';
    var currentCf = (state.payload && state.payload.message && state.payload.message.custom_folder) || '';
    if (target === currentCf) {
      showToast(target ? 'Mail zaten bu klasörde.' : 'Mail zaten Gelen Kutusu\'nda.', 'info');
      closeMoveMenu();
      return;
    }
    postForm(cfg.urls.action, { action: 'move_message', message_id: id, target_folder: target }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Mail taşınamadı.', 'error'); return; }
      showToast(d.message || 'Mail taşındı.', 'success');
      closeMoveMenu();
      if (window.proarsMailNotify) window.proarsMailNotify.refresh();
      setTimeout(function () { location.reload(); }, 700);
    });
  };
  var createFolderAndMove = function () {
    var ask = window.mailFolderModal ? window.mailFolderModal({ title: 'Yeni Klasör', label: 'Klasör adı', confirmText: 'Oluştur', icon: 'bi-folder-plus' }) : Promise.resolve(window.prompt('Yeni klasör adı (en fazla 60 karakter):'));
    ask.then(function (name) {
    if (name === null) return;
    name = String(name).trim().replace(/\s+/g, ' ');
    if (!name) return;
    var msgId = state.selected;
    postForm(cfg.urls.action, { action: 'folder_add', name: name }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Klasör oluşturulamadı.', 'error'); return; }
      var newName = d.folder || name;
      if (!msgId) {
        location.href = cfg.urls.index + '?cf=' + encodeURIComponent(newName) + (cfg.accountId ? '&account=' + encodeURIComponent(cfg.accountId) : '');
        return;
      }
      postForm(cfg.urls.action, { action: 'move_message', message_id: msgId, target_folder: newName }).then(function (m) {
        if (!m.ok) {
          showToast(m.error || 'Klasör oluşturuldu ancak mail taşınamadı.', 'error');
          setTimeout(function () { location.reload(); }, 800);
          return;
        }
        showToast(m.message || 'Mail taşındı.', 'success');
        closeMoveMenu();
        setTimeout(function () { location.reload(); }, 700);
      });
    });
    });
  };
  if (rdMoveWrap && rdMove && rdMoveMenu) {
    rdMove.addEventListener('click', function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      if (rdMove.disabled) return;
      var open = !rdMoveWrap.classList.contains('is-open');
      rdMoveWrap.classList.toggle('is-open', open);
      rdMove.classList.toggle('is-open', open);
      rdMove.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    rdMoveMenu.addEventListener('click', function (ev) {
      var newBtn = ev.target.closest('#rdMoveNewFolder');
      if (newBtn) {
        ev.preventDefault();
        closeMoveMenu();
        createFolderAndMove();
        return;
      }
      var manageBtn = ev.target.closest('[data-cf-action]');
      if (manageBtn) {
        ev.preventDefault();
        ev.stopPropagation();
        var act = manageBtn.dataset.cfAction;
        var oldName = manageBtn.dataset.folder || '';
        closeMoveMenu();
        if (act === 'rename') renameCustomFolder(oldName);
        else if (act === 'delete') deleteCustomFolder(oldName);
        return;
      }
      var item = ev.target.closest('[data-move-folder]');
      if (item) {
        ev.preventDefault();
        moveSelectedMessage(item.dataset.moveFolder || '');
      }
    });
    document.addEventListener('click', function (ev) {
      if (!rdMoveWrap.classList.contains('is-open')) return;
      if (rdMoveWrap.contains(ev.target)) return;
      closeMoveMenu();
    });
  }

  /* ----- Klasör sayaçları ----- */
  function updateSidebarCount(el, total, unread) {
    if (!el) return;
    total = Math.max(0, total);
    var hasUnread = typeof unread === 'number';
    if (hasUnread) unread = Math.max(0, unread);
    var showUnread = hasUnread && unread > 0;
    el.textContent = String(showUnread ? unread : total);
    el.classList.toggle('is-unread', showUnread);
    if (el.dataset.count !== undefined) el.dataset.count = String(total);
    if (hasUnread) el.dataset.unread = String(unread);
  }
  function adjustSidebarCount(folder, cf, totalDelta, unreadDelta) {
    if (cf) {
      var cfEls = document.querySelectorAll('[data-cf-count]');
      for (var i = 0; i < cfEls.length; i++) {
        if (cfEls[i].getAttribute('data-cf-count') === cf) {
          var cTotal = parseInt(cfEls[i].dataset.count || cfEls[i].textContent || '0', 10) + totalDelta;
          updateSidebarCount(cfEls[i], cTotal);
          break;
        }
      }
      return;
    }
    var el = document.querySelector('[data-folder-count="' + folder + '"]');
    if (!el) return;
    var total = parseInt(el.dataset.count || el.textContent || '0', 10) + totalDelta;
    if (folder === 'inbox') {
      var unread = parseInt(el.dataset.unread || '0', 10) + (unreadDelta || 0);
      updateSidebarCount(el, total, unread);
    } else {
      updateSidebarCount(el, total);
    }
  }

  /* ----- Okuma bölmesi ----- */
  function clearReading() {
    closeMoveMenu();
    state.selected = 0;
    state.payload = null;
    shell.classList.remove('has-selection');
    document.body.classList.remove('is-reading');
    var rows = list ? list.querySelectorAll('.mail-row.is-selected') : [];
    rows.forEach(function (r) { r.classList.remove('is-selected'); });
    enableSelectionTools(false);
  }

  function selectMessage(id, opts) {
    var row = rowEl(id);
    if (!row) return;
    if (row.dataset.draft === '1') {
      openCompose(row.dataset.composeUrl || (cfg.urls.compose + '?draft=' + id + '&embed=1'), true);
      return;
    }
    opts = opts || {};
    state.selected = id;
    if (list) {
      list.querySelectorAll('.mail-row.is-selected').forEach(function (r) { r.classList.remove('is-selected'); });
    }
    row.classList.add('is-selected');
    shell.classList.add('has-selection');
    document.body.classList.add('is-reading');
    closeMoveMenu();
    enableSelectionTools(true);

    fetch(cfg.urls.message + '?id=' + encodeURIComponent(id) + (opts.showImages ? '&show_images=1' : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (d) { d._status = r.status; return d; }); })
      .then(function (d) {
        if (!d || !d.ok) {
          showToast((d && d.error) || 'Mail açılamadı.', 'error');
          clearReading();
          return;
        }
        if (state.selected !== id) return;
        if (d.csrf_token) state.csrf = d.csrf_token;
        state.payload = d;
        if (window.proarsMailNotify) window.proarsMailNotify.refresh();
        if (row.classList.contains('is-unread')) {
          row.classList.remove('is-unread');
          if (cfg.folder === 'inbox' && !cfg.cf) {
            adjustSidebarCount('inbox', '', 0, -1);
          }
        }
        renderPayload(d);
      })
      .catch(function () {
        showToast('Mail yüklenemedi. Bağlantınızı kontrol edin.', 'error');
      });
  }

  function renderLinked(links) {
    var ul = document.getElementById('rdLinked');
    var cnt = document.getElementById('rdLinkCount');
    if (!ul) return;
    links = links || [];
    if (cnt) cnt.textContent = String(links.length);
    ul.innerHTML = '';
    if (!links.length) {
      ul.innerHTML = '<li style="color:#475569;font-size:13px;border:0;padding:0;">Bu mail henüz bir kayda bağlı değil.</li>';
      return;
    }
    links.forEach(function (l) {
      var li = document.createElement('li');
      var main = document.createElement('div');
      main.className = 'linked-main';
      var type = document.createElement('span');
      type.className = 'linked-type';
      type.innerHTML = '<i class="bi ' + esc(l.icon || 'bi-link-45deg') + '"></i> ' + esc(l.label || l.type);
      var a = document.createElement(l.exists ? 'a' : 'span');
      a.className = 'linked-title';
      a.textContent = (l.title || ('#' + l.id)) + (l.exists ? '' : ' (kayıt silinmiş)');
      if (l.exists && l.url) { a.href = l.url; a.target = '_blank'; a.rel = 'noopener'; }
      main.appendChild(type);
      main.appendChild(a);
      var rm = document.createElement('button');
      rm.type = 'button';
      rm.className = 'linked-remove';
      rm.title = 'Bağlantıyı kaldır';
      rm.setAttribute('aria-label', 'Bağlantıyı kaldır');
      rm.innerHTML = '<i class="bi bi-x-lg"></i>';
      rm.addEventListener('click', function () {
        postForm(cfg.urls.action, { action: 'link_remove', message_id: state.selected, entity_type: l.type, entity_id: l.id })
          .then(function (d) {
            if (d.ok) {
              if (state.payload) state.payload.links = d.links || [];
              renderLinked(d.links || []);
              showToast(d.message || 'Bağlantı kaldırıldı.', 'info');
              refreshRowBadge(state.selected);
            } else showToast(d.error || 'Bağlantı kaldırılamadı.', 'error');
          });
      });
      li.appendChild(main);
      li.appendChild(rm);
      ul.appendChild(li);
    });
  }

  function refreshRowBadge(id) {
    var row = rowEl(id);
    if (!row || !state.payload) return;
    var badges = row.querySelector('.mr-badges');
    if (!badges) return;
    var n = (state.payload.links || []).filter(function (l) { return l.exists; }).length;
    var old = badges.querySelector('.mr-badge.is-linked');
    if (old) old.remove();
    if (n > 0) {
      var b = document.createElement('span');
      b.className = 'mr-badge is-linked';
      b.innerHTML = '<i class="bi bi-link-45deg"></i> ' + n + ' bağlı';
      badges.appendChild(b);
    }
  }

  function renderAttachments(p) {
    var strip = document.getElementById('rdAttachments');
    var listEl = document.getElementById('rdAttList');
    var cntEl = document.getElementById('rdAttCount');
    var atts = p.attachments || [];
    if (cntEl) cntEl.textContent = String(atts.length);
    if (!atts.length) {
      if (strip) strip.style.display = 'none';
      if (listEl) listEl.innerHTML = '';
      return;
    }
    if (strip) {
      strip.style.display = 'block';
      var head = strip.querySelector('.mas-title');
      if (head) {
        head.querySelectorAll('.mas-all').forEach(function (x) { x.remove(); });
        var zip = document.createElement('a');
        zip.className = 'mas-all';
        zip.href = cfg.urls.zip + '?message_id=' + encodeURIComponent(p.message.id);
        zip.innerHTML = '<i class="bi bi-file-earmark-zip"></i> Tümünü indir';
        head.appendChild(zip);
      }
    }
    if (listEl) {
      listEl.innerHTML = '';
      atts.forEach(function (a) {
        var kind = a.is_pdf ? 'pdf' : (a.is_image ? 'img' : '');
        var icon = a.is_pdf ? 'bi-file-earmark-pdf' : (a.is_image ? 'bi-file-earmark-image' : 'bi-file-earmark');
        var wrap = document.createElement('span');
        wrap.className = 'att-chip' + (kind ? ' is-' + kind : '');
        var open = document.createElement('a');
        open.className = 'att-chip-main';
        open.href = a.inline_url || a.download_url;
        open.target = '_blank';
        open.rel = 'noopener noreferrer';
        open.title = 'Aç / görüntüle';
        open.innerHTML = '<span class="att-ic"><i class="bi ' + icon + '"></i></span>' +
          '<span class="att-name">' + esc(a.filename) + '</span><span class="att-size">' + esc(fmtSize(a.size_bytes)) + '</span>';
        wrap.appendChild(open);
        if (a.is_image || a.is_pdf) {
          var pv = document.createElement('button');
          pv.type = 'button';
          pv.className = 'att-act att-preview-btn';
          pv.title = 'Önizle';
          pv.setAttribute('aria-label', 'Önizle: ' + a.filename);
          pv.setAttribute('data-preview-url', a.inline_url || a.download_url);
          pv.setAttribute('data-preview-type', a.is_pdf ? 'pdf' : 'image');
          pv.setAttribute('data-preview-name', a.filename);
          pv.setAttribute('data-download-url', a.download_url);
          pv.innerHTML = '<i class="bi bi-eye"></i>';
          wrap.appendChild(pv);
        }
        var dl = document.createElement('a');
        dl.href = a.download_url;
        dl.className = 'att-act';
        dl.title = 'İndir';
        dl.setAttribute('aria-label', 'İndir: ' + a.filename);
        dl.innerHTML = '<i class="bi bi-download"></i>';
        wrap.appendChild(dl);
        listEl.appendChild(wrap);
      });
    }
    renderAttachModule(p);
  }

  function renderAttachModule(p) {
    var box = document.getElementById('rdAttachModule');
    if (!box) return;
    box.innerHTML = '';
    var atts = p.attachments || [];
    if (!atts.length) {
      box.innerHTML = '<div class="link-hint" style="margin:0;">Bu mailde ek yok. Ek bulunan maillerde dosya veya resmi doğrudan bir kayda ekleyebilirsiniz.</div>';
      return;
    }
    if (!(p.attach_types || []).length) {
      box.innerHTML = '<div class="link-hint" style="margin:0;">Erişebileceğiniz bir modül kaydı yok.</div>';
      return;
    }
    atts.forEach(function (a) {
      var row = document.createElement('div');
      row.className = 'attach-module-row';
      var name = document.createElement('span');
      name.className = 'am-file';
      name.innerHTML = '<i class="bi bi-paperclip me-1"></i>' + esc(a.filename) + ' <span style="font-weight:500;color:#475569;">(' + esc(fmtSize(a.size_bytes)) + ')</span>';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'am-btn';
      btn.innerHTML = '<i class="bi bi-plus-lg me-1"></i>Modüle Ekle';
      row.appendChild(name);
      row.appendChild(btn);
      var pickerBox = null;
      btn.addEventListener('click', function () {
        if (pickerBox) { pickerBox.remove(); pickerBox = null; return; }
        pickerBox = document.createElement('div');
        pickerBox.className = 'am-picker';
        var prow = document.createElement('div');
        prow.className = 'am-picker-row';
        var sel = document.createElement('select');
        p.attach_types.forEach(function (t) {
          var o = document.createElement('option');
          o.value = t.key;
          o.textContent = t.label;
          sel.appendChild(o);
        });
        var q = document.createElement('input');
        q.type = 'search';
        q.placeholder = 'Hedef kayıt ara (boş bırakıp tümünü listele)';
        prow.appendChild(sel);
        prow.appendChild(q);
        var hint = document.createElement('div');
        hint.className = 'am-picker-hint';
        var res = document.createElement('div');
        res.style.cssText = 'display:flex;flex-direction:column;gap:.3rem;max-height:160px;overflow-y:auto;';
        pickerBox.appendChild(prow);
        pickerBox.appendChild(hint);
        pickerBox.appendChild(res);
        row.parentNode.insertBefore(pickerBox, row.nextSibling);

        var seq = 0;
        var tmr = null;
        var doSearch = function () {
          var type = sel.value;
          var t = (p.attach_types || []).filter(function (x) { return x.key === type; })[0];
          hint.textContent = t ? (t.hint || '') : '';
          var mySeq = ++seq;
          res.innerHTML = '<div style="font-size:12px;color:#475569;">Aranıyor...</div>';
          fetch(cfg.urls.entitySearch + '?type=' + encodeURIComponent(type) + '&q=' + encodeURIComponent((q.value || '').trim()), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
              if (mySeq !== seq) return;
              var items = (d && d.results) || [];
              res.innerHTML = '';
              if (!items.length) {
                res.innerHTML = '<div style="font-size:12px;color:#475569;">Hedef kayıt bulunamadı.</div>';
                return;
              }
              items.forEach(function (it) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'ep-result-btn';
                b.innerHTML = esc(it.label || ('#' + it.id)) + (it.sub ? '<span class="sub">' + esc(it.sub) + '</span>' : '');
                b.addEventListener('click', function () {
                  b.disabled = true;
                  postForm(cfg.urls.action, {
                    action: 'attach_to_entity', message_id: state.selected,
                    attachment_id: a.id, entity_type: type, entity_id: it.id
                  }).then(function (r2) {
                    if (r2.ok) {
                      showToast(r2.message || 'Ek modüle eklendi.');
                      if (pickerBox) { pickerBox.remove(); pickerBox = null; }
                    } else {
                      b.disabled = false;
                      showToast(r2.error || 'Ek eklenemedi.', 'error');
                    }
                  });
                });
                res.appendChild(b);
              });
            })
            .catch(function () { res.innerHTML = '<div style="font-size:12px;color:#991b1b;">Arama başarısız oldu.</div>'; });
        };
        sel.addEventListener('change', doSearch);
        q.addEventListener('input', function () { clearTimeout(tmr); tmr = setTimeout(doSearch, 250); });
        doSearch();
      });
      box.appendChild(row);
    });
  }

  function renderPayload(p) {
    var m = p.message;
    var setText = function (id, val) { var el = document.getElementById(id); if (el) el.textContent = val || '—'; };
    setText('rdSubject', m.subject || '(konu yok)');
    setText('rdFromName', m.from_name || m.from_email || '—');
    setText('rdFromEmail', m.from_name && m.from_email ? '<' + m.from_email + '>' : '');
    var avatar = document.getElementById('rdAvatar');
    if (avatar) avatar.textContent = (m.from_name || m.from_email || 'E').trim().charAt(0).toUpperCase() || 'E';
    setText('rdTo', m.to_emails || '—');
    setText('rdCc', m.cc_emails || '—');
    setText('rdDate', fmtDate(m.date));
    var starBtn = document.getElementById('rdStar');
    var starIcon = document.getElementById('rdStarIcon');
    if (starBtn && starIcon) {
      var starred = !!Number(m.is_starred);
      starBtn.classList.toggle('is-active', starred);
      starIcon.className = starred ? 'bi bi-star-fill' : 'bi bi-star';
    }
    var openView = document.getElementById('rdOpenView');
    if (openView) openView.href = cfg.urls.view + '?id=' + m.id;

    if (printBtn) printBtn.disabled = false;

    updateDeleteLabels(m.folder);
    var moveBtn = document.getElementById('rdMove');
    if (moveBtn) moveBtn.disabled = m.folder === 'trash';
    if (moveBtn) moveBtn.title = m.folder === 'trash' ? 'Çöp kutusundaki mail taşınamaz' : 'Özel klasöre taşı';
    updateMoveMenuCurrent(m.custom_folder || '');

    // Gövde
    var bodyEl = document.getElementById('rdBody');
    if (bodyEl) {
      var html = p.html || '';
      if (!html) {
        bodyEl.innerHTML = '<div style="white-space:pre-wrap;">' + esc(m.body_text || '') + '</div>';
      } else {
        bodyEl.innerHTML = html;
      }
      if (p.has_blocked_images) {
        // Bir tane "Resimleri göster" butonu garanti et
        var existing = bodyEl.querySelector('[data-mail-show-images]');
        if (!existing) {
          var bar = document.createElement('div');
          bar.className = 'blocked-image';
          bar.innerHTML = '<i class="bi bi-shield-exclamation"></i><span>Uzak görseller güvenlik için engellendi.</span>' +
            '<button type="button" class="btn-show" data-mail-show-images="1"><i class="bi bi-image"></i> Resimleri göster</button>';
          bar.querySelector('button').addEventListener('click', function () {
            selectMessage(m.id, { showImages: true });
          });
          bodyEl.insertBefore(bar, bodyEl.firstChild);
        } else {
          existing.addEventListener('click', function (ev) { ev.preventDefault(); selectMessage(m.id, { showImages: true }); });
        }
      }
    }

    renderAttachments(p);
    renderLinked(p.links || []);

    var scroll = document.getElementById('rdScroll');
    if (scroll) scroll.scrollTop = 0;
  }

  /* ----- Silme / geri alma ----- */
  var deleteOverlay = document.getElementById('deleteOverlay');
  function openDeleteModal() {
    var p = state.payload;
    if (!p) return;
    var links = (p.links || []).filter(function (l) { return l.exists; });
    var targets = document.getElementById('deleteTargets');
    var attCnt = document.getElementById('deleteAttCount');
    if (targets) {
      targets.innerHTML = links.map(function (l) {
        return '<span class="mp-target-pill"><i class="bi ' + esc(l.icon || 'bi-link-45deg') + '"></i>' + esc(l.label || l.type) + ': ' + esc(l.title || ('#' + l.id)) + '</span>';
      }).join(' ');
    }
    if (attCnt) attCnt.textContent = String((p.attachments || []).length);
    state.pendingDelete = true;
    if (deleteOverlay) deleteOverlay.classList.add('is-open');
  }
  function closeDeleteModal() {
    state.pendingDelete = false;
    if (deleteOverlay) deleteOverlay.classList.remove('is-open');
  }
  function removeRowAndClear(id) {
    var row = rowEl(id);
    if (row) row.remove();
    clearReading();
    if (list && !list.querySelector('.mail-row')) {
      list.innerHTML = '<div class="mail-list-empty"><i class="bi bi-inbox"></i>Bu klasörde mail yok.</div>';
    }
  }
  function doDelete() {
    var p = state.payload;
    if (!p) return;
    var id = p.message.id;
    if (p.message.folder === 'trash') {
      if (!window.confirm('Bu mail kalıcı olarak silinsin mi? Bu işlem geri alınamaz.')) return;
      setBusy(document.getElementById('confirmDelete'), true);
      postForm(cfg.urls.action, { action: 'purge', message_id: id }).then(function (d) {
        setBusy(document.getElementById('confirmDelete'), false);
        if (d.ok) {
          showToast(d.message || 'Mail kalıcı olarak silindi.', 'info');
          adjustSidebarCount('trash', '', -1);
          removeRowAndClear(id);
          state.lastDeleted = 0;
          var undo = document.getElementById('btnUndo');
          if (undo) undo.disabled = true;
          setTimeout(function () { location.reload(); }, 700);
        } else showToast(d.error || 'Mail silinemedi.', 'error');
      });
      return;
    }
    closeDeleteModal();
    setBusy(document.getElementById('confirmDelete'), true);
    postForm(cfg.urls.action, { action: 'delete', message_id: id }).then(function (d) {
      setBusy(document.getElementById('confirmDelete'), false);
      if (d.ok) {
        showToast(d.message || 'Mail çöp kutusuna taşındı.', d.copied ? 'success' : 'info');
        state.lastDeleted = id;
        var undo = document.getElementById('btnUndo');
        if (undo) undo.disabled = false;
        var srcCf = p.message.custom_folder || '';
        adjustSidebarCount(srcCf ? '' : (p.message.folder || ''), srcCf, -1);
        adjustSidebarCount('trash', '', 1);
        removeRowAndClear(id);
      } else {
        showToast(d.error || 'Mail silinemedi.', 'error');
      }
    });
  }
  function doUndo() {
    if (!state.lastDeleted) return;
    postForm(cfg.urls.action, { action: 'restore', message_id: state.lastDeleted }).then(function (d) {
      if (d.ok) {
        showToast(d.message || 'Mail geri alındı.');
        state.lastDeleted = 0;
        var undo = document.getElementById('btnUndo');
        if (undo) undo.disabled = true;
        setTimeout(function () { location.reload(); }, 600);
      } else showToast(d.error || 'Mail geri alınamadı.', 'error');
    });
  }

  /* ----- Modüle bağlama araması ----- */
  var linkTypeSelect = document.getElementById('linkTypeSelect');
  var linkQuery = document.getElementById('linkEntityQuery');
  var linkResults = document.getElementById('linkEntityResults');
  if (linkTypeSelect && linkQuery && linkResults) {
    var lSeq = 0;
    var lTimer = null;
    var doLinkSearch = function () {
      if (!state.selected) {
        linkResults.innerHTML = '<div style="font-size:12px;color:#475569;">Önce bir mail seçin.</div>';
        return;
      }
      var type = linkTypeSelect.value;
      var mySeq = ++lSeq;
      linkResults.innerHTML = '<div style="font-size:12px;color:#475569;">Aranıyor...</div>';
      fetch(cfg.urls.entitySearch + '?type=' + encodeURIComponent(type) + '&q=' + encodeURIComponent((linkQuery.value || '').trim()), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (mySeq !== lSeq) return;
          var items = (d && d.results) || [];
          linkResults.innerHTML = '';
          if (!items.length) {
            linkResults.innerHTML = '<div style="font-size:12px;color:#475569;">Sonuç bulunamadı.</div>';
            return;
          }
          items.forEach(function (it) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'ep-result-btn';
            b.innerHTML = esc(it.label || ('#' + it.id)) + (it.sub ? '<span class="sub">' + esc(it.sub) + '</span>' : '');
            b.addEventListener('click', function () {
              b.disabled = true;
              postForm(cfg.urls.action, { action: 'link_add', message_id: state.selected, entity_type: type, entity_id: it.id })
                .then(function (r2) {
                  if (r2.ok) {
                    if (state.payload) state.payload.links = r2.links || [];
                    renderLinked(r2.links || []);
                    refreshRowBadge(state.selected);
                    linkResults.innerHTML = '';
                    showToast(r2.message || 'Kayıt bağlandı.');
                  } else {
                    b.disabled = false;
                    showToast(r2.error || 'Kayıt bağlanamadı.', 'error');
                  }
                });
            });
            linkResults.appendChild(b);
          });
        })
        .catch(function () { linkResults.innerHTML = '<div style="font-size:12px;color:#991b1b;">Arama başarısız oldu.</div>'; });
    };
    linkTypeSelect.addEventListener('change', doLinkSearch);
    linkQuery.addEventListener('input', function () {
      clearTimeout(lTimer);
      lTimer = setTimeout(doLinkSearch, 250);
    });
  }

  /* ----- Compose penceresi (iframe) ----- */
  var composeOverlay = document.getElementById('composeOverlay');
  var composeFrame = document.getElementById('composeFrame');
  function openCompose(url) {
    if (!composeOverlay || !composeFrame) return;
    composeFrame.src = url;
    composeOverlay.classList.add('is-open');
  }
  function closeCompose() {
    if (!composeOverlay) return;
    composeOverlay.classList.remove('is-open');
    if (composeFrame) composeFrame.src = 'about:blank';
  }
  window.addEventListener('message', function (ev) {
    if (ev.origin !== window.location.origin) return;
    if (composeFrame && ev.source !== composeFrame.contentWindow) return;
    if (ev.data === 'mail-compose-close') closeCompose();
  });
  if (composeOverlay) {
    composeOverlay.addEventListener('click', function (ev) {
      if (ev.target === composeOverlay) closeCompose();
    });
  }

  /* ----- Senkron ----- */
  function updateSyncLabel(label) {
    if (syncText) syncText.textContent = label ? ('Son senkron: ' + label) : 'Henüz senkronize edilmedi';
  }
  function doSync(auto) {
    if (state.syncing) return;
    state.syncing = true;
    if (syncState) {
      syncState.classList.add('is-busy');
      if (!auto) syncState.classList.remove('is-error');
    }
    if (!auto && syncText) syncText.textContent = 'Senkronize ediliyor...';
    var body = new URLSearchParams();
    body.set('csrf_token', state.csrf);
    body.set('auto', auto ? '1' : '0');
    if (cfg.accountId > 0) body.set('account_id', cfg.accountId);
    fetch(cfg.urls.sync, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: body.toString()
    }).then(function (r) { return r.json(); }).then(function (d) {
      state.syncing = false;
      if (syncState) syncState.classList.remove('is-busy');
      if (d && d.csrf_token) state.csrf = d.csrf_token;
      if (d && d.last_sync_label) updateSyncLabel(d.last_sync_label);
      else if (d && !auto) updateSyncLabel('');
      var failed = !d || d.ok === false;
      if (failed) {
        if (syncState) syncState.classList.add('is-error');
        if (!auto) showToast('Senkronizasyon hatası: ' + ((d && (d.status || d.error)) || 'bilinmeyen hata'), 'error');
        return;
      }
      if (syncState) syncState.classList.remove('is-error');
      var added = Number((d && d.new) || 0);
      if (added > 0) {
        showToast(added + ' yeni mail alındı.', 'success');
        if (window.proarsMailNotify) window.proarsMailNotify.refresh();
        setTimeout(function () { location.reload(); }, 1200);
      } else if (!auto) {
        showToast('Senkronizasyon tamamlandı. Yeni mail yok.', 'info');
      }
    }).catch(function () {
      state.syncing = false;
      if (syncState) { syncState.classList.remove('is-busy'); syncState.classList.add('is-error'); }
      if (!auto) showToast('Senkronizasyon başarısız oldu. Bağlantınızı kontrol edin.', 'error');
    });
  }
  var syncNowLink = document.getElementById('syncNowLink');
  if (syncNowLink) syncNowLink.addEventListener('click', function (ev) { ev.preventDefault(); doSync(false); });
  var btnSync = document.getElementById('btnSync');
  if (btnSync) btnSync.addEventListener('click', function () { doSync(false); });
  setInterval(function () {
    if (document.hidden) return;
    if (composeOverlay && composeOverlay.classList.contains('is-open')) return;
    doSync(true);
  }, Math.max(1, Number(cfg.syncInterval || 5)) * 60000);

  /* ----- Araç çubuğu ve satır olayları ----- */
  document.getElementById('btnNewMail').addEventListener('click', function () {
    openCompose(cfg.urls.compose + '?embed=1&mode=new');
  });
  document.getElementById('btnReply').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=reply&id=' + state.selected);
  });
  document.getElementById('btnReplyAll').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=reply_all&id=' + state.selected);
  });
  document.getElementById('btnForward').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=forward&id=' + state.selected);
  });
  document.getElementById('rdReply').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=reply&id=' + state.selected);
  });
  document.getElementById('rdReplyAll').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=reply_all&id=' + state.selected);
  });
  document.getElementById('rdForward').addEventListener('click', function () {
    if (state.selected) openCompose(cfg.urls.compose + '?embed=1&mode=forward&id=' + state.selected);
  });

  function requestDelete() {
    var p = state.payload;
    if (!p) return;
    if (p.message.folder !== 'trash') {
      var linked = (p.links || []).filter(function (l) { return l.exists; });
      if (linked.length > 0) {
        openDeleteModal();
        return;
      }
    }
    doDelete();
  }
  document.getElementById('btnDelete').addEventListener('click', requestDelete);
  document.getElementById('rdDelete').addEventListener('click', requestDelete);
  document.getElementById('btnUndo').addEventListener('click', doUndo);
  document.getElementById('rdRestore').addEventListener('click', function () {
    if (state.payload && state.payload.message.folder === 'trash') {
      state.lastDeleted = state.payload.message.id;
      doUndo();
    }
  });
  document.getElementById('confirmDelete').addEventListener('click', function () {
    doDelete();
  });
  document.getElementById('deleteCancel').addEventListener('click', closeDeleteModal);
  document.getElementById('deleteClose').addEventListener('click', closeDeleteModal);
  if (deleteOverlay) {
    deleteOverlay.addEventListener('click', function (ev) { if (ev.target === deleteOverlay) closeDeleteModal(); });
  }

  var rdStar = document.getElementById('rdStar');
  if (rdStar) rdStar.addEventListener('click', function () {
    if (!state.selected) return;
    postForm(cfg.urls.action, { action: 'star', message_id: state.selected }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Yıldız değiştirilemedi.', 'error'); return; }
      if (state.payload) state.payload.message.is_starred = d.is_starred;
      var icon = document.getElementById('rdStarIcon');
      rdStar.classList.toggle('is-active', !!d.is_starred);
      if (icon) icon.className = d.is_starred ? 'bi bi-star-fill' : 'bi bi-star';
      var row = selectedRow();
      if (row) {
        row.classList.toggle('is-starred', !!d.is_starred);
        var flag = row.querySelector('.mr-flag i');
        if (flag) flag.className = d.is_starred ? 'bi bi-star-fill' : 'bi bi-star';
      }
    });
  });

  var rdUnread = document.getElementById('rdUnread');
  if (rdUnread) rdUnread.addEventListener('click', function () {
    if (!state.selected) return;
    var id = state.selected;
    postForm(cfg.urls.action, { action: 'mark_unread', message_id: id }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'İşaretlenemedi.', 'error'); return; }
      var row = rowEl(id);
      if (row) row.classList.add('is-unread');
      showToast(d.message || 'Mail okunmadı olarak işaretlendi.', 'info');
      if (cfg.folder === 'inbox' && !cfg.cf) {
        adjustSidebarCount('inbox', '', 0, 1);
      }
      if (window.proarsMailNotify) window.proarsMailNotify.refresh();
      clearReading();
    });
  });

  if (list) {
    list.addEventListener('click', function (ev) {
      if (dragJustEnded) { ev.preventDefault(); return; }
      var row = ev.target.closest('.mail-row');
      if (!row) return;
      selectMessage(Number(row.dataset.id));
    });
    list.addEventListener('keydown', function (ev) {
      var row = ev.target.closest('.mail-row');
      if (!row) return;
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        selectMessage(Number(row.dataset.id));
      }
    });
  }

  /* ----- Gelişmiş arama paneli + kayıtlı aramalar ----- */
  var btnAdv = document.getElementById('btnAdvancedSearch');
  var advPanel = document.getElementById('advSearchPanel');
  var advForm = document.getElementById('advSearchForm');
  var advBadge = document.getElementById('advFilterBadge');
  var advActiveCount = document.getElementById('advActiveCount');
  var savedForm = document.getElementById('savedSearchForm');
  var savedNameInput = document.getElementById('savedSearchName');
  var savedList = document.getElementById('savedSearchList');
  var advQEl = document.getElementById('advQ');
  var searchBoxEl = document.getElementById('mailSearch');
  var advParamIds = { from: 'advFrom', date_from: 'advDateFrom', date_to: 'advDateTo', att: 'advAtt', att_filename: 'advAttFile', linked: 'advLinked', read: 'advRead' };
  var advValue = function (id) {
    var el = document.getElementById(id);
    return el ? (el.value || '').trim() : '';
  };
  var advFilters = function () {
    return {
      q: advValue('advQ') || (searchBoxEl ? (searchBoxEl.value || '').trim() : ''),
      from: advValue('advFrom'),
      date_from: advValue('advDateFrom'),
      date_to: advValue('advDateTo'),
      att: advValue('advAtt'),
      att_filename: advValue('advAttFile'),
      linked: advValue('advLinked'),
      read: advValue('advRead')
    };
  };
  var advFilterCount = function () {
    var f = advFilters();
    return ['q', 'from', 'date_from', 'date_to', 'att', 'att_filename', 'linked', 'read'].filter(function (k) { return f[k] !== ''; }).length;
  };
  var updateAdvCount = function () {
    var n = advFilterCount();
    if (advBadge) {
      advBadge.textContent = String(n);
      advBadge.style.display = n > 0 ? '' : 'none';
    }
    if (advActiveCount) advActiveCount.textContent = n > 0 ? n + ' etkin filtre' : 'Etkin filtre yok';
    if (btnAdv) btnAdv.classList.toggle('is-active', n > 0);
  };
  var buildAdvUrl = function () {
    var f = advFilters();
    var p = new URLSearchParams();
    p.set('folder', cfg.folder || 'inbox');
    if (cfg.cf) p.set('cf', cfg.cf);
    if (cfg.accountId > 0) p.set('account', String(cfg.accountId));
    var scopeEl = document.getElementById('searchScope');
    if (scopeEl && scopeEl.value === 'all') p.set('scope', 'all');
    ['q', 'from', 'date_from', 'date_to', 'att', 'att_filename', 'linked', 'read'].forEach(function (k) {
      if (f[k]) p.set(k, f[k]);
    });
    return cfg.urls.index + '?' + p.toString();
  };
  if (btnAdv && advPanel) {
    btnAdv.addEventListener('click', function () {
      var open = !advPanel.classList.contains('is-open');
      advPanel.classList.toggle('is-open', open);
      btnAdv.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) {
        var first = advPanel.querySelector('input, select');
        if (first) first.focus();
      }
    });
  }
  if (advForm) {
    advForm.addEventListener('input', updateAdvCount);
    advForm.addEventListener('change', updateAdvCount);
  }
  if (advQEl && searchBoxEl) {
    advQEl.addEventListener('input', function () { searchBoxEl.value = advQEl.value; });
    searchBoxEl.addEventListener('input', function () { advQEl.value = searchBoxEl.value; updateAdvCount(); });
  }
  var summarizeFilters = function (f) {
    var parts = [];
    if (f.q) parts.push('Kelime: ' + f.q);
    if (f.from) parts.push('Gönderen: ' + f.from);
    if (f.date_from || f.date_to) parts.push('Tarih: ' + (f.date_from || '…') + ' – ' + (f.date_to || '…'));
    // Backward compat: old saved searches stored a filename in 'att'
    var attVal = (f.att || '');
    var attFile = f.att_filename || '';
    if (attVal && attVal !== '0' && attVal !== '1') { attFile = attFile || attVal; attVal = ''; }
    if (attVal === '0') parts.push('Eksiz');
    else if (attFile) parts.push('Ek dosyası: ' + attFile);
    else if (attVal === '1') parts.push('Ekli');
    if (f.linked) {
      var sel = document.getElementById('advLinked');
      var opt = sel ? sel.querySelector('option[value="' + String(f.linked).replace(/"/g, '\\"') + '"]') : null;
      parts.push('Bağlı: ' + (opt ? opt.textContent : f.linked));
    }
    if (f.read === 'read') parts.push('Okunmuş'); else if (f.read === 'unread') parts.push('Okunmamış');
    return parts.join(' · ');
  };
  var ensureSavedEmpty = function () {
    if (!savedList) return;
    if (!savedList.querySelector('.adv-saved-item') && !savedList.querySelector('#savedSearchEmpty')) {
      var li = document.createElement('li');
      li.className = 'adv-saved-empty';
      li.id = 'savedSearchEmpty';
      li.textContent = 'Henüz kayıtlı arama yok.';
      savedList.appendChild(li);
    }
  };
  var renderSavedItem = function (saved) {
    if (!savedList) return;
    var existing = null;
    Array.prototype.forEach.call(savedList.querySelectorAll('.adv-saved-item'), function (el) {
      if (el.dataset.savedName === saved.name) existing = el;
    });
    var li = existing || document.createElement('li');
    li.className = 'adv-saved-item';
    li.dataset.savedId = String(saved.id || '');
    li.dataset.savedName = saved.name || '';
    li.innerHTML = '';
    var a = document.createElement('a');
    a.className = 'adv-saved-link';
    a.href = buildAdvUrl();
    var ic = document.createElement('i');
    ic.className = 'bi bi-bookmark';
    var main = document.createElement('span');
    main.className = 'adv-saved-main';
    var nm = document.createElement('span');
    nm.className = 'adv-saved-name';
    nm.textContent = saved.name || '';
    main.appendChild(nm);
    var sum = summarizeFilters(saved.filters || {});
    if (sum) {
      var sm = document.createElement('small');
      sm.className = 'adv-saved-summary';
      sm.textContent = sum;
      main.appendChild(sm);
    }
    a.appendChild(ic);
    a.appendChild(main);
    var del = document.createElement('button');
    del.type = 'button';
    del.className = 'adv-saved-del';
    del.dataset.savedDelete = String(saved.id || '');
    del.title = 'Kayıtlı aramayı sil';
    del.setAttribute('aria-label', (saved.name || '') + ' aramasını sil');
    del.innerHTML = '<i class="bi bi-x-lg"></i>';
    li.appendChild(a);
    li.appendChild(del);
    if (!existing) {
      var empty = savedList.querySelector('#savedSearchEmpty');
      if (empty) empty.remove();
      savedList.appendChild(li);
    }
  };
  if (savedForm) {
    savedForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var name = ((savedNameInput && savedNameInput.value) || '').trim().replace(/\s+/g, ' ');
      if (!name) {
        showToast('Arama adı girin.', 'error');
        if (savedNameInput) savedNameInput.focus();
        return;
      }
      var filters = advFilters();
      postForm(cfg.urls.action, { action: 'saved_search_save', name: name, filters: JSON.stringify(filters) }).then(function (d) {
        if (!d.ok) { showToast(d.error || 'Arama kaydedilemedi.', 'error'); return; }
        renderSavedItem({ id: d.id, name: d.name || name, filters: d.filters || filters });
        if (savedNameInput) savedNameInput.value = '';
        showToast(d.message || 'Arama kaydedildi.', 'success');
      });
    });
  }
  if (savedList) {
    savedList.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-saved-delete]');
      if (!btn) return;
      ev.preventDefault();
      ev.stopPropagation();
      if (!window.confirm('Bu kayıtlı arama silinsin mi?')) return;
      var id = Number(btn.dataset.savedDelete) || 0;
      postForm(cfg.urls.action, { action: 'saved_search_delete', id: id }).then(function (d) {
        if (!d.ok) { showToast(d.error || 'Kayıtlı arama silinemedi.', 'error'); return; }
        var item = btn.closest('.adv-saved-item');
        if (item) item.remove();
        ensureSavedEmpty();
        showToast(d.message || 'Kayıtlı arama silindi.', 'success');
      });
    });
  }

  /* ----- Arama ----- */
  var searchBox = searchBoxEl;
  if (searchBox) {
    var sTimer = null;
    var navigateSearch = function () {
      var qq = new URLSearchParams();
      qq.set('folder', cfg.folder);
      if (cfg.cf) qq.set('cf', cfg.cf);
      if (cfg.accountId > 0) qq.set('account', String(cfg.accountId));
      var scopeEl = document.getElementById('searchScope');
      if (scopeEl && scopeEl.value === 'all') qq.set('scope', 'all');
      if ((searchBox.value || '').trim()) qq.set('q', searchBox.value.trim());
      Object.keys(advParamIds).forEach(function (k) {
        var v = advValue(advParamIds[k]);
        if (v) qq.set(k, v);
      });
      location.href = cfg.urls.index + '?' + qq.toString();
    };
    searchBox.addEventListener('input', function () {
      clearTimeout(sTimer);
      sTimer = setTimeout(navigateSearch, 450);
    });
    searchBox.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); clearTimeout(sTimer); navigateSearch(); }
      if (ev.key === 'Escape') { searchBox.value = ''; navigateSearch(); }
    });
  }

  /* ----- Klasör ekle ----- */
  var btnAddFolder = document.getElementById('btnAddFolder');
  if (btnAddFolder) btnAddFolder.addEventListener('click', function () {
    var ask = window.mailFolderModal ? window.mailFolderModal({ title: 'Yeni Klasör', label: 'Klasör adı', confirmText: 'Oluştur', icon: 'bi-folder-plus' }) : Promise.resolve(window.prompt('Yeni klasör adı (en fazla 60 karakter):'));
    ask.then(function (name) {
    if (name === null) return;
    name = String(name).trim();
    if (!name) return;
    postForm(cfg.urls.action, { action: 'folder_add', name: name }).then(function (d) {
      if (d.ok) {
        var qq = new URLSearchParams();
        qq.set('folder', 'inbox');
        qq.set('cf', d.folder || name);
        if (cfg.accountId) qq.set('account', String(cfg.accountId));
        location.href = cfg.urls.index + '?' + qq.toString();
      } else showToast(d.error || 'Klasör oluşturulamadı.', 'error');
    });
    });
  });

  /* ----- Özel klasörler: yeniden adlandır, sil, sırala + mail sürükle-bırak ----- */
  var customFolderListEl = document.getElementById('customFolderList');
  var inboxDropEl = document.querySelector('[data-drop-inbox="1"]');
  var draggingMailId = 0;
  var draggingFolderName = '';
  var dragJustEnded = false;
  var clearDropMarks = function () {
    document.querySelectorAll('.is-drop-before, .is-drop-after, .is-drop-target').forEach(function (el) {
      el.classList.remove('is-drop-before', 'is-drop-after', 'is-drop-target');
    });
  };
  var moveMailByDrop = function (id, target) {
    if (!id) return;
    postForm(cfg.urls.action, { action: 'move_message', message_id: id, target_folder: target || '' }).then(function (d) {
      if (!d.ok) { showToast(d.error || 'Mail taşınamadı.', 'error'); return; }
      showToast(d.message || 'Mail taşındı.', 'success');
      setTimeout(function () { location.reload(); }, 700);
    });
  };
  if (customFolderListEl) {
    customFolderListEl.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-cf-action]');
      if (!btn) return;
      ev.preventDefault();
      ev.stopPropagation();
      var act = btn.dataset.cfAction;
      var oldName = btn.dataset.folder || '';
      if (!oldName) return;
      if (act === 'rename') renameCustomFolder(oldName);
      else if (act === 'delete') deleteCustomFolder(oldName);
    });
    customFolderListEl.addEventListener('dragstart', function (ev) {
      var grip = ev.target.closest('.cf-grip');
      if (!grip) return;
      var li = grip.closest('[data-cf-folder]');
      if (!li) return;
      draggingMailId = 0;
      draggingFolderName = li.dataset.cfFolder || '';
      if (!draggingFolderName) return;
      li.classList.add('is-dragging');
      if (ev.dataTransfer) {
        ev.dataTransfer.effectAllowed = 'move';
        try { ev.dataTransfer.setData('text/plain', 'folder:' + draggingFolderName); } catch (e) {}
      }
    });
    customFolderListEl.addEventListener('dragend', function () {
      draggingFolderName = '';
      clearDropMarks();
      customFolderListEl.querySelectorAll('.is-dragging').forEach(function (el) { el.classList.remove('is-dragging'); });
    });
    customFolderListEl.addEventListener('dragover', function (ev) {
      if (!draggingMailId && !draggingFolderName) return;
      ev.preventDefault();
      if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'move';
      clearDropMarks();
      if (draggingFolderName) {
        var overLi = ev.target.closest('[data-cf-folder]');
        var dragLi = customFolderListEl.querySelector('.mail-cf-item.is-dragging');
        if (overLi && dragLi && overLi !== dragLi) {
          var rect = overLi.getBoundingClientRect();
          overLi.classList.add(ev.clientY < rect.top + rect.height / 2 ? 'is-drop-before' : 'is-drop-after');
        }
      } else {
        var targetLi = ev.target.closest('[data-cf-folder]');
        if (targetLi) targetLi.classList.add('is-drop-target');
      }
    });
    customFolderListEl.addEventListener('dragleave', function (ev) {
      if (ev.relatedTarget && customFolderListEl.contains(ev.relatedTarget)) return;
      clearDropMarks();
    });
    customFolderListEl.addEventListener('drop', function (ev) {
      if (!draggingMailId && !draggingFolderName) return;
      ev.preventDefault();
      if (draggingFolderName) {
        ev.stopPropagation();
        var draggedLi = customFolderListEl.querySelector('.mail-cf-item.is-dragging');
        var targetFolderLi = ev.target.closest('[data-cf-folder]');
        if (!draggedLi || !targetFolderLi || draggedLi === targetFolderLi) {
          clearDropMarks();
          return;
        }
        var rect = targetFolderLi.getBoundingClientRect();
        var before = ev.clientY < rect.top + rect.height / 2;
        if (before) customFolderListEl.insertBefore(draggedLi, targetFolderLi);
        else customFolderListEl.insertBefore(draggedLi, targetFolderLi.nextSibling);
        var order = Array.prototype.slice.call(customFolderListEl.querySelectorAll('[data-cf-folder]')).map(function (el) { return el.dataset.cfFolder; });
        draggingFolderName = '';
        draggedLi.classList.remove('is-dragging');
        clearDropMarks();
        postForm(cfg.urls.action, { action: 'folder_reorder', order: order }).then(function (d) {
          if (!d.ok) {
            showToast(d.error || 'Klasör sırası kaydedilemedi.', 'error');
            setTimeout(function () { location.reload(); }, 800);
          } else {
            showToast(d.message || 'Klasör sırası kaydedildi.', 'success');
          }
        });
        return;
      }
      var targetMailFolder = ev.target.closest('[data-cf-folder]');
      if (!targetMailFolder) { clearDropMarks(); return; }
      var moveId = draggingMailId;
      draggingMailId = 0;
      clearDropMarks();
      moveMailByDrop(moveId, targetMailFolder.dataset.cfFolder || '');
    });
  }
  if (inboxDropEl) {
    inboxDropEl.addEventListener('dragover', function (ev) {
      if (!draggingMailId) return;
      ev.preventDefault();
      if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'move';
      inboxDropEl.classList.add('is-drop-target');
    });
    inboxDropEl.addEventListener('dragleave', function (ev) {
      if (ev.relatedTarget && inboxDropEl.contains(ev.relatedTarget)) return;
      inboxDropEl.classList.remove('is-drop-target');
    });
    inboxDropEl.addEventListener('drop', function (ev) {
      if (!draggingMailId) return;
      ev.preventDefault();
      var id = draggingMailId;
      draggingMailId = 0;
      inboxDropEl.classList.remove('is-drop-target');
      moveMailByDrop(id, '');
    });
  }
  if (list) {
    list.addEventListener('dragstart', function (ev) {
      var row = ev.target.closest('.mail-row');
      if (!row || row.getAttribute('draggable') !== 'true') return;
      draggingFolderName = '';
      draggingMailId = Number(row.dataset.id) || 0;
      if (!draggingMailId) return;
      row.classList.add('is-dragging');
      if (ev.dataTransfer) {
        ev.dataTransfer.effectAllowed = 'move';
        try { ev.dataTransfer.setData('text/plain', 'mail:' + draggingMailId); } catch (e) {}
      }
    });
    list.addEventListener('dragend', function (ev) {
      var row = ev.target.closest('.mail-row');
      if (row) row.classList.remove('is-dragging');
      draggingMailId = 0;
      clearDropMarks();
      dragJustEnded = true;
      setTimeout(function () { dragJustEnded = false; }, 150);
    });
  }

  /* ----- Mobil ----- */
  var btnFolders = document.getElementById('btnFolders');
  if (btnFolders) btnFolders.addEventListener('click', function () {
    var side = document.querySelector('.mail-side');
    if (side) side.classList.toggle('is-open');
  });
  var btnMobileBack = document.getElementById('btnMobileBack');
  if (btnMobileBack) btnMobileBack.addEventListener('click', function () {
    document.body.classList.remove('is-reading');
    window.scrollTo(0, 0);
  });

  /* ----- Klavye kısayolları ----- */
  document.addEventListener('keydown', function (ev) {
    var t = ev.target;
    var tag = t && t.tagName ? t.tagName.toLowerCase() : '';
    if (tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable)) return;
    if (deleteOverlay && deleteOverlay.classList.contains('is-open')) {
      if (ev.key === 'Escape') closeDeleteModal();
      return;
    }
    if (composeOverlay && composeOverlay.classList.contains('is-open')) return;
    if (ev.key === 'Escape' && rdMoveWrap && rdMoveWrap.classList.contains('is-open')) {
      ev.preventDefault();
      closeMoveMenu();
      return;
    }
    if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
    var k = ev.key;
    if (k === 'n' || k === 'N') {
      ev.preventDefault();
      openCompose(cfg.urls.compose + '?embed=1&mode=new');
    } else if (k === 'r' && !ev.shiftKey) {
      if (state.selected) { ev.preventDefault(); openCompose(cfg.urls.compose + '?embed=1&mode=reply&id=' + state.selected); }
    } else if (k === 'R' || (k === 'r' && ev.shiftKey)) {
      if (state.selected) { ev.preventDefault(); openCompose(cfg.urls.compose + '?embed=1&mode=reply_all&id=' + state.selected); }
    } else if (k === 'F' || (k === 'f' && ev.shiftKey)) {
      if (state.selected) { ev.preventDefault(); openCompose(cfg.urls.compose + '?embed=1&mode=forward&id=' + state.selected); }
    } else if (k === 'Delete' || k === 'Backspace') {
      if (state.selected) { ev.preventDefault(); requestDelete(); }
    } else if (k === 'u' || k === 'U') {
      if (state.selected && rdUnread) { ev.preventDefault(); rdUnread.click(); }
    } else if (k === 'Escape') {
      document.body.classList.remove('is-reading');
    } else if (k === 'ArrowDown' || k === 'ArrowUp') {
      var rows = list ? Array.prototype.slice.call(list.querySelectorAll('.mail-row')) : [];
      if (!rows.length) return;
      ev.preventDefault();
      var idx = rows.findIndex(function (r) { return Number(r.dataset.id) === state.selected; });
      if (k === 'ArrowDown') idx = Math.min(rows.length - 1, idx + 1);
      else idx = Math.max(0, idx - 1);
      var target = rows[idx];
      if (target) { selectMessage(Number(target.dataset.id)); target.focus(); }
    }
  });

  /* ----- Başlangıç: açılacak maili seç ----- */
  if (cfg.openId > 0 && rowEl(cfg.openId)) {
    selectMessage(cfg.openId);
  } else if (cfg.folder !== 'drafts' && cfg.folder !== 'trash' && list && window.matchMedia('(min-width: 992px)').matches) {
    var firstUnread = list.querySelector('.mail-row.is-unread:not([data-draft="1"])');
    var first = firstUnread || list.querySelector('.mail-row:not([data-draft="1"])');
    if (first) selectMessage(Number(first.dataset.id));
  }
})();

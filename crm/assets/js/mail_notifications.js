/* Proars CRM - Yeni mail bildirimleri: menü sayacı, sekme başlığı, uygulama içi bildirim, tarayıcı bildirimi */
(function () {
  'use strict';

  var cfgEl = document.getElementById('mailNotifyConfig');
  if (!cfgEl) return;
  var cfg;
  try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { return; }
  if (!cfg.url) return;

  var userId = Number(cfg.userId || 0);
  var storageKey = 'proars_mail_last_id_' + userId;
  var notifiedKey = 'proars_mail_notified_ids_' + userId;
  var state = { data: null, panelOpen: false };
  var toggleBtn = document.getElementById('mailNotifyToggle');
  var panel = null;

  function readStored() {
    try {
      var raw = localStorage.getItem(storageKey);
      if (raw === null) return null;
      var n = Number(raw);
      return isFinite(n) && n >= 0 ? Math.floor(n) : null;
    } catch (e) { return null; }
  }
  function writeStored(v) {
    try { localStorage.setItem(storageKey, String(v)); } catch (e) {}
  }
  function readNotified() {
    try {
      var raw = localStorage.getItem(notifiedKey);
      if (raw === null) return new Set();
      return new Set(JSON.parse(raw));
    } catch (e) { return new Set(); }
  }
  function writeNotified(ids) {
    try { localStorage.setItem(notifiedKey, JSON.stringify(Array.from(ids))); } catch (e) {}
  }
  function safeMailUrl(raw) {
    var fallback = cfg.inboxUrl || '#';
    if (!raw) return fallback;
    var probe = document.createElement('a');
    probe.href = String(raw);
    if (probe.protocol !== location.protocol || probe.host !== location.host) return fallback;
    return probe.href;
  }
  function mailLabel(count) {
    return count > 1 ? count + ' yeni mail' : 'Yeni mail';
  }
  function mailSender(mail) {
    return mail.from_name || mail.from_email || '';
  }
  function mailSubject(mail) {
    return mail.subject || '(konu yok)';
  }
  function badgeText(n) { n = Number(n || 0); return n > 99 ? '99+' : String(n); }

  function isSilentHour() {
    if (!cfg.silentHours || !cfg.silentHours.length) return false;
    var now = new Date();
    var hour = now.getHours();
    var minute = now.getMinutes();
    var time = hour * 60 + minute;
    for (var i = 0; i < cfg.silentHours.length; i++) {
      var sh = cfg.silentHours[i].start;
      var eh = cfg.silentHours[i].end;
      if (sh <= eh) {
        if (time >= sh * 60 && time < eh * 60) return true;
      } else {
        if (time >= sh * 60 || time < eh * 60) return true;
      }
    }
    return false;
  }

  function updateBadge(id, unread) {
    var el = document.getElementById(id);
    if (!el) return;
    el.textContent = badgeText(unread);
    el.style.display = unread > 0 ? '' : 'none';
  }
  function updateTitle(unread) {
    if (isSilentHour()) return;
    var base = document.title.replace(/^\(\d+\+?\)\s*/, '');
    document.title = unread > 0 ? '(' + badgeText(unread) + ') ' + base : base;
  }

  function applyUi(data) {
    var unread = Number(data.unread || 0);
    updateBadge('navEmailBadge', unread);
    updateBadge('navEmailMenuBadge', unread);
    updateTitle(unread);
    var side = document.getElementById('inboxUnreadCount');
    if (side) {
      side.textContent = String(unread);
      side.style.display = unread > 0 ? '' : 'none';
    }
    renderPanel();
  }

  function canBrowserNotify() {
    return 'Notification' in window && typeof Notification === 'function';
  }
  function updateBell() {
    if (!toggleBtn) return;
    if (!canBrowserNotify()) { toggleBtn.style.display = 'none'; return; }
    var icon = document.getElementById('mailNotifyIcon');
    var granted = Notification.permission === 'granted';
    if (icon) icon.className = granted ? 'bi bi-bell-fill' : 'bi bi-bell';
    toggleBtn.title = granted ? 'Mail bildirimleri açık' : 'Yeni mail bildirimleri';
  }
  function showBrowserNotification(mails) {
    if (!canBrowserNotify() || Notification.permission !== 'granted') return;
    if (isSilentHour()) return;
    var latest = mails[0] || null;
    if (!latest) return;
    var from = mailSender(latest);
    var body = (from ? from + ' — ' : '') + mailSubject(latest);
    try {
      var n = new Notification(mailLabel(mails.length), {
        body: body,
        icon: cfg.icon || undefined,
        tag: 'proars-mail-' + latest.id
      });
      n.onclick = function () {
        try { window.focus(); } catch (e) {}
        window.location.href = safeMailUrl(latest.url);
        n.close();
      };
    } catch (e) {}
  }
  function showToast(mails) {
    if (!mails || !mails.length) return;
    if (isSilentHour()) return;
    var old = document.querySelector('.mail-notify-toast');
    if (old) old.remove();
    var latest = mails[0];
    var box = document.createElement('div');
    box.className = 'mail-notify-toast';
    box.setAttribute('role', 'alert');
    box.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:1090;max-width:360px;background:#fff;border:1px solid #dbe4f0;border-left:4px solid #2563eb;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:12px 14px;font-family:Inter,Arial,sans-serif;color:#0f172a;';
    var link = document.createElement('a');
    link.href = safeMailUrl(latest.url);
    link.style.cssText = 'display:block;color:inherit;text-decoration:none;';
    var head = document.createElement('div');
    head.style.cssText = 'font-size:12px;font-weight:700;color:#2563eb;margin-bottom:3px;';
    head.textContent = mailLabel(mails.length);
    var from = document.createElement('div');
    from.style.cssText = 'font-size:11px;color:#64748b;';
    from.textContent = mailSender(latest);
    head.appendChild(from);
    var list = document.createElement('div');
    list.className = 'mail-notify-list';
    list.style.cssText = 'max-height:280px;overflow-y:auto;';
    var perm = document.createElement('div');
    perm.className = 'mail-notify-perm';
    perm.style.cssText = 'font-size:11px;color:#64748b;padding:0;';
    var hspan = document.createElement('span');
    hspan.textContent = 'Yeni Mailler';
    var all = document.createElement('a');
    all.href = cfg.inboxUrl || '#';
    all.textContent = 'Gelen Kutusu';
    all.style.cssText = 'font-size:11px;font-weight:600;color:#2563eb;text-decoration:none;';
    head.appendChild(hspan);
    head.appendChild(all);
    box.appendChild(head);
    box.appendChild(list);
    box.appendChild(perm);
    document.body.appendChild(box);
  }
  function togglePanel() {
    ensurePanel();
    if (!panel) return;
    state.panelOpen = !state.panelOpen;
    panel.style.display = state.panelOpen ? 'block' : 'none';
    if (state.panelOpen) { renderPanel(); poll(); }
  }
  function ensurePanel() {
    if (panel) return;
    panel = document.createElement('div');
    panel.className = 'mail-notify-panel';
    panel.style.cssText = 'position:fixed;right:18px;top:18px;z-index:1090;max-width:360px;background:#fff;border:1px solid #dbe4f0;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.18);display:none;padding:12px;font-family:Inter,Arial,sans-serif;';
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.style.cssText = 'position:absolute;right:10px;top:8px;width:24px;height:24px;border:none;background:transparent;font-size:18px;color:#64748b;cursor:pointer;';
    closeBtn.innerHTML = '&times;';
    closeBtn.addEventListener('click', function() { state.panelOpen = false; panel.style.display = 'none'; });
    panel.appendChild(closeBtn);
    document.body.appendChild(panel);
  }
  function renderPanel() {
    if (!panel) return;
    var unread = Number(state.data?.unread || readStored() || 0);
    updateBadge('navEmailBadge', unread);
    updateBadge('navEmailMenuBadge', unread);
    updateTitle(unread);
    var side = document.getElementById('inboxUnreadCount');
    if (side) {
      side.textContent = String(unread);
      side.style.display = unread > 0 ? '' : 'none';
    }
    var head = document.createElement('div');
    head.style.cssText = 'font-size:12px;font-weight:700;color:#2563eb;margin-bottom:8px;';
    head.textContent = 'Yeni Mailler';
    var from = document.createElement('div');
    from.style.cssText = 'font-size:11px;color:#64748b;margin-bottom:4px;';
    from.textContent = readStored() > 0 ? 'Yeniden kontrol ediliyor...' : '';
    var list = document.createElement('div');
    list.className = 'mail-notify-list';
    list.style.cssText = 'max-height:280px;overflow-y:auto;';
    var items = state.data?.mails || [];
    if (!items.length) {
      list.textContent = 'Yeni mail yok';
    } else {
      items.slice(0, 5).forEach(function (m) {
        var item = document.createElement('div');
        item.style.cssText = 'padding:4px 0;border-bottom:1px solid #e2e8f0;';
        item.textContent = (m.from_name || '') + ': ' + (m.subject || '(konu yok)');
        list.appendChild(item);
      });
    }
    panel.innerHTML = '';
    panel.appendChild(head);
    panel.appendChild(list);
  }
  function claimFresh(data) {
    var latest = Number(data.latest_id || 0) || 0;
    var mails = Array.isArray(data.mails) ? data.mails : [];
    var last = readStored();
    if (last === null) {
      writeStored(latest);
      return [];
    }
    if (latest <= last) return [];
    var fresh = mails.filter(function (m) { return Number(m && m.id || 0) > last; });
    writeStored(latest);
    return fresh;
  }

  function poll() {
    var url = cfg.url;
    if (cfg.accountId) url += (url.indexOf('?') === -1 ? '?' : '&') + 'account=' + encodeURIComponent(cfg.accountId);
    if (cfg.folder) url += (url.indexOf('?') === -1 ? '?' : '&') + 'folder=' + encodeURIComponent(cfg.folder);
    return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok) return;
        state.data = d;
        applyUi(d);
        var notified = readNotified();
        var fresh = claimFresh(d).filter(function (m) { return !notified.has(m.id); });
        if (fresh && fresh.length) {
          showBrowserNotification(fresh);
          showToast(fresh);
          var newNotified = new Set(notified);
          fresh.forEach(function (m) { newNotified.add(m.id); });
          writeNotified(newNotified);
        }
        return fresh;
      })
      .catch(function () {});
  }

  function requestBrowserPermission() {
    if (!canBrowserNotify()) return Promise.resolve('unsupported');
    if (Notification.permission !== 'default') return Promise.resolve(Notification.permission);
    return new Promise(function (resolve) {
      var settled = false;
      function done(p) {
        if (settled) return;
        settled = true;
        updateBell();
        renderPanel();
        resolve(p || 'denied');
      }
      try {
        var result = Notification.requestPermission(done);
        if (result && typeof result.then === 'function') {
          result.then(done, function () { done('denied'); });
        }
      } catch (e) { done('denied'); }
    });
  }

  if (canBrowserNotify()) {
    updateBell();
    ensurePanel();
    document.addEventListener('click', function (ev) {
      if (state.panelOpen) {
        if (panel && panel.contains(ev.target)) return;
        if (toggleBtn && toggleBtn.contains(ev.target)) return;
        state.panelOpen = false;
        if (panel) panel.style.display = 'none';
      }
      var toast = document.querySelector('.mail-notify-toast');
      if (toast && !toast.contains(ev.target)) toast.remove();
    });
    if (toggleBtn) {
      toggleBtn.addEventListener('click', function (ev) {
        ev.preventDefault();
        if (Notification.permission === 'default') {
          requestBrowserPermission().then(function () { togglePanel(); });
        } else {
          togglePanel();
        }
      });
    }
  } else if (toggleBtn) {
    toggleBtn.style.display = 'none';
  }

  window.proarsMailNotify = { refresh: poll };

  poll();
  setInterval(poll, 30000);
  document.addEventListener('visibilitychange', function () {
    poll();
  });
})();

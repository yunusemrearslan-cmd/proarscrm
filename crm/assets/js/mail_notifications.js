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
  var state = { data: null, stored: null, panelOpen: false, lastNotifyAt: 0 };
  var toggleBtn = document.getElementById('mailNotifyToggle');
  var panel = null;

  function readStored() {
    try {
      var v = localStorage.getItem(storageKey);
      return v === null ? null : Number(v) || 0;
    } catch (e) { return null; }
  }
  function writeStored(v) {
    try { localStorage.setItem(storageKey, String(v)); } catch (e) {}
  }
  function badgeText(n) { n = Number(n || 0); return n > 99 ? '99+' : String(n); }

  function updateBadge(id, unread) {
    var el = document.getElementById(id);
    if (!el) return;
    el.textContent = badgeText(unread);
    el.style.display = unread > 0 ? '' : 'none';
  }

  function updateTitle(unread) {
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
    return 'Notification' in window;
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
    var latest = mails[0] || null;
    if (!latest) return;
    var count = Math.max(1, mails.length);
    var title = count > 1 ? count + ' yeni mail' : 'Yeni mail';
    var from = latest.from_name || latest.from_email || '';
    var body = (from ? from + ' — ' : '') + latest.subject;
    try {
      var n = new Notification(title, {
        body: body,
        icon: cfg.icon || undefined,
        tag: 'proars-mail-' + latest.id,
        data: { url: latest.url }
      });
      n.onclick = function () {
        try { window.focus(); } catch (e) {}
        if (latest.url) window.location.href = latest.url;
        n.close();
      };
    } catch (e) {}
  }

  function showToast(mails) {
    if (!mails || !mails.length) return;
    var old = document.querySelector('.mail-notify-toast');
    if (old) old.remove();
    var latest = mails[0];
    var count = Math.max(1, mails.length);
    var box = document.createElement('div');
    box.className = 'mail-notify-toast';
    box.setAttribute('role', 'alert');
    box.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:1090;max-width:360px;background:#fff;border:1px solid #dbe4f0;border-left:4px solid #2563eb;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:12px 14px;font-family:Inter,Arial,sans-serif;color:#0f172a;';
    var link = document.createElement('a');
    link.href = latest.url || cfg.inboxUrl || '#';
    link.style.cssText = 'display:block;color:inherit;text-decoration:none;';
    var head = document.createElement('div');
    head.style.cssText = 'font-size:12px;font-weight:700;color:#2563eb;margin-bottom:3px;';
    head.textContent = count > 1 ? count + ' yeni mail' : 'Yeni mail';
    var from = document.createElement('div');
    from.style.cssText = 'font-size:12px;color:#475569;margin-bottom:2px;';
    from.textContent = latest.from_name || latest.from_email || '';
    var subj = document.createElement('div');
    subj.style.cssText = 'font-size:13px;font-weight:600;line-height:1.35;';
    subj.textContent = latest.subject || '(konu yok)';
    link.appendChild(head);
    if (from.textContent) link.appendChild(from);
    link.appendChild(subj);
    var close = document.createElement('button');
    close.type = 'button';
    close.setAttribute('aria-label', 'Bildirimi kapat');
    close.textContent = '×';
    close.style.cssText = 'position:absolute;top:4px;right:8px;border:0;background:transparent;font-size:18px;line-height:1;color:#64748b;cursor:pointer;';
    close.addEventListener('click', function (ev) { ev.preventDefault(); ev.stopPropagation(); box.remove(); });
    box.appendChild(link);
    box.appendChild(close);
    document.body.appendChild(box);
    setTimeout(function () { if (box.parentNode) box.remove(); }, 10000);
  }

  function requestBrowserPermission() {
    if (!canBrowserNotify()) return Promise.resolve('unsupported');
    if (Notification.permission !== 'default') return Promise.resolve(Notification.permission);
    return Notification.requestPermission().then(function (p) { updateBell(); renderPanel(); return p; }).catch(function () { return 'denied'; });
  }

  function renderPanel() {
    if (!panel) return;
    var mails = (state.data && state.data.mails) ? state.data.mails : [];
    var list = panel.querySelector('.mail-notify-list');
    if (!list) return;
    list.innerHTML = '';
    if (!mails.length) {
      var empty = document.createElement('div');
      empty.style.cssText = 'padding:8px 10px;font-size:12px;color:#64748b;';
      empty.textContent = 'Okunmamış mail yok.';
      list.appendChild(empty);
    } else {
      mails.forEach(function (m) {
        var a = document.createElement('a');
        a.href = m.url || cfg.inboxUrl || '#';
        a.style.cssText = 'display:block;padding:8px 10px;border-top:1px solid #eef2f7;text-decoration:none;color:#0f172a;';
        var s = document.createElement('div');
        s.style.cssText = 'font-size:12px;font-weight:600;line-height:1.35;';
        s.textContent = m.subject || '(konu yok)';
        var f = document.createElement('div');
        f.style.cssText = 'font-size:11px;color:#64748b;margin-top:2px;';
        f.textContent = m.from_name || m.from_email || '';
        a.appendChild(s);
        if (f.textContent) a.appendChild(f);
        list.appendChild(a);
      });
    }
    var perm = panel.querySelector('.mail-notify-perm');
    if (perm) {
      if (!canBrowserNotify()) {
        perm.textContent = 'Bu tarayıcı bildirimleri desteklemiyor.';
        perm.style.display = '';
      } else if (Notification.permission === 'granted') {
        perm.textContent = 'Tarayıcı bildirimleri açık.';
        perm.style.display = '';
      } else if (Notification.permission === 'denied') {
        perm.textContent = 'Tarayıcı bildirimleri engellendi. Tarayıcı ayarlarından izin verin.';
        perm.style.display = '';
      } else {
        perm.innerHTML = '';
        var b = document.createElement('button');
        b.type = 'button';
        b.style.cssText = 'width:100%;border:0;border-top:1px solid #eef2f7;background:#f8fafc;padding:8px 10px;font-size:12px;font-weight:600;color:#2563eb;cursor:pointer;text-align:left;';
        b.textContent = 'Tarayıcı bildirimlerini aç';
        b.addEventListener('click', function (ev) {
          ev.preventDefault();
          requestBrowserPermission().then(function (p) {
            if (p === 'granted') showToast([{ id: 0, subject: 'Yeni mailler için bildirimler açık.', from_name: '', url: cfg.inboxUrl || '#' }]);
            renderPanel();
          });
        });
        perm.appendChild(b);
        perm.style.display = '';
      }
    }
  }

  function ensurePanel() {
    if (panel || !toggleBtn) return;
    var wrap = toggleBtn.parentElement;
    if (!wrap) return;
    wrap.style.position = 'relative';
    panel = document.createElement('div');
    panel.id = 'mailNotifyPanel';
    panel.style.cssText = 'display:none;position:absolute;right:0;top:calc(100% + 8px);width:300px;max-width:calc(100vw - 24px);background:#fff;border:1px solid #dbe4f0;border-radius:10px;box-shadow:0 14px 34px rgba(15,23,42,.16);z-index:1080;overflow:hidden;font-family:Inter,Arial,sans-serif;';
    var head = document.createElement('div');
    head.style.cssText = 'padding:9px 10px;font-size:12px;font-weight:700;color:#0f172a;display:flex;justify-content:space-between;align-items:center;';
    var hspan = document.createElement('span');
    hspan.textContent = 'Yeni Mailler';
    var all = document.createElement('a');
    all.href = cfg.inboxUrl || '#';
    all.textContent = 'Gelen Kutusu';
    all.style.cssText = 'font-size:11px;font-weight:600;color:#2563eb;text-decoration:none;';
    head.appendChild(hspan);
    head.appendChild(all);
    var list = document.createElement('div');
    list.className = 'mail-notify-list';
    list.style.cssText = 'max-height:280px;overflow-y:auto;';
    var perm = document.createElement('div');
    perm.className = 'mail-notify-perm';
    perm.style.cssText = 'font-size:11px;color:#64748b;padding:0;';
    panel.appendChild(head);
    panel.appendChild(list);
    panel.appendChild(perm);
    wrap.appendChild(panel);
    document.addEventListener('click', function (ev) {
      if (!state.panelOpen) return;
      if (panel.contains(ev.target) || toggleBtn.contains(ev.target)) return;
      state.panelOpen = false;
      panel.style.display = 'none';
    });
  }

  function togglePanel() {
    ensurePanel();
    if (!panel) return;
    state.panelOpen = !state.panelOpen;
    panel.style.display = state.panelOpen ? 'block' : 'none';
    if (state.panelOpen) { renderPanel(); poll({ notify: false }); }
  }

  function notify(mails) {
    if (!mails || !mails.length) return;
    var now = Date.now();
    if (now - state.lastNotifyAt < 2500) return;
    state.lastNotifyAt = now;
    showBrowserNotification(mails);
    showToast(mails);
  }

  function poll(opts) {
    opts = opts || {};
    return fetch(cfg.url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) return;
        var currentLatest = Number(d.latest_id || 0);
        var stored = readStored();
        var initial = stored === null;
        if (initial) {
          stored = opts.forceNotify ? 0 : currentLatest;
          writeStored(currentLatest);
        }
        if (currentLatest > stored) {
          var fresh = (d.mails || []).filter(function (m) { return Number(m.id) > stored; });
          if (!fresh.length && d.mails && d.mails.length) fresh = [d.mails[0]];
          if (!initial || opts.forceNotify) notify(fresh);
          writeStored(Math.max(stored, currentLatest));
        }
        state.data = d;
        applyUi(d);
      })
      .catch(function () {});
  }

  if (canBrowserNotify()) {
    updateBell();
    ensurePanel();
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

  window.proarsMailNotify = {
    refresh: function () { return poll({ notify: true }); },
    notifySync: function () { return poll({ notify: true, forceNotify: true }); }
  };

  poll({ notify: false });
  setInterval(function () { poll({ notify: true }); }, 30000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) poll({ notify: true });
  });
})();

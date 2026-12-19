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
  var lockKey = 'proars_mail_notify_lock_' + userId;
  var lockName = 'proars-mail-notify-' + userId;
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
  function readLock() {
    try { return JSON.parse(localStorage.getItem(lockKey) || 'null'); } catch (e) { return null; }
  }
  function withLocalStorageLock(fn) {
    var token = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
    var deadline = Date.now() + 1200;
    function release() {
      var cur = readLock();
      if (cur && cur.token === token) {
        try { localStorage.removeItem(lockKey); } catch (e) {}
      }
    }
    return new Promise(function (resolve) {
      function attempt() {
        var now = Date.now();
        var cur = readLock();
        if (!cur || !cur.until || cur.until <= now) {
          try {
            localStorage.setItem(lockKey, JSON.stringify({ token: token, until: now + 1500 }));
          } catch (e) { resolve(null); return; }
          setTimeout(function () {
            var check = readLock();
            if (!check || check.token !== token) {
              if (Date.now() >= deadline) { resolve(null); return; }
              setTimeout(attempt, 30);
              return;
            }
            var result = null;
            try { result = fn(); } catch (e) {} finally { release(); }
            resolve(result);
          }, 25);
        } else if (now >= deadline) {
          resolve(null);
        } else {
          setTimeout(attempt, 30);
        }
      }
      attempt();
    });
  }
  function withNotifyLock(fn) {
    if (window.isSecureContext && navigator.locks && typeof navigator.locks.request === 'function') {
      try {
        return navigator.locks.request(lockName, function () { return fn(); }).catch(function () {
          return withLocalStorageLock(fn);
        });
      } catch (e) {}
    }
    return withLocalStorageLock(fn);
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
    from.style.cssText = 'font-size:12px;color:#475569;margin-bottom:2px;';
    from.textContent = mailSender(latest);
    var subj = document.createElement('div');
    subj.style.cssText = 'font-size:13px;font-weight:600;line-height:1.35;';
    subj.textContent = mailSubject(latest);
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

  function renderPanel() {
    if (!panel) return;
    var mails = (state.data && state.data.mails) ? state.data.mails : [];
    var list = panel.querySelector('.mail-notify-list');
    if (!list) return;
    list.textContent = '';
    if (!mails.length) {
      var empty = document.createElement('div');
      empty.style.cssText = 'padding:8px 10px;font-size:12px;color:#64748b;';
      empty.textContent = 'Okunmamış mail yok.';
      list.appendChild(empty);
    } else {
      mails.forEach(function (m) {
        var a = document.createElement('a');
        a.href = safeMailUrl(m.url);
        a.style.cssText = 'display:block;padding:8px 10px;border-top:1px solid #eef2f7;text-decoration:none;color:#0f172a;';
        var s = document.createElement('div');
        s.style.cssText = 'font-size:12px;font-weight:600;line-height:1.35;';
        s.textContent = mailSubject(m);
        var f = document.createElement('div');
        f.style.cssText = 'font-size:11px;color:#64748b;margin-top:2px;';
        f.textContent = mailSender(m);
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
        perm.textContent = '';
        var b = document.createElement('button');
        b.type = 'button';
        b.style.cssText = 'width:100%;border:0;border-top:1px solid #eef2f7;background:#f8fafc;padding:8px 10px;font-size:12px;font-weight:600;color:#2563eb;cursor:pointer;text-align:left;';
        b.textContent = 'Tarayıcı bildirimlerini aç';
        b.addEventListener('click', function (ev) {
          ev.preventDefault();
          requestBrowserPermission();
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
    if (state.panelOpen) { renderPanel(); poll(); }
  }

  function notify(mails) {
    if (!mails || !mails.length) return;
    showBrowserNotification(mails);
    showToast(mails);
  }

  function claimFresh(data) {
    var latest = Number(data.latest_id || 0) || 0;
    var mails = Array.isArray(data.mails) ? data.mails : [];
    return withNotifyLock(function () {
      var last = readStored();
      if (last === null) {
        writeStored(latest);
        return [];
      }
      if (latest <= last) return [];
      var fresh = mails.filter(function (m) { return Number(m && m.id || 0) > last; });
      writeStored(latest);
      return fresh;
    }).then(function (fresh) {
      if (fresh && fresh.length) notify(fresh);
      return fresh;
    });
  }

  function poll() {
    return fetch(cfg.url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok) return;
        state.data = d;
        applyUi(d);
        return claimFresh(d);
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

  window.proarsMailNotify = { refresh: poll };

  poll();
  setInterval(poll, 30000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) poll();
  });
})();

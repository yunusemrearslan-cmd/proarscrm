/* Proars CRM - Yeni mail bildirimleri: menü sayacı, sekme başlığı, uygulama içi bildirim, tarayıcı bildirimi */
(function () {
  'use strict';

  // Konfigürasyon elementinden ayarları oku
  var cfgEl = document.getElementById('mailNotifyConfig');
  var cfg = {};
  if (cfgEl) {
    try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { cfg = {}; }
  }

  var userId = Number(cfg.userId || 0);
  var storageKey = 'proars_mail_last_id_' + userId;
  var silentHoursCache = null;
  var panelOpen = false;
  var stateData = null;
  var toggleBtn = document.getElementById('mailNotifyToggle');
  var panel = null;

  // Pruning ayarları: maksimum girdi sayısı ve eski girişler için gün sayısı threshold
  var MAX_STORED_IDS = 50;
  var PRUNE_DAYS = 30;

  // localStorage'a kaydedilen ID'ler zaman damgası ile birlikte
  function readStoredIds() {
    try {
      var raw = localStorage.getItem(storageKey);
      if (raw === null) return [];
      var ids = JSON.parse(raw);
      if (!Array.isArray(ids)) return [ids];
      var now = Date.now();
      var cutoff = PRUNE_DAYS * 24 * 60 * 60 * 1000;
      var filtered = ids.filter(function (entry) {
        return (now - entry.timestamp) < cutoff;
      });
      if (filtered.length > MAX_STORED_IDS) {
        filtered = filtered.slice(-MAX_STORED_IDS);
      }
      return filtered;
    } catch (e) { return []; }
  }

  function writeStoredIds(ids) {
    try { localStorage.setItem(storageKey, JSON.stringify(ids)); } catch (e) {}
  }

  // Basit lastID okuma: en yeni ID
  function readLastId() {
    var ids = readStoredIds();
    if (ids.length === 0) return 0;
    var lastEntry = ids[ids.length - 1];
    if (typeof lastEntry === 'number') return lastEntry;
    return Number(lastEntry.id || 0);
  }

  // Ensure storage is initialized before first poll; do not overwrite a pre-set 0
  var rawStored = localStorage.getItem(storageKey);
  if (rawStored === null) {
    writeStoredIds([]);
  }
  // Web Locks feature detection: just check if API exists (do not await here)
  var lockSupported = false;
  try {
    if (navigator.locks && typeof navigator.locks.request === 'function') {
      lockSupported = true;
    }
  } catch (e) { lockSupported = false; }

  // Guarded refresh: Web Locks first, localStorage fallback, poll always runs.
  // Lock is best-effort: never blocks refresh, failures disable Web Locks for future calls.
  async function guardedRefresh() {
    var pollRan = false;

    // Try Web Locks first (best-effort, with 5s timeout)
    if (lockSupported) {
      try {
        await Promise.race([
          navigator.locks.request('proarsMailRefresh', async function (lock) {
            await poll();
            pollRan = true;
          }),
          new Promise(function (resolve, reject) {
            setTimeout(function () { reject(new Error('lock timeout')); }, 15000);
          })
        ]);
        return; // poll already ran inside lock
      } catch (e) {
        // Lock failed or timed out: disable for future calls, fall through
        lockSupported = false;
        if (pollRan) return;
      }
    }

    // Fallback: localStorage timestamp lock (best-effort)
    // Only run poll if no other tab is currently holding the lock
    try {
      var lsKey = 'proarsMailRefreshLock_' + userId;
      var ls = localStorage.getItem(lsKey);
      var now = Date.now();
      var lockHeld = ls && (now - parseInt(ls) < 15000);
      if (!lockHeld) {
        localStorage.setItem(lsKey, now);
        // Always run poll if it hasn't already (lock failure never prevents refresh)
        if (!pollRan) {
          try { await poll(); } catch (e) {}
        }
        // Clean up localStorage lock (best-effort)
        try { localStorage.removeItem(lsKey); } catch (e) {}
      }
      // else: another tab holds the lock, skip poll to avoid duplicates
    } catch (e) {
      // On error, still try to poll
      if (!pollRan) {
        try { await poll(); } catch (e) {}
      }
    }
  }

  // Dışarıdan erişim noktası: guardedRefresh tek noktadan erişilir.
  window.proarsMailNotify = { refresh: guardedRefresh };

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

  function readSilentSettings() {
    if (silentHoursCache !== null) return silentHoursCache;
    try {
      var raw = localStorage.getItem('proars_mail_notify_settings_' + userId);
      if (raw) {
        var s = JSON.parse(raw);
        if (s && s.silentEnabled) {
          var sh = parseInt((s.silentStart || '22:00').split(':')[0], 10);
          var sm = parseInt((s.silentStart || '22:00').split(':')[1], 10);
          var eh = parseInt((s.silentEnd || '07:00').split(':')[0], 10);
          var em = parseInt((s.silentEnd || '07:00').split(':')[1], 10);
          var result = [{ start: sh + sm / 60, end: eh + em / 60 }];
          silentHoursCache = result;
          return result;
        }
      }
    } catch (e) {}
    silentHoursCache = cfg.silentHours || [];
    return silentHoursCache;
  }

  function readNotificationSettings() {
    try {
      var raw = localStorage.getItem('proars_mail_notify_settings_' + userId);
      if (raw) return JSON.parse(raw);
    } catch (e) {}
    return {
      notifyNewMail: true,
      notifySyncStatus: true,
      notifyErrors: true,
      browserToasts: true
    };
  }

  function isSilentHour() {
    var silentHours = readSilentSettings();
    if (!silentHours || !silentHours.length) return false;
    var now = new Date();
    var hour = now.getHours();
    var minute = now.getMinutes();
    var time = hour * 60 + minute;
    for (var i = 0; i < silentHours.length; i++) {
      var sh = silentHours[i].start;
      var eh = silentHours[i].end;
      // start/end are now in minutes (not hours)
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

  function canBrowserNotify() { return 'Notification' in window && typeof Notification === 'function'; }
  function updateBell() {
    if (!toggleBtn) return;
    if (!canBrowserNotify()) { toggleBtn.style.display = 'none'; return; }
    var icon = document.getElementById('mailNotifyIcon');
    var granted = Notification.permission === 'granted';
    if (icon) icon.className = granted ? 'bi bi-bell-fill' : 'bi bi-bell';
    toggleBtn.title = granted ? 'Mail bildirimleri açık' : 'Yeni mail bildirimleri';
  }

  function onboardingDismissed() { try { return localStorage.getItem('proars_mail_notify_onboarded_' + userId) === '1'; } catch (e) { return false; } }
  function markOnboarded() { try { localStorage.setItem('proars_mail_notify_onboarded_' + userId, '1'); } catch (e) {} }
  function showOnboardingPrompt() {
    if (!toggleBtn || !canBrowserNotify()) return;
    if (Notification.permission !== 'default') return;
    if (onboardingDismissed()) return;
    if (document.getElementById('mailNotifyOnboard')) return;
    var tip = document.createElement('div');
    tip.id = 'mailNotifyOnboard';
    tip.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:1091;max-width:min(320px,calc(100vw - 36px));background:#fff;border:1px solid #dbe4f0;border-left:4px solid #2563eb;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:12px 14px;font-family:Inter,Arial,sans-serif;color:#0f172a;font-size:13px;';
    var title = document.createElement('div');
    title.style.cssText = 'font-weight:700;color:#2563eb;margin-bottom:4px;';
    title.textContent = 'Yeni mail bildirimleri';
    var body = document.createElement('div');
    body.style.cssText = 'color:#475569;margin-bottom:8px;';
    body.textContent = 'Yeni mail geldiğinde tarayıcı bildirimi ve uygulama içi bildirim almak için zil simgesine tıklayın ve izin verin.';
    var actions = document.createElement('div');
    actions.style.cssText = 'display:flex;gap:8px;align-items:center;';
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.style.cssText = 'background:#2563eb;color:#fff;border:none;border-radius:6px;padding:6px 12px;font-size:12px;font-weight:600;cursor:pointer;';
    btn.textContent = 'İzin ver';
    btn.addEventListener('click', function (ev) {
      ev.preventDefault();
      requestBrowserPermission().then(function (p) {
        markOnboarded();
        if (tip.parentNode) tip.parentNode.removeChild(tip);
        updateBell();
      });
    });
    var settingsLink = document.createElement('a');
    settingsLink.href = (cfg.inboxUrl || '').replace(/modules\/email\/index\.php$/, 'modules/email/notification_settings.php');
    settingsLink.style.cssText = 'background:transparent;color:#2563eb;border:none;font-size:12px;cursor:pointer;padding:6px 4px;text-decoration:none;';
    settingsLink.textContent = 'Ayarlar';
    settingsLink.target = '_blank';

    var dismiss = document.createElement('button');
    dismiss.type = 'button';
    dismiss.style.cssText = 'background:transparent;color:#64748b;border:none;font-size:12px;cursor:pointer;padding:6px 4px;';
    dismiss.textContent = 'Daha sonra';
    dismiss.addEventListener('click', function () {
      markOnboarded();
      if (tip.parentNode) tip.parentNode.removeChild(tip);
    });
    actions.appendChild(btn);
    actions.appendChild(settingsLink);
    actions.appendChild(dismiss);
    tip.appendChild(title);
    tip.appendChild(body);
    tip.appendChild(actions);
    document.body.appendChild(tip);
  }
  function showBrowserNotification(mails) {
    if (!canBrowserNotify() || Notification.permission !== 'granted') return;
    if (isSilentHour()) return;
    var settings = readNotificationSettings();
    if (!settings.notifyNewMail) return;
    if (settings.browserToasts) return;  // Let showToast handle it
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
    var settings = readNotificationSettings();
    if (settings.browserToasts) return;  // Let showBrowserNotification handle it
    if (!settings.notifySyncStatus && !settings.notifyErrors) return;
    var latest = mails[0];
    var box = document.createElement('div');
    box.className = 'mail-notify-toast';
    box.setAttribute('role', 'status');
    box.setAttribute('aria-live', 'polite');
    box.setAttribute('aria-atomic', 'true');
    box.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:1090;max-width:360px;background:#fff;border:1px solid #dbe4f0;border-left:4px solid #2563eb;border-radius:10px;box-shadow:0 12px 32px rgba(15,23,42,.18);padding:12px 14px;font-family:Inter,Arial,sans-serif;color:#0f172a;';
    var link = document.createElement('a');
    link.href = safeMailUrl(latest.url);
    link.style.cssText = 'display:block;color:inherit;text-decoration:none;';
    link.textContent = mailLabel(mails.length) + ' - ' + mailSender(latest);
    box.appendChild(link);
    document.body.appendChild(box);
    setTimeout(function () { if (box.parentNode) box.parentNode.removeChild(box); }, 5000);
  }
  function togglePanel() {
    ensurePanel();
    if (!panel) return;
    panelOpen = !panelOpen;
    panel.style.display = panelOpen ? 'block' : 'none';
    if (panelOpen) { renderPanel(); poll(); }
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
    closeBtn.addEventListener('click', function() { panelOpen = false; panel.style.display = 'none'; });
    panel.appendChild(closeBtn);
    document.body.appendChild(panel);
  }
  function renderPanel() {
    if (!panel) return;
    var items = (stateData && stateData.mails) || [];
    var list = panel.querySelector('.mail-notify-list');
    if (!list) {
      list = document.createElement('div');
      list.className = 'mail-notify-list';
      list.style.cssText = 'max-height:280px;overflow-y:auto;';
      panel.appendChild(list);
    }
    list.innerHTML = '';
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
  }
  function claimFresh(data) {
    var latest = Number(data.latest_id || 0) || 0;
    var mails = Array.isArray(data.mails) ? data.mails : [];
    var last = readLastId();
    if (latest <= last) return [];
    var fresh = mails.filter(function (m) { return Number(m && m.id || 0) > last; });
    // Son ID'yi kaydet (pruning ile birlikte)
    var stored = readStoredIds();
    // Aynı ID'yi ekleme (tekil)
    var already = stored.some(function (e) { return e.id == latest; });
    if (!already) {
      stored.push({ id: latest, timestamp: Date.now() });
      // Maksimum sayiya kadar kisa\'
      if (stored.length > MAX_STORED_IDS) {
        stored = stored.slice(-MAX_STORED_IDS);
      }
      writeStoredIds(stored);
    }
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
        stateData = d;
        applyUi(d);
        var fresh = claimFresh(d);
        if (fresh && fresh.length) {
          showBrowserNotification(fresh);
          showToast(fresh);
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
    showOnboardingPrompt();
    document.addEventListener('click', function (ev) {
      if (panelOpen) {
        if (panel && panel.contains(ev.target)) return;
        if (toggleBtn && toggleBtn.contains(ev.target)) return;
        panelOpen = false;
        if (panel) panel.style.display = 'none';
      }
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

  poll();
  setInterval(poll, 30000);
  document.addEventListener('visibilitychange', function () { poll(); });
})();
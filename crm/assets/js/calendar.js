/* ============================================================
   Proars CRM — Takvim Modülü (canlı)
   Veri: window.CALENDAR_DATA (index.php tarafından gerçek
   kayıtlardan üretilir). Görünümler: ay, hafta, gün, ajanda.
   ============================================================ */
(function () {
  'use strict';

  var DATA = window.CALENDAR_DATA || {};
  var EVENTS = DATA.events || [];
  var TODAY = DATA.today || '';

  var TYPE_LABELS = {
    call: 'Arama',
    meeting: 'Toplantı',
    email: 'E-posta',
    note: 'Not',
    follow_up: 'Takip',
    reminder: 'Hatırlatma',
    po: 'Satın Alma Siparişi',
    quote: 'Teklif',
    contract: 'Sözleşme',
    demo: 'Demo'
  };
  var WD_LONG = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];
  var WD_SHORT = ['Paz', 'Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt'];
  var MONTHS = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
  var AGENDA_PAGE_SIZE = 10;

  var EVENT_MAP = {};
  EVENTS.forEach(function (e) { EVENT_MAP[String(e.id)] = e; });

  function pad(n) { return n < 10 ? '0' + n : '' + n; }
  function iso(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function parseISO(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
  function addDays(d, n) { var x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() + n); return x; }
  function toMin(t) { var p = (t || '00:00').split(':'); return (+p[0]) * 60 + (+p[1]); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function typeOf(e) { return TYPE_LABELS[e.type] ? e.type : 'note'; }
  function sortKey(e) { return e.date + (e.start || '00:00'); }

  var state = {
    view: 'month',
    cursor: parseISO(TODAY || iso(new Date())),
    search: '',
    type: '',
    owner: '',
    agendaPage: 1,
    agendaScopeKey: ''
  };
  var lastViewBeforeForm = 'month';

  function filtered() {
    var q = state.search.toLowerCase().trim();
    return EVENTS.filter(function (e) {
      if (state.type && e.type !== state.type) return false;
      if (state.owner && e.owner !== state.owner) return false;
      if (q) {
        var hay = (e.title + ' ' + e.customer + ' ' + e.owner + ' ' + (TYPE_LABELS[e.type] || '')).toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    }).sort(function (a, b) { return sortKey(a).localeCompare(sortKey(b)); });
  }

  function eventsOn(dateStr, list) {
    return list.filter(function (e) { return e.date === dateStr; });
  }

  function eventsInMonth(list, date) {
    var y = date.getFullYear(), m = date.getMonth();
    return list.filter(function (e) {
      var d = parseISO(e.date);
      return d.getFullYear() === y && d.getMonth() === m;
    });
  }

  function typePill(type) {
    var t = typeOf({ type: type });
    return '<span class="type-pill type-' + t + '">' + esc(TYPE_LABELS[t]) + '</span>';
  }

  function chip(e, withTime) {
    var t = typeOf(e);
    return '<button type="button" class="ev-chip type-' + t + '" data-id="' + esc(e.id) + '" title="' + esc(e.title) + '">' +
      (withTime && e.start ? '<span class="ev-time">' + esc(e.start) + '</span>' : '') +
      '<span class="ev-title">' + esc(e.title) + '</span></button>';
  }

  function fmtLong(d) {
    return d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + ', ' + WD_LONG[d.getDay()];
  }

  function updatePeriodLabel() {
    var d = state.cursor, lbl;
    var v = state.view === 'form' ? (lastViewBeforeForm || 'month') : state.view;
    if (v === 'month') {
      lbl = MONTHS[d.getMonth()] + ' ' + d.getFullYear();
    } else if (v === 'week') {
      var mon = addDays(d, -((d.getDay() + 6) % 7));
      var sun = addDays(mon, 6);
      lbl = mon.getDate() + ' – ' + sun.getDate() + ' ' + MONTHS[sun.getMonth()] + ' ' + sun.getFullYear();
    } else if (v === 'day') {
      lbl = fmtLong(d);
    } else {
      lbl = 'Ajanda · ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
    }
    document.getElementById('periodLabel').textContent = lbl;
  }

  /* ---------- Ay görünümü ---------- */
  function renderMonth(list) {
    var y = state.cursor.getFullYear(), m = state.cursor.getMonth();
    var first = new Date(y, m, 1);
    var offset = (first.getDay() + 6) % 7; // Pazartesi başlangıç
    var daysInMonth = new Date(y, m + 1, 0).getDate();
    var totalCells = Math.ceil((offset + daysInMonth) / 7) * 7;
    var start = addDays(first, -offset);
    var grid = document.getElementById('monthGrid');
    var html = '';
    var monthCount = 0;

    for (var i = 0; i < totalCells; i++) {
      var d = addDays(start, i);
      var ds = iso(d);
      var out = d.getMonth() !== m;
      var evs = eventsOn(ds, list);
      if (!out) monthCount += evs.length;
      var isToday = ds === TODAY;
      html += '<div class="day-cell' + (out ? ' is-out' : '') + (isToday ? ' is-today' : '') + '" data-date="' + ds + '">';
      html += '<div class="day-top"><span class="day-num">' + d.getDate() + '</span>';
      if (evs.length > 3) html += '<span class="day-count">' + evs.length + '</span>';
      html += '</div>';
      evs.slice(0, 3).forEach(function (e) { html += chip(e, false); });
      if (evs.length > 3) {
        html += '<button type="button" class="ev-more" data-more="' + ds + '">+' + (evs.length - 3) + ' daha</button>';
      }
      html += '</div>';
    }
    grid.innerHTML = html;

    // Mobil kompakt liste: seçili ayın etkinlik günleri
    var mobileHtml = '';
    var d2 = new Date(y, m, 1);
    while (d2.getMonth() === m) {
      var ds2 = iso(d2);
      var dayEvs = eventsOn(ds2, list);
      if (dayEvs.length) {
        var todayCls = ds2 === TODAY ? ' is-today' : '';
        mobileHtml += '<div class="m-list-day' + todayCls + '">';
        mobileHtml += '<div class="m-date"><span class="d">' + d2.getDate() + '</span><span class="w">' + WD_SHORT[d2.getDay()] + '</span></div>';
        mobileHtml += '<div class="m-events">';
        dayEvs.forEach(function (e) { mobileHtml += chip(e, true); });
        mobileHtml += '</div></div>';
      }
      d2 = addDays(d2, 1);
    }
    if (!mobileHtml) mobileHtml = '<div class="empty-note">Bu ay için etkinlik yok.</div>';
    document.getElementById('monthMobileList').innerHTML = mobileHtml;
    document.getElementById('mobileMonthLabel').textContent = MONTHS[m] + ' ' + y + ' · Etkinlikler';
    document.getElementById('mobileCount').textContent = monthCount + ' etkinlik';
  }

  /* ---------- Hafta görünümü ---------- */
  function renderWeek(list) {
    var d = state.cursor;
    var mon = addDays(d, -((d.getDay() + 6) % 7));
    var html = '';
    for (var i = 0; i < 7; i++) {
      var day = addDays(mon, i);
      var ds = iso(day);
      var evs = eventsOn(ds, list);
      var isToday = ds === TODAY;
      html += '<div class="week-col' + (isToday ? ' is-today' : '') + '">';
      html += '<div class="week-col-head"><span class="wd">' + WD_SHORT[day.getDay()] + '</span><span class="dn">' + day.getDate() + ' ' + MONTHS[day.getMonth()].slice(0, 3) + '</span></div>';
      html += '<div class="week-col-body">';
      evs.forEach(function (e) { html += chip(e, true); });
      html += '</div></div>';
    }
    document.getElementById('weekGrid').innerHTML = html;
  }

  /* ---------- Gün görünümü ---------- */
  function renderDay(list) {
    var d = state.cursor;
    var ds = iso(d);
    var evs = eventsOn(ds, list);
    var timed = evs.filter(function (e) { return !!e.start; });
    var untimed = evs.filter(function (e) { return !e.start; });
    var START_H = 8, END_H = 18, H = 56;
    document.getElementById('dayHeadLabel').textContent = fmtLong(d);

    var hoursHtml = '';
    for (var h = START_H; h <= END_H; h++) {
      hoursHtml += '<div class="day-hour">' + pad(h) + ':00</div>';
    }
    document.getElementById('dayHours').innerHTML = hoursHtml;

    var track = document.getElementById('dayTrack');
    track.style.height = ((END_H - START_H) * H) + 'px';
    var trackHtml = '';
    timed.forEach(function (e) {
      var s = Math.max(toMin(e.start), START_H * 60);
      var en = e.end ? toMin(e.end) : Math.min(s + 30, END_H * 60);
      if (en <= s) en = Math.min(s + 30, END_H * 60);
      en = Math.min(en, END_H * 60);
      var top = (s - START_H * 60) / 60 * H;
      var height = Math.max(28, (en - s) / 60 * H - 4);
      var isShort = (en - s) <= 35;
      var t = typeOf(e);
      trackHtml += '<button type="button" class="day-ev type-' + t + (isShort ? ' is-short' : '') + '" data-id="' + esc(e.id) + '" style="top:' + top + 'px;height:' + height + 'px">' +
        '<span class="s"><span class="t">' + esc(e.start) + (e.end ? ' – ' + esc(e.end) : '') + '</span>' + esc(e.title) + '</span>' +
        '<span class="m">' + esc(e.customer) + (e.owner ? ' · ' + esc(e.owner) : '') + '</span>' +
        '</button>';
    });
    if (!timed.length) {
      trackHtml += '<div class="empty-note">Bu gün için saatli etkinlik yok.</div>';
    }
    track.innerHTML = trackHtml;

    var untimedEl = document.getElementById('dayUntimed');
    if (untimed.length) {
      var uHtml = '<div class="ut-title">Saatsiz etkinlikler</div>';
      untimed.forEach(function (e) { uHtml += chip(e, false); });
      untimedEl.innerHTML = uHtml;
      untimedEl.hidden = false;
    } else {
      untimedEl.innerHTML = '';
      untimedEl.hidden = true;
    }
  }

  /* ---------- Ajanda ---------- */
  function renderAgenda(list) {
    var body = document.getElementById('agendaBody');
    var pager = document.getElementById('agendaPager');
    var prev = document.getElementById('agendaPrev');
    var next = document.getElementById('agendaNext');
    var info = document.getElementById('agendaPageInfo');
    var scope = eventsInMonth(list, state.cursor);
    var scopeKey = state.cursor.getFullYear() + '-' + state.cursor.getMonth() + '|' + state.search + '|' + state.type + '|' + state.owner;
    if (state.agendaScopeKey !== scopeKey) {
      state.agendaScopeKey = scopeKey;
      state.agendaPage = 1;
    }
    var total = scope.length;
    var totalPages = Math.max(1, Math.ceil(total / AGENDA_PAGE_SIZE));
    if (state.agendaPage > totalPages) state.agendaPage = totalPages;
    if (state.agendaPage < 1) state.agendaPage = 1;
    var start = (state.agendaPage - 1) * AGENDA_PAGE_SIZE;
    var pageList = scope.slice(start, start + AGENDA_PAGE_SIZE);

    if (!total) {
      body.innerHTML = '<tr><td colspan="6" class="empty-note">Bu dönemde filtrelere uygun etkinlik bulunamadı.</td></tr>';
    } else {
      var html = '';
      pageList.forEach(function (e) {
        var d = parseISO(e.date);
        var timeText = e.start ? (esc(e.start) + (e.end ? ' – ' + esc(e.end) : '')) : '—';
        html += '<tr data-id="' + esc(e.id) + '">' +
          '<td data-label="Tarih"><div class="agenda-cell-main agenda-date"><strong>' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + '</strong><span>' + WD_LONG[d.getDay()] + '</span></div></td>' +
          '<td data-label="Saat" class="agenda-time"><span class="agenda-cell-main">' + timeText + '</span></td>' +
          '<td data-label="Tür"><span class="agenda-cell-main">' + typePill(e.type) + '</span></td>' +
          '<td data-label="Konu" class="agenda-subject"><div class="agenda-cell-main"><span class="agenda-sub">' + esc(e.title) + '</span><div class="agenda-meta">' + esc(e.customer) + '<span class="agenda-meta-owner">' + (e.owner ? (e.customer ? ' · ' : '') + esc(e.owner) : '') + '</span></div></div></td>' +
          '<td data-label="Sorumlu"><span class="agenda-cell-main">' + esc(e.owner || '—') + '</span></td>' +
          '<td data-label="İşlem" class="text-end"><span class="agenda-cell-main"><button type="button" class="btn btn-sm btn-outline-primary ev-open" data-id="' + esc(e.id) + '" aria-label="Etkinliği görüntüle"><i class="bi bi-eye"></i><span class="agenda-action-label ms-1">Görüntüle</span></button></span></td>' +
          '</tr>';
      });
      body.innerHTML = html;
    }
    document.getElementById('agendaCount').textContent = total + ' kayıt';
    if (pager && prev && next && info) {
      pager.hidden = totalPages <= 1;
      prev.disabled = state.agendaPage <= 1;
      next.disabled = state.agendaPage >= totalPages;
      info.textContent = total > 0
        ? (start + 1) + '–' + Math.min(start + AGENDA_PAGE_SIZE, total) + ' / ' + total + ' · Sayfa ' + state.agendaPage + '/' + totalPages
        : '';
    }
  }

  /* ---------- Yaklaşan etkinlikler ---------- */
  function renderUpcoming() {
    var list = EVENTS.filter(function (e) { return e.date >= TODAY; })
      .sort(function (a, b) { return sortKey(a).localeCompare(sortKey(b)); })
      .slice(0, 6);
    var html = '';
    list.forEach(function (e) {
      var d = parseISO(e.date);
      var t = typeOf(e);
      html += '<li class="list-row" data-id="' + esc(e.id) + '" tabindex="0" role="button">' +
        '<span class="date-badge"><span class="m">' + MONTHS[d.getMonth()].slice(0, 3) + '</span><span class="d">' + d.getDate() + '</span></span>' +
        '<div class="list-main"><div class="list-title">' + esc(e.title) + '</div>' +
        '<div class="list-meta">' + (e.start ? esc(e.start) + ' · ' : '') + esc(e.customer) + '</div></div>' +
        '<span class="type-pill type-' + t + ' d-none d-xl-inline-flex">' + esc(TYPE_LABELS[t]) + '</span>' +
        '</li>';
    });
    document.getElementById('upcomingList').innerHTML = html || '<li class="empty-note">Yaklaşan etkinlik yok.</li>';
  }

  function renderAll() {
    var list = filtered();
    renderMonth(list);
    renderWeek(list);
    renderDay(list);
    renderAgenda(list);
    renderUpcoming();
    updatePeriodLabel();
  }

  function setView(view) {
    state.view = view;
    ['month', 'week', 'day', 'agenda', 'form'].forEach(function (v) {
      var p = document.getElementById('panel-' + v);
      if (p) p.hidden = (v !== view);
    });
    if (view !== 'form') {
      document.querySelectorAll('.view-tab').forEach(function (t) {
        var on = t.getAttribute('data-view') === view;
        t.classList.toggle('is-active', on);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
      });
    }
    updatePeriodLabel();
  }

  /* ---------- Önizleme penceresi ---------- */
  var modal = document.getElementById('eventModal');
  function openEvent(id) {
    var e = EVENT_MAP[String(id)];
    if (!e) return;
    var d = parseISO(e.date);
    var t = typeOf(e);
    var pill = document.getElementById('mTypePill');
    pill.className = 'type-pill type-' + t;
    pill.textContent = TYPE_LABELS[t];
    document.getElementById('mTitle').textContent = e.title;
    document.getElementById('mWhen').textContent = fmtLong(d) + ' · ' + (e.start ? e.start + (e.end ? ' – ' + e.end : '') : 'Saat belirtilmemiş');
    document.getElementById('mCustomer').textContent = e.customer || '—';
    document.getElementById('mOwner').textContent = e.owner || '—';
    document.getElementById('mType').textContent = TYPE_LABELS[t];
    document.getElementById('mNote').textContent = e.note || 'Not yok.';
    var openLink = document.getElementById('mOpenActivity');
    if (e.url) {
      openLink.href = e.url;
      openLink.classList.remove('d-none');
      openLink.innerHTML = '<i class="bi bi-box-arrow-up-right me-1"></i> ' + esc(e.urlLabel || 'Kaydı aç');
    } else {
      openLink.classList.add('d-none');
    }
    var modalDeleteForm = document.getElementById('mDeleteActivityForm');
    if (modalDeleteForm) {
      var deleteInput = document.getElementById('mDeleteActivityId');
      var canDelete = !!e.activityId;
      deleteInput.value = canDelete ? String(e.activityId) : '';
      modalDeleteForm.hidden = !canDelete;
    }
    modal.classList.add('is-open');
    document.getElementById('mClose').focus();
  }
  function closeModal() { modal.classList.remove('is-open'); }

  function openForm() {
    if (state.view !== 'form') lastViewBeforeForm = state.view;
    setView('form');
    var t = document.getElementById('fTitle');
    if (t) t.focus();
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
  function closeForm() {
    setView(lastViewBeforeForm || 'month');
  }

  /* ---------- Olaylar ---------- */
  document.querySelectorAll('.view-tab').forEach(function (t) {
    t.addEventListener('click', function () { setView(t.getAttribute('data-view')); });
  });

  document.getElementById('btnPrev').addEventListener('click', function () {
    var d = state.cursor;
    if (state.view === 'month') { state.cursor = new Date(d.getFullYear(), d.getMonth() - 1, 1); }
    else if (state.view === 'week') { state.cursor = addDays(d, -7); }
    else if (state.view === 'day') { state.cursor = addDays(d, -1); }
    else { state.cursor = new Date(d.getFullYear(), d.getMonth() - 1, Math.min(d.getDate(), 28)); }
    renderAll();
  });
  document.getElementById('btnNext').addEventListener('click', function () {
    var d = state.cursor;
    if (state.view === 'month') { state.cursor = new Date(d.getFullYear(), d.getMonth() + 1, 1); }
    else if (state.view === 'week') { state.cursor = addDays(d, 7); }
    else if (state.view === 'day') { state.cursor = addDays(d, 1); }
    else { state.cursor = new Date(d.getFullYear(), d.getMonth() + 1, Math.min(d.getDate(), 28)); }
    renderAll();
  });
  function goToday() {
    if (TODAY) state.cursor = parseISO(TODAY);
    renderAll();
  }
  document.getElementById('btnTodayTop').addEventListener('click', goToday);

  var btnNewTop = document.getElementById('btnNewTop');
  if (btnNewTop) btnNewTop.addEventListener('click', openForm);
  var btnFormCancel = document.getElementById('btnFormCancel');
  if (btnFormCancel) btnFormCancel.addEventListener('click', closeForm);
  var btnFormCancelTop = document.getElementById('btnFormCancelTop');
  if (btnFormCancelTop) btnFormCancelTop.addEventListener('click', closeForm);
  var mNewBtn = document.getElementById('mNewBtn');
  if (mNewBtn) mNewBtn.addEventListener('click', function () { closeModal(); openForm(); });
  document.getElementById('mClose').addEventListener('click', closeModal);
  modal.addEventListener('click', function (ev) { if (ev.target === modal) closeModal(); });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeModal(); });

  var eventForm = document.getElementById('eventForm');
  if (eventForm) eventForm.addEventListener('submit', function (ev) {
    var title = document.getElementById('fTitle').value.trim();
    var date = document.getElementById('fDate').value;
    var start = document.getElementById('fStart').value;
    var end = document.getElementById('fEnd').value;
    if (!title) {
      ev.preventDefault();
      document.getElementById('fTitle').classList.add('is-invalid');
      document.getElementById('fTitle').focus();
      return;
    }
    document.getElementById('fTitle').classList.remove('is-invalid');
    if (!date) {
      ev.preventDefault();
      document.getElementById('fDate').classList.add('is-invalid');
      document.getElementById('fDate').focus();
      return;
    }
    document.getElementById('fDate').classList.remove('is-invalid');
    if (start && end && end <= start) {
      ev.preventDefault();
      document.getElementById('fEnd').classList.add('is-invalid');
      document.getElementById('fEnd').focus();
      alert('Bitiş saati başlangıç saatinden sonra olmalı.');
      return;
    }
    document.getElementById('fEnd').classList.remove('is-invalid');
  });

  var deleteForm = document.getElementById('mDeleteActivityForm');
  if (deleteForm) {
    deleteForm.addEventListener('submit', function (ev) {
      if (!window.confirm('Bu aktiviteyi silmek istediğinize emin misiniz? Kayıt iptal edilip arşivlenecek.')) {
        ev.preventDefault();
        return;
      }
      var btn = document.getElementById('mDeleteActivityBtn');
      if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Yükleniyor...';
      }
    });
  }

  function onFilterChange() {
    state.search = document.getElementById('filterSearch').value;
    state.type = document.getElementById('filterType').value;
    state.owner = document.getElementById('filterOwner').value;
    renderAll();
  }
  document.getElementById('filterSearch').addEventListener('input', onFilterChange);
  document.getElementById('filterType').addEventListener('change', onFilterChange);
  document.getElementById('filterOwner').addEventListener('change', onFilterChange);

  var agendaPrev = document.getElementById('agendaPrev');
  if (agendaPrev) agendaPrev.addEventListener('click', function () {
    if (state.agendaPage <= 1) return;
    state.agendaPage--;
    renderAgenda(filtered());
    var panel = document.getElementById('panel-agenda');
    if (panel && panel.scrollIntoView) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  var agendaNext = document.getElementById('agendaNext');
  if (agendaNext) agendaNext.addEventListener('click', function () {
    state.agendaPage++;
    renderAgenda(filtered());
    var panel = document.getElementById('panel-agenda');
    if (panel && panel.scrollIntoView) panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  // Çip / satır tıklamaları (delegasyon)
  document.addEventListener('click', function (ev) {
    var more = ev.target.closest('.ev-more');
    if (more) {
      var moreDate = more.getAttribute('data-more');
      if (moreDate) state.cursor = parseISO(moreDate);
      setView('agenda');
      renderAll();
      return;
    }
    var open = ev.target.closest('[data-id], .ev-open');
    if (open) {
      var holder = open.closest('[data-id]') || open;
      var id = holder.getAttribute('data-id') || open.getAttribute('data-id');
      if (id) openEvent(id);
    }
  });
  document.getElementById('upcomingList').addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && ev.target.closest('[data-id]')) {
      openEvent(ev.target.closest('[data-id]').getAttribute('data-id'));
    }
  });

  renderAll();
   setView('month');

  if (/[?&]open=form\b/.test(window.location.search) && btnNewTop) {
    openForm();
  }
})();

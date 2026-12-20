/* Proars CRM / IT SM - Çağrı Merkezi widget ve yardımcıları */
(function () {
    'use strict';
    var cfgEl = document.getElementById('pcallsConfig');
    if (!cfgEl) { return; }
    var cfg = {};
    try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { return; }
    function $(id) { return document.getElementById(id); }
    var state = {
        call: null, hidden: false, dirty: false, saving: false, saveTimer: null,
        tickTimer: null, pollTimer: null, muted: false, consult: false,
        pendingAction: null, allowLeave: false, lastNote: '', outcomesSig: ''
    };
    var STATUS = { ringing: 'Aranıyor', answered: 'Görüşmede', held: 'Beklemede', ended: 'Sonlandı' };

    function api(action, data) {
        var params = new URLSearchParams();
        params.set('action', action);
        params.set('csrf_token', cfg.csrf || '');
        Object.keys(data || {}).forEach(function (k) {
            if (data[k] !== undefined && data[k] !== null) { params.set(k, data[k]); }
        });
        return fetch(cfg.apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-CSRF-Token': cfg.csrf || '' },
            body: params.toString()
        }).then(function (res) {
            return res.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı.' }; }).then(function (json) {
                if (!res.ok || !json.ok) { throw new Error(json.error || ('İşlem başarısız (HTTP ' + res.status + ').')); }
                return json;
            });
        });
    }
    function showError(msg) {
        var el = $('pcallsError');
        if (!el) { return; }
        el.textContent = msg || 'Bir hata oluştu.';
        el.classList.add('is-visible');
    }
    function clearError() {
        var el = $('pcallsError');
        if (el) { el.classList.remove('is-visible'); el.textContent = ''; }
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h > 0 ? pad(h) + ':' : '') + pad(m) + ':' + pad(s);
    }
    function parseTime(str) {
        if (!str) { return 0; }
        var t = Date.parse(String(str).replace(' ', 'T'));
        return isNaN(t) ? 0 : t;
    }
    function elapsed() {
        var c = state.call;
        if (!c) { return 0; }
        if (c.status === 'ended') { return c.duration_seconds || 0; }
        var base = parseTime(c.answered_at || c.started_at);
        return base ? Math.max(0, (Date.now() - base) / 1000) : 0;
    }
    function updateTimer() {
        var c = state.call;
        if (!c) { return; }
        var txt = fmt(elapsed());
        $('pcallsTimer').textContent = txt;
        $('pcallsPillTimer').textContent = txt;
    }
    function activeOrDirty() {
        return state.dirty || (state.call && state.call.status !== 'ended');
    }
    function renderOutcomes(list) {
        if (!list) { return; }
        var sig = list.map(function (o) { return o.id + ':' + o.label; }).join('|');
        if (sig === state.outcomesSig) { return; }
        state.outcomesSig = sig;
        var sel = $('pcallsOutcome');
        var current = sel.value;
        sel.innerHTML = '<option value="0">Seçiniz</option>';
        list.forEach(function (o) {
            var opt = document.createElement('option');
            opt.value = String(o.id);
            opt.textContent = o.label;
            sel.appendChild(opt);
        });
        if (state.call && state.call.outcome_id) { sel.value = String(state.call.outcome_id); }
        else if (current && sel.querySelector('option[value="' + current + '"]')) { sel.value = current; }
    }
    function render() {
        var c = state.call;
        var win = $('pcallsWindow');
        if (!c) { return; }
        var ended = c.status === 'ended';
        win.classList.toggle('is-inbound', c.direction === 'inbound' && !ended);
        win.classList.toggle('is-ended', ended);
        $('pcallsTitle').textContent = ended ? 'Çağrı Özeti' : (c.direction === 'inbound' ? 'Gelen Arama' : 'Giden Arama');
        var num = c.direction === 'inbound' ? c.from_number : c.to_number;
        $('pcallsCardName').textContent = c.customer_name || 'Bilinmeyen numara';
        $('pcallsCardNum').textContent = (num || '—') + (c.extension ? ' · Dahili ' + c.extension : '');
        $('pcallsCallNo').textContent = c.call_no + (c.outcome_label ? ' · ' + c.outcome_label : '');
        var st = $('pcallsStatus');
        st.textContent = c.direction === 'inbound' && c.status === 'ringing' ? 'Gelen arama' : (STATUS[c.status] || c.status);
        st.className = 'pcalls-status st-' + c.status;
        $('pcallsAnswer').style.display = (c.direction === 'inbound' && c.status === 'ringing') ? '' : 'none';
        var holdBtn = $('pcallsHold');
        holdBtn.innerHTML = c.status === 'held' ? '<i class="bi bi-play-circle me-1"></i>Devam Et' : '<i class="bi bi-pause-circle me-1"></i>Beklet';
        holdBtn.classList.toggle('active', c.status === 'held');
        $('pcallsMute').classList.toggle('active', state.muted);
        $('pcallsAnswer').disabled = ended;
        holdBtn.disabled = ended;
        $('pcallsMute').disabled = ended;
        $('pcallsDtmfBtn').disabled = ended;
        $('pcallsTransferBtn').disabled = ended;
        $('pcallsAddBtn').disabled = ended;
        $('pcallsTransferComplete').style.display = state.consult ? '' : 'none';
        $('pcallsTransferCancel').style.display = state.consult ? '' : 'none';
        $('pcallsAttend').style.display = state.consult ? 'none' : '';
        $('pcallsBlind').disabled = state.consult;
        $('pcallsEndLabel').textContent = ended ? 'Pencereyi Kapat' : (c.status === 'ringing' ? 'Aramayı İptal Et' : 'Çağrıyı Bitir');
        $('pcallsEnd').className = 'btn btn-sm btn-end ' + (ended ? 'btn-secondary' : 'btn-danger');
        var note = $('pcallsNote');
        if (!ended) { note.disabled = false; }
        else { note.disabled = true; }
        if (!state.dirty && document.activeElement !== note && note.value !== (c.interaction_note || '')) {
            note.value = c.interaction_note || '';
        }
        if (!ended) {
            $('pcallsOutcome').value = c.outcome_id ? String(c.outcome_id) : '0';
        }
        updateTimer();
    }
    function openWindow() {
        state.hidden = false;
        $('pcallsWindow').classList.add('is-open');
        $('pcallsPill').classList.remove('is-visible');
        render();
    }
    function hideWindow() {
        $('pcallsWindow').classList.remove('is-open');
        if (!state.call || state.call.status === 'ended') {
            state.call = null;
            state.dirty = false;
            state.muted = false;
            state.consult = false;
            $('pcallsPill').classList.remove('is-visible');
            return;
        }
        state.hidden = true;
        $('pcallsPill').classList.add('is-visible');
    }
    function setCall(call) {
        if (!call) { return; }
        var switched = !state.call || state.call.id !== call.id;
        if (switched) {
            state.dirty = false;
            state.muted = false;
            state.consult = false;
            $('pcallsDtmfPanel').style.display = 'none';
            $('pcallsTransferPanel').style.display = 'none';
            $('pcallsAddPanel').style.display = 'none';
            $('pcallsNote').value = call.interaction_note || '';
            state.lastNote = call.interaction_note || '';
            $('pcallsSaveState').textContent = '—';
        }
        state.call = call;
        render();
    }
    function showLeaveConfirm(action) {
        state.pendingAction = action;
        $('pcallsLeaveBackdrop').classList.add('is-open');
    }
    function hideLeaveConfirm() {
        state.pendingAction = null;
        $('pcallsLeaveBackdrop').classList.remove('is-open');
    }
    function saveNote() {
        var c = state.call;
        var note = $('pcallsNote');
        if (!c || c.status === 'ended') { return Promise.resolve(); }
        var body = note.value;
        if (body === state.lastNote) {
            state.dirty = false;
            $('pcallsSaveState').textContent = 'Kaydedildi';
            return Promise.resolve();
        }
        if (state.saving) { return Promise.resolve(); }
        state.saving = true;
        $('pcallsSaveState').textContent = 'Kaydediliyor...';
        return api('note', { call_id: c.id, body: body }).then(function (res) {
            state.lastNote = res.note.body;
            if (c.id === state.call.id) { state.call.interaction_note = res.note.body; }
            if ($('pcallsNote').value === res.note.body) {
                state.dirty = false;
                var d = new Date();
                $('pcallsSaveState').textContent = 'Kaydedildi ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
            }
            return res;
        }).catch(function (err) {
            $('pcallsSaveState').textContent = 'Kaydedilemedi';
            showError(err.message);
        }).then(function (r) {
            state.saving = false;
            if (state.dirty && c.id === state.call.id) { return saveNote(); }
            return r;
        });
    }
    function scheduleNoteSave() {
        state.dirty = true;
        $('pcallsSaveState').textContent = 'Yazılıyor...';
        clearTimeout(state.saveTimer);
        state.saveTimer = setTimeout(saveNote, 800);
    }
    function runControl(control, value) {
        if (!state.call) { return; }
        clearError();
        api('control', { call_id: state.call.id, control: control, value: value || '' }).then(function (res) {
            if (state.call && res.call.id === state.call.id) { state.call = res.call; render(); }
        }).catch(function (err) { showError(err.message); });
    }
    function runTransfer(action, value) {
        if (!state.call) { return; }
        clearError();
        api(action, { call_id: state.call.id, value: value || '' }).then(function (res) {
            if (state.call && res.call.id === state.call.id) {
                state.call = res.call;
                if (action === 'transfer_attended') { state.consult = true; }
                if (action === 'transfer_cancel' || action === 'transfer_complete' || action === 'transfer_blind') { state.consult = false; }
                render();
            }
        }).catch(function (err) { showError(err.message); });
    }
    function startCall(data) {
        clearError();
        api('start', data).then(function (res) {
            setCall(res.call);
            openWindow();
        }).catch(function (err) {
            showError(err.message);
            if (!state.call) { $('pcallsTitle').textContent = 'Arama Başlatılamadı'; $('pcallsWindow').classList.add('is-open'); }
        });
    }
    function openCallById(id) {
        clearError();
        api('poll', { call_id: id }).then(function (res) {
            if (res.call) { setCall(res.call); openWindow(); }
        }).catch(function (err) { showError(err.message); });
    }
    function endOrClose() {
        var c = state.call;
        if (!c) { hideWindow(); return; }
        if (c.status === 'ended') { hideWindow(); return; }
        clearError();
        var finish = function () {
            var outcome = parseInt($('pcallsOutcome').value, 10) || 0;
            api('end', { call_id: state.call.id, outcome_id: outcome }).then(function (res) {
                state.call = res.call;
                state.consult = false;
                render();
                $('pcallsDtmfPanel').style.display = 'none';
                $('pcallsTransferPanel').style.display = 'none';
                $('pcallsAddPanel').style.display = 'none';
            }).catch(function (err) { showError(err.message); });
        };
        if (state.dirty) { clearTimeout(state.saveTimer); saveNote().then(finish); } else { finish(); }
    }

    /* ---- Olay bağlamaları ---- */
    $('pcallsPill').addEventListener('click', openWindow);
    $('pcallsAnswer').addEventListener('click', function () { runControl('answer'); });
    $('pcallsHold').addEventListener('click', function () {
        if (!state.call) { return; }
        runControl(state.call.status === 'held' ? 'unhold' : 'hold');
    });
    $('pcallsMute').addEventListener('click', function () {
        state.muted = !state.muted;
        runControl(state.muted ? 'mute' : 'unmute');
        render();
    });
    $('pcallsDtmfBtn').addEventListener('click', function () {
        var p = $('pcallsDtmfPanel');
        p.style.display = p.style.display === 'none' ? '' : 'none';
    });
    $('pcallsTransferBtn').addEventListener('click', function () {
        var p = $('pcallsTransferPanel');
        p.style.display = p.style.display === 'none' ? '' : 'none';
    });
    $('pcallsAddBtn').addEventListener('click', function () {
        var p = $('pcallsAddPanel');
        p.style.display = p.style.display === 'none' ? '' : 'none';
    });
    $('pcallsSendDtmf').addEventListener('click', function () {
        var input = $('pcallsDtmfInput');
        if (!input.value) { return; }
        runControl('dtmf', input.value);
        input.value = '';
    });
    Array.prototype.forEach.call(document.querySelectorAll('.pcalls-dtmf-key'), function (btn) {
        btn.addEventListener('click', function () { runControl('dtmf', btn.getAttribute('data-dtmf')); });
    });
    $('pcallsBlind').addEventListener('click', function () {
        var target = $('pcallsTransferTarget').value.trim();
        if (!target) { showError('Lütfen aktarım hedefini girin.'); return; }
        runTransfer('transfer_blind', target);
    });
    $('pcallsAttend').addEventListener('click', function () {
        var target = $('pcallsTransferTarget').value.trim();
        if (!target) { showError('Lütfen danışma hedefini girin.'); return; }
        runTransfer('transfer_attended', target);
    });
    $('pcallsTransferComplete').addEventListener('click', function () {
        runTransfer('transfer_complete', $('pcallsTransferTarget').value.trim());
    });
    $('pcallsTransferCancel').addEventListener('click', function () { runTransfer('transfer_cancel', ''); });
    $('pcallsAddSubmit').addEventListener('click', function () {
        var target = $('pcallsAddTarget').value.trim();
        if (!target) { showError('Lütfen eklenecek numarayı girin.'); return; }
        clearError();
        api('add_call', { call_id: state.call.id, value: target }).then(function (res) {
            state.call = res.call;
            $('pcallsAddTarget').value = '';
            render();
        }).catch(function (err) { showError(err.message); });
    });
    $('pcallsOutcome').addEventListener('change', function () {
        if (!state.call) { return; }
        var outcomeId = parseInt(this.value, 10) || 0;
        clearError();
        api('outcome', { call_id: state.call.id, outcome_id: outcomeId }).then(function (res) {
            state.call = res.call;
            render();
        }).catch(function (err) { showError(err.message); });
    });
    $('pcallsNote').addEventListener('input', scheduleNoteSave);
    $('pcallsEnd').addEventListener('click', endOrClose);
    $('pcallsClose').addEventListener('click', function () {
        if (activeOrDirty()) { showLeaveConfirm(hideWindow); } else { hideWindow(); }
    });
    $('pcallsLeaveStay').addEventListener('click', hideLeaveConfirm);
    $('pcallsLeaveGo').addEventListener('click', function () {
        var action = state.pendingAction;
        hideLeaveConfirm();
        if (typeof action === 'function') { action(); }
    });
    document.addEventListener('click', function (ev) {
        var startBtn = ev.target.closest ? ev.target.closest('[data-call-start]') : null;
        if (startBtn) {
            ev.preventDefault();
            startCall({
                customer_id: startBtn.getAttribute('data-call-customer') || '',
                contact_id: startBtn.getAttribute('data-call-contact') || '',
                phone: startBtn.getAttribute('data-call-phone') || '',
                linked_type: startBtn.getAttribute('data-call-linked-type') || 'none',
                linked_id: startBtn.getAttribute('data-call-linked-id') || ''
            });
            return;
        }
        var openBtn = ev.target.closest ? ev.target.closest('[data-call-open]') : null;
        if (openBtn) {
            ev.preventDefault();
            openCallById(openBtn.getAttribute('data-call-open'));
            return;
        }
        if (!activeOrDirty() || state.allowLeave) { return; }
        var link = ev.target.closest ? ev.target.closest('a[href]') : null;
        if (!link) { return; }
        var href = link.getAttribute('href');
        if (!href || href.charAt(0) === '#' || link.target === '_blank' || link.hasAttribute('download')) { return; }
        ev.preventDefault();
        showLeaveConfirm(function () { state.allowLeave = true; window.location.href = link.href; });
    });
    window.addEventListener('beforeunload', function (ev) {
        if (activeOrDirty() && !state.allowLeave) {
            ev.preventDefault();
            ev.returnValue = '';
            return '';
        }
    });
    function poll() {
        api('poll', { call_id: state.call ? state.call.id : 0 }).then(function (res) {
            renderOutcomes(res.outcomes);
            if (res.call) {
                var isNew = !state.call || state.call.id !== res.call.id;
                if (isNew) {
                    setCall(res.call);
                    if (!state.hidden) { openWindow(); }
                } else {
                    state.call = res.call;
                    render();
                }
            }
        }).catch(function () { /* geçici ağ hatalarını sessiz geç */ });
    }
    window.ProarsCalls = { start: startCall, openCall: openCallById, poll: poll };
    state.tickTimer = setInterval(updateTimer, 1000);
    state.pollTimer = setInterval(poll, Math.max(1000, parseInt(cfg.pollMs, 10) || 2000));
    poll();
})();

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
        pendingAction: null, allowLeave: false, lastNote: '', outcomesSig: '', lastFocus: null,
        timerCall: null, elapsedBase: 0, elapsedAt: 0, clockOffset: 0, saveRetryTimer: null, savePromise: null,
        dismissedCallId: 0, timedOut: false, endFailed: false, hangupWarning: false
    };
    var STATUS = { ringing: 'Aranıyor', answered: 'Görüşmede', held: 'Beklemede', ended: 'Sonlandı' };

    function api(action, data, timeoutMs) {
        var params = new URLSearchParams();
        params.set('action', action);
        params.set('csrf_token', cfg.csrf || '');
        Object.keys(data || {}).forEach(function (k) {
            if (data[k] !== undefined && data[k] !== null) { params.set(k, data[k]); }
        });
        var limit = Math.max(1000, parseInt(timeoutMs || cfg.requestTimeoutMs, 10) || 15000);
        return new Promise(function (resolve, reject) {
            var done = false;
            var controller = null;
            if (typeof AbortController === 'function') {
                try { controller = new AbortController(); } catch (e) { controller = null; }
            }
            var timer = setTimeout(function () {
                if (done) { return; }
                done = true;
                if (controller) { try { controller.abort(); } catch (e) {} }
                var err = new Error('Sunucu yanıt vermedi (zaman aşımı). Lütfen tekrar deneyin.');
                err.status = 0;
                err.timeout = true;
                reject(err);
            }, limit);
            var opts = {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-CSRF-Token': cfg.csrf || '' },
                body: params.toString()
            };
            if (controller) { opts.signal = controller.signal; }
            var finish = function (fn, value) {
                if (done) { return; }
                done = true;
                clearTimeout(timer);
                fn(value);
            };
            try {
                fetch(cfg.apiUrl, opts).then(function (res) {
                    return res.json().catch(function () { return { ok: false, error: 'Sunucu yanıtı okunamadı.' }; }).then(function (json) {
                        if (!res.ok || !json.ok) {
                            var err = new Error(json.error || ('İşlem başarısız (HTTP ' + res.status + ').'));
                            err.status = res.status;
                            throw err;
                        }
                        return json;
                    });
                }).then(function (json) { finish(resolve, json); }, function (err) { finish(reject, err); });
            } catch (err) {
                finish(reject, err);
            }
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
    function showNotice(msg) {
        var el = $('pcallsNotice');
        if (!el) { return; }
        el.textContent = msg || '';
        el.classList.add('is-visible');
    }
    function clearNotice() {
        var el = $('pcallsNotice');
        if (el) { el.classList.remove('is-visible'); el.textContent = ''; }
    }
    function staleLimitSeconds() {
        return Math.max(30, parseInt(cfg.staleTimeoutSec, 10) || 180);
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h > 0 ? pad(h) + ':' : '') + pad(m) + ':' + pad(s);
    }
    function syncTimer(c) {
        state.elapsedBase = Number(c.elapsed_seconds || 0);
        state.elapsedAt = Date.now();
        if (c.server_time) {
            var serverTs = Date.parse(c.server_time);
            if (!isNaN(serverTs)) { state.clockOffset = serverTs - Date.now(); }
        }
    }
    function elapsed() {
        var c = state.call;
        if (!c) { return 0; }
        if (c.status === 'ended') { return c.duration_seconds || 0; }
        return Math.max(0, state.elapsedBase + ((Date.now() + state.clockOffset) - state.elapsedAt) / 1000);
    }
    function updateTimer() {
        var c = state.call;
        if (!c) { return; }
        var txt = fmt(elapsed());
        $('pcallsTimer').textContent = txt;
        $('pcallsPillTimer').textContent = txt;
        var active = c.status !== 'ended';
        if (active && elapsed() >= staleLimitSeconds() && !state.timedOut) {
            state.timedOut = true;
            showNotice('Bu çağrı uzun süredir açık görünüyor. Gerekirse pencereyi kapatabilirsiniz.');
        }
        var force = $('pcallsForceClose');
        if (force) {
            force.style.display = (active && (state.timedOut || state.endFailed)) ? '' : 'none';
        }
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
        $('pcallsClaim').style.display = (!ended && !c.agent_user_id) ? '' : 'none';
        $('pcallsClaim').disabled = ended;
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
        var serverEditable = c.note_editable !== false && (!ended || c.note_editable === true);
        var noteEditable = serverEditable || state.dirty;
        note.disabled = !noteEditable;
        var hint = $('pcallsNoteHint');
        if (hint) {
            if (ended) {
                hint.textContent = serverEditable
                    ? 'Çağrı bitti; not kısa süre daha düzenlenebilir.'
                    : (state.dirty ? 'Çağrı sonlandı; kaydedilmemiş notunuz korunuyor.' : 'Çağrı sonlandı; not artık düzenlenemez.');
            } else {
                hint.textContent = '';
            }
        }
        if (!state.dirty && document.activeElement !== note && note.value !== (c.interaction_note || '')) {
            note.value = c.interaction_note || '';
        }
        if (!ended) {
            $('pcallsOutcome').value = c.outcome_id ? String(c.outcome_id) : '0';
        }
        if (c !== state.timerCall) {
            syncTimer(c);
            state.timerCall = c;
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
        var c = state.call;
        if (c && c.status === 'ended' && state.dirty) {
            flushNote().then(function () {
                if (state.dirty) {
                    showError('Görüşme notu kaydedilemedi. Pencereyi kapatmadan önce tekrar deneyin.');
                    return;
                }
                hideWindow();
            });
            return;
        }
        $('pcallsWindow').classList.remove('is-open');
        if (!c || c.status === 'ended') {
            clearTimeout(state.saveTimer);
            clearTimeout(state.saveRetryTimer);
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
            state.timerCall = null;
            state.dirty = false;
            state.muted = false;
            state.consult = false;
            state.timedOut = false;
            state.endFailed = false;
            state.hangupWarning = false;
            state.dismissedCallId = 0;
            clearNotice();
            $('pcallsDtmfPanel').style.display = 'none';
            $('pcallsTransferPanel').style.display = 'none';
            $('pcallsAddPanel').style.display = 'none';
            $('pcallsDtmfBtn').setAttribute('aria-expanded', 'false');
            $('pcallsTransferBtn').setAttribute('aria-expanded', 'false');
            $('pcallsAddBtn').setAttribute('aria-expanded', 'false');
            $('pcallsNote').value = call.interaction_note || '';
            state.lastNote = call.interaction_note || '';
            $('pcallsSaveState').textContent = '—';
        }
        state.call = call;
        render();
    }
    function showLeaveConfirm(action) {
        state.pendingAction = action;
        state.lastFocus = document.activeElement;
        $('pcallsLeaveBackdrop').classList.add('is-open');
        $('pcallsLeaveStay').focus();
    }
    function hideLeaveConfirm() {
        state.pendingAction = null;
        $('pcallsLeaveBackdrop').classList.remove('is-open');
        var prev = state.lastFocus;
        state.lastFocus = null;
        if (prev && typeof prev.focus === 'function') { try { prev.focus(); } catch (e) {} }
    }
    function saveNote() {
        var c = state.call;
        var note = $('pcallsNote');
        if (!c) { return Promise.resolve(); }
        var body = note.value;
        if (body === state.lastNote) {
            state.dirty = false;
            $('pcallsSaveState').textContent = 'Kaydedildi';
            return Promise.resolve();
        }
        if (state.saving) { return state.savePromise || Promise.resolve(); }
        state.saving = true;
        var failed = false;
        clearTimeout(state.saveRetryTimer);
        $('pcallsSaveState').textContent = 'Kaydediliyor...';
        var p = api('note', { call_id: c.id, body: body }).then(function (res) {
            state.lastNote = res.note.body;
            if (res.note.unchanged) { note.value = res.note.body; }
            if (state.call && c.id === state.call.id) { state.call.interaction_note = res.note.body; }
            if (note.value === res.note.body) {
                state.dirty = false;
                var d = new Date();
                $('pcallsSaveState').textContent = 'Kaydedildi ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
            } else {
                state.dirty = true;
            }
            return res;
        }).catch(function (err) {
            failed = true;
            $('pcallsSaveState').textContent = 'Kaydedilemedi';
            if (err && err.status === 409 && state.call && c.id === state.call.id) {
                state.call.note_editable = false;
                render();
            }
            showError((err && err.message) || 'Görüşme notu kaydedilemedi.');
            if (state.dirty && state.call && state.call.note_editable !== false) {
                clearTimeout(state.saveRetryTimer);
                state.saveRetryTimer = setTimeout(function () { if (state.dirty) { saveNote(); } }, 3000);
            }
        }).then(function (r) {
            state.saving = false;
            state.savePromise = null;
            if (!failed && state.dirty && state.call && c.id === state.call.id) {
                return saveNote();
            }
            return r;
        });
        state.savePromise = p;
        return p;
    }
    function flushNote() {
        clearTimeout(state.saveTimer);
        clearTimeout(state.saveRetryTimer);
        if (!state.call || !state.dirty) { return Promise.resolve(); }
        return saveNote();
    }
    function scheduleNoteSave() {
        state.dirty = true;
        $('pcallsSaveState').textContent = 'Yazılıyor...';
        clearTimeout(state.saveTimer);
        clearTimeout(state.saveRetryTimer);
        state.saveTimer = setTimeout(function () { saveNote(); }, 800);
    }
    function runControl(control, value) {
        if (!state.call) { return; }
        clearError();
        api('control', { call_id: state.call.id, control: control, value: value || '' }).then(function (res) {
            if (state.call && res.call.id === state.call.id) { state.call = res.call; render(); }
        }).catch(function (err) {
            if (control === 'mute' || control === 'unmute') { state.muted = !state.muted; render(); }
            showError(err.message);
        });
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
    function claimCall() {
        if (!state.call) { return; }
        clearError();
        api('claim', { call_id: state.call.id }).then(function (res) {
            state.call = res.call;
            state.timerCall = null;
            render();
        }).catch(function (err) { showError(err.message); });
    }
    function togglePanel(panelId, btnId) {
        var p = $(panelId);
        var btn = $(btnId);
        var open = p.style.display === 'none';
        p.style.display = open ? '' : 'none';
        if (btn) { btn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }
    function endOrClose() {
        var c = state.call;
        if (!c) { hideWindow(); return; }
        if (c.status === 'ended') { hideWindow(); return; }
        clearError();
        var finish = function () {
            var outcome = parseInt($('pcallsOutcome').value, 10) || 0;
            clearNotice();
            api('end', { call_id: state.call.id, outcome_id: outcome }).then(function (res) {
                state.call = res.call;
                state.consult = false;
                state.endFailed = false;
                state.timedOut = false;
                state.hangupWarning = !!(res.warning || res.hangup_ok === false);
                render();
                $('pcallsDtmfPanel').style.display = 'none';
                $('pcallsTransferPanel').style.display = 'none';
                $('pcallsAddPanel').style.display = 'none';
                if (res.warning) {
                    showNotice(res.warning);
                } else if (res.hangup_ok === false) {
                    showNotice('Çağrı CRM\'de kapatıldı ancak santralde kapatılamadı.');
                }
            }).catch(function (err) {
                state.endFailed = true;
                render();
                showError(err.message || 'Çağrı sonlandırılamadı.');
                showNotice('Çağrı sunucuda kapanmadıysa "Pencereyi Kapat" ile pencereyi kapatabilirsiniz.');
            });
        };
        if (state.dirty) {
            flushNote().then(function () {
                if (state.dirty) {
                    showError('Görüşme notu kaydedilemedi. Çağrıyı bitirmeden önce tekrar deneyin.');
                    return;
                }
                finish();
            });
        } else { finish(); }
    }

    function forceCloseCall() {
        var c = state.call;
        if (!c) { hideWindow(); return; }
        if (c.status === 'ended') { hideWindow(); return; }
        var closeNow = function () {
            state.dismissedCallId = c.id;
            clearTimeout(state.saveTimer);
            clearTimeout(state.saveRetryTimer);
            clearNotice();
            clearError();
            state.call = null;
            state.dirty = false;
            state.muted = false;
            state.consult = false;
            state.timerCall = null;
            state.endFailed = false;
            state.timedOut = false;
            state.hidden = false;
            $('pcallsWindow').classList.remove('is-open');
            $('pcallsPill').classList.remove('is-visible');
        };
        if (state.dirty) {
            flushNote().then(function () {
                if (state.dirty) {
                    showError('Görüşme notu kaydedilemedi. Pencereyi kapatmadan önce notu kopyalayın.');
                    return;
                }
                closeNow();
            });
        } else {
            closeNow();
        }
    }

    /* ---- Olay bağlamaları ---- */
    $('pcallsPill').addEventListener('click', openWindow);
    $('pcallsAnswer').addEventListener('click', function () { runControl('answer'); });
    $('pcallsClaim').addEventListener('click', claimCall);
    $('pcallsHold').addEventListener('click', function () {
        if (!state.call) { return; }
        runControl(state.call.status === 'held' ? 'unhold' : 'hold');
    });
    $('pcallsMute').addEventListener('click', function () {
        state.muted = !state.muted;
        runControl(state.muted ? 'mute' : 'unmute');
        render();
    });
    $('pcallsDtmfBtn').addEventListener('click', function () { togglePanel('pcallsDtmfPanel', 'pcallsDtmfBtn'); });
    $('pcallsTransferBtn').addEventListener('click', function () { togglePanel('pcallsTransferPanel', 'pcallsTransferBtn'); });
    $('pcallsAddBtn').addEventListener('click', function () { togglePanel('pcallsAddPanel', 'pcallsAddBtn'); });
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
    $('pcallsForceClose').addEventListener('click', forceCloseCall);
    $('pcallsClose').addEventListener('click', function () {
        if (activeOrDirty()) { showLeaveConfirm(hideWindow); } else { hideWindow(); }
    });
    $('pcallsLeaveStay').addEventListener('click', hideLeaveConfirm);
    $('pcallsLeaveGo').addEventListener('click', function () {
        var action = state.pendingAction;
        hideLeaveConfirm();
        if (typeof action === 'function') { action(); }
    });
    document.addEventListener('keydown', function (ev) {
        var backdrop = $('pcallsLeaveBackdrop');
        if (!backdrop.classList.contains('is-open')) { return; }
        if (ev.key === 'Escape') {
            ev.preventDefault();
            hideLeaveConfirm();
            return;
        }
        if (ev.key === 'Tab') {
            var focusables = backdrop.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
            if (!focusables.length) { return; }
            var first = focusables[0];
            var last = focusables[focusables.length - 1];
            if (ev.shiftKey && document.activeElement === first) { ev.preventDefault(); last.focus(); }
            else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
        }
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
                if (state.dismissedCallId && res.call.id === state.dismissedCallId) {
                    return;
                }
                if (state.dismissedCallId && res.call.id !== state.dismissedCallId) {
                    state.dismissedCallId = 0;
                }
                var isNew = !state.call || state.call.id !== res.call.id;
                if (isNew) {
                    setCall(res.call);
                    if (!state.hidden) { openWindow(); }
                } else {
                    var wasEnded = state.call && state.call.status === 'ended';
                    state.call = res.call;
                    render();
                    if (!wasEnded && state.call.status === 'ended' && state.dirty) {
                        flushNote();
                    }
                }
            } else if (state.call) {
                clearTimeout(state.saveTimer);
                clearTimeout(state.saveRetryTimer);
                state.call = null;
                state.dirty = false;
                state.timerCall = null;
                hideWindow();
            }
        }).catch(function () { /* geçici ağ hatalarını sessiz geç */ });
    }
    window.ProarsCalls = { start: startCall, openCall: openCallById, poll: poll };
    state.tickTimer = setInterval(updateTimer, 1000);
    state.pollTimer = setInterval(poll, Math.max(1000, parseInt(cfg.pollMs, 10) || 2000));
    poll();
})();

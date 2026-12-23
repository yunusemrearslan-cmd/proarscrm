/* Proars CRM - WebRTC / SIP Telefon (JsSIP) */
(function () {
    'use strict';
    var cfgEl = document.getElementById('softphoneConfig');
    if (!cfgEl) { return; }
    var cfg = {};
    try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { return; }
    function $(id) { return document.getElementById(id); }

    var state = {
        ua: null,
        session: null,
        incoming: false,
        call: null,
        config: null,
        ready: false,
        registered: false,
        confirmed: false,
        answeredAt: 0,
        startedAt: 0,
        held: false,
        muted: false,
        answerSent: false,
        endReasonHint: '',
        finishedSession: null,
        timer: null,
        watchdog: null,
        noticeTimer: null,
        heartbeat: null,
        remoteAudio: $('spRemoteAudio'),
        connState: 'idle'
    };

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
                if (!res.ok || !json.ok) {
                    var err = new Error(json.error || ('İşlem başarısız (HTTP ' + res.status + ').'));
                    err.status = res.status;
                    throw err;
                }
                return json;
            });
        });
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function fmt(sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h > 0 ? pad(h) + ':' : '') + pad(m) + ':' + pad(s);
    }
    function cleanTarget(value) {
        return String(value || '').replace(/[^0-9*#+]/g, '').replace(/^\+/, '');
    }
    function showAlert(msg, type) {
        var el = $('spAlert');
        if (!el) { return; }
        el.className = 'alert alert-' + (type || 'info') + ' small';
        $('spAlertText').textContent = msg || '';
    }
    function hideAlert() {
        var el = $('spAlert');
        if (el) { el.classList.add('d-none'); }
    }
    function setConn(text, kind) {
        var badge = $('spConnBadge');
        $('spConnText').textContent = text;
        if (!badge) { return; }
        badge.classList.remove('is-success', 'is-warning', 'is-danger');
        if (kind) { badge.classList.add('is-' + kind); }
    }
    function showCallError(msg) {
        var el = $('spCallError');
        if (!el) { return; }
        el.textContent = msg || '';
        el.classList.toggle('d-none', !msg);
    }
    function showCallNotice(msg) {
        var el = $('spCallNotice');
        if (!el) { return; }
        el.textContent = msg || '';
        el.classList.toggle('d-none', !msg);
        clearTimeout(state.noticeTimer);
        if (msg) { state.noticeTimer = setTimeout(function () { el.classList.add('d-none'); }, 6000); }
    }

    function refreshButtons() {
        var callBtn = $('spCallBtn');
        if (callBtn) { callBtn.disabled = !state.ready || !state.registered || !!state.session; }
        var active = !!state.session;
        var confirmed = active && state.confirmed;
        var ringingIn = active && state.incoming && !confirmed;
        var ringingOut = active && !state.incoming && !confirmed;
        ['spHoldBtn', 'spMuteBtn', 'spDtmfToggle', 'spTransferToggle'].forEach(function (id) {
            var el = $(id);
            if (el) { el.disabled = !confirmed; }
        });
        var answer = $('spAnswerBtn'), reject = $('spRejectBtn'), hangup = $('spHangupBtn');
        if (answer) { answer.classList.toggle('d-none', !ringingIn); }
        if (reject) { reject.classList.toggle('d-none', !ringingIn); }
        if (hangup) { hangup.classList.toggle('d-none', !(active && (confirmed || ringingOut))); }
        if (!active) {
            ['spDtmfPanel', 'spTransferPanel'].forEach(function (id) {
                var p = $(id);
                if (p) { p.classList.add('d-none'); }
            });
            var dt = $('spDtmfToggle'), tr = $('spTransferToggle');
            if (dt) { dt.setAttribute('aria-expanded', 'false'); }
            if (tr) { tr.setAttribute('aria-expanded', 'false'); }
        }
    }

    function setCallStatus(text, cls) {
        var el = $('spCallStatus');
        if (!el) { return; }
        el.textContent = text;
        var head = el.closest('.sp-call-head');
        if (head) {
            head.classList.toggle('is-inbound', cls === 'inbound');
            head.classList.toggle('is-failed', cls === 'failed');
        }
    }
    function updateCallLabels() {
        var holdBtn = $('spHoldBtn');
        if (holdBtn) {
            holdBtn.innerHTML = state.held ? '<i class="bi bi-play-circle me-1"></i>Devam Et' : '<i class="bi bi-pause-circle me-1"></i>Beklet';
            holdBtn.classList.toggle('active', state.held);
        }
        var muteBtn = $('spMuteBtn');
        if (muteBtn) {
            muteBtn.innerHTML = state.muted ? '<i class="bi bi-mic me-1"></i>Sesi Aç' : '<i class="bi bi-mic-mute me-1"></i>Sessiz';
            muteBtn.classList.toggle('active', state.muted);
        }
    }
    function startTimer() {
        stopTimer();
        state.timer = setInterval(updateTimer, 500);
        updateTimer();
    }
    function stopTimer() {
        if (state.timer) { clearInterval(state.timer); state.timer = null; }
    }
    function updateTimer() {
        var el = $('spCallTimer');
        if (!el) { return; }
        if (state.answeredAt > 0) {
            el.textContent = fmt((Date.now() - state.answeredAt) / 1000);
        } else if (state.session) {
            el.textContent = '00:00';
        }
    }

    function resetCallCard(direction, number, name) {
        state.incoming = direction === 'incoming';
        state.confirmed = false;
        state.answeredAt = 0;
        state.startedAt = Date.now();
        state.held = false;
        state.muted = false;
        state.answerSent = false;
        state.endReasonHint = '';
        stopTimer();
        var card = $('spCallCard');
        if (card) { card.classList.remove('d-none'); }
        $('spCallTitle').innerHTML = state.incoming
            ? '<i class="bi bi-telephone-inbound me-2"></i>Gelen Arama'
            : '<i class="bi bi-telephone-outbound me-2"></i>Giden Arama';
        $('spCallName').textContent = name || (state.incoming ? 'Gelen numara' : 'Bilinmeyen numara');
        $('spCallNumber').textContent = number || '—';
        $('spCallTimer').textContent = '00:00';
        setCallStatus(state.incoming ? 'Gelen arama' : 'Aranıyor...', state.incoming ? 'inbound' : '');
        showCallError('');
        showCallNotice('');
        updateCallLabels();
        refreshButtons();
    }

    function closeCallAudio() {
        try {
            if (state.remoteAudio) { state.remoteAudio.srcObject = null; }
        } catch (e) {}
    }
    function stopHeartbeat() {
        if (state.heartbeat) { clearInterval(state.heartbeat); state.heartbeat = null; }
    }
    function ensureHeartbeat() {
        if (state.heartbeat) { return; }
        state.heartbeat = setInterval(function () {
            if (state.session && state.call && state.call.id) {
                api('call_ping', { call_id: state.call.id }).catch(function () {});
            }
        }, 45000);
    }

    function bindRemote(pc) {
        if (!pc) { return; }
        var audio = state.remoteAudio;
        if (!audio) { return; }
        var useStream = function (stream) {
            if (!stream) { return; }
            try {
                audio.srcObject = stream;
                var p = audio.play();
                if (p && p.catch) { p.catch(function () {}); }
            } catch (e) {}
        };
        if (pc.__spTrackBound) { return; }
        pc.__spTrackBound = true;
        pc.addEventListener('track', function (ev) {
            if (state.session && state.session.connection === pc) {
                if (ev.streams && ev.streams[0]) { useStream(ev.streams[0]); }
                else if (ev.track) { useStream(new MediaStream([ev.track])); }
            }
        });
        try {
            var receivers = pc.getReceivers ? pc.getReceivers() : [];
            var tracks = [];
            receivers.forEach(function (r) { if (r.track) { tracks.push(r.track); } });
            if (tracks.length) { useStream(new MediaStream(tracks)); }
        } catch (e) {}
    }

    function causeText(ev) {
        var cause = ev && ev.cause ? String(ev.cause) : 'Bilinmeyen neden';
        var code = '';
        try {
            if (ev.message && ev.message.status_code) { code = ' (' + ev.message.status_code + ')'; }
        } catch (e) {}
        return cause + code;
    }

    function notifyAnswered() {
        if (state.answerSent || !state.call || !state.call.id) { return; }
        state.answerSent = true;
        api('call_answer', { call_id: state.call.id }).then(function (j) {
            if (j.call) { state.call = j.call; }
        }).catch(function () {});
    }

    function bindSession(session) {
        session.on('peerconnection', function (e) { bindRemote(e.peerconnection); });
        session.on('progress', function () {
            if (state.session !== session) { return; }
            if (!state.confirmed && !state.incoming) { setCallStatus('Aranıyor...', ''); }
        });
        session.on('confirmed', function () {
            if (state.session !== session) { return; }
            state.confirmed = true;
            state.answeredAt = Date.now();
            bindRemote(session.connection);
            $('spCallTitle').innerHTML = '<i class="bi bi-telephone-fill me-2"></i>Görüşme';
            setCallStatus(state.held ? 'Beklemede' : 'Görüşmede', '');
            startTimer();
            updateCallLabels();
            refreshButtons();
            notifyAnswered();
        });
        session.on('ended', function (e) { finishCall(session, 'ended', e); });
        session.on('failed', function (e) { finishCall(session, 'failed', e); });
        session.on('hold', function (e) {
            if (state.session !== session) { return; }
            if (e && e.originator === 'local') {
                state.held = true;
                setCallStatus('Beklemede', '');
                updateCallLabels();
                if (state.call && state.call.id) {
                    api('call_hold', { call_id: state.call.id, hold: 1 }).catch(function () {});
                }
            } else {
                showCallNotice('Karşı taraf çağrıyı beklemeye aldı.');
                setCallStatus('Beklemede', '');
            }
        });
        session.on('unhold', function (e) {
            if (state.session !== session) { return; }
            if (e && e.originator === 'local') {
                state.held = false;
                setCallStatus('Görüşmede', '');
                updateCallLabels();
                if (state.call && state.call.id) {
                    api('call_hold', { call_id: state.call.id, hold: 0 }).catch(function () {});
                }
            } else {
                showCallNotice('Karşı taraf çağrıyı bekletmeden aldı.');
                setCallStatus('Görüşmede', '');
            }
        });
        session.on('muted', function () {
            if (state.session !== session) { return; }
            state.muted = true;
            updateCallLabels();
        });
        session.on('unmuted', function () {
            if (state.session !== session) { return; }
            state.muted = false;
            updateCallLabels();
        });
        session.on('getusermediafailed', function () {
            if (state.session !== session) { return; }
            showCallError('Mikrofon erişimi alınamadı. Tarayıcı izinlerini kontrol edin.');
        });
        session.on('renegotiationError', function () {
            if (state.session !== session) { return; }
            showCallError('Medya görüşmesi yenilenemedi. Çağrıyı kapatıp tekrar deneyin.');
        });
    }

    function finishCall(session, eventType, ev) {
        if (state.finishedSession === session) { return; }
        state.finishedSession = session;
        stopTimer();
        stopHeartbeat();
        var wasIncoming = state.incoming;
        var wasConfirmed = state.confirmed;
        var hint = state.endReasonHint;
        var reason = 'ended';
        var detail = '';
        var failed = eventType === 'failed';
        if (failed) {
            reason = 'failed';
            detail = causeText(ev);
        } else if (!wasConfirmed) {
            if (hint === 'rejected' || wasIncoming) {
                reason = hint === 'rejected' ? 'rejected' : (wasIncoming ? 'missed' : 'canceled');
            } else {
                reason = 'canceled';
            }
        } else if (hint === 'rejected') {
            reason = 'rejected';
        }
        if (ev && !failed && ev.cause && causeText(ev)) {
            detail = causeText(ev);
        }
        var callId = state.call && state.call.id ? state.call.id : 0;
        var endedAt = state.answeredAt > 0 ? Math.max(0, Math.floor((Date.now() - state.answeredAt) / 1000)) : 0;

        state.session = null;
        state.confirmed = false;
        state.incoming = false;
        state.held = false;
        state.muted = false;
        closeCallAudio();
        updateCallLabels();
        refreshButtons();

        if (endedAt > 0) { $('spCallTimer').textContent = fmt(endedAt); }
        setCallStatus(failed ? 'Başarısız' : (wasConfirmed ? 'Sonlandı' : (reason === 'rejected' ? 'Reddedildi' : (reason === 'missed' ? 'Cevapsız' : 'İptal edildi'))), failed ? 'failed' : '');
        if (failed) {
            showCallError('Arama başarısız: ' + detail);
        } else if (reason === 'missed') {
            showCallError('Cevapsız gelen arama.');
        } else if (reason === 'rejected') {
            showCallNotice('Gelen arama reddedildi.');
        } else {
            showCallNotice('Çağrı sonlandırıldı.');
        }

        if (callId > 0) {
            api('call_end', { call_id: callId, reason: reason, detail: detail }).then(function (j) {
                if (j.call) { addHistoryRow(j.call); }
            }).catch(function () {});
        }
        state.call = null;
        state.endReasonHint = '';
        state.finishedSession = null;
    }

    function addHistoryRow(c) {
        var table = $('spHistoryTable');
        if (!table || !c || !c.id) { return; }
        var tbody = table.querySelector('tbody');
        if (!tbody) { return; }
        if (tbody.querySelector('tr[data-call-id="' + String(c.id) + '"]')) { return; }
        var empty = table.closest('.card-body').querySelector('.text-center');
        if (empty) { empty.remove(); }
        var num = c.direction === 'inbound' ? c.from_number : c.to_number;
        var labels = { ringing: 'Aranıyor', answered: 'Görüşmede', held: 'Beklemede', ended: 'Sonlandı' };
        var badges = { ringing: 'warning text-dark', answered: 'success', held: 'info', ended: 'secondary' };
        var tr = document.createElement('tr');
        tr.dataset.callId = String(c.id);
        var d = new Date(String(c.started_at || '').replace(' ', 'T'));
        var dateText = isNaN(d.getTime()) ? String(c.started_at || '') : (pad(d.getDate()) + '.' + pad(d.getMonth() + 1) + '.' + d.getFullYear() + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()));
        var cells = [];
        var tdDate = document.createElement('td');
        tdDate.className = 'small text-muted text-nowrap';
        tdDate.textContent = dateText + ' ';
        var no = document.createElement('div');
        no.textContent = c.call_no || '';
        tdDate.appendChild(no);
        cells.push(tdDate);
        var tdDir = document.createElement('td');
        var db = document.createElement('span');
        db.className = 'badge bg-' + (c.direction === 'inbound' ? 'success' : 'primary');
        db.textContent = c.direction === 'inbound' ? 'Gelen' : 'Giden';
        tdDir.appendChild(db);
        cells.push(tdDir);
        var tdNum = document.createElement('td');
        tdNum.className = 'text-nowrap';
        tdNum.textContent = num || '—';
        cells.push(tdNum);
        var tdStatus = document.createElement('td');
        var sb = document.createElement('span');
        sb.className = 'badge bg-' + (badges[c.status] || 'secondary');
        sb.textContent = labels[c.status] || c.status;
        tdStatus.appendChild(sb);
        cells.push(tdStatus);
        var tdDur = document.createElement('td');
        tdDur.className = 'small text-nowrap';
        var sec = Number(c.duration_seconds || 0);
        tdDur.textContent = sec >= 60 ? (Math.floor(sec / 60) + ' dk ' + (sec % 60) + ' sn') : (sec + ' sn');
        cells.push(tdDur);
        var tdAct = document.createElement('td');
        tdAct.className = 'text-end';
        var a = document.createElement('a');
        a.href = (cfg.baseUrl || '') + 'modules/calls/detail.php?id=' + encodeURIComponent(String(c.id));
        a.className = 'btn btn-sm btn-outline-secondary';
        a.title = 'Çağrı detayı';
        a.innerHTML = '<i class="bi bi-eye"></i>';
        tdAct.appendChild(a);
        cells.push(tdAct);
        cells.forEach(function (td) { tr.appendChild(td); });
        tbody.insertBefore(tr, tbody.firstChild);
    }

    function startSipCall(target, serverCall) {
        if (!state.ua || !state.ready || !state.registered) {
            showCallError('SIP bağlantısı hazır değil.');
            return;
        }
        var uri = 'sip:' + encodeURIComponent(target).replace(/%2B/g, '+') + '@' + state.config.domain;
        var session;
        try {
            session = state.ua.call(uri, {
                mediaConstraints: { audio: true, video: false },
                pcConfig: { iceServers: [] }
            });
        } catch (err) {
            showCallError('Arama başlatılamadı: ' + (err && err.message ? err.message : 'bilinmeyen hata'));
            if (serverCall && serverCall.id) {
                api('call_end', { call_id: serverCall.id, reason: 'failed', detail: 'SIP araması başlatılamadı' }).catch(function () {});
            }
            state.call = null;
            refreshButtons();
            return;
        }
        state.session = session;
        state.incoming = false;
        state.call = serverCall || null;
        bindSession(session);
        ensureHeartbeat();
        refreshButtons();
    }

    function placeOutboundCall(rawTarget) {
        var target = cleanTarget(rawTarget);
        if (!target) {
            showCallError('Geçerli bir numara veya dahili girin.');
            return;
        }
        if (state.session) {
            showCallNotice('Devam eden bir çağrı var. Önce onu bitirin.');
            return;
        }
        var tmpId = 'sp-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10);
        resetCallCard('outbound', target, '');
        $('spCallTitle').innerHTML = '<i class="bi bi-telephone-outbound me-2"></i>Giden Arama';
        showCallNotice('Arama başlatılıyor...');
        api('call_start', { direction: 'outbound', phone: target, sip_call_id: tmpId }).then(function (j) {
            state.call = j.call;
            startSipCall(target, j.call);
        }).catch(function (err) {
            showCallError(err.message || 'Arama kaydı oluşturulamadı.');
            setCallStatus('Başarısız', 'failed');
            refreshButtons();
        });
    }

    function answerIncoming() {
        if (!state.session || !state.incoming || state.confirmed) { return; }
        try {
            state.session.answer({
                mediaConstraints: { audio: true, video: false },
                pcConfig: { iceServers: [] }
            });
        } catch (err) {
            showCallError('Çağrı cevaplanamadı: ' + (err && err.message ? err.message : 'bilinmeyen hata'));
        }
        refreshButtons();
    }

    function handleIncoming(ev) {
        var session = ev.session;
        if (state.session) {
            try { session.terminate({ status_code: 486, reason_phrase: 'Busy Here' }); } catch (e) {}
            return;
        }
        var remote = '';
        try { remote = ev.request.from.uri.user || ''; } catch (e) {}
        var display = '';
        try { display = ev.request.from.displayName || ''; } catch (e) {}
        var phone = remote || 'Bilinmeyen';
        state.session = session;
        state.call = null;
        state.incoming = true;
        state.confirmed = false;
        state.answeredAt = 0;
        resetCallCard('incoming', phone, display && display !== remote ? display : '');
        bindSession(session);
        refreshButtons();
        showCallNotice('Gelen arama...');
        api('call_start', { direction: 'inbound', phone: phone, sip_call_id: session.id || 'sp-in-' + Date.now() }).then(function (j) {
            if (state.session !== session) {
                if (j.call && j.call.id) { api('call_end', { call_id: j.call.id, reason: 'missed', detail: 'Çağrı kapandı' }).catch(function () {}); }
                return;
            }
            state.call = j.call;
            ensureHeartbeat();
            if (state.confirmed) { notifyAnswered(); }
        }).catch(function (err) {
            showCallError(err.message || 'Gelen arama kaydı oluşturulamadı.');
        });
    }

    function hangupOrCancel() {
        if (!state.session) { return; }
        if (state.incoming && !state.confirmed) {
            state.endReasonHint = 'rejected';
            try { state.session.terminate({ status_code: 486, reason_phrase: 'Busy Here' }); } catch (e) {}
            return;
        }
        if (!state.confirmed) { state.endReasonHint = 'canceled'; }
        try { state.session.terminate(); } catch (e) {}
    }

    function stopUa() {
        clearTimeout(state.watchdog);
        if (state.ua) {
            try { state.ua.stop(); } catch (e) {}
        }
        state.ua = null;
        state.registered = false;
        state.ready = false;
        refreshButtons();
    }

    function startUa() {
        stopUa();
        if (!state.config || !state.config.ready) { return; }
        if (!window.JsSIP || !window.JsSIP.UA) {
            showAlert('SIP kütüphanesi yüklenemedi. Sayfayı yenileyin.', 'danger');
            setConn('Kütüphane yok', 'danger');
            return;
        }
        state.ready = true;
        setConn('Bağlanıyor...', 'warning');
        showAlert('Santrale WebSocket bağlantısı kuruluyor...', 'info');
        var socket;
        try {
            socket = new window.JsSIP.WebSocketInterface(state.config.ws_url);
        } catch (err) {
            showAlert('WSS adresi geçersiz: ' + (err && err.message ? err.message : ''), 'danger');
            setConn('Adres hatası', 'danger');
            state.ready = false;
            refreshButtons();
            return;
        }
        var ua;
        try {
            ua = new window.JsSIP.UA({
                sockets: [socket],
                uri: state.config.sip_uri,
                password: state.config.password,
                display_name: state.config.display_name || state.config.extension,
                register: true,
                register_expires: 300,
                session_timers: false,
                user_agent: 'ProarsCRM-WebRTC'
            });
        } catch (err) {
            showAlert('SIP ayarları geçersiz: ' + (err && err.message ? err.message : ''), 'danger');
            setConn('Ayar hatası', 'danger');
            state.ready = false;
            refreshButtons();
            return;
        }
        state.ua = ua;
        ua.on('connecting', function () {
            setConn('Bağlanıyor...', 'warning');
        });
        ua.on('connected', function () {
            setConn('Kayıt oluyor...', 'warning');
            showAlert('Sunucuya bağlanıldı, SIP kaydı yapılıyor...', 'info');
        });
        ua.on('registered', function () {
            clearTimeout(state.watchdog);
            state.registered = true;
            setConn('Kayıtlı', 'success');
            hideAlert();
            refreshButtons();
        });
        ua.on('unregistered', function () {
            state.registered = false;
            setConn('Kayıt kapalı', 'warning');
            refreshButtons();
        });
        ua.on('registrationFailed', function (e) {
            clearTimeout(state.watchdog);
            state.registered = false;
            var cause = e && e.cause ? e.cause : 'bilinmeyen';
            setConn('Kayıt başarısız', 'danger');
            showAlert('SIP kaydı başarısız (' + cause + '). SIP kullanıcı adı/şifresini ve santralin WSS erişimini kontrol edin.', 'danger');
            refreshButtons();
        });
        ua.on('disconnected', function () {
            state.registered = false;
            setConn('Bağlantı kesildi', 'danger');
            if (state.ready) {
                showAlert('Santral WebSocket bağlantısı kesildi. "Yeniden Bağlan" düğmesini kullanın.', 'warning');
            }
            refreshButtons();
        });
        ua.on('newRTCSession', function (e) {
            if (e.originator === 'remote') { handleIncoming(e); }
        });
        try {
            ua.start();
        } catch (err) {
            showAlert('Bağlantı başlatılamadı: ' + (err && err.message ? err.message : ''), 'danger');
            setConn('Başlatılamadı', 'danger');
            state.ready = false;
            refreshButtons();
            return;
        }
        state.watchdog = setTimeout(function () {
            if (!state.registered) {
                setConn('Sunucuya ulaşılamıyor', 'danger');
                showAlert('Santrale WSS bağlantısı kurulamadı (' + state.config.ws_url + '). Santralde 8089 portunun bu bilgisayara açık olduğundan emin olun.', 'danger');
            }
        }, 12000);
        refreshButtons();
    }

    function loadConfig() {
        api('config').then(function (j) {
            state.config = j.config || {};
            var c = state.config;
            $('spAccount').textContent = (c.extension ? c.extension + ' · ' : '') + (c.sip_user || '—');
            $('spServer').textContent = c.ws_url || '—';
            if (!c.ready) {
                state.ready = false;
                setConn('Yapılandırma eksik', 'warning');
                showAlert((c.errors && c.errors.length ? c.errors.join(' ') : 'SIP hesabı hazır değil.'), 'warning');
                refreshButtons();
                return;
            }
            startUa();
        }).catch(function (err) {
            setConn('Hata', 'danger');
            showAlert(err.message || 'Telefon ayarları alınamadı.', 'danger');
        });
    }

    function bindUi() {
        $('spReconnectBtn').addEventListener('click', function () {
            if (state.session) {
                showCallNotice('Aktif çağrı varken bağlantı yenilenemez.');
                return;
            }
            loadConfig();
        });
        $('spPhone').addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
                ev.preventDefault();
                placeOutboundCall($('spPhone').value);
            }
        });
        $('spCallBtn').addEventListener('click', function () { placeOutboundCall($('spPhone').value); });
        $('spBackspaceBtn').addEventListener('click', function () {
            var input = $('spPhone');
            input.value = input.value.slice(0, -1);
            input.focus();
        });
        document.querySelectorAll('.sp-key').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var input = $('spPhone');
                input.value += btn.getAttribute('data-key') || '';
                input.focus();
            });
        });
        $('spAnswerBtn').addEventListener('click', answerIncoming);
        $('spRejectBtn').addEventListener('click', function () {
            if (!state.session) { return; }
            state.endReasonHint = 'rejected';
            try { state.session.terminate({ status_code: 486, reason_phrase: 'Busy Here' }); } catch (e) {}
        });
        $('spHangupBtn').addEventListener('click', hangupOrCancel);
        $('spHoldBtn').addEventListener('click', function () {
            if (!state.session || !state.confirmed) { return; }
            showCallError('');
            if (state.held) {
                if (state.session.unhold() === false) { showCallError('Bekletmeden alma başlatılamadı.'); }
            } else if (state.session.hold() === false) {
                showCallError('Çağrı beklemeye alınamadı.');
            }
        });
        $('spMuteBtn').addEventListener('click', function () {
            if (!state.session || !state.confirmed) { return; }
            try {
                if (state.muted) { state.session.unmute({ audio: true }); }
                else { state.session.mute({ audio: true }); }
            } catch (e) {
                showCallError('Mikrofon durumu değiştirilemedi.');
            }
        });
        $('spDtmfToggle').addEventListener('click', function () {
            var p = $('spDtmfPanel');
            if (!p) { return; }
            var open = p.classList.toggle('d-none') === false;
            this.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        $('spTransferToggle').addEventListener('click', function () {
            var p = $('spTransferPanel');
            if (!p) { return; }
            var open = p.classList.toggle('d-none') === false;
            this.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) { $('spTransferTarget').focus(); }
        });
        document.querySelectorAll('[data-dtmf]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!state.session || !state.confirmed) { return; }
                try {
                    state.session.sendDTMF(btn.getAttribute('data-dtmf') || '', { duration: 120 });
                } catch (e) {
                    showCallError('Tuş gönderilemedi.');
                }
            });
        });
        $('spTransferBtn').addEventListener('click', function () {
            if (!state.session || !state.confirmed) { return; }
            var target = cleanTarget($('spTransferTarget').value);
            if (!target) { showCallError('Aktarım hedefi girin.'); return; }
            showCallError('');
            var uri = 'sip:' + encodeURIComponent(target).replace(/%2B/g, '+') + '@' + state.config.domain;
            var ok = false;
            try { ok = state.session.refer(uri) !== false; } catch (e) { ok = false; }
            if (!ok) {
                showCallError('Aktarım başlatılamadı.');
                return;
            }
            showCallNotice('Aktarım istendi: ' + target);
            if (state.call && state.call.id) {
                api('call_transfer', { call_id: state.call.id, target: target }).catch(function () {});
            }
            $('spTransferPanel').classList.add('d-none');
            $('spTransferToggle').setAttribute('aria-expanded', 'false');
        });
        window.addEventListener('beforeunload', function (ev) {
            if (state.session) {
                ev.preventDefault();
                ev.returnValue = '';
            }
        });

        var search = $('spContactSearch');
        var box = $('spSearchResults');
        var timer = null;
        function renderResults(list) {
            if (!list || !list.length) {
                box.innerHTML = '<div class="p-2 small text-muted">Sonuç bulunamadı.</div>';
                box.classList.add('is-open');
                return;
            }
            box.innerHTML = list.map(function (r) {
                return '<div class="sp-result"><div><div class="fw-semibold">' + esc(r.name) + '</div><div class="small text-muted">' + esc(r.phone || 'Telefon yok') + '</div></div>' +
                    '<button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-sp-pick="' + esc(r.phone || '') + '"' + (r.phone ? '' : ' disabled') + '>Seç</button></div>';
            }).join('');
            box.classList.add('is-open');
        }
        if (search && box) {
            search.addEventListener('input', function () {
                clearTimeout(timer);
                var q = search.value.trim();
                if (q.length < 2) { box.classList.remove('is-open'); box.innerHTML = ''; return; }
                timer = setTimeout(function () {
                    api('search', { q: q }).then(function (j) {
                        if (search.value.trim() === q) { renderResults(j.results || []); }
                    }).catch(function () {});
                }, 300);
            });
            box.addEventListener('click', function (ev) {
                var btn = ev.target.closest('[data-sp-pick]');
                if (!btn) { return; }
                $('spPhone').value = btn.getAttribute('data-sp-pick') || '';
                box.classList.remove('is-open');
                box.innerHTML = '';
                search.value = '';
                $('spPhone').focus();
            });
            document.addEventListener('click', function (ev) {
                if (!box.contains(ev.target) && ev.target !== search) {
                    box.classList.remove('is-open');
                }
            });
        }
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') { return; }
            ['spSearchResults', 'spDtmfPanel', 'spTransferPanel'].forEach(function (id) {
                var el = $(id);
                if (el) { el.classList.add('d-none'); }
            });
        });
    }

    bindUi();
    refreshButtons();
    loadConfig();
})();

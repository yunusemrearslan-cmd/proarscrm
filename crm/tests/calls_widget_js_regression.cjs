'use strict';
/**
 * Çağrı penceresi (calls.js) davranış regresyonu: uzaktan kapanan çağrıda
 * yazılmakta olan notun kaybolmaması ve çağrı API CSRF jetonunun kullanımı.
 * Kullanım: node crm/tests/calls_widget_js_regression.cjs crm/assets/js/calls.js
 */
const fs = require('fs');
const vm = require('vm');

const jsPath = process.argv[2];
if (!jsPath) {
    console.error('Kullanım: node calls_widget_js_regression.cjs <calls.js yolu>');
    process.exit(2);
}
const source = fs.readFileSync(jsPath, 'utf8');

let pass = 0;
let fail = 0;
function check(name, cond, detail) {
    if (cond) {
        pass++;
        console.log('[PASS] ' + name);
    } else {
        fail++;
        console.log('[FAIL] ' + name + (detail ? ' — ' + detail : ''));
    }
}
const tick = () => new Promise((resolve) => setImmediate(resolve));
async function settle(n = 14) {
    for (let i = 0; i < n; i++) { await tick(); }
}

function makeElement(id) {
    const listeners = Object.create(null);
    const classes = new Set();
    return {
        id,
        value: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        style: {},
        className: '',
        classList: {
            add(c) { classes.add(c); },
            remove(c) { classes.delete(c); },
            contains(c) { return classes.has(c); },
            toggle(c, force) {
                if (force === undefined) {
                    if (classes.has(c)) { classes.delete(c); } else { classes.add(c); }
                } else if (force) { classes.add(c); } else { classes.delete(c); }
            }
        },
        addEventListener(type, fn) {
            if (!listeners[type]) { listeners[type] = []; }
            listeners[type].push(fn);
        },
        dispatch(type, ev) {
            const event = ev || { preventDefault() {}, target: this };
            (listeners[type] || []).forEach((fn) => fn.call(this, event));
        },
        setAttribute() {},
        getAttribute() { return ''; },
        focus() {},
        appendChild() {},
        querySelector() { return null; },
        closest() { return null; }
    };
}

function createApp(responder) {
    const elements = Object.create(null);
    const document = {
        activeElement: null,
        getElementById(id) {
            if (!elements[id]) { elements[id] = makeElement(id); }
            return elements[id];
        },
        querySelectorAll() { return []; },
        createElement() { return makeElement('option'); },
        addEventListener() {}
    };
    document.getElementById('pcallsConfig').textContent = JSON.stringify({
        apiUrl: '/crm/modules/calls/api.php',
        scope: 'crm',
        csrf: 'calls-token-1234567890',
        pollMs: 2000
    });
    document.getElementById('pcallsOutcome').value = '0';

    const requests = [];
    const timeouts = new Map();
    let timerSeq = 0;
    const window = {
        addEventListener() {},
        location: { href: 'http://example.test/crm/index.php' }
    };
    const sandbox = {
        document,
        window,
        URLSearchParams,
        console,
        fetch(url, opts) {
            const params = new URLSearchParams((opts && opts.body) || '');
            const req = {
                url,
                action: params.get('action'),
                params,
                headers: (opts && opts.headers) || {}
            };
            requests.push(req);
            return Promise.resolve(responder(req));
        },
        setTimeout(fn, ms) {
            const id = ++timerSeq;
            timeouts.set(id, { fn, ms });
            return id;
        },
        clearTimeout(id) { timeouts.delete(id); },
        setInterval() { return ++timerSeq; },
        clearInterval() {}
    };
    vm.runInNewContext(source, sandbox, { filename: jsPath });

    function runTimers(maxMs) {
        for (const [id, timer] of Array.from(timeouts.entries())) {
            if (timer.ms <= maxMs) {
                timeouts.delete(id);
                timer.fn();
            }
        }
    }
    return { elements, requests, window, runTimers };
}

function response(payload, status) {
    const code = status || 200;
    return {
        ok: code >= 200 && code < 300,
        status: code,
        json: () => Promise.resolve(payload)
    };
}

function activeCall(overrides) {
    return Object.assign({
        id: 7,
        call_no: 'CL-2026-000007',
        direction: 'outbound',
        status: 'answered',
        from_number: '101',
        to_number: '05320000000',
        extension: '101',
        customer_name: 'Test Müşteri',
        outcome_id: 0,
        note_editable: true,
        interaction_note: '',
        duration_seconds: 0,
        elapsed_seconds: 5,
        started_at: '2026-12-21 03:00:00',
        answered_at: '2026-12-21 03:00:05',
        ended_at: null,
        agent_user_id: 1,
        provider: 'mock',
        server_time: new Date().toISOString()
    }, overrides || {});
}

(async () => {
    // 1. Uzaktan kapanan çağrıda bekleyen not, zamanlayıcı beklemeden kaydedilir.
    {
        const running = activeCall();
        const ended = activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', duration_seconds: 17 });
        let current = running;
        let postedBody = null;
        const app = createApp((req) => {
            if (req.action === 'poll') {
                return response({ ok: true, call: current, outcomes: [{ id: 1, label: 'Ulaşıldı', badge: 'success' }] });
            }
            if (req.action === 'note') {
                postedBody = req.params.get('body');
                return response({
                    ok: true,
                    note: { id: 1, body: postedBody, unchanged: false },
                    call: activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', interaction_note: postedBody })
                });
            }
            return response({ ok: true, call: current });
        });
        await settle();
        const firstPoll = app.requests.find((r) => r.action === 'poll');
        check('Widget çağrı API isteklerinde çağrı CSRF jetonunu başlıkta ve gövdede gönderir',
            !!firstPoll && firstPoll.params.get('csrf_token') === 'calls-token-1234567890'
            && firstPoll.headers['X-CSRF-Token'] === 'calls-token-1234567890');

        app.elements.pcallsNote.value = 'Uzaktan kapanırken yazılan not';
        app.elements.pcallsNote.dispatch('input');
        check('Not yazılınca kaydetme zamanlayıcısı bekler',
            app.requests.filter((r) => r.action === 'note').length === 0
            && app.elements.pcallsSaveState.textContent === 'Yazılıyor...');

        current = ended;
        app.window.ProarsCalls.poll();
        await settle();
        check('Uzaktan kapanan çağrıda bekleyen not zamanlayıcıyı beklemeden kaydedilir',
            postedBody === 'Uzaktan kapanırken yazılan not', 'posted=' + String(postedBody));
        check('Uzaktan kapanan çağrıda not alanı açık kalır ve yazılan metin korunur',
            app.elements.pcallsNote.disabled === false
            && app.elements.pcallsNote.value === 'Uzaktan kapanırken yazılan not');
        check('Uzaktan kapanan çağrıda kaydedilen not geri bildirimi gösterilir',
            String(app.elements.pcallsSaveState.textContent).startsWith('Kaydedildi'));
    }

    // 2. Uzaktan kapanan çağrıda not kaydı sürerken pencere kapatılırsa kayıt bitmeden kapanmaz.
    {
        const running = activeCall();
        const ended = activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', duration_seconds: 17 });
        let current = running;
        let resolveNote = null;
        let postedBody = null;
        const pendingNote = new Promise((resolve) => { resolveNote = resolve; });
        const app = createApp((req) => {
            if (req.action === 'poll') {
                return response({ ok: true, call: current, outcomes: [] });
            }
            if (req.action === 'note') {
                postedBody = req.params.get('body');
                return {
                    ok: true,
                    status: 200,
                    json: () => pendingNote.then(() => ({
                        ok: true,
                        note: { id: 2, body: postedBody, unchanged: false },
                        call: activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', interaction_note: postedBody })
                    }))
                };
            }
            return response({ ok: true, call: current });
        });
        await settle();
        app.elements.pcallsNote.value = 'Pencere kapanmadan önce yazılan not';
        app.elements.pcallsNote.dispatch('input');
        current = ended;
        app.window.ProarsCalls.poll();
        await settle(4);
        app.elements.pcallsEnd.dispatch('click');
        await settle(4);
        check('Uzaktan kapanan çağrıda not kaydedilmeden pencere kapanmaz',
            app.elements.pcallsWindow.classList.contains('is-open')
            && app.elements.pcallsNote.value === 'Pencere kapanmadan önce yazılan not');
        resolveNote();
        await settle();
        check('Not kaydedilince pencere kapanır',
            !app.elements.pcallsWindow.classList.contains('is-open')
            && postedBody === 'Pencere kapanmadan önce yazılan not');
    }

    // 3. Sunucu notu reddederse pencere ve yazılan metin korunur.
    {
        const running = activeCall();
        const ended = activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', duration_seconds: 17 });
        let current = running;
        const app = createApp((req) => {
            if (req.action === 'poll') {
                return response({ ok: true, call: current, outcomes: [] });
            }
            if (req.action === 'note') {
                return response({ ok: false, error: 'Sonlanmış çağrının notu artık değiştirilemez.' }, 409);
            }
            return response({ ok: true, call: current });
        });
        await settle();
        app.elements.pcallsNote.value = 'Kaydedilemeyen taslak not';
        app.elements.pcallsNote.dispatch('input');
        current = ended;
        app.window.ProarsCalls.poll();
        await settle();
        app.elements.pcallsEnd.dispatch('click');
        await settle();
        check('Not reddedilince pencere kapanmaz, taslak ve hata görünür kalır',
            app.elements.pcallsWindow.classList.contains('is-open')
            && app.elements.pcallsNote.value === 'Kaydedilemeyen taslak not'
            && app.elements.pcallsError.classList.contains('is-visible'));
    }

    // 4. Santral kapatılamadıysa kullanıcıya uyarı gösterilir; çağrı ended kalır.
    {
        const running = activeCall();
        const ended = activeCall({ status: 'ended', ended_at: '2026-12-21 03:00:22', duration_seconds: 17 });
        let current = running;
        const app = createApp((req) => {
            if (req.action === 'poll') {
                return response({ ok: true, call: current, outcomes: [] });
            }
            if (req.action === 'end') {
                current = ended;
                return response({ ok: true, call: ended, hangup_ok: false, warning: 'Çağrı CRM\'de kapatıldı ancak santralde kapatılamadı: Santral erişilemedi.' });
            }
            return response({ ok: true, call: current });
        });
        await settle();
        app.elements.pcallsEnd.dispatch('click');
        await settle();
        check('Sonlandırmada santral uyarısı kullanıcıya gösterilir ve çağrı ended kalır',
            app.elements.pcallsWindow.classList.contains('is-ended')
            && app.elements.pcallsNotice.classList.contains('is-visible')
            && String(app.elements.pcallsNotice.textContent).includes('santralde kapatılamadı')
            && app.elements.pcallsEndLabel.textContent === 'Pencereyi Kapat',
            String(app.elements.pcallsNotice.textContent));
    }

    // 5. Sonlandırma isteği askıda kalırsa istemci süre aşımına uğrar ve pencereyi kapatma imkanı verir.
    {
        const running = activeCall();
        let endRequests = 0;
        const app = createApp((req) => {
            if (req.action === 'poll') {
                return response({ ok: true, call: running, outcomes: [] });
            }
            if (req.action === 'end') {
                endRequests++;
                return { ok: true, status: 200, json: () => new Promise(() => {}) };
            }
            return response({ ok: true, call: running });
        });
        await settle();
        app.elements.pcallsEnd.dispatch('click');
        await settle();
        check('Sonlandırma isteği gönderilir', endRequests === 1);
        app.runTimers(20000);
        await settle();
        check('Asılı sonlandırma isteği zaman aşımına uğrar ve kullanıcı bilgilendirilir',
            app.elements.pcallsError.classList.contains('is-visible')
            && String(app.elements.pcallsError.textContent).includes('zaman aşımı')
            && app.elements.pcallsForceClose.style.display === '',
            String(app.elements.pcallsError.textContent));
        app.elements.pcallsForceClose.dispatch('click');
        await settle();
        check('Zaman aşımında "Pencereyi Kapat" pencereyi kapatır',
            !app.elements.pcallsWindow.classList.contains('is-open')
            && !app.elements.pcallsPill.classList.contains('is-visible'));
        app.window.ProarsCalls.poll();
        await settle();
        check('Kapatılan asılı çağrı poll ile pencereyi yeniden açmaz',
            !app.elements.pcallsWindow.classList.contains('is-open'));
    }

    // 6. Uzun süre açık kalan çağrıda istemci süre aşımı ve kapatma düğmesi görünür.
    {
        const stale = activeCall({ elapsed_seconds: 10000 });
        const app = createApp((req) => response({ ok: true, call: stale, outcomes: [] }));
        await settle();
        check('Uzun süre açık çağrıda süre aşımı bildirimi ve Pencereyi Kapat görünür',
            app.elements.pcallsNotice.classList.contains('is-visible')
            && String(app.elements.pcallsNotice.textContent).includes('uzun süredir açık')
            && app.elements.pcallsForceClose.style.display === '',
            String(app.elements.pcallsNotice.textContent));
        app.elements.pcallsForceClose.dispatch('click');
        await settle();
        check('Süre aşımındaki çağrıda pencere kapatılabilir',
            !app.elements.pcallsWindow.classList.contains('is-open'));
    }

    console.log('Sonuç: ' + pass + ' geçti, ' + fail + ' başarısız.');
    process.exit(fail > 0 ? 1 : 0);
})().catch((err) => {
    console.error('Test istisnası: ' + (err && err.stack ? err.stack : String(err)));
    process.exit(1);
});

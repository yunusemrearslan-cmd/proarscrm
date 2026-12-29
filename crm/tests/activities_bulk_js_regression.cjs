'use strict';
/**
 * Aktivite toplu işlem JavaScript davranış regresyonu.
 * index.php içindeki toplu seçim betiği küçük bir DOM sahtesiyle çalıştırılır.
 * Kullanım: node crm/tests/activities_bulk_js_regression.cjs crm/modules/activities/index.php
 */
const fs = require('fs');
const vm = require('vm');

const indexPath = process.argv[2];
if (!indexPath) {
    console.error('Kullanım: node activities_bulk_js_regression.cjs <index.php yolu>');
    process.exit(2);
}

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

try {
    const phpSource = fs.readFileSync(indexPath, 'utf8');

    const ascii = phpSource.indexOf("id=\"activitiesBulkForm\"") !== -1
        && phpSource.indexOf("id=\"activitiesSelectAll\"") !== -1
        && phpSource.indexOf("id=\"activitiesBulkCancel\"") !== -1
        && phpSource.indexOf("id=\"activitiesSelectionCount\"") !== -1
        && /<input[^\n]*name="ids\[\]"[^\n]*form="activitiesBulkForm"[^\n]*class="[^"]*\bactivity-select\b/i.test(phpSource)
        && /<button\b[^>]*name="bulk_action"[^>]*value="cancel"/i.test(phpSource);
    check('Sayfa toplu form, tümünü seç, iptal düğmesi, seçim sayacı ve satır kutularını içerir', ascii);

    const scriptMatch = phpSource.match(/<script>\s*([\s\S]*?activitiesBulkForm[\s\S]*?)<\/script>/);
    check('Sayfada aktivite toplu işlem betiği bulunur', !!scriptMatch);
    if (!scriptMatch) {
        throw new Error('Aktivite toplu işlem betiği bulunamadı.');
    }
    const source = scriptMatch[1];

    function makeCheckbox(value) {
        const listeners = Object.create(null);
        return {
            value,
            checked: false,
            indeterminate: false,
            classList: {
                contains(name) { return name === 'activity-select'; }
            },
            addEventListener(type, fn) {
                if (!listeners[type]) { listeners[type] = []; }
                listeners[type].push(fn);
            },
            dispatch(type, event) {
                (listeners[type] || []).forEach((fn) => fn.call(this, event));
            }
        };
    }

    function createApp() {
        const alerts = [];
        const confirms = [];
        let nextConfirmResult = true;
        const elements = Object.create(null);
        const boxes = [makeCheckbox('11'), makeCheckbox('12'), makeCheckbox('13')];
        const documentListeners = Object.create(null);

        function makeButton(id, name, value) {
            const listeners = Object.create(null);
            return {
                id,
                name,
                value,
                addEventListener(type, fn) {
                    if (!listeners[type]) { listeners[type] = []; }
                    listeners[type].push(fn);
                }
            };
        }

        elements.activitiesBulkForm = {
            addEventListener(type, fn) {
                if (!documentListeners['form:' + type]) { documentListeners['form:' + type] = []; }
                documentListeners['form:' + type].push(fn);
            }
        };
        elements.activitiesSelectAll = makeCheckbox('all');
        elements.activitiesBulkCancel = makeButton('activitiesBulkCancel', 'bulk_action', 'cancel');
        elements.activitiesSelectionCount = { textContent: '', id: 'activitiesSelectionCount' };

        const document = {
            getElementById(id) {
                return elements[id] || null;
            },
            querySelectorAll(selector) {
                return selector === '.activity-select' ? boxes.slice() : [];
            },
            addEventListener(type, fn) {
                if (!documentListeners[type]) { documentListeners[type] = []; }
                documentListeners[type].push(fn);
            }
        };
        const window = {
            alert(message) { alerts.push(String(message)); },
            confirm(message) {
                confirms.push(String(message));
                return nextConfirmResult;
            }
        };

        vm.runInNewContext(source, { document, window, Array, console }, { filename: indexPath });

        function changeSelectAll(checked) {
            elements.activitiesSelectAll.checked = checked;
            elements.activitiesSelectAll.dispatch('change', { target: elements.activitiesSelectAll });
        }
        function changeBox(box, checked) {
            box.checked = checked;
            const event = { target: box };
            (documentListeners.change || []).forEach((fn) => fn.call(document, event));
        }
        function submit(submitter) {
            let prevented = false;
            const event = {
                preventDefault() { prevented = true; },
                submitter: submitter || null
            };
            (documentListeners['form:submit'] || []).forEach((fn) => fn.call(elements.activitiesBulkForm, event));
            return prevented;
        }

        return {
            elements,
            boxes,
            alerts,
            confirms,
            setConfirmResult(value) { nextConfirmResult = value; },
            changeSelectAll,
            changeBox,
            submit
        };
    }

    {
        const app = createApp();
        const selectAll = app.elements.activitiesSelectAll;
        const count = app.elements.activitiesSelectionCount;

        check('Başlangıçta seçim sayısı 0 ve tümünü seç işaretsizdir',
            count.textContent === '0 seçili'
            && selectAll.checked === false
            && selectAll.indeterminate === false,
            'sayı=' + count.textContent + ' checked=' + selectAll.checked + ' indeterminate=' + selectAll.indeterminate);

        app.changeSelectAll(true);
        check('Tümünü seç tüm satırları seçer ve sayacı günceller',
            app.boxes.every((box) => box.checked)
            && selectAll.checked === true
            && selectAll.indeterminate === false
            && count.textContent === '3 seçili',
            'sayı=' + count.textContent + ' checked=' + selectAll.checked + ' indeterminate=' + selectAll.indeterminate);

        app.changeSelectAll(false);
        check('Tümünü seç kaldırılınca tüm satırlar ve sayaç temizlenir',
            app.boxes.every((box) => !box.checked)
            && selectAll.checked === false
            && selectAll.indeterminate === false
            && count.textContent === '0 seçili',
            'sayı=' + count.textContent);

        app.changeBox(app.boxes[0], true);
        check('Tek satır seçilince kısmi seçim sayısı ve indeterminate durumu görünür',
            app.boxes[0].checked === true
            && app.boxes[1].checked === false
            && app.boxes[2].checked === false
            && selectAll.checked === false
            && selectAll.indeterminate === true
            && count.textContent === '1 seçili',
            'sayı=' + count.textContent + ' indeterminate=' + selectAll.indeterminate);

        app.changeBox(app.boxes[1], true);
        check('İki satır seçilince sayaç 2 seçili olur ve indeterminate sürer',
            selectAll.checked === false
            && selectAll.indeterminate === true
            && count.textContent === '2 seçili',
            'sayı=' + count.textContent + ' indeterminate=' + selectAll.indeterminate);

        app.changeBox(app.boxes[2], true);
        check('Tüm satırlar seçilince tümünü seç işaretlenir ve indeterminate kalkar',
            selectAll.checked === true
            && selectAll.indeterminate === false
            && count.textContent === '3 seçili',
            'sayı=' + count.textContent + ' checked=' + selectAll.checked + ' indeterminate=' + selectAll.indeterminate);

        app.changeBox(app.boxes[1], false);
        check('Tümü seçiliyken tek satır kaldırılınca indeterminate durumuna dönülür',
            selectAll.checked === false
            && selectAll.indeterminate === true
            && count.textContent === '2 seçili',
            'sayı=' + count.textContent + ' indeterminate=' + selectAll.indeterminate);

        app.changeBox(app.boxes[0], false);
        app.changeBox(app.boxes[2], false);
        const emptyBlocked = app.submit(null);
        check('Seçim yokken gönderim engellenir ve kullanıcı uyarılır',
            emptyBlocked === true
            && app.alerts.length === 1
            && app.alerts[0] === 'Lütfen en az bir aktivite seçin.'
            && app.confirms.length === 0,
            'engellendi=' + emptyBlocked + ' uyarı=' + JSON.stringify(app.alerts) + ' onay=' + JSON.stringify(app.confirms));

        app.changeBox(app.boxes[0], true);
        app.changeBox(app.boxes[2], true);
        const normalPrevented = app.submit(null);
        check('Normal toplu gönderim seçimle engellenmez ve onay istemez',
            normalPrevented === false
            && app.confirms.length === 0
            && count.textContent === '2 seçili',
            'engellendi=' + normalPrevented + ' onay=' + JSON.stringify(app.confirms));

        app.setConfirmResult(false);
        const cancelRejected = app.submit(app.elements.activitiesBulkCancel);
        check('İptal onayı seçilen sayıyı gösterir ve reddedilince gönderim engellenir',
            cancelRejected === true
            && app.confirms.length === 1
            && app.confirms[0] === 'Seçilen 2 aktivite iptal edilip arşivlensin mi?',
            'engellendi=' + cancelRejected + ' onay=' + JSON.stringify(app.confirms));

        app.setConfirmResult(true);
        const cancelAccepted = app.submit(app.elements.activitiesBulkCancel);
        check('İptal onayı kabul edilince gönderim devam eder',
            cancelAccepted === false
            && app.confirms.length === 2
            && app.confirms[1] === 'Seçilen 2 aktivite iptal edilip arşivlensin mi?',
            'engellendi=' + cancelAccepted + ' onay=' + JSON.stringify(app.confirms));
    }

    console.log('Sonuç: ' + pass + ' geçti, ' + fail + ' başarısız.');
    process.exit(fail > 0 ? 1 : 0);
} catch (err) {
    console.error('Test istisnası: ' + (err && err.stack ? err.stack : String(err)));
    process.exit(1);
}

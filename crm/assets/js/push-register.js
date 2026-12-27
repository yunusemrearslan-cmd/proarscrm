(function () {
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;
    var base = (window.CRM_BASE_URL || '/crm/');
    navigator.serviceWorker.register(base + 'sw.js').then(function (reg) {
        return fetch(base + 'modules/notifications/vapid.php').then(function (r) { return r.json(); }).then(function (j) {
            if (!j || !j.publicKey) return null;
            return reg.pushManager.getSubscription().then(function (sub) {
                if (sub) return sub;
                var key = urlBase64ToUint8Array(j.publicKey);
                return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
            }).then(function (sub) {
                if (!sub) return;
                return fetch(base + 'modules/notifications/subscribe.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(sub.toJSON())
                });
            });
        });
    }).catch(function (e) { console.warn('push register failed', e); });

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - base64String.length % 4) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; ++i) outputArray[i] = rawData.charCodeAt(i);
        return outputArray;
    }
})();

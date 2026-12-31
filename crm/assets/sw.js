// Minimal service worker for Web Push notifications.
self.addEventListener('push', function (event) {
    var data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) {}
    event.waitUntil(self.registration.showNotification(data.title || 'Proars CRM', {
        body: data.body || '',
        icon: '/assets/icons/192.png',
        tag: data.tag || 'proars-notification',
        data: { url: data.url || '/' }
    }));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = (event.notification.data && event.notification.data.url) || '/';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
            for (var i = 0; i < list.length; i++) {
                if (list[i].url === url && 'focus' in list[i]) return list[i].focus();
            }
            return clients.openWindow ? clients.openWindow(url) : Promise.resolve();
        })
    );
});

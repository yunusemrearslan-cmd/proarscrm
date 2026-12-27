self.addEventListener('push', function (event) {
    var data = {};
    try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'Bildirim', body: event.data ? event.data.text() : '' }; }
    var title = data.title || 'Proars CRM';
    var options = {
        body: data.body || '',
        icon: (self.registration.scope || '/') + 'assets/img/logo.png',
        badge: (self.registration.scope || '/') + 'assets/img/logo.png',
        data: data.data || {},
        tag: data.tag || 'proars-notification',
        renotify: true
    };
    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var url = (self.registration.scope || '/') + 'modules/notifications/index.php';
    if (event.notification.data && event.notification.data.url) {
        url = event.notification.data.url;
    }
    event.waitUntil(clients.openWindow(url));
});

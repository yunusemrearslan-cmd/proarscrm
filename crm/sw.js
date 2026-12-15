/* ============================================================
   Proars CRM - Service Worker (PWA Offline Cache)
   ============================================================ */

const CACHE_NAME = 'proars-crm-v1';
const PRECACHE_URLS = [
  '/crm/index.php',
  '/crm/modules/purchase/index.php',
  '/crm/modules/purchase/dashboard.php',
  '/crm/modules/orders/index.php',
  '/crm/modules/activities/form.php',
  '/crm/includes/functions.php',
  '/crm/assets/css/style.css',
  '/crm/assets/js/app.js',
  '/crm/manifest.json',
  '/crm/favicon.ico'
];

// Install event: precache assets
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => cache.addAll(PRECACHE_URLS))
      .then(() => self.skipWaiting())
  );
});

// Activate event: clean old caches
self.addEventListener('activate', event => {
  const currentCachelist = [CACHE_NAME];
  event.waitUntil(
    caches.keys().then(keys => {
      return Promise.all(keys.map(key => {
        if (!currentCachelist.includes(key)) {
          return caches.delete(key);
        }
      }));
    })
      .then(() => self.clients.claim())
  );
});

// Fetch event: return cached, fall back to network
self.addEventListener('fetch', event => {
  // Skip non-GET requests
  if (event.request.method !== 'GET') return;

  event.respondWith(
    caches.match(event.request)
      .then(cachedResponse => {
        // Return cached if available
        if (cachedResponse) return cachedResponse;

        // Otherwise fetch from network
        return fetch(event.request).then(networkResponse => {
          // Don't cache non-GET or non-200 responses
          if (!networkResponse || networkResponse.status !== 200 || networkResponse.type !== 'basic') {
            return networkResponse;
          }

          // Clone the response
          const responseToCache = networkResponse.clone();

          caches.open(CACHE_NAME)
            .then(cache => {
              // Don't cache cross-origin requests
              if (event.request.url.startsWith(self.location.origin)) {
                cache.put(event.request, responseToCache);
              }
            });

          return networkResponse;
        });
      })
  );
});

// Message listener: for UI notifications, sync, etc.
self.addEventListener('message', event => {
  if (event.data && event.data.type === 'SKIP_WAIT') {
    self.skipWaiting();
  }
});
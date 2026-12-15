/** 
 * Service Worker for Proars CRM PWA 
 * Installs and caches essential assets for offline work 
 */ 

const CACHE_NAME = 'proars-crm-v1';
const ASSETS_TO_CACHE = [
  '/',
  '/manifest.json',
  '/assets/icons/192.png',
  '/assets/icons/512.png',
  '/assets/icons/favicon.png',
  '/assets/sw.js'
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache => {
      return cache.addAll(ASSETS_TO_CACHE);
    })
  );
});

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
  );
  // Claim all clients so the SW controls pages immediately
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  // Only cache GET requests for same-origin same-site assets
  if (event.request.method !== 'GET') return;
  if (event.request.url.includes('localhost') || event.request.url.includes('127.0.0.1')) {
    // For local development, serve from network
    event.respondWith(fetch(event.request));
    return;
  }
  event.respondWith(
    caches.match(event.request).then(cachedResponse => {
      if (cachedResponse) return cachedResponse;
      return fetch(event.request);
    })
  );
});
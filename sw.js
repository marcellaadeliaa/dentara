/**
 * DENTARA PWA SERVICE WORKER
 * File: sw.js
 */

const CACHE_NAME = 'dentara-static-v3';
const STATIC_ASSETS = [
  'assets/css/design_tokens.css',
  'assets/css/components.css',
  'assets/css/modern_ui.css',
  'assets/css/landing.css',
  'assets/css/admin_theme.css',
  'assets/css/pasien_theme.css',
  'assets/css/gamifikasi.css',
  'assets/css/odontogram.css',
  'assets/css/tv.css',
  'assets/js/global.js',
  'assets/img/favicon.svg',
  'offline.html'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(STATIC_ASSETS);
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((key) => {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
        })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  // Hanya proses GET requests same-origin
  if (event.request.method !== 'GET') return;

  const url = new URL(event.request.url);
  if (url.origin !== self.location.origin) return;

  // Lewati langsung API, form process, dan request SPA AJAX agar tidak ada overhead proxy Service Worker
  if (
    url.pathname.includes('/api/') ||
    url.pathname.includes('/process/') ||
    event.request.headers.get('X-Requested-With') === 'XMLHttpRequest' ||
    event.request.headers.get('X-Dentara-SPA') === '1'
  ) {
    return;
  }

  const isStaticAsset = /\.(css|js|svg|png|jpg|jpeg|webp|ico|woff2?|ttf)$/i.test(url.pathname) ||
    url.pathname.endsWith('/offline.html') ||
    url.pathname.endsWith('/manifest.json');

  // Aset statis: Stale-While-Revalidate (instan dari cache, diperbarui di background)
  if (isStaticAsset) {
    event.respondWith(
      caches.open(CACHE_NAME).then((cache) => {
        return cache.match(event.request).then((cachedResponse) => {
          const networkFetch = fetch(event.request).then((networkResponse) => {
            if (networkResponse && networkResponse.status === 200 && networkResponse.type === 'basic') {
              cache.put(event.request, networkResponse.clone());
            }
            return networkResponse;
          }).catch(() => cachedResponse);

          return cachedResponse || networkFetch;
        });
      })
    );
    return;
  }

  // Hanya cegat navigasi dokumen penuh untuk fallback offline.html
  if (event.request.mode === 'navigate') {
    event.respondWith(
      fetch(event.request).catch(() => caches.match('offline.html'))
    );
  }
});


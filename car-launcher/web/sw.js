/* يعمل اللانشر بدون إنترنت */
const CACHE = 'car-launcher-v2';
const FILES = ['./', './index.html', './style.css', './app.js', './obd.js', './manifest.webmanifest', './icons/icon-192.png', './icons/icon-512.png', './lib/leaflet.js', './lib/leaflet.css'];
self.addEventListener('install', e => { e.waitUntil(caches.open(CACHE).then(c => c.addAll(FILES))); self.skipWaiting(); });
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(ks => Promise.all(ks.filter(k => k !== CACHE).map(k => caches.delete(k)))));
  self.clients.claim();
});
self.addEventListener('fetch', e => {
  if (e.request.method !== 'GET' || new URL(e.request.url).origin !== location.origin) return; // بلاطات الخريطة: كاش المتصفح
  // الشبكة أولاً للتحديثات، ثم النسخة المحفوظة
  e.respondWith(fetch(e.request).then(r => {
    const copy = r.clone(); caches.open(CACHE).then(c => c.put(e.request, copy)); return r;
  }).catch(() => caches.match(e.request, { ignoreSearch: true })));
});

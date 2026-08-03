/* Service Worker: Assets aus dem Cache, Seiten aus dem Netz (mit Offline-Fallback) */
var CACHE = 'einkauf-v1';
var ASSETS = [
    'assets/bootstrap.min.css',
    'assets/bootstrap.bundle.min.js',
    'assets/app.css',
    'assets/app.js',
    'assets/icon-192.png',
    'assets/icon-512.png',
    'offline.html'
];

self.addEventListener('install', function (e) {
    e.waitUntil(caches.open(CACHE).then(function (c) { return c.addAll(ASSETS); }).then(function () {
        return self.skipWaiting();
    }));
});

self.addEventListener('activate', function (e) {
    e.waitUntil(caches.keys().then(function (keys) {
        return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) {
            return caches.delete(k);
        }));
    }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (e) {
    var url = new URL(e.request.url);
    if (e.request.method !== 'GET') { return; }
    if (url.pathname.indexOf('/assets/') !== -1) {
        e.respondWith(caches.match(e.request).then(function (hit) {
            return hit || fetch(e.request).then(function (resp) {
                var copy = resp.clone();
                caches.open(CACHE).then(function (c) { c.put(e.request, copy); });
                return resp;
            });
        }));
        return;
    }
    if (e.request.mode === 'navigate') {
        e.respondWith(fetch(e.request).catch(function () {
            return caches.match('offline.html');
        }));
    }
});

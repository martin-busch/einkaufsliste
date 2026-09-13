/* Service Worker: Assets aus dem Cache, Seiten aus dem Netz (mit Offline-Fallback) */

/* WICHTIG bei jedem Release: Diesen Namen hochzählen (passend zu APP_VERSION in
   inc/bootstrap.php). Assets werden cache-first ausgeliefert – ohne neuen
   Cache-Namen bekommen bereits installierte Geräte die neuen Dateien nie. */
var VERSION = '1.1.1';
var CACHE = 'einkauf-v' + VERSION;

/* Die Versionskennung muss zu asset() in inc/layout.php passen: Nur wenn HTML
   und Service Worker dieselbe Adresse benutzen, greift der Cache. Die Icons
   binden Manifest und HTML ohne Kennung ein, sie bleiben deshalb unversioniert. */
var ASSETS = [
    'assets/bootstrap.min.css?v=' + VERSION,
    'assets/bootstrap.bundle.min.js?v=' + VERSION,
    'assets/app.css?v=' + VERSION,
    'assets/app.js?v=' + VERSION,
    'assets/icon-192.png',
    'assets/icon-512.png',
    'offline.html'
];

self.addEventListener('install', function (e) {
    // Einzeln statt addAll: Eine fehlende Datei darf nicht die gesamte
    // Installation des Service Workers scheitern lassen.
    e.waitUntil(caches.open(CACHE).then(function (c) {
        return Promise.all(ASSETS.map(function (a) {
            return c.add(a).catch(function () {});
        }));
    }).then(function () {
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
    if (e.request.method !== 'GET') { return; }

    var url = new URL(e.request.url);
    // Nur eigene Adressen behandeln – sonst würde der Cache auch fremde
    // Ursprünge abfangen, deren Pfad zufällig "/assets/" enthält.
    if (url.origin !== self.location.origin) { return; }

    if (url.pathname.indexOf('/assets/') !== -1) {
        e.respondWith(caches.match(e.request).then(function (hit) {
            return hit || fetch(e.request).then(function (resp) {
                // Fehlerantworten (404, 500 …) nicht dauerhaft einlagern.
                if (resp && resp.ok && resp.type === 'basic') {
                    var copy = resp.clone();
                    caches.open(CACHE).then(function (c) { c.put(e.request, copy); }).catch(function () {});
                }
                return resp;
            });
        }));
        return;
    }

    if (e.request.mode === 'navigate') {
        e.respondWith(fetch(e.request).catch(function () {
            // Falls das Einlagern der Offline-Seite seinerzeit fehlschlug, darf
            // respondWith nicht mit undefined erfüllt werden – sonst zeigt der
            // Browser seine eigene Fehlerseite statt einer Erklärung.
            return caches.match('offline.html').then(function (hit) {
                return hit || new Response(
                    'Keine Verbindung. Bitte gleich noch einmal versuchen.',
                    { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } }
                );
            });
        }));
    }
});

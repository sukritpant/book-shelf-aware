/* BookShelfAware service worker.
 * Keeps the app's own files (styles, scripts, fonts, icons, the barcode reader) on the phone so it opens fast.
 * Pages, searches and everything about your books always come live from your server and are never stored here.
 * When the server can't be reached, a small "can't reach your library" page is shown instead of a browser error. */
const VERSION = '0.8.0';
const CACHE = 'booklib-' + VERSION;
const PRECACHE = [
  'offline.html',
  'manifest.webmanifest',
  'assets/tokens.css?v=' + VERSION,
  'assets/base.css?v=' + VERSION,
  'assets/app.css?v=' + VERSION,
  'assets/suggest.js?v=' + VERSION,
  'assets/scan.js?v=' + VERSION,
  'assets/bulk.js?v=' + VERSION,
  'assets/photos.js?v=' + VERSION,
  'assets/pwa.js?v=' + VERSION,
  'assets/vendor/zxing.min.js',
  'assets/fonts/epilogue-latin.woff2',
  'assets/fonts/epilogue-latin-ext.woff2',
  'assets/icon.svg?v=' + VERSION,
  'assets/icon-192.png',
  'assets/apple-touch-icon.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => Promise.all(PRECACHE.map((url) => cache.add(url).catch(() => null))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k.startsWith('booklib-') && k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

function isStatic(url) {
  const scope = new URL(self.registration.scope);
  if (url.origin !== scope.origin || !url.pathname.startsWith(scope.pathname)) return false;
  const rel = url.pathname.slice(scope.pathname.length);
  return rel.startsWith('assets/') || rel === 'manifest.webmanifest';
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;            // forms and API writes always go straight to the server
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return; // book covers and other sites: browser default

  if (req.mode === 'navigate') {
    // Pages: always from the server, never stored. Offline page only when the server can't be reached.
    event.respondWith(fetch(req).catch(() => caches.match('offline.html')));
    return;
  }

  if (isStatic(url)) {
    // App files: from the phone first, fetched and kept when missing.
    event.respondWith(
      caches.match(req).then((hit) => hit || fetch(req).then((res) => {
        if (res.ok) {
          const copy = res.clone();
          caches.open(CACHE).then((cache) => cache.put(req, copy));
        }
        return res;
      }))
    );
  }
  // Everything else (api.php searches and lookups): straight to the server.
});

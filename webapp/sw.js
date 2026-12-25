/* snippet - service worker.
   Servito dalla root della webapp (scope = tutta l'app). Rete per prima, sia
   per gli asset (con copia in cache) sia per le navigazioni (con fallback
   offline.html). Allegati e dati del diario non finiscono mai in cache.
   Delle richieste non-GET tocca solo share.php: i contenuti condivisi da
   un'altra app restano sul dispositivo e finiscono nel modulo di scrittura,
   dove si salvano a mano. Cosi' funziona anche senza rete. */

importScripts('assets/store.js');

const CACHE = 'snippet-v6';
const PRECACHE = [
  'assets/style.css',
  'assets/theme.js',
  'assets/page.js',
  'assets/store.js',
  'assets/files.js',
  'assets/pwa.js',
  'assets/app.js',
  'assets/map.js',
  'assets/icon-192.png',
  'assets/icon-512.png',
  'manifest.php',
  'offline.html',
];

self.addEventListener('install', (e) => {
  e.waitUntil(
    caches.open(CACHE)
      .then((c) => c.addAll(PRECACHE.map((u) => new Request(u, { cache: 'reload' }))))
      .then(() => self.skipWaiting())
      .catch(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method === 'POST' && new URL(req.url).pathname === new URL('share.php', self.registration.scope).pathname) {
    e.respondWith(receive(req));
    return;
  }
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  if (url.origin !== location.origin) return;

  // Navigazioni: rete, poi cache della stessa pagina, poi offline.html.
  if (req.mode === 'navigate') {
    e.respondWith(
      fetch(req).catch(() =>
        caches.match(req).then((hit) => hit || caches.match('offline.html'))
      )
    );
    return;
  }

  // Asset: rete, poi cache. Con la cache per prima, dopo un aggiornamento la
  // pagina nuova girerebbe una volta con gli script vecchi.
  if (url.pathname.indexOf('/assets/') === -1 && !url.pathname.endsWith('/manifest.php')) return;
  e.respondWith(
    fetch(req)
      .then((res) => {
        if (res && res.ok) {
          const copy = res.clone();
          caches.open(CACHE).then((c) => c.put(req, copy));
        }
        return res;
      })
      .catch(() => caches.match(req).then((hit) => hit || Response.error()))
  );
});

async function receive(req) {
  const to = (p) => Response.redirect(new URL(p, self.registration.scope), 303);
  // la condivisione del sistema non ha una pagina di provenienza; un altro sito si'
  if (req.referrer && !req.referrer.startsWith('about:') && new URL(req.referrer).origin !== location.origin) return to('compose.php');
  try {
    const f = await req.formData();
    const text = (k) => { const v = f.get(k); return typeof v === 'string' ? v : ''; };
    const files = f.getAll('files').filter((x) => typeof x !== 'string' && x.size);
    if (files.length || text('text') || text('url') || text('title')) {
      await self.snippetStore('shared', 'readwrite', (s) => s.add({ title: text('title'), text: text('text'), url: text('url'), files, ts: Date.now() }));
    }
    return to('compose.php');
  } catch (e) {
    return to('share.php');
  }
}

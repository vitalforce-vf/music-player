// sw.js — заготовка service worker (P3-3).
//
// Стратегия кэширования:
//   - Оболочка приложения (index.html, CSS, JS-бандл): cache-first с фоновой
//     догрузкой (stale-while-revalidate).
//   - API GET (tracks, playlists, settings): network-first, откат к кэшу
//     при офлайне.
//   - API stream.php + cover.php: полностью обходить кэш (range-запросы,
//     авторизация, большие payload'ы).
//   - State-changing API (POST/DELETE): никогда не кэшировать.
//
// Статус: ЗАГОТОВКА — регистрируется из index.php через
//   if ('serviceWorker' in navigator) navigator.register('sw.js');
// Иконки (icon-192.png, icon-512.png) нужно сгенерировать перед установкой.

const CACHE_VERSION = 'mp-v7.91.0';
const SHELL_ASSETS = [
  './',
  'index.php',
  'assets/css/style.css',
  'assets/css/mobile.css',
  'assets/css/admin.css',
  'assets/js/auth-guard.js',
  'assets/js/bootstrap-data.js',
  'assets/js/visualizer-loader.js',
  'assets/js/player.js',
  'assets/js/remote.js',
  'assets/js/mobile.js',
  'assets/js/admin.js',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_VERSION).then((cache) => cache.addAll(SHELL_ASSETS)).catch(() => {})
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE_VERSION).map((k) => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  const url = new URL(req.url);

  // Никогда не кэшировать аудио-потоки и обложки (range-запросы + авторизация).
  if (url.pathname.includes('api/stream.php') || url.pathname.includes('api/cover.php')) {
    return;
  }

  // Никогда не кэшировать non-GET (state-changing) запросы.
  if (req.method !== 'GET') {
    return;
  }

  // API GET: network-first.
  if (url.pathname.includes('/api/')) {
    event.respondWith(
      fetch(req).then((resp) => {
        const copy = resp.clone();
        caches.open(CACHE_VERSION).then((c) => c.put(req, copy)).catch(() => {});
        return resp;
      }).catch(() => caches.match(req))
    );
    return;
  }

  // Оболочка приложения: cache-first, фоновая догрузка.
  event.respondWith(
    caches.match(req).then((cached) => {
      const fetchPromise = fetch(req).then((resp) => {
        const copy = resp.clone();
        caches.open(CACHE_VERSION).then((c) => c.put(req, copy)).catch(() => {});
        return resp;
      }).catch(() => cached);
      return cached || fetchPromise;
    })
  );
});

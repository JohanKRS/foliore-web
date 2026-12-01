// Foliore Web's service worker, served by index.php?pwa=sw (app/src/Pwa.php
// fills in the stamp and the files). It lets Foliore open without a
// connection:
//
// - the page and its scripts, styles, translations and icons are kept for
//   this version of the assets, and dropped when a new version installs;
// - the library's lists and covers, and the account's photo, are fetched from
//   the server as usual and a copy is kept, which answers only when the server
//   cannot be reached;
// - books opened for reading are kept by the page itself (assets/js/offline.js).
//
// Nothing is sent anywhere else. Signing out deletes what was kept for the
// account (the page clears foliore-data and foliore-books).

const STAMP = __STAMP__;
const PRECACHE = __PRECACHE__;

const SHELL = `foliore-shell-${STAMP}`;
const DATA = 'foliore-data';
const BASE = new URL('./', self.location).pathname;
// API reads a copy is kept of, for when there is no connection.
const DATA_ROUTES = new Set(['state', 'books', 'books/get', 'reading', 'trash', 'settings', 'kindle', 'ai']);

/** Where the last page of each kind is kept: the library's and the reader's. */
const pageKey = (reader) => new URL(`index.php?pwa=page-${reader ? 'reader' : 'app'}`, self.location).href;

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const cache = await caches.open(SHELL);
    await cache.addAll(PRECACHE.map((path) => new Request(path, { cache: 'reload' })));
    // The two pages too, so the first visit without a connection already opens.
    await Promise.all([false, true].map(async (reader) => {
      try {
        const response = await fetch(reader ? 'index.php?read=' : 'index.php', { credentials: 'same-origin', cache: 'no-store' });
        if (isPage(response)) await cache.put(pageKey(reader), response);
      } catch {
        // The next visit keeps it.
      }
    }));
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    for (const name of await caches.keys()) {
      if (name.startsWith('foliore-shell-') && name !== SHELL) await caches.delete(name);
    }
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith(BASE)) return;
  const path = url.pathname.slice(BASE.length);
  const index = path === '' || path === 'index.php';
  const api = url.searchParams.get('api');
  if (request.mode === 'navigate') {
    // A share link's page (index.php?share=...) is the server's own, never the kept one.
    if (index && api === null && !url.searchParams.has('pwa') && !url.searchParams.has('share')) {
      event.respondWith(page(event, url.searchParams.has('read')));
    }
  } else if (path.startsWith('assets/')) {
    event.respondWith(asset(event));
  } else if (index && (api === 'books/cover' || api === 'profile/avatar')) {
    event.respondWith(cover(event));
  } else if (index && DATA_ROUTES.has(api)) {
    event.respondWith(data(event));
  }
});

function isPage(response) {
  return response.ok && (response.headers.get('Content-Type') || '').startsWith('text/html');
}

/** The page from the server, and the last one kept when it cannot be reached. */
async function page(event, reader) {
  try {
    const response = await fetch(event.request);
    if (isPage(response)) {
      const copy = response.clone();
      event.waitUntil(caches.open(SHELL).then((cache) => cache.put(pageKey(reader), copy)));
    }
    return response;
  } catch (error) {
    const kept = await caches.match(pageKey(reader), { cacheName: SHELL })
      || await caches.match(pageKey(reader));
    if (kept) return kept;
    throw error;
  }
}

/** Assets carry their version in the address: the kept copy, else the server's (kept too). */
async function asset(event) {
  const request = event.request;
  const kept = await caches.match(request);
  if (kept) return kept;
  try {
    const response = await fetch(request);
    if (response.ok) {
      const copy = response.clone();
      event.waitUntil(caches.open(SHELL).then((cache) => cache.put(request, copy)));
    }
    return response;
  } catch (error) {
    // Without a connection, another version of the same file beats nothing.
    const other = await caches.match(request, { ignoreSearch: true });
    if (other) return other;
    throw error;
  }
}

/** A cover's address changes with the cover (and an account's photo's with the photo), so a kept one is always right. */
async function cover(event) {
  const request = event.request;
  const kept = await caches.match(request, { cacheName: DATA });
  if (kept) return kept;
  const response = await fetch(request);
  if (response.ok) {
    const copy = response.clone();
    event.waitUntil(caches.open(DATA).then((cache) => cache.put(request, copy)));
  }
  return response;
}

/** The server's answer, kept; the kept one only when the server cannot be reached. */
async function data(event) {
  const request = event.request;
  try {
    const response = await fetch(request);
    if (response.ok) {
      const copy = response.clone();
      event.waitUntil(caches.open(DATA).then((cache) => cache.put(request, copy)));
    }
    return response;
  } catch (error) {
    const kept = await caches.match(request, { cacheName: DATA });
    if (kept) return kept;
    throw error;
  }
}

// Foliore without a connection, on this device:
//
// - books opened in the reader are kept in this browser (the last
//   KEPT_BOOKS of them), so they open again offline, at the place they were
//   left here;
// - a place reached while offline waits here and goes to the server with the
//   time it was read, once the connection is back (the server keeps a newer
//   place from another browser over it);
// - the service worker keeps the page and the library's lists (see
//   app/views/service-worker.js).
//
// Everything kept belongs to the signed-in account: signing out, or another
// account signing in, deletes it (the dictionaries kept for offline use too,
// see offline-dictionaries.js). "Settings > App" turns keeping books off.

import { useEffect, useState } from './lib.js';
import { api, setCsrf } from './api.js';
import { forgetKeptDictionaries } from './offline-dictionaries.js';

const BOOKS = 'foliore-books';
const DATA = 'foliore-data';
const KEPT_BOOKS = 20;
const PREFIX = 'foliore.offline.';
const ACCOUNT_KEY = `${PREFIX}account`;
const KEEP_KEY = `${PREFIX}keepBooks`;
const PENDING_KEY = `${PREFIX}pending`;
const PLACE_KEY = `${PREFIX}place.`;

const hasCaches = () => typeof caches !== 'undefined' && window.isSecureContext;

function read(key) {
  try {
    return JSON.parse(localStorage.getItem(key) || 'null');
  } catch {
    return null;
  }
}

function write(key, value) {
  try {
    if (value === null) localStorage.removeItem(key);
    else localStorage.setItem(key, JSON.stringify(value));
  } catch {
    // Private windows may refuse storage: the book then opens online only.
  }
}

/** Whether this browser keeps the books it opens (on unless turned off in Settings). */
export function keepsBooks() {
  return hasCaches() && read(KEEP_KEY) !== false;
}

export async function setKeepsBooks(on) {
  write(KEEP_KEY, on ? null : false);
  if (!on) await forgetBooks();
}

const bookKey = (account, id, part) => new URL(`index.php?pwa=offline&account=${encodeURIComponent(account)}&book=${encodeURIComponent(id)}&part=${part}`, document.baseURI).href;

/**
 * Keeps a book just opened: its details, the version of its prepared EPUB
 * and the EPUB itself. The oldest beyond KEPT_BOOKS go.
 */
export async function keepBook(account, book, version, bytes) {
  if (!account || !keepsBooks()) return;
  try {
    const cache = await caches.open(BOOKS);
    await cache.put(bookKey(account, book.id, 'epub'), new Response(bytes, { headers: { 'Content-Type': 'application/epub+zip' } }));
    const about = { id: book.id, title: book.title, authors: book.authors || [], version, size: bytes.byteLength, openedAt: Date.now() };
    await cache.put(bookKey(account, book.id, 'about'), new Response(JSON.stringify({ about, book }), { headers: { 'Content-Type': 'application/json' } }));
    const kept = await keptBooks(account);
    for (const old of kept.slice(KEPT_BOOKS)) await dropBook(account, old.id);
  } catch {
    // Storage full or refused: the book still reads online.
  }
}

/** Marks a kept book as just opened, so it is the last to go. */
export async function touchBook(account, id) {
  try {
    const cache = await caches.open(BOOKS);
    const response = await cache.match(bookKey(account, id, 'about'));
    if (!response) return;
    const entry = await response.json();
    entry.about.openedAt = Date.now();
    await cache.put(bookKey(account, id, 'about'), new Response(JSON.stringify(entry), { headers: { 'Content-Type': 'application/json' } }));
  } catch {
    // Only the order of the next clean-up changes.
  }
}

/** A kept book: { book, version, bytes }, or null. When expectedVersion is given, skips reading stale EPUB bytes. */
export async function keptBook(account, id, expectedVersion = null) {
  if (!account || !hasCaches()) return null;
  try {
    const cache = await caches.open(BOOKS);
    const about = await cache.match(bookKey(account, id, 'about'));
    if (!about) return null;
    const entry = await about.json();
    if (expectedVersion !== null && entry.about.version !== expectedVersion) return null;
    const epub = await cache.match(bookKey(account, id, 'epub'));
    if (!epub) return null;
    return { book: entry.book, version: entry.about.version, bytes: await epub.arrayBuffer() };
  } catch {
    return null;
  }
}

/** The books kept for this account, most recently opened first. */
export async function keptBooks(account) {
  if (!account || !hasCaches()) return [];
  try {
    const cache = await caches.open(BOOKS);
    const matching = (await cache.keys()).filter((request) => {
      const url = new URL(request.url);
      return url.searchParams.get('account') === account && url.searchParams.get('part') === 'about';
    });
    const entries = (await Promise.all(matching.map(async (request) => {
      const response = await cache.match(request);
      return response ? (await response.json()).about : null;
    }))).filter(Boolean);
    return entries.sort((a, b) => b.openedAt - a.openedAt);
  } catch {
    return [];
  }
}

/** The ids of books kept for this account, read from cache keys without loading or parsing bodies. */
async function keptBookIds(account) {
  if (!account || !hasCaches()) return new Set();
  try {
    const cache = await caches.open(BOOKS);
    const ids = new Set();
    for (const request of await cache.keys()) {
      const url = new URL(request.url);
      if (url.searchParams.get('account') === account && url.searchParams.get('part') === 'about') {
        const id = url.searchParams.get('book');
        if (id) ids.add(id);
      }
    }
    return ids;
  } catch {
    return new Set();
  }
}

async function dropBook(account, id) {
  const cache = await caches.open(BOOKS);
  await cache.delete(bookKey(account, id, 'epub'));
  await cache.delete(bookKey(account, id, 'about'));
}

/** Deletes every kept book from this browser. */
export async function forgetBooks() {
  if (hasCaches()) await caches.delete(BOOKS).catch(() => {});
}

/** Deletes everything kept for the account: books, lists, covers, places and dictionaries. */
export async function forgetAccount() {
  write(ACCOUNT_KEY, null);
  try {
    for (const key of Object.keys(localStorage)) {
      if (key.startsWith(PLACE_KEY) || key === PENDING_KEY) localStorage.removeItem(key);
    }
  } catch {
    // Nothing was kept.
  }
  if (hasCaches()) {
    await Promise.all([caches.delete(BOOKS), caches.delete(DATA)].map((done) => done.catch(() => {})));
  }
  await forgetKeptDictionaries().catch(() => {});
}

/**
 * Called with every state from the server: what was kept for another account,
 * or for nobody signed in, is deleted.
 */
export async function followAccount(state) {
  const account = state.authenticated && state.account ? state.account.id : null;
  const kept = read(ACCOUNT_KEY);
  if (account === kept) return;
  if (kept !== null || !account) await forgetAccount();
  if (account) write(ACCOUNT_KEY, account);
}

/** The account what is kept here belongs to (the one signed in), or null. */
export function keptFor() {
  return read(ACCOUNT_KEY);
}

/** The ids of the books kept here for the signed-in account, or null while they are being read. */
export function useKeptIds(enabled) {
  const [ids, setIds] = useState(null);
  useEffect(() => {
    if (!enabled) return undefined;
    let cancelled = false;
    keptBookIds(keptFor()).then((found) => { if (!cancelled) setIds(found); });
    return () => { cancelled = true; };
  }, [enabled]);
  return enabled ? ids : null;
}

/**
 * Where the book was left in this browser: { locator, at, waiting }. waiting
 * is true while the place, read without a connection, has not reached the
 * server; false once it went there (places kept by older versions have none).
 */
export function placeHere(account, id) {
  return read(`${PLACE_KEY}${account}.${id}`);
}

/**
 * The place to open the book at: the server's, which holds the latest place
 * read in any browser, unless the one left here was read offline after it
 * and has not reached the server yet. server is GET reading's position.
 */
export function placeToOpen(here, server) {
  if (!here) return server?.locator || null;
  // A place the server had and no longer has: the book was marked not read, from the start.
  if (!server) return here.waiting === false ? null : here.locator;
  // Older versions did not say whether the place was sent: the newer of the two, as before.
  const unsent = here.waiting === true || here.waiting === undefined;
  return unsent && here.at > (server.clock || 0) ? here.locator : server.locator;
}

/** Forgets where these books were in this browser, read or waiting: they were marked not read. */
export function forgetPlaces(account, ids) {
  if (!account) return;
  const pending = read(PENDING_KEY) || {};
  for (const id of ids) {
    write(`${PLACE_KEY}${account}.${id}`, null);
    delete pending[`${account}:${id}`];
  }
  write(PENDING_KEY, pending);
}

/**
 * Remembers where the book is in this browser; offline, the place also waits
 * for the server, with the seconds read meanwhile (for the statistics).
 */
export function rememberPlace(account, id, { locator, fraction, seconds = 0, contentHash = null }, offline) {
  if (!account) return;
  const at = Date.now();
  if (locator) write(`${PLACE_KEY}${account}.${id}`, { locator, at, waiting: Boolean(offline), ...(contentHash && { contentHash }) });
  if (!offline) return;
  const pending = read(PENDING_KEY) || {};
  const key = `${account}:${id}`;
  const before = pending[key] || {};
  pending[key] = {
    id,
    account,
    locator: locator || before.locator || null,
    fraction: fraction ?? before.fraction ?? null,
    at: locator ? at : (before.at || at),
    seconds: Math.min(3600, (before.seconds || 0) + (seconds || 0)),
    contentHash: contentHash || before.contentHash || null,
  };
  write(PENDING_KEY, pending);
}

let sending = null;

/**
 * Sends the places read offline. Each one that the server took, or that no
 * longer has a book, is done; the rest wait for the next connection.
 */
export function sendPending(account, knownState = null) {
  if (!account || sending) return sending || Promise.resolve();
  const waiting = Object.entries(read(PENDING_KEY) || {}).filter(([, item]) => item.account === account);
  if (waiting.length === 0 || navigator.onLine === false) return Promise.resolve();
  sending = (async () => {
    try {
      // The session may have changed while away: its current token, and still the same account.
      const state = knownState || await api('state');
      if (!state.authenticated || state.account?.id !== account) return;
      setCsrf(state.csrf);
    } catch {
      return;
    }
    for (const [key, item] of waiting) {
      try {
        await api('reading/position', {
          id: item.id,
          // The text it was read in: a place in a file the book no longer has is not kept.
          ...(item.contentHash && { contentHash: item.contentHash }),
          ...(item.locator && { locator: item.locator }),
          // When it was read: for the place, and for the hour its seconds count in.
          ...((item.locator || item.seconds > 0) && { at: item.at }),
          ...(item.fraction !== null && { fraction: item.fraction }),
          ...(item.seconds > 0 && { seconds: Math.min(3600, item.seconds) }),
        });
      } catch (error) {
        // Without a connection, signed out, refused for now or a server problem: try again later.
        if (error.status === 0 || error.status === 401 || error.status === 403 || error.status === 429 || error.status >= 500) break;
      }
      const now = read(PENDING_KEY) || {};
      // A newer place read meanwhile stays for the next time, with only the seconds not sent yet.
      if (now[key] && now[key].at === item.at && now[key].fraction === item.fraction && (now[key].seconds || 0) === (item.seconds || 0)) delete now[key];
      else if (now[key] && item.seconds > 0) now[key] = { ...now[key], seconds: Math.max(0, (now[key].seconds || 0) - item.seconds) };
      write(PENDING_KEY, now);
      // The place kept here reached the server: from now on the server's place, maybe newer from elsewhere, counts.
      const placeKey = `${PLACE_KEY}${account}.${item.id}`;
      const place = read(placeKey);
      if (place && place.waiting && place.at === item.at) write(placeKey, { ...place, waiting: false });
    }
  })().finally(() => { sending = null; });
  return sending;
}

/** True while the browser has a connection; Foliore then works as usual. */
export function useOnline() {
  const [online, setOnline] = useState(() => navigator.onLine !== false);
  useEffect(() => {
    const update = () => setOnline(navigator.onLine !== false);
    window.addEventListener('online', update);
    window.addEventListener('offline', update);
    return () => {
      window.removeEventListener('online', update);
      window.removeEventListener('offline', update);
    };
  }, []);
  return online;
}

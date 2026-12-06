// Dictionaries kept in this browser, to look words up without a connection
// (Settings > Dictionaries, "Keep for offline use", one language of the words
// at a time). The server keeps every dictionary and answers lookups; this
// keeps the StarDict files of the languages chosen here (GET
// device/dictionaries and device/dictionary-file, as the Kindle takes them)
// in IndexedDB, and looks words up in them as the server does (stardict.js),
// cleaning the definitions as DefinitionHtml.php does.
//
// Files are kept in pieces of PIECE bytes, read in blocks of BLOCK bytes, the
// last BLOCKS_KEPT of them in memory. Beside .idx and .syn, where each entry
// starts (one 32-bit number each) is written once they are here.

import { api, apiUrl, ApiError } from './api.js';
import { MAX_WORD, StarDict, cleanWord, entryStarts, parseInfo, variants, wordsFor } from './stardict.js';

const DB_NAME = 'foliore-dictionaries';
const PIECE = 8 * 1024 * 1024;
const BLOCK = 64 * 1024;
const BLOCKS_KEPT = 160;
const KEPT_KEY = 'foliore.offline.dictionaries';
// Updates are looked for at most this often, besides each visit to Settings > Dictionaries.
const CHECK_EVERY = 6 * 60 * 60 * 1000;
// The files a lookup needs (not the style sheet, nor the pictures, which the reader does not show).
const NEEDED = /^[^/]+\.(ifo|idx|syn|dict|dict\.dz)$/;

/** Whether this browser can keep dictionaries (IndexedDB) and read their compressed definitions. */
export function canKeepDictionaries() {
  return typeof indexedDB !== 'undefined' && typeof DecompressionStream !== 'undefined';
}

// ---------------------------------------------------------------------------
// What is kept: the languages chosen here (localStorage), and each dictionary's
// description and files (IndexedDB).

function readKept() {
  try {
    const saved = JSON.parse(localStorage.getItem(KEPT_KEY) || 'null');
    return {
      languages: Array.isArray(saved?.languages) ? saved.languages.filter((code) => typeof code === 'string') : [],
      order: Array.isArray(saved?.order) ? saved.order.filter((code) => typeof code === 'string') : [],
      checked: Number(saved?.checked) || 0,
    };
  } catch {
    return { languages: [], order: [], checked: 0 };
  }
}

function writeKept(kept) {
  try {
    if (!kept.languages.length) localStorage.removeItem(KEPT_KEY);
    else localStorage.setItem(KEPT_KEY, JSON.stringify(kept));
  } catch {
    // Storage refused (a private window): nothing is kept.
  }
}

let opening = null;

function database() {
  if (!opening) {
    opening = new Promise((resolve, reject) => {
      const request = indexedDB.open(DB_NAME, 1);
      request.onupgradeneeded = () => {
        request.result.createObjectStore('pieces');
        request.result.createObjectStore('dictionaries', { keyPath: 'id' });
      };
      request.onsuccess = () => {
        const db = request.result;
        // Another tab deleting everything (sign-out) closes this connection.
        db.onversionchange = () => {
          db.close();
          opening = null;
        };
        resolve(db);
      };
      request.onerror = () => reject(request.error);
      request.onblocked = () => reject(new Error('blocked'));
    });
    opening.catch(() => {
      opening = null;
    });
  }
  return opening;
}

/** Runs work(store) in a transaction; resolves with its request's result once the transaction is done. */
async function transact(name, mode, work) {
  const db = await database();
  return new Promise((resolve, reject) => {
    const transaction = db.transaction(name, mode);
    const request = work(transaction.objectStore(name));
    transaction.oncomplete = () => resolve(request ? request.result : undefined);
    transaction.onerror = () => reject(transaction.error);
    transaction.onabort = () => reject(transaction.error || new Error('aborted'));
  });
}

const pieceKey = (id, file, index) => `${id}/${file}/${index}`;
const getMetas = () => transact('dictionaries', 'readonly', (store) => store.getAll()).then((list) => list || []);
const putMeta = (meta) => transact('dictionaries', 'readwrite', (store) => store.put(meta));
const putPiece = (key, blob) => transact('pieces', 'readwrite', (store) => store.put(blob, key));

async function dropDictionary(id) {
  forgetOpen(id);
  await transact('pieces', 'readwrite', (store) => store.delete(IDBKeyRange.bound(`${id}/`, `${id}/￿`)));
  await transact('dictionaries', 'readwrite', (store) => store.delete(id));
}

// ---------------------------------------------------------------------------
// Saving: what is being saved now, for Settings to show, and its listeners.

const listeners = new Set();
// The language being saved: { words, done, total } in bytes.
let saving = null;
let failure = null;
let syncing = null;
let queued = null;

function changed() {
  listeners.forEach((listener) => listener());
}

/** Calls listener whenever what is kept, or being saved, changes; returns what stops it. */
export function onKeptDictionaries(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/**
 * What this browser keeps, for Settings: the languages chosen, those whose
 * dictionaries are all here ("ready"), the one being saved and how far, and
 * whether a saving is under way (another language may wait its turn) and
 * the last saving's error.
 */
export async function keptDictionaries() {
  const kept = readKept();
  if (!kept.languages.length || !canKeepDictionaries()) return { languages: [], ready: [], saving: null, busy: false, error: failure };
  const metas = await getMetas().catch(() => []);
  const ready = kept.languages.filter((words) => {
    const own = metas.filter((meta) => meta.words === words);
    return own.length > 0 && own.every((meta) => meta.complete) && saving?.words !== words;
  });
  return { languages: kept.languages, ready, saving, busy: Boolean(syncing || queued), error: failure };
}

/** Keeps the dictionaries of a language of the words in this browser (all those the server has for it). */
export function keepLanguage(words) {
  const kept = readKept();
  if (!kept.languages.includes(words)) kept.languages.push(words);
  writeKept(kept);
  failure = null;
  // Asked once: without it, the browser may delete what is kept when space runs short.
  navigator.storage?.persist?.().catch(() => {});
  changed();
  return syncKept();
}

/** Deletes a language's dictionaries from this browser (also stopping their saving). */
export async function dropLanguage(words) {
  const kept = readKept();
  kept.languages = kept.languages.filter((code) => code !== words);
  writeKept(kept);
  failure = null;
  changed();
  // A saving under way stops at its next step and deletes what it wrote (Dropped).
  for (const meta of await getMetas().catch(() => [])) {
    if (meta.words === words) await dropDictionary(meta.id);
  }
  forgetLookupsHere();
  changed();
}

/** Deletes every dictionary kept here (signing out). */
export async function forgetKeptDictionaries() {
  writeKept({ languages: [], order: [], checked: 0 });
  openDictionaries.clear();
  blocks.clear();
  if (typeof indexedDB === 'undefined') return;
  const db = await opening?.catch(() => null);
  db?.close();
  opening = null;
  await new Promise((resolve) => {
    const request = indexedDB.deleteDatabase(DB_NAME);
    request.onsuccess = request.onerror = request.onblocked = () => resolve();
  });
}

/** Looks for updates now and then (every CHECK_EVERY), when there is something kept. */
export function checkKeptSoon() {
  const kept = readKept();
  if (!kept.languages.length || !canKeepDictionaries() || !navigator.onLine) return;
  if (Date.now() - kept.checked < CHECK_EVERY) return;
  syncKept().catch(() => {});
}

/**
 * Brings what is kept in line with the server: the dictionaries of the
 * languages chosen, at the server's version; what the server no longer has,
 * or a language no longer chosen, goes. One at a time.
 */
export function syncKept() {
  if (syncing) {
    // A language chosen while another is being saved: its turn comes after.
    if (!queued) {
      queued = syncing.catch(() => {}).then(() => {
        queued = null;
        return syncKept();
      });
    }
    return queued;
  }
  syncing = sync().finally(() => {
    syncing = null;
    saving = null;
    changed();
  });
  return syncing;
}

class Dropped extends Error {}

async function sync() {
  if (!canKeepDictionaries()) return;
  const kept = readKept();
  const metas = await getMetas();
  if (!kept.languages.length) {
    for (const meta of metas) await dropDictionary(meta.id);
    return;
  }
  const listed = await api('device/dictionaries');
  const order = Array.isArray(listed.definitions) ? listed.definitions : [];
  writeKept({ ...readKept(), order, checked: Date.now() });
  const wanted = (listed.dictionaries || []).filter((item) => kept.languages.includes(item.words));
  for (const meta of metas) {
    const now = wanted.find((item) => item.id === meta.id);
    if (!now || now.version !== meta.version || !meta.complete) await dropDictionary(meta.id);
  }
  forgetLookupsHere();
  const here = new Set((await getMetas()).filter((meta) => meta.complete).map((meta) => meta.id));
  const jobs = wanted.filter((item) => !here.has(item.id));
  const languages = [...new Set(jobs.map((item) => item.words))];
  for (const words of languages) {
    const theirs = jobs.filter((item) => item.words === words);
    const files = (item) => (item.files || []).filter((file) => NEEDED.test(file.name));
    saving = { words, done: 0, total: theirs.reduce((sum, item) => sum + files(item).reduce((size, file) => size + file.size, 0), 0) };
    changed();
    const still = () => readKept().languages.includes(words);
    try {
      for (const item of theirs) {
        const meta = { id: item.id, words: item.words, definitions: item.definitions, name: item.name, version: item.version,
          files: files(item), complete: false };
        await putMeta(meta);
        for (const file of meta.files) {
          await download(item.id, file.name, (bytes) => {
            saving.done += bytes;
            changed();
          }, still);
        }
        const names = meta.files.map((file) => file.name);
        const wide = (await info(item.id, names)).idxoffsetbits === '64';
        for (const [suffix, tail] of [['.idx', wide ? 12 : 8], ['.syn', 4]]) {
          const name = names.find((each) => each.endsWith(suffix));
          const file = meta.files.find((each) => each.name === name);
          if (file) await writeStarts(item.id, name, file.size, tail);
        }
        if (!still()) throw new Dropped();
        await putMeta({ ...meta, complete: true });
        forgetLookupsHere();
      }
    } catch (error) {
      for (const item of theirs) await dropDictionary(item.id).catch(() => {});
      if (error instanceof Dropped) continue;
      // The language then shows as on the server only, with why; the next check tries again, unless space ran out.
      const full = error?.name === 'QuotaExceededError';
      if (full) {
        const after = readKept();
        writeKept({ ...after, languages: after.languages.filter((code) => code !== words) });
      }
      failure = full ? new ApiError(0, 'dictionary_storage_full', error.message) : error;
      throw failure;
    }
  }
}

/** Downloads a file into pieces of PIECE bytes. */
async function download(id, name, step, still) {
  let response;
  try {
    response = await fetch(apiUrl('device/dictionary-file', { id, file: name }), { credentials: 'same-origin', cache: 'no-store' });
  } catch (error) {
    throw new ApiError(0, 'network_error', error.message);
  }
  if (!response.ok || !response.body) {
    throw new ApiError(response.status, response.status === 404 ? 'dictionary_not_found' : 'bad_response', `HTTP ${response.status}`);
  }
  const reader = response.body.getReader();
  let parts = [];
  let held = 0;
  let index = 0;
  const flush = async (all) => {
    while (held >= PIECE || (all && held > 0)) {
      const blob = new Blob(parts);
      await putPiece(pieceKey(id, name, index), blob.slice(0, PIECE));
      index += 1;
      const rest = blob.slice(PIECE);
      parts = rest.size ? [rest] : [];
      held = rest.size;
    }
  };
  for (;;) {
    let read;
    try {
      read = await reader.read();
    } catch (error) {
      throw new ApiError(0, 'network_error', error.message);
    }
    if (read.done) break;
    if (!still()) {
      reader.cancel().catch(() => {});
      throw new Dropped();
    }
    parts.push(read.value);
    held += read.value.byteLength;
    step(read.value.byteLength);
    if (held >= PIECE) await flush(false);
  }
  await flush(true);
}

/** Writes where each entry of .idx or .syn starts: after its word, an entry has tail bytes. */
async function writeStarts(id, name, size, tail) {
  const scan = entryStarts(tail);
  for (let index = 0; index * PIECE < size; index += 1) {
    const blob = await transact('pieces', 'readonly', (store) => store.get(pieceKey(id, name, index)));
    if (!blob) throw new Error(`${name} is incomplete`);
    scan.push(new Uint8Array(await blob.arrayBuffer()));
  }
  await putPiece(pieceKey(id, `${name}.at`, 0), new Blob([scan.done().buffer]));
}

async function info(id, names) {
  const name = names.find((each) => each.endsWith('.ifo'));
  const blob = name ? await transact('pieces', 'readonly', (store) => store.get(pieceKey(id, name, 0))) : null;
  return parseInfo(blob ? await blob.text() : '');
}

// ---------------------------------------------------------------------------
// Reading: blocks of the files, the last ones kept in memory.

const blocks = new Map();
const pieceBlobs = new Map();

async function pieceBlob(id, name, index) {
  const key = pieceKey(id, name, index);
  if (!pieceBlobs.has(key)) {
    const blob = await transact('pieces', 'readonly', (store) => store.get(key));
    if (!blob) throw new Error(`${name} is missing`);
    pieceBlobs.set(key, blob);
  }
  return pieceBlobs.get(key);
}

async function block(id, name, index) {
  const key = `${id}/${name}#${index}`;
  const hit = blocks.get(key);
  if (hit) {
    blocks.delete(key);
    blocks.set(key, hit);
    return hit;
  }
  const piece = Math.floor((index * BLOCK) / PIECE);
  const start = index * BLOCK - piece * PIECE;
  const blob = await pieceBlob(id, name, piece);
  const bytes = new Uint8Array(await blob.slice(start, start + BLOCK).arrayBuffer());
  blocks.set(key, bytes);
  if (blocks.size > BLOCKS_KEPT) blocks.delete(blocks.keys().next().value);
  return bytes;
}

/** length bytes of a file from offset (fewer at its end). */
async function readRange(id, name, offset, length) {
  const out = new Uint8Array(length);
  let filled = 0;
  while (filled < length) {
    const at = offset + filled;
    const index = Math.floor(at / BLOCK);
    const bytes = await block(id, name, index);
    const from = at - index * BLOCK;
    if (from >= bytes.length) break;
    const take = Math.min(bytes.length - from, length - filled);
    out.set(bytes.subarray(from, from + take), filled);
    filled += take;
    if (bytes.length < BLOCK) break;
  }
  return filled === length ? out : out.subarray(0, filled);
}

const openDictionaries = new Map();

function forgetOpen(id) {
  openDictionaries.delete(id);
  for (const key of [...blocks.keys()]) if (key.startsWith(`${id}/`)) blocks.delete(key);
  for (const key of [...pieceBlobs.keys()]) if (key.startsWith(`${id}/`)) pieceBlobs.delete(key);
}

/** A dictionary kept here, as a StarDict reading its pieces. */
function keptDictionary(meta) {
  const names = meta.files.map((file) => file.name);
  const find = (suffix) => names.find((name) => name.endsWith(suffix));
  const dictionary = new StarDict({
    names: { ifo: find('.ifo'), idx: find('.idx'), syn: find('.syn'), dz: find('.dict.dz'), dict: find('.dict') },
    read: (name, offset, length) => readRange(meta.id, name, offset, length),
    starts: async (name) => new Uint32Array(await (await pieceBlob(meta.id, `${name}.at`, 0)).arrayBuffer()),
  });
  dictionary.meta = meta;
  return dictionary;
}

function opened(meta) {
  let dictionary = openDictionaries.get(meta.id);
  if (!dictionary || dictionary.meta.version !== meta.version) {
    dictionary = keptDictionary(meta);
    openDictionaries.set(meta.id, dictionary);
  }
  return dictionary;
}

let completeMetas = null;

function forgetLookupsHere() {
  completeMetas = null;
}

// ---------------------------------------------------------------------------
// Looking a word up, as GET dictionary/lookup answers.

async function completeKept() {
  if (!readKept().languages.length || !canKeepDictionaries()) return [];
  if (!completeMetas) completeMetas = getMetas().then((list) => list.filter((meta) => meta.complete), () => []);
  return completeMetas;
}

/**
 * A word's definitions in the dictionaries kept here, as the server gives
 * them: first those of the book's language, the others only when those have
 * nothing, and those defined in the book's language before the others;
 * "covered" says whether some are of the book's language. Null when this
 * browser keeps none.
 */
export async function lookupKept(word, language, limit = 6) {
  word = cleanWord(word);
  const metas = await completeKept();
  const available = [...new Set(metas.map((meta) => meta.words))];
  const preferred = wordsFor(language, available);
  const covered = !language || preferred.length > 0;
  if (!metas.length) return null;
  if (!word) return { word, results: [], covered };
  const own = wordsFor(language, [...new Set(metas.map((meta) => meta.definitions))]);
  const order = [...new Set([...own, ...readKept().order])];
  const search = async (list) => {
    const rank = (meta) => (order.includes(meta.definitions) ? order.indexOf(meta.definitions) : order.length);
    const sorted = [...list].sort((a, b) => rank(a) - rank(b) || a.id.localeCompare(b.id));
    const results = [];
    for (const meta of sorted) {
      let found = [];
      try {
        for (const variant of variants(word)) {
          found = await opened(meta).lookup(variant, limit);
          if (found.length) break;
        }
      } catch (error) {
        console.warn(`[Foliore] Dictionary ${meta.id}:`, error);
        continue;
      }
      if (!found.length) continue;
      results.push({
        id: meta.id,
        words: meta.words,
        definitions: meta.definitions,
        entries: found.map((entry) => ({ word: entry.word, html: cleanDefinition(entry.definition, entry.type) })),
      });
    }
    return results;
  };
  let results = await search(metas.filter((meta) => preferred.includes(meta.words)));
  if (!results.length) results = await search(metas.filter((meta) => !preferred.includes(meta.words)));
  return { word, results, covered };
}

// ---------------------------------------------------------------------------
// A definition as the reader shows it (app/src/Dictionary/DefinitionHtml.php).

const KEPT_TAGS = new Set(['p', 'br', 'b', 'strong', 'i', 'em', 'u', 'sub', 'sup', 'small', 'ol', 'ul', 'li', 'dl', 'dt', 'dd', 'h4', 'h5',
  'blockquote', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'div']);
const RENAMED = { h1: 'h4', h2: 'h4', h3: 'h4', h6: 'h5', section: 'div', article: 'div', caption: 'p' };
const DROPPED = new Set(['script', 'style', 'template', 'head', 'title', 'iframe', 'object', 'embed', 'noscript', 'img', 'picture', 'svg',
  'math', 'audio', 'video', 'source', 'link', 'meta', 'form', 'input', 'button', 'select', 'textarea']);

const escapeHtml = (text) => text.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&apos;' })[char]);

export function cleanDefinition(definition, type = 'h') {
  if (type === 'm' || type === '') return escapeHtml(definition.trim()).replace(/(\r\n|\n\r|\n|\r)/g, '<br>$1');
  const body = new DOMParser().parseFromString(`<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>${definition}</body></html>`, 'text/html').body;
  return children(body).replace(/<p>(?:\s|<br>)*<\/p>/g, '').trim();
}

function children(node) {
  let out = '';
  for (const child of node.childNodes) {
    if (child.nodeType === Node.TEXT_NODE) out += escapeHtml(child.data);
    else if (child.nodeType === Node.ELEMENT_NODE) out += element(child);
  }
  return out;
}

function element(node) {
  let name = node.localName;
  if (DROPPED.has(name)) return '';
  if (name === 'a') {
    const href = (node.getAttribute('href') || '').trim();
    if (href.toLowerCase().startsWith('bword://')) {
      let word = href.slice(8);
      try {
        word = decodeURIComponent(word);
      } catch {
        // Kept as it is written.
      }
      word = word.replace(/\s+/gu, ' ').trim();
      if (word && [...word].length <= MAX_WORD) return `<a data-word="${escapeHtml(word)}">${children(node)}</a>`;
    }
    return children(node);
  }
  if (name === 'span') {
    const ipa = (node.getAttribute('class') || '').toLowerCase().split(/\s+/).includes('ipa');
    return ipa ? `<span class="ipa">${children(node)}</span>` : children(node);
  }
  name = RENAMED[name] || name;
  if (!KEPT_TAGS.has(name)) return children(node);
  if (name === 'br') return '<br>';
  let attributes = '';
  if (name === 'td' || name === 'th') {
    for (const span of ['colspan', 'rowspan']) {
      const value = node.getAttribute(span) || '';
      if (/^[1-9]\d?$/.test(value)) attributes += ` ${span}="${value}"`;
    }
  }
  return `<${name}${attributes}>${children(node)}</${name}>`;
}

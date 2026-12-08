// What the page already knows about the books, so moving around the library
// does not wait for the server:
//
// - a book's page opens at once with the library's own line for it (title,
//   authors, cover and the other fields of the list) while its details
//   arrive, and with its details right away when it was open a moment ago;
// - a tap on a book starts loading its details while the finger is still
//   down, and a page opened twice at the same time asks the server once;
// - the library's list (and the book shown, after a reload) start loading
//   with the page, next to the check of who is signed in.
//
// Everything here belongs to the account signed in and is forgotten with it.

import { api } from './api.js';
import { forgetPlaces, keptFor } from './offline.js';

// Details younger than this, of a book the list says has not changed, are used as they are.
const FRESH_MS = 30_000;

let summaries = new Map();
const details = new Map();
const loading = new Map();
let earlyList = null;
let earlyRead = null;

/** The library's list as it last arrived: each book's line, for its page to show at once. */
export function rememberSummaries(books) {
  summaries = new Map((books || []).map((book) => [book.id, book]));
}

/** Details just received from the server (a load, a save, a new cover...). */
export function rememberDetails(book) {
  if (book && book.id) details.set(book.id, { book, at: Date.now() });
}

export function forgetDetails(id) {
  details.delete(id);
}

const changes = new Set();

/**
 * Books changed away from their page (the conversation about the library
 * applied changes): what is known of them is forgotten, and a page showing
 * one of them asks for it again (onBooksChanged).
 */
export function booksChanged(ids) {
  ids.forEach((id) => details.delete(id));
  changes.forEach((listener) => listener(ids));
}

/** Calls listener with the ids of books changed away from their page; returns what stops it. */
export function onBooksChanged(listener) {
  changes.add(listener);
  return () => changes.delete(listener);
}

/** Forgets everything: another account may sign in on this page. */
export function forgetBooks() {
  summaries = new Map();
  details.clear();
  loading.clear();
  earlyList = null;
  earlyRead = null;
}

function fresh(entry, id) {
  if (!entry || Date.now() - entry.at > FRESH_MS) return false;
  const line = summaries.get(id);
  // The list arrived after these details and says the book changed since.
  return !line || (line.revision === entry.book.revision && line.updatedAt === entry.book.updatedAt);
}

/**
 * What a book's page can show before asking the server: { book, fresh }.
 * book is its last details, else its line from the list marked partial (no
 * description, file details or originals yet), else null. fresh means the
 * details need not be asked for again.
 */
export function knownBook(id) {
  const entry = details.get(id);
  if (entry) return { book: entry.book, fresh: fresh(entry, id) };
  const line = summaries.get(id);
  return { book: line ? { ...line, partial: true } : null, fresh: false };
}

/** A book's details from the server; one request at a time per book. */
export function loadDetails(id) {
  const pending = loading.get(id);
  if (pending) return pending;
  const request = api('books/get', undefined, { id })
    .then((result) => {
      rememberDetails(result.book);
      return result.book;
    })
    .finally(() => loading.delete(id));
  loading.set(id, request);
  return request;
}

/** Starts loading a book's details, unless they are fresh: a tap on its cover calls this. */
export function prefetchDetails(id) {
  if (!fresh(details.get(id), id)) loadDetails(id).catch(() => {});
}

/**
 * Called as the page starts, when an account was signed in here last time:
 * the reader's book (index.php?read=<id>), or else the library's list and
 * the book whose page is shown (#/book/<id>), start loading at once.
 */
export function startEarly(readerBook) {
  if (readerBook) {
    earlyRead = { id: readerBook, request: api('books/read', undefined, { id: readerBook }) };
    earlyRead.request.catch(() => {});
    return;
  }
  earlyList = api('books');
  earlyList.catch(() => {});
  const path = location.hash.replace(/^#\/?/, '');
  if (path.startsWith('book/')) {
    try {
      prefetchDetails(decodeURIComponent(path.slice(5).split('/')[0]));
    } catch {
      // Malformed percent-encoding in the URL hash.
    }
  }
}

/** What the reader needs to open a book (see books/read), from the request started with the page when there is one. */
export function loadReading(id) {
  const early = earlyRead && earlyRead.id === id ? earlyRead.request : null;
  earlyRead = null;
  return early || api('books/read', undefined, { id });
}

/** The library's list, from the request started with the page if it is still unused. */
export function loadList() {
  const early = earlyList;
  earlyList = null;
  return early || api('books');
}

// From here on a book read this far is at its end (Reading::FINISHED on the server).
export const FINISHED = 0.995;

/** Whether the book is marked read, by reaching its end or by hand. */
export function isFinished(book) {
  return Boolean(book && book.reading && book.reading.finishedAt);
}

/** A book marked read that was opened again since, and is not at its end. */
export function isReread(book) {
  const reading = book && book.reading;
  return isFinished(book) && reading.lastReadAt > reading.finishedAt && !(reading.fraction >= FINISHED);
}

/** Whether the book is marked abandoned: started and left. It keeps its place, and reading on takes the mark away. */
export function isAbandoned(book) {
  return Boolean(book && book.reading && book.reading.abandonedAt);
}

/** Where the mark after a book's title stands: 'read', 'abandoned' or 'unread'. */
export function readState(book) {
  if (isAbandoned(book)) return 'abandoned';
  return isFinished(book) ? 'read' : 'unread';
}

/** The mark's next state, as it is clicked: not read, read, abandoned, and not read again. */
export const NEXT_READ_STATE = { unread: 'read', read: 'abandoned', abandoned: 'unread' };

/**
 * Marks books read, abandoned or unread (POST reading/status): { reading } by id.
 * Not read, a book opens from its start, here too; abandoned, it keeps its place.
 */
export async function markReading(ids, status) {
  const result = await api('reading/status', { ids, status });
  const reading = result.reading || {};
  if (status === 'unread') forgetPlaces(keptFor(), ids);
  for (const id of ids) keepReading(id, reading[id] || null);
  return reading;
}

/**
 * When the reading of a book read ended (epoch milliseconds), or null for no
 * known date (POST reading/read-on). Answers with the book's reading activity.
 */
export async function setReadOn(id, readOn) {
  const result = await api('reading/read-on', { id, readOn });
  keepReading(id, result.reading || null);
  return result.reading || null;
}

// What is known of the book says so too, so that its page opens as it is now.
function keepReading(id, reading) {
  const entry = details.get(id);
  if (entry) details.set(id, { ...entry, book: { ...entry.book, reading } });
  const line = summaries.get(id);
  if (line) summaries.set(id, { ...line, reading });
}

/**
 * Gives books 1 to 5 stars, or takes their rating away (null): POST
 * books/rating. Answers with each book's rating, by id.
 */
export async function rateBooks(ids, rating) {
  const result = await api('books/rating', { ids, rating });
  const ratings = result.ratings || {};
  for (const id of ids) {
    const value = ratings[id] ?? null;
    const entry = details.get(id);
    if (entry) details.set(id, { ...entry, book: { ...entry.book, rating: value } });
    const line = summaries.get(id);
    if (line) summaries.set(id, { ...line, rating: value });
  }
  return ratings;
}

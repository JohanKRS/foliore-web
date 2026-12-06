import { html, memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { authorsLabel, coverUrl, formatSeriesIndex, placeholderTone, seriesLabel } from '../format.js';
import { Dialog, Notice, sheetWidth } from './common.js';
import { EditDialog } from './edit-books.js';
import { AiBatchFillDialog, AiSeriesCoversDialog } from './ai-batch.js';
import { useOpening } from '../conversations.js';
import { useAiStatus } from './ai.js';
import { BottomBar, ChromeButton, LIBRARY_HOME, TopChrome, openSettingsAt, useRoomy, useWide } from './chrome.js';
import { usePopover } from './popover.js';
import { useBackLayers } from './back-close.js';
import { useInstall } from '../pwa.js';
import { useKeptIds, useOnline } from '../offline.js';
import { sendToKindle } from '../kindle.js';
import { KindleBatchDialog, KindleProgress, KindleResult, kindleFailure } from './kindle.js';
import { PublicDomainLinks } from './public-domain.js';
import { SHARE_MAX_BOOKS, ShareFlow } from './share.js';
import { pageReady } from '../transition.js';
import { FINISHED, NEXT_READ_STATE, isAbandoned, isFinished, isReread, markReading, prefetchDetails, rateBooks, readState } from '../books.js';
import { RatingInput, RatingStars } from './rating.js';
import { dialogOpen, shortcut, typing, usingKeyboard } from '../keys.js';

// The library's display options are kept in this browser, like the app keeps them on the phone.
const STORE = 'foliore.library';
const SERIES = ['all', 'with', 'without'];
// Where the person is with each book: not opened yet, being read, read.
const READING = ['all', 'unread', 'reading', 'read', 'abandoned'];
const SORTS = ['importedNewest', 'recentlyRead', 'titleAsc', 'titleDesc', 'authorAsc', 'authorDesc', 'yearDesc', 'yearAsc', 'ratingDesc', 'ratingAsc', 'series'];
// How big the grid is. A phone (a screen whose short side is under 600 px,
// held either way) has a fixed width, so it picks books per row: Auto (columns
// of at least 150 px, as in the app) or 1 to 4, with 2 by default. A computer's
// window can be any width, so it picks a cover size instead, as library apps
// usually do on desktops, and the number of books per row follows the window:
// on a full HD screen about 13, 10, 8 or 6. Each kind of screen keeps its own choice.
const PHONE = Math.min(window.screen.width, window.screen.height) < 600;
// Under a mouse a book can be marked read, or not read, from the ✓ after its title (see TileTitle).
const MOUSE = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
const COLUMNS = PHONE ? ['auto', '1', '2', '3', '4'] : ['small', 'medium', 'large', 'xlarge'];
const COLUMNS_KEY = PHONE ? 'columnsPhone' : 'coverSize';
const COVER_WIDTHS = { small: 110, medium: 150, large: 200, xlarge: 260 };
const DEFAULTS = {
  reading: 'all', series: 'all', stacks: false, sort: 'importedNewest', columns: PHONE ? '2' : 'medium', showTitle: true, showAuthor: true, showSeries: true, showRating: false,
};

function savedOptions() {
  try {
    return JSON.parse(localStorage.getItem(STORE) || '{}') || {};
  } catch {
    return {};
  }
}

function loadOptions() {
  const saved = savedOptions();
  const pick = (name, allowed) => (allowed.includes(saved[name]) ? saved[name] : DEFAULTS[name]);
  const flag = (name) => (typeof saved[name] === 'boolean' ? saved[name] : DEFAULTS[name]);
  return {
    reading: pick('reading', READING),
    series: pick('series', SERIES),
    stacks: flag('stacks'),
    sort: pick('sort', SORTS),
    columns: COLUMNS.includes(saved[COLUMNS_KEY]) ? saved[COLUMNS_KEY] : DEFAULTS.columns,
    showTitle: flag('showTitle'),
    showAuthor: flag('showAuthor'),
    showSeries: flag('showSeries'),
    showRating: flag('showRating'),
  };
}

function saveOptions(options) {
  const { columns, ...rest } = options;
  const saved = savedOptions();
  try {
    localStorage.setItem(STORE, JSON.stringify({ ...rest, columns: saved.columns, columnsPhone: saved.columnsPhone, [COLUMNS_KEY]: columns }));
  } catch {
    // Private windows may refuse; the options then last until the page closes.
  }
}

// How long a finger rests on a book to start choosing books, as a long press in the app.
const LONG_PRESS_MS = 450;
const LONG_PRESS_SLOP = 10;

// Kept while the person opens a book and comes back. The place in the list is kept for the session too,
// because reading a book loads another page; a search is not, so with one on the list starts at its top.
const PLACE = 'foliore.library.place';
let rememberedQuery = '';
let rememberedScroll = savedPlace();
// Raised when the account signs out: a screen still closing then does not write its place back.
let placeEpoch = 0;

function savedPlace() {
  try {
    const place = Number(sessionStorage.getItem(PLACE));
    return Number.isFinite(place) && place > 0 ? place : 0;
  } catch {
    return 0;
  }
}

function savePlace(place) {
  try {
    if (place > 0) sessionStorage.setItem(PLACE, String(Math.round(place)));
    else sessionStorage.removeItem(PLACE);
  } catch {
    // Private windows may refuse; the place then lasts until the page closes.
  }
}

/** Whoever signs in next starts at the top of their own list, with no search. */
export function forgetLibraryPlace() {
  rememberedQuery = '';
  rememberedScroll = 0;
  seriesPlace = { series: null, scroll: 0 };
  homeSeries = null;
  fromStats = false;
  placeEpoch += 1;
  savePlace(0);
  openingBook(null);
}

// The proportions of the covers that have arrived, kept in this browser. A cover starts as 2:3 and takes
// its own shape when its image arrives, which moves every row under it. Knowing the shape beforehand, the
// grid is laid out the same before and after the images: the list is found exactly where it was left on
// the way back from a book, and it does not move while the covers load.
const SHAPES = 'foliore.library.covers';
const shapes = savedShapes();
let shapesTimer = 0;

function savedShapes() {
  try {
    const saved = JSON.parse(localStorage.getItem(SHAPES) || '{}');
    return new Map(Object.entries(saved && typeof saved === 'object' ? saved : {})
      .filter(([, shape]) => typeof shape === 'string' && /^[1-9]\d{0,4}\/[1-9]\d{0,4}$/.test(shape)));
  } catch {
    return new Map();
  }
}

function saveShapesSoon() {
  clearTimeout(shapesTimer);
  shapesTimer = setTimeout(() => {
    try {
      localStorage.setItem(SHAPES, JSON.stringify(Object.fromEntries(shapes)));
    } catch {
      // Private windows may refuse; the shapes then last until the page closes.
    }
  }, 1000);
}

function rememberShape(key, image) {
  const { naturalWidth: width, naturalHeight: height } = image;
  if (!key || !width || !height || shapes.get(key) === `${width}/${height}`) return;
  shapes.set(key, `${width}/${height}`);
  saveShapesSoon();
}

/** A cover's proportions ("width/height") once the library has shown it, or null. */
export const coverShape = (key) => (key && shapes.get(key)) || null;

/** The covers that left the library are forgotten. */
function keepShapesOf(books) {
  const covers = new Set(books.map((book) => book.cover));
  let forgot = false;
  for (const key of shapes.keys()) {
    if (!covers.has(key)) forgot = shapes.delete(key) || forgot;
  }
  if (forgot) saveShapesSoon();
}

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').toLocaleLowerCase();
const hasSeries = (book) => Boolean(book.seriesName && book.seriesName.trim());
const year = (book) => {
  const match = /\d{4}/.exec(book.publishedDate || '');
  return match ? Number(match[0]) : null;
};
const authorKey = (book) => (book.sortAuthor || '').trim() || (book.authors || []).find((author) => author.trim()) || null;

// Cache folded search haystacks per book object so typing in search does not re-run NFD normalization across the whole library.
const searchCache = new WeakMap();
function searchText(book) {
  let text = searchCache.get(book);
  if (text === undefined) {
    text = fold([book.title, book.subtitle, ...(book.authors || []), book.seriesName, book.isbn, ...(book.tags || [])].join('\n'));
    searchCache.set(book, text);
  }
  return text;
}

const collators = new Map();
function getCollator(locale) {
  let collator = collators.get(locale);
  if (!collator) {
    collator = new Intl.Collator(locale, { sensitivity: 'base', numeric: true });
    collators.set(locale, collator);
  }
  return collator;
}

function matchesSeries(book, series) {
  if (series === 'with') return hasSeries(book);
  if (series === 'without') return !hasSeries(book);
  return true;
}

/** A book opened and not at its end, or read and opened again since; not one abandoned. */
function beingRead(book) {
  return Boolean(book.reading && book.reading.lastReadAt && !(book.reading.fraction >= FINISHED)
    && (!isFinished(book) || isReread(book)) && !isAbandoned(book));
}

/** A book read again is both being read and read, as its tile shows. */
function matchesReading(book, reading) {
  if (reading === 'read') return isFinished(book);
  if (reading === 'reading') return beingRead(book);
  if (reading === 'abandoned') return isAbandoned(book);
  if (reading === 'unread') return !isFinished(book) && !beingRead(book) && !isAbandoned(book);
  return true;
}

function matchesQuery(book, words) {
  if (!words.length) return true;
  const text = searchText(book);
  return words.every((word) => text.includes(word));
}

/** The app's orders; ties fall back to the title. Books without the sorted value go last. */
function sortBooks(books, sort) {
  const collator = getCollator(language());
  const byTitle = (a, b) => collator.compare(a.title || '', b.title || '');
  const missingLast = (a, b) => (a === null) - (b === null);
  const newest = (a, b) => {
    const ai = a.importedAt || '';
    const bi = b.importedAt || '';
    return (ai === bi ? 0 : bi > ai ? 1 : -1) || byTitle(a, b);
  };
  // A book marked read by hand without being opened here has no time it was read.
  const readAt = (book) => book.reading?.lastReadAt || null;
  if (sort === 'authorAsc' || sort === 'authorDesc') {
    const authors = new Map(books.map((book) => [book, authorKey(book)]));
    const dir = sort === 'authorAsc' ? 1 : -1;
    return [...books].sort((a, b) => {
      const ka = authors.get(a);
      const kb = authors.get(b);
      return missingLast(ka, kb) || dir * collator.compare(ka || '', kb || '') || byTitle(a, b);
    });
  }
  if (sort === 'yearDesc' || sort === 'yearAsc') {
    const years = new Map(books.map((book) => [book, year(book)]));
    const dir = sort === 'yearAsc' ? 1 : -1;
    return [...books].sort((a, b) => {
      const ya = years.get(a);
      const yb = years.get(b);
      return missingLast(ya, yb) || dir * ((ya ?? 0) - (yb ?? 0)) || byTitle(a, b);
    });
  }
  if (sort === 'ratingDesc' || sort === 'ratingAsc') {
    const dir = sort === 'ratingAsc' ? 1 : -1;
    return [...books].sort((a, b) => missingLast(a.rating ?? null, b.rating ?? null)
      || dir * ((a.rating ?? 0) - (b.rating ?? 0)) || byTitle(a, b));
  }
  const compare = {
    importedNewest: newest,
    // Books never opened keep the newest-first order below the ones being read.
    recentlyRead: (a, b) => missingLast(readAt(a), readAt(b)) || (readAt(b) ?? 0) - (readAt(a) ?? 0) || newest(a, b),
    titleAsc: byTitle,
    titleDesc: (a, b) => byTitle(b, a),
    series: (a, b) => (!hasSeries(a)) - (!hasSeries(b))
      || collator.compare(a.seriesName || '', b.seriesName || '')
      || (a.seriesIndex ?? Number.MAX_VALUE) - (b.seriesIndex ?? Number.MAX_VALUE)
      || byTitle(a, b),
  }[sort] || byTitle;
  return [...books].sort(compare);
}

/**
 * The books the library shows, in its order: its filters, its search and its
 * sort. held: books marked read or not read while choosing books, which stay
 * where they are until the choosing ends, though the filter would now leave them out.
 */
function shownBooks(books, options, words, held = null) {
  const filtered = books.filter((book) => matchesSeries(book, options.series) && matchesQuery(book, words)
    && (matchesReading(book, options.reading) || Boolean(held && held.has(book.id))));
  return sortBooks(filtered, options.sort);
}

const searchWords = (query) => fold(query).split(/\s+/).filter(Boolean);

// Series in stacks, when chosen in Organize (off by default): the books of a
// series that the grid shows are one stack, which opens the series' own screen
// (#/series/<name>), its books in their order.
const foldSeries = (name) => fold(name).trim().replace(/\s+/g, ' ');
const seriesKey = (book) => foldSeries(book.seriesName);
export const seriesHref = (name) => `#/series/${encodeURIComponent(name)}`;

/** A series' books in their order: by number, those without one last, then by title. */
function byVolume(books) {
  const collator = getCollator(language());
  return [...books].sort((a, b) => ((a.seriesIndex ?? null) === null) - ((b.seriesIndex ?? null) === null)
    || (a.seriesIndex ?? 0) - (b.seriesIndex ?? 0)
    || collator.compare(a.title || '', b.title || ''));
}

/**
 * The grid with the series in stacks: a book ({ key, book }) or a stack of two
 * books or more ({ key, series: { name, books } }). A stack stands where its
 * first book would; in an order by title, where its name would.
 */
function stacked(books, sort) {
  const groups = new Map();
  for (const book of books) {
    if (!hasSeries(book)) continue;
    const key = seriesKey(book);
    if (groups.has(key)) groups.get(key).push(book);
    else groups.set(key, [book]);
  }
  const entries = [];
  const placed = new Set();
  for (const book of books) {
    const key = hasSeries(book) ? seriesKey(book) : null;
    const group = key === null ? null : groups.get(key);
    if (!group || group.length < 2) {
      entries.push({ key: book.id, book });
    } else if (!placed.has(key)) {
      placed.add(key);
      const ordered = byVolume(group);
      entries.push({ key: `series:${key}`, series: { name: ordered[0].seriesName.trim(), books: ordered } });
    }
  }
  if (sort === 'titleAsc' || sort === 'titleDesc') {
    const collator = getCollator(language());
    const label = (entry) => (entry.book ? entry.book.title : entry.series.name) || '';
    const dir = sort === 'titleAsc' ? 1 : -1;
    entries.sort((a, b) => dir * collator.compare(label(a), label(b)));
  }
  return entries;
}

/**
 * What the grid shows: the books as shownBooks gives them, with the series in
 * stacks when chosen (not while searching: a search finds books); or, on a
 * series' screen, its books in their order, with the reading filter only.
 */
function libraryEntries(books, options, words, held = null, series = null) {
  if (series !== null) {
    const key = foldSeries(series);
    const own = books.filter((book) => hasSeries(book) && seriesKey(book) === key
      && (matchesReading(book, options.reading) || Boolean(held && held.has(book.id))));
    return byVolume(own).map((book) => ({ key: book.id, book }));
  }
  const shown = shownBooks(books, options, words, held);
  if (options.stacks && !words.length) return stacked(shown, options.sort);
  return shown.map((book) => ({ key: book.id, book }));
}

/** The books of the grid in its order, a stack's books where the stack is. */
const booksOf = (entries) => entries.flatMap((entry) => (entry.book ? [entry.book] : entry.series.books));
const idsOf = (entry) => (entry.book ? [entry.book.id] : entry.series.books.map((book) => book.id));

// Where a book's page goes back to: the library, the series whose screen it was opened from, or the
// statistics, when the book or its series was opened there.
let homeSeries = null;
let fromStats = false;

export function libraryHome() {
  if (homeSeries !== null) return seriesHref(homeSeries);
  return fromStats ? '#/stats' : '#/library';
}

/** Where a series' screen goes back to: the statistics when it was opened there, else the library. */
function seriesBack() {
  return fromStats ? '#/stats' : '#/library';
}

/** Leaving the library for another screen: a book opened from there goes back to the library. */
export function forgetSeriesHome() {
  homeSeries = null;
}

/**
 * A book or a series opened from the statistics (true) goes back there, with the page where it was
 * left (see stats.js), until a screen other than the books, their covers and the statistics is opened (false).
 */
export function cameFromStats(value) {
  fromStats = value;
}

/** Whether the statistics are being opened again from a book or a series opened there. */
export function backToStats() {
  return fromStats;
}

/**
 * The library's order around a book, for a book's page (its arrow keys): the
 * books as the library (or the series' screen it came from) shows them, or, for
 * a book its filters or search leave out, every book in the library's sort.
 * { previous, next }, each an id or null.
 */
export function libraryNeighbours(books, id) {
  if (!books || !books.length) return { previous: null, next: null };
  const options = loadOptions();
  const words = homeSeries === null ? searchWords(rememberedQuery) : [];
  let order = booksOf(libraryEntries(books, options, words, null, homeSeries));
  if (!order.some((book) => book.id === id)) order = sortBooks(books, options.sort);
  const at = order.findIndex((book) => book.id === id);
  if (at < 0) return { previous: null, next: null };
  return { previous: order[at - 1]?.id ?? null, next: order[at + 1]?.id ?? null };
}

// The book whose page was left for the library: when the arrows went on to
// another book, its cover is brought into view (they may have gone far from where
// the library was left); back from the very book opened from the list, the list
// stays exactly where it was left. When the way back was the keyboard, the book
// gets the focus, to go on from there. The book opened is kept for the session
// too, as the place is, because reading it loads another page.
const OPENED = 'foliore.library.opened';
let leftBook = null;
let openedBook = sessionText(OPENED);

function sessionText(key) {
  try {
    return sessionStorage.getItem(key);
  } catch {
    return null;
  }
}

/** The book about to open from the list (the library or a series' screen), or null for one opened elsewhere. */
export function openingBook(id) {
  openedBook = id;
  try {
    if (id) sessionStorage.setItem(OPENED, id);
    else sessionStorage.removeItem(OPENED);
  } catch {
    // Private windows may refuse; it then lasts until the page closes.
  }
}

export function returningFrom(id) {
  leftBook = id;
}

/** The space between the header and the bottom bar or strip, where a book can be seen. */
function openArea() {
  const top = document.querySelector('.top-chrome')?.getBoundingClientRect().bottom ?? 0;
  const bottom = document.querySelector('.bottom-bar, .footer-strip')?.getBoundingClientRect().top ?? window.innerHeight;
  return { top: Math.max(0, top), bottom: Math.min(window.innerHeight, bottom > top ? bottom : window.innerHeight) };
}

/** Scrolls as little as it takes for the element to show whole between the bars. */
function bringIntoView(element, center = false) {
  const box = element.getBoundingClientRect();
  const area = openArea();
  const gap = 12;
  if (center && (box.top < area.top || box.bottom > area.bottom)) {
    window.scrollBy(0, box.top - area.top - Math.max(gap, (area.bottom - area.top - box.height) / 2));
  } else if (box.top < area.top + gap) {
    window.scrollBy(0, box.top - area.top - gap);
  } else if (box.bottom > area.bottom - gap) {
    window.scrollBy(0, Math.min(box.bottom - area.bottom + gap, box.top - area.top - gap));
  }
}

/**
 * The arrow keys move the focus over the covers as they stand on the screen:
 * left and right to the book before or after, up and down to the closest
 * book of the row above or below; Home and End to the first and the last.
 * With no book focused, an arrow starts at the first book on the screen.
 * Returns whether the key was used.
 */
function moveInGrid(key) {
  const items = [...document.querySelectorAll('.book-grid .tile-item')];
  if (!items.length) return false;
  const at = items.findIndex((item) => item.contains(document.activeElement));
  let next = null;
  if (at < 0) {
    if (key === 'Home' || key === 'End') return false;
    const area = openArea();
    next = items.find((item) => item.getBoundingClientRect().bottom > area.top + 24) || items[0];
  } else if (key === 'Home' || key === 'End') {
    next = key === 'Home' ? items[0] : items[items.length - 1];
  } else if (key === 'ArrowLeft' || key === 'ArrowRight') {
    next = items[at + (key === 'ArrowRight' ? 1 : -1)] || null;
  } else {
    const from = items[at].getBoundingClientRect();
    const down = key === 'ArrowDown';
    const boxes = items.map((item) => [item, item.getBoundingClientRect()])
      .filter(([, box]) => (down ? box.top > from.top + 2 : box.top < from.top - 2));
    if (boxes.length) {
      const row = down ? Math.min(...boxes.map(([, box]) => box.top)) : Math.max(...boxes.map(([, box]) => box.top));
      const middle = from.left + from.width / 2;
      const distance = (box) => Math.abs(box.left + box.width / 2 - middle);
      next = boxes.filter(([, box]) => Math.abs(box.top - row) < 2)
        .reduce((best, entry) => (!best || distance(entry[1]) < distance(best[1]) ? entry : best), null)[0];
    }
  }
  if (next) {
    next.querySelector('.tile')?.focus({ preventScroll: true });
    bringIntoView(next);
  }
  return true;
}

/** The few states worth a badge on the cover; the rest are on the book's page. */
function gridBadge(book) {
  if (book.status === 'ERROR') return { tone: 'danger', label: t('bookStatus.ERROR') };
  if (book.status === 'NEEDS_REVIEW') return { tone: 'warning', label: t('bookStatus.NEEDS_REVIEW') };
  return null;
}

/**
 * A cover, or a coloured stand-in with the title when the book has none (or it fails to load).
 * With shapeKey (the cover's own id), the image keeps the place of its real proportions from the start
 * once they are known (see rememberShape).
 */
export function Cover({ title, authors, src, toneKey, alt = '', large = false, shapeKey = null }) {
  const [failed, setFailed] = useState(false);
  useEffect(() => setFailed(false), [src]);
  if (src && !failed) {
    const shape = shapeKey ? shapes.get(shapeKey) : null;
    return html`<img class="cover" src=${src} alt=${alt} loading=${large ? 'eager' : 'lazy'} decoding="async"
      style=${shape ? { aspectRatio: `auto ${shape.replace('/', ' / ')}` } : undefined}
      onLoad=${shapeKey ? (event) => rememberShape(shapeKey, event.currentTarget) : undefined}
      onError=${() => setFailed(true)} />`;
  }
  return html`
    <span class=${`cover placeholder tone-${placeholderTone(toneKey || title)}`} role=${alt ? 'img' : undefined} aria-label=${alt || undefined}>
      <span class="placeholder-title">${title}</span>
      ${authors && authors.length > 0 && html`<span class="placeholder-author">${authors[0]}</span>`}
    </span>`;
}

/** A book opened and not finished: the ones Continue offers, the last read first. */
export function booksBeingRead(books) {
  return (books || []).filter(beingRead).sort((a, b) => b.reading.lastReadAt - a.reading.lastReadAt);
}

/**
 * The share of the book read here, as a whole percent; 0 hides the bar, as in
 * the app. A book read has its ✓ instead, until it is opened again, and one
 * abandoned its own mark.
 */
const readPercent = (book) => {
  if (isFinished(book) && !isReread(book) || isAbandoned(book)) return 0;
  return typeof book.reading?.fraction === 'number' ? Math.min(100, Math.max(0, Math.floor(book.reading.fraction * 100))) : 0;
};

// Shared ResizeObserver + batched rAF queue: the titles with a ✓ are measured together, reads only, as their width changes.
const tileWidths = new WeakMap();
const tileFits = new Map();
const pendingTiles = new Set();
let tileFlush = 0;
let sharedTileObserver = null;
let fontsWatched = false;

function flushTiles() {
  tileFlush = 0;
  const dirty = [];
  for (const title of pendingTiles) {
    if (!title.isConnected) continue;
    const width = title.clientWidth;
    if (width === tileWidths.get(title)) continue;
    tileWidths.set(title, width);
    dirty.push(title);
  }
  pendingTiles.clear();
  // The full title keeps its place under the shortened one, so measuring it needs no change first.
  const fits = dirty.map(titleFit);
  dirty.forEach((title, at) => tileFits.get(title)?.(fits[at]));
}

// The ✓ and its gap after the title, and a little to spare.
const MARK_ROOM = 14 + 5 + 2;
const ellipsisWidths = new Map();

function ellipsisWidth(style) {
  const font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
  if (!ellipsisWidths.has(font)) {
    const context = document.createElement('canvas').getContext('2d');
    let width = 12;
    if (context) {
      context.font = font;
      width = context.measureText('…').width;
    }
    ellipsisWidths.set(font, width);
  }
  return ellipsisWidths.get(font);
}

/**
 * Where a title with a ✓ ends when it does not fit in its two lines with the
 * ✓ after it: the text up to the last whole word of the second line that
 * leaves room for "…" and the ✓ (a word is cut only when the second line has
 * no whole word that fits), shown by TileTitle in place of the title; or null
 * when the ✓ fits after the last word.
 */
function titleFit(title) {
  const full = title.firstElementChild;
  const mark = full && full.querySelector('.tile-done');
  if (!mark) return null;
  const box = full.getBoundingClientRect();
  if (mark.getBoundingClientRect().bottom <= box.bottom + 1) return null;
  const room = box.right - ellipsisWidth(getComputedStyle(full)) - MARK_ROOM;
  const range = document.createRange();
  const walker = document.createTreeWalker(full, NodeFilter.SHOW_TEXT);
  let text = '';
  let end = 0;
  let firstTop = null;
  let secondLine = -1;
  const shortened = (value) => {
    let at = end;
    // Rather a whole word of the second line than a piece of the next one.
    if (at < value.length && !/\s/.test(value[at])) {
      const space = value.slice(0, at).search(/\s\S*$/);
      if (space >= 0 && secondLine >= 0 && space > secondLine) at = space;
    }
    return value.slice(0, at).replace(/[\s,;:.\-–—]+$/u, '');
  };
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const value = node.data;
    for (let i = 0; i < value.length; i += 1) {
      range.setStart(node, i);
      range.setEnd(node, i + 1);
      const rect = range.getBoundingClientRect();
      if (!rect.height) continue;
      if (firstTop === null) firstTop = rect.top;
      // A letter on the third line, hidden: the second line ended before it.
      if (rect.top + rect.height / 2 > box.bottom) return shortened(text + value);
      if (secondLine < 0 && rect.top - firstTop > rect.height / 2) secondLine = text.length + i;
      const code = value.charCodeAt(i);
      if (rect.width && rect.right <= room && !/\s/.test(value[i]) && !(code >= 0xd800 && code <= 0xdbff)) {
        end = text.length + i + 1;
      }
    }
    text += value;
  }
  return shortened(text);
}

function scheduleTile(title) {
  pendingTiles.add(title);
  if (!tileFlush) tileFlush = requestAnimationFrame(flushTiles);
}

/** Measures every title again: the book font arriving changes where they break, not how wide they are. */
function measureAllTiles() {
  for (const title of tileFits.keys()) {
    tileWidths.delete(title);
    scheduleTile(title);
  }
}

function observeTile(title, onFit) {
  tileFits.set(title, onFit);
  tileWidths.delete(title);
  scheduleTile(title);
  if (!fontsWatched && document.fonts) {
    fontsWatched = true;
    document.fonts.ready.then(measureAllTiles);
    document.fonts.addEventListener?.('loadingdone', measureAllTiles);
  }
  const forget = () => {
    tileFits.delete(title);
    pendingTiles.delete(title);
    tileWidths.delete(title);
  };
  if (typeof ResizeObserver === 'undefined') return forget;
  if (!sharedTileObserver) {
    sharedTileObserver = new ResizeObserver((entries) => {
      for (const entry of entries) scheduleTile(entry.target);
    });
  }
  sharedTileObserver.observe(title);
  return () => {
    sharedTileObserver?.unobserve(title);
    forget();
  };
}

/**
 * The title, and right after its last word a ✓ in a full circle when the book
 * is read, or a dash in a hollow one when it was abandoned (state: 'read',
 * 'abandoned' or 'unread'). A title that does not fit in two lines with its
 * mark is shortened to end in "…", with the mark right after it (see
 * titleFit); the full title stays under it, hidden, to be measured again as
 * the tile's width changes.
 * With toggle (under a mouse), the mark changes the book's state, a click at a
 * time: not read, read, abandoned, not read. A book not read has it too, a
 * hollow ✓ showing only under the mouse, in the same place, so that the title
 * does not move when it shows or when it is clicked. While books are being
 * chosen it stays in place but does nothing.
 */
const MARKS = {
  read: { icon: 'icon-done', label: 'book.markAbandoned', said: 'book.finished' },
  abandoned: { icon: 'icon-abandoned abandoned', label: 'book.markUnread', said: 'book.abandoned' },
  unread: { icon: 'icon-done-outline unread', label: 'book.markRead', said: null },
};

function TileTitle({ text, state = 'unread', toggle = false, choosing = false }) {
  const ref = useRef(null);
  const [fit, setFit] = useState(null);
  const marked = state !== 'unread' || toggle;
  useLayoutEffect(() => {
    const title = ref.current;
    if (!marked || !title) return undefined;
    setFit(null);
    return observeTile(title, setFit);
  }, [marked, text]);
  if (!marked) return html`<span class="tile-title">${text}</span>`;
  const title = String(text || '').trim();
  const at = title.lastIndexOf(' ');
  const kind = MARKS[state] || MARKS.unread;
  const label = toggle && !choosing ? t(kind.label) : undefined;
  const mark = html`<span class=${`icon ${kind.icon} tile-done ${toggle ? 'toggle' : ''}`}
    aria-hidden="true" title=${label}></span>`;
  return html`
    <span ref=${ref} class=${`tile-title marked ${fit !== null ? 'fitted' : ''}`}>
      <span class="tile-title-full">${at > 0 ? title.slice(0, at + 1) : ''}<span class="tile-title-end">${at > 0 ? title.slice(at + 1) : title}${mark}</span></span>
      ${fit !== null && html`<span class="tile-title-fit" aria-hidden="true">${fit}<span class="tile-title-end">…${mark}</span></span>`}
      ${kind.said && html`<span class="visually-hidden">${t(kind.said)}</span>`}
    </span>`;
}

/**
 * One book. Outside selection it is a link to the book's page, with a round
 * marker on its cover that appears under the mouse; clicking the marker, or the
 * book with Ctrl, Cmd or Shift, starts selecting. While selecting, the book is a
 * toggle button, the same element (see tileProps), and the marker shows whether
 * it is chosen. With Show › Rating, its rating is at the end of the author's
 * line and, under a mouse, five stars on the cover's foot give it from here
 * (beside the link, not inside it). Under a mouse, the mark after the title
 * changes the book's state: read, abandoned, not read (see TileTitle). state:
 * as the tile shows it.
 */
const BookTile = memo(function BookTile({
  book, showTitle, showAuthor, showSeries, showRating, rating, state, inSeries = false, batch, selected, away, onPick, onRate, onFinish,
}) {
  const badge = gridBadge(book);
  const percent = readPercent(book);
  // On a series' screen its name is the title: the number is enough.
  const number = inSeries ? formatSeriesIndex(book.seriesIndex) : null;
  const series = !showSeries ? null : inSeries ? number && t('library.seriesNumber', { number }) : seriesLabel(book);
  // With Show › Rating, a star and the number at the end of the author's line.
  const stars = showRating && rating ? html`<${RatingStars} value=${rating} />` : null;
  const showText = showTitle || showAuthor || series || stars;
  const inner = html`
    <span class="tile-cover">
      <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id}
        shapeKey=${book.cover} alt=${showTitle ? '' : t('book.coverOf', { title: book.title })} />
      ${badge && html`<span class=${`badge ${badge.tone}`}>${badge.label}</span>`}
      ${percent > 0 && html`
        <span class="tile-progress" aria-hidden="true"><span style=${{ width: `${percent}%` }}></span></span>
        <span class="visually-hidden">${t('library.bookProgress', { percent })}</span>`}
      <span class="tile-check" aria-hidden="true" title=${batch ? undefined : t('library.selectBook')}></span>
    </span>
    <span class=${`tile-text ${showText ? '' : 'bare'}`}>
      ${showTitle && html`<${TileTitle} text=${book.title} state=${state} toggle=${MOUSE} choosing=${batch} />`}
      ${stars
        ? html`<span class="tile-author-row">
            <span class="tile-author">${showAuthor ? authorsLabel(book.authors) : ''}</span>${stars}
          </span>`
        : showAuthor && html`<span class="tile-author">${authorsLabel(book.authors)}</span>`}
      ${series && html`<span class="tile-series">${series}</span>`}
    </span>`;
  const ids = [book.id];
  const { link: pickLink, key } = pickHandlers(book.id, ids, onPick, batch);
  // The mark after the title changes the book's state instead of opening it.
  const link = (event) => {
    if (event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.target.closest('.tile-done.toggle')) {
      event.preventDefault();
      onFinish(book.id, NEXT_READ_STATE[state] || 'read');
      return;
    }
    pickLink(event);
  };
  const props = tileProps({
    batch, selected, away, href: `#/book/${encodeURIComponent(book.id)}`, onLink: link, key,
    onChoose: (event) => onPick(book.id, ids, event.shiftKey),
  });
  return html`
    <li class="tile-item" data-key=${book.id}>
      <a ...${props} onPointerDown=${batch ? undefined : (event) => { if (event.button === 0) prefetchDetails(book.id); }}>${inner}</a>
      ${showRating && !batch && html`
        <${RatingInput} className="tile-rate" value=${rating || null} focusable=${false} onChange=${(value) => onRate(book.id, value)} />`}
    </li>`;
});

/**
 * Outside selection a tile is a link. Its marker, or a click with Ctrl, Cmd or
 * Shift, chooses it instead of opening it; Space chooses the tile under the
 * keyboard, and while choosing Enter does too, as on a button.
 */
function pickHandlers(entryKey, ids, onPick, batch) {
  return {
    link(event) {
      if (event.button !== 0 || !(event.target.closest('.tile-check') || event.ctrlKey || event.metaKey || event.shiftKey)) return;
      event.preventDefault();
      onPick(entryKey, ids, event.shiftKey);
    },
    key(event) {
      if (!(event.key === ' ' || (batch && event.key === 'Enter')) || event.ctrlKey || event.metaKey || event.altKey) return;
      event.preventDefault();
      onPick(entryKey, ids, event.shiftKey);
    },
  };
}

/**
 * What a tile is, as a link (outside selection) or as a toggle button (while
 * choosing): the same element either way, so that starting or ending the
 * choosing changes only its attributes. Made again, every cover of the library
 * went blank for a moment and came back one by one, and with many books the
 * page stopped long enough for the next click to undo the one before.
 */
function tileProps({ batch, selected, away, href, onLink, onChoose, key }) {
  if (batch) {
    // The last book unchosen makes it a link again before its click is over: the click must not open it.
    // The second click of a double click with a mouse (one that clicks twice, a click repeated while the page
    // was busy) does not undo the first; a finger can tap a book twice in a row to choose it and unchoose it.
    const choose = (event) => {
      event.preventDefault();
      if (event.detail > 1 && (event.pointerType ? event.pointerType === 'mouse' : MOUSE)) return;
      onChoose(event);
    };
    return {
      class: `tile ${selected ? 'selected' : ''}`, role: 'button', tabindex: '0', 'aria-pressed': String(selected),
      onClick: choose, onKeyDown: key,
    };
  }
  return { class: `tile ${away ? 'away' : ''}`, href, onClick: onLink, onKeyDown: key, title: away ? t('offline.notKept') : undefined };
}

/** The worst state among a stack's books, for its badge. */
function stackBadge(books) {
  const badges = books.map(gridBadge).filter(Boolean);
  return badges.find((badge) => badge.tone === 'danger') || badges[0] || null;
}

/**
 * A series in a stack: its first book in front and the next two behind it,
 * then the series' name (with the ✓ when every book is read), the author and
 * how many books. It opens the series; choosing it chooses all its books.
 */
const StackTile = memo(function StackTile({ entry, showTitle, showAuthor, showSeries, batch, selected, away, onPick }) {
  const { name, books } = entry.series;
  const [front, ...rest] = books;
  const ids = books.map((book) => book.id);
  const badge = stackBadge(books);
  const count = t('library.stackCount', { count: books.length });
  const showText = showTitle || showAuthor || showSeries;
  const inner = html`
    <span class="tile-cover stack-cover">
      ${rest.slice(0, 2).map((book, at) => html`
        <span key=${book.id} class=${`stack-back back-${at + 1}`} aria-hidden="true">
          <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} shapeKey=${book.cover} />
        </span>`).reverse()}
      <span class="stack-front">
        <${Cover} title=${front.title} authors=${front.authors} src=${coverUrl(front.id, front.cover)} toneKey=${front.id}
          shapeKey=${front.cover} alt=${showTitle ? '' : `${name} · ${count}`} />
        ${badge && html`<span class=${`badge ${badge.tone}`}>${badge.label}</span>`}
        <span class="tile-check" aria-hidden="true" title=${batch ? undefined : t('library.selectBook')}></span>
      </span>
    </span>
    <span class=${`tile-text ${showText ? '' : 'bare'}`}>
      ${showTitle && html`<${TileTitle} text=${name} state=${books.every(isFinished) ? 'read' : 'unread'} />`}
      ${showAuthor && html`<span class="tile-author">${authorsLabel(front.authors)}</span>`}
      ${showSeries && html`<span class="tile-series">${count}</span>`}
    </span>`;
  const { link, key } = pickHandlers(entry.key, ids, onPick, batch);
  const props = tileProps({
    batch, selected, away, href: seriesHref(name), onLink: link, key, onChoose: (event) => onPick(entry.key, ids, event.shiftKey),
  });
  return html`
    <li class="tile-item stack" data-key=${entry.key}>
      <a ...${props}>${inner}</a>
    </li>`;
});

/**
 * One choice of the library's look. pairs: the values in pairs that keep to
 * one row (an order and its reverse), the rows filled with as many as fit.
 */
function Choices({ name, legend, values, labelKey, value, onChange, pairs = false, className = '', children = null }) {
  const chip = (option) => html`
    <label key=${option} class=${option === value ? 'selected' : ''}>
      <input type="radio" name=${name} checked=${option === value} onChange=${() => onChange(option)} />
      <span>${labelKey(option)}</span>
    </label>`;
  const groups = [];
  if (pairs) for (let at = 0; at < values.length; at += 2) groups.push(values.slice(at, at + 2));
  return html`
    <fieldset class="option-group">
      <legend>${legend}</legend>
      <div class=${`option-chips ${className}`}>
        ${pairs ? groups.map((group) => html`<span key=${group[0]} class="chip-pair">${group.map(chip)}</span>`) : values.map(chip)}
      </div>
      ${children}
    </fieldset>`;
}

const columnsLabel = (value) => {
  if (value === 'auto') return t('organize.gridAuto');
  return PHONE ? value : t(`organize.size.${value}`);
};

/** The grid's columns: a fixed count, or as many as fit at the chosen cover width. */
function gridLayout(columns) {
  if (PHONE && columns !== 'auto') return { className: 'fixed', style: { '--columns': columns } };
  return { className: 'auto', style: { '--cover-min': `${COVER_WIDTHS[columns] || 150}px` } };
}

const isDefault = (options) => Object.keys(DEFAULTS).every((name) => options[name] === DEFAULTS[name]);

/**
 * The header's button for the library's filters and how it looks, and the
 * small window it opens under it, as the AI's list does: the page stays in
 * view and changes as the choices are made. A click outside, Esc or the
 * button closes it; on an upright tablet Back too, and on a phone, where it
 * is a sheet from the bottom as the other dialogs are, Back and pulling it
 * down (see popover.js).
 */
function OrganizeMenu({ options, onChange, wide }) {
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  // Closes it, taking its entry out of the history on a phone or an upright tablet.
  const close = usePopover(open, setOpen, root, !wide);
  const set = (name) => (value) => onChange({ ...options, [name]: value });

  const choices = open && html`
    <${Choices} name="reading" legend=${t('organize.reading')} values=${READING} value=${options.reading} className="reading-chips"
      labelKey=${(value) => t(`readingFilter.${value}`)} onChange=${set('reading')} />
    <${Choices} name="series" legend=${t('organize.series')} values=${SERIES} value=${options.series}
      labelKey=${(value) => t(`seriesFilter.${value}`)} onChange=${set('series')}>
      <div class="option-chips option-toggle">
        <label class=${options.stacks ? 'selected' : ''}>
          <input type="checkbox" checked=${options.stacks} onChange=${(event) => onChange({ ...options, stacks: event.currentTarget.checked })} />
          <span>${t('organize.stacks')}</span>
        </label>
      </div>
    <//>
    <${Choices} name="sort" legend=${t('organize.sort')} values=${SORTS} value=${options.sort} pairs
      labelKey=${(value) => t(`sort.${value}`)} onChange=${set('sort')} />
    <${Choices} name="columns" legend=${t(PHONE ? 'organize.grid' : 'organize.coverSize')} values=${COLUMNS} value=${options.columns}
      labelKey=${columnsLabel} onChange=${set('columns')} />
    <fieldset class="option-group">
      <legend>${t('organize.display')}</legend>
      <div class="option-chips">
        ${['showTitle', 'showAuthor', 'showSeries', 'showRating'].map((name) => html`
          <label class=${options[name] ? 'selected' : ''}>
            <input type="checkbox" checked=${options[name]} onChange=${(event) => onChange({ ...options, [name]: event.currentTarget.checked })} />
            <span>${t(`organize.${name}`)}</span>
          </label>`)}
      </div>
    </fieldset>
    ${!isDefault(options) && html`
      <button type="button" class="organize-reset" onClick=${() => onChange({ ...DEFAULTS })}>${t('organize.reset')}</button>`}`;

  return html`
    <div class="organize-menu" ref=${root}>
      <${ChromeButton} icon="tune" label=${t('organize.title')} pressed=${open}
        onClick=${() => (open ? close() : setOpen(true))} />
      ${open && (wide || !sheetWidth()
        ? html`<div class="organize-pop" role="dialog" aria-label=${t('organize.title')}>${choices}</div>`
        : html`<${Dialog} label=${t('organize.title')} className="organize-sheet" onClose=${close}>${choices}<//>`)}
    </div>`;
}

/**
 * The app's EmptyLibrary (ui/library/LibraryScreen.kt): the title in the
 * system serif, what to do, assist chips (import, Kindle and, when the browser
 * offers it, installing the app) and the public domain links, aligned to the
 * start and centred in the page's height.
 */
function EmptyLibrary({ onPick }) {
  const install = useInstall();
  return html`
    <div class="empty-library">
      <h2 class="empty-title">${t('library.emptyTitle')}</h2>
      <p class="empty-body">${t('library.emptyBody')} ${t('library.emptyDrop')}</p>
      <div class="assist-chips">
        <button type="button" class="assist-chip" onClick=${onPick}>
          <span class="icon icon-add" aria-hidden="true"></span>${t('library.import')}
        </button>
        <button type="button" class="assist-chip" onClick=${() => openSettingsAt('kindle')}>
          <span class="icon icon-mail" aria-hidden="true"></span>${t('library.emptyKindleSetup')}
        </button>
        ${install.canPrompt && !install.installed && html`
          <button type="button" class="assist-chip" onClick=${() => install.install()}>
            <span class="icon icon-install" aria-hidden="true"></span>${t('pwa.install')}
          </button>`}
      </div>
      <${PublicDomainLinks} empty />
    </div>`;
}

// A series' screen keeps its place while the person goes into its books and back.
let seriesPlace = { series: null, scroll: 0 };

/**
 * The library, or with series (a series' name) the screen of that series,
 * opened from its stack: its books in their order, with Back to the library.
 */
export function LibraryView({ books, error, onReload, onImport, onTrash, banner, series = null }) {
  const shelf = series === null;
  const [options, setOptions] = useState(loadOptions);
  const [query, setQuery] = useState(shelf ? rememberedQuery : '');
  const [searching, setSearching] = useState(shelf && rememberedQuery !== '');
  const [batch, setBatch] = useState(false);
  const [selected, setSelected] = useState(() => new Set());
  // The books marked read or not read while choosing books: shown until the choosing ends (see shownBooks).
  const [held, setHeld] = useState(null);
  // Edit or the AI's fill-in or covers, on the books chosen when it opened (the choosing ends as it opens).
  const [dialog, setDialog] = useState(null);
  // A series' covers or a batch opened again from the AI's list: its own dialog, on the books still here.
  const [reopened, setReopened] = useState(null);
  const [notice, setNotice] = useState(null);
  // Marks from the selection's button, sent one after the other (see finishSelected).
  const marks = useRef(Promise.resolve());
  const markTurn = useRef(0);
  const [kindle, setKindle] = useState(null);
  // The books being shared (see share.js), from the tap on Share until its menu or dialog closes.
  const [sharing, setSharing] = useState(null);
  // Ratings just given from the library, shown until the list brings them back.
  const [rated, setRated] = useState(() => new Map());
  // Books just marked read (true) or not read (false) from the library, shown so until the list brings them back.
  const [marked, setMarked] = useState(() => new Map());
  const ai = useAiStatus();
  const wide = useWide();
  // From an upright tablet up the search is a field always open in the header; on a phone it opens in the header's row.
  const roomy = useRoomy();
  const reload = useRef(onReload);
  reload.current = onReload;
  const rate = useCallback(async (id, rating) => {
    setRated((current) => new Map(current).set(id, rating));
    try {
      await rateBooks([id], rating);
      await reload.current();
    } catch (failure) {
      setNotice({ tone: 'danger', text: errorText(failure) });
    } finally {
      setRated((current) => {
        const next = new Map(current);
        next.delete(id);
        return next;
      });
    }
  }, []);
  /**
   * Marks one book read, abandoned (it keeps its place) or not read (its
   * progress and place go), from the mark after its title. It stays in the
   * grid, as books marked while choosing do, even if the reading filter would
   * now leave it out.
   */
  const finish = useCallback(async (id, status) => {
    setHeld((current) => new Set([...(current || []), id]));
    setMarked((current) => new Map(current).set(id, status));
    try {
      await markReading([id], status);
      await reload.current();
    } catch (failure) {
      setNotice({ tone: 'danger', text: errorText(failure) });
    } finally {
      setMarked((current) => {
        const next = new Map(current);
        next.delete(id);
        return next;
      });
    }
  }, []);
  useOpening((conversation) => ['series-covers', 'batch', 'edit'].includes(conversation.kind), setReopened);
  // Without a connection, the books not kept in this browser are shown faded: they do not open.
  const online = useOnline();
  const kept = useKeptIds(!online);
  const fileInput = useRef(null);
  const searchInput = useRef(null);
  // The book a Shift-click counts from: the last one chosen or unchosen on its own.
  const anchor = useRef(null);
  // A finger resting on a book (see pressStart), and the book to keep the keyboard on once the grid changes.
  const press = useRef(null);
  const refocus = useRef(null);

  const words = useMemo(() => searchWords(query), [query]);
  // The grid's books and stacks, and its books in its order (a stack's where the stack is).
  const entries = useMemo(() => (books ? libraryEntries(books, options, words, held, series) : []),
    [books, options.reading, options.series, options.stacks, options.sort, words, held, series]);
  const visible = useMemo(() => booksOf(entries), [entries]);
  const entriesRef = useRef(entries);
  entriesRef.current = entries;

  // A book opened from here comes back here.
  useLayoutEffect(() => {
    homeSeries = series;
  }, [series]);

  // The list goes back where it was left, once: as the screen opens with the books or, when they arrive
  // later (the page was loaded here), only if the person has not moved it yet. A series' screen opens at its top.
  const late = useRef(!books);
  const placed = useRef(false);
  useLayoutEffect(() => {
    if (!books || placed.current) return;
    placed.current = true;
    const place = shelf ? rememberedScroll : seriesPlace.series === series ? seriesPlace.scroll : 0;
    if (!late.current || window.scrollY === 0) window.scrollTo(0, place);
  }, [Boolean(books)]);

  // Back from a book's page: the list where it was left, or, when the arrows went on to another book, that
  // book in view (or the stack it is in); and the book under the keyboard if the keyboard brought the library back.
  useLayoutEffect(() => {
    if (!books) return;
    const id = leftBook;
    leftBook = null;
    const opened = openedBook;
    if (id) openingBook(null);
    const entry = id && entries.find((one) => idsOf(one).includes(id));
    const item = entry && [...document.querySelectorAll('.book-grid .tile-item')].find((tile) => tile.dataset.key === entry.key);
    if (!item) return;
    if (id !== opened) bringIntoView(item, true);
    if (usingKeyboard()) item.querySelector('.tile')?.focus({ preventScroll: true });
  }, [Boolean(books)]);

  useLayoutEffect(() => {
    const epoch = placeEpoch;
    // The browser's own restoring, on the way back, would scroll the book's page (still on screen) to this
    // list's place before the list is there. This screen's history entries are restored here instead.
    const restoring = history.scrollRestoration;
    if (restoring) history.scrollRestoration = 'manual';
    return () => {
      // By now the address is the next screen's: its entry gets the browser's restoring back.
      if (restoring) history.scrollRestoration = restoring;
      if (!placed.current || epoch !== placeEpoch) return;
      if (!shelf) {
        seriesPlace = { series, scroll: window.scrollY };
        return;
      }
      rememberedScroll = window.scrollY;
      savePlace(rememberedQuery === '' ? rememberedScroll : 0);
    };
  }, []);

  useEffect(() => {
    if (books) keepShapesOf(books);
  }, [books]);

  // The slide back from a book shows the shelf as it was (see transition.js).
  useLayoutEffect(() => {
    if (books || error) pageReady();
  }, [Boolean(books || error)]);

  useEffect(() => {
    if (shelf) rememberedQuery = query;
  }, [query]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(null), 6000);
    return () => clearTimeout(timer);
  }, [notice]);

  // Read by the keyboard shortcuts below, which are set up once.
  const latest = useRef({});
  // On a phone the search opens in the header's row; on a tablet and a computer its field is always in the header.
  const searchOpen = searching || query !== '';
  latest.current = { batch, visible, searching: searchOpen, roomy };

  useEffect(() => {
    const key = (event) => {
      // Ctrl+A (Cmd+A) chooses every book shown.
      if (event.key.toLowerCase() === 'a' && (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey) {
        if (!latest.current.visible.length || typing(event.target) || dialogOpen()) return;
        event.preventDefault();
        setBatch(true);
        setSelected(new Set(latest.current.visible.map((book) => book.id)));
        return;
      }
      if (!shortcut(event)) return;
      // "/" jumps to the search box, as on many sites; a series' screen has none.
      if (event.key === '/' && shelf) {
        event.preventDefault();
        if (!latest.current.roomy) setSearching(true);
        requestAnimationFrame(() => searchInput.current?.select());
        return;
      }
      // Esc stops choosing books, then closes the search; on a series' screen, goes back to the library
      // (or to the statistics, where the series was opened).
      if (event.key === 'Escape') {
        if (latest.current.batch) {
          event.preventDefault();
          endBatch();
        } else if (latest.current.searching) {
          event.preventDefault();
          setSearching(false);
          setQuery('');
        } else if (!shelf) {
          event.preventDefault();
          location.hash = seriesBack();
        }
        return;
      }
      if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key) && !event.shiftKey) {
        if (moveInGrid(event.key)) event.preventDefault();
      }
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, []);

  // Library or Foliore clicked on the library itself, or its title tapped on a phone: the search is
  // cleared and the whole library shown from its top; with no search, the list just goes up.
  useEffect(() => {
    if (!shelf) return undefined;
    const home = () => {
      if (latest.current.batch) return;
      if (latest.current.searching) {
        setSearching(false);
        setQuery('');
        window.scrollTo(0, 0);
        return;
      }
      const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      if (window.scrollY > 0) window.scrollTo({ top: 0, behavior: still ? 'auto' : 'smooth' });
    };
    window.addEventListener(LIBRARY_HOME, home);
    return () => window.removeEventListener(LIBRARY_HOME, home);
  }, []);

  // A book chosen from the keyboard keeps the focus when its link becomes a toggle, or back.
  useLayoutEffect(() => {
    const id = refocus.current;
    refocus.current = null;
    if (!id) return;
    const tile = [...document.querySelectorAll('.book-grid .tile-item')].find((item) => item.dataset.key === id);
    tile?.querySelector('.tile')?.focus({ preventScroll: true });
  });

  useEffect(() => {
    // Books removed elsewhere leave the selection.
    if (!books) return;
    const ids = new Set(books.map((book) => book.id));
    setSelected((current) => new Set([...current].filter((id) => ids.has(id))));
  }, [books]);

  // The choosing ends with its last book, however it goes (its marker, Shift, the select-all button,
  // books removed elsewhere): the bars of the choosing are there only while a book is chosen.
  useLayoutEffect(() => {
    if (batch && selected.size === 0) endBatch();
  }, [batch, selected]);

  function changeOptions(next) {
    if (next.reading !== options.reading || next.series !== options.series) setHeld(null);
    setOptions(next);
    saveOptions(next);
  }

  // On a phone and a tablet, Back closes the search and stops the choosing (the one opened last first)
  // before it leaves the library.
  useBackLayers([
    { name: 'search', open: shelf && searchOpen, close: closeSearch },
    { name: 'select', open: batch, close: endBatch },
  ]);

  function closeSearch() {
    searchInput.current?.blur();
    setSearching(false);
    setQuery('');
  }

  function toggleSearch() {
    if (searchOpen) {
      setSearching(false);
      setQuery('');
    } else {
      setSearching(true);
      requestAnimationFrame(() => searchInput.current?.focus());
    }
  }

  function pickFiles() {
    fileInput.current?.click();
  }

  function filesChosen(event) {
    onImport(event.currentTarget.files);
    event.currentTarget.value = '';
  }

  const visibleRef = useRef(visible);
  visibleRef.current = visible;

  /**
   * Chooses a book, or a stack's books, or unchooses them, and starts choosing
   * books if that had not started. With Shift, every book shown from the last
   * one chosen up to these is chosen too, as in file managers.
   */
  const pick = useCallback((key, picked, range = false) => {
    if (document.activeElement?.closest?.('.tile-item')?.dataset.key === key) refocus.current = key;
    setBatch(true);
    const ids = visibleRef.current.map((book) => book.id);
    const from = range ? ids.indexOf(anchor.current) : -1;
    const at = picked.map((id) => ids.indexOf(id)).filter((index) => index >= 0);
    if (from >= 0 && at.length) {
      const first = Math.min(from, ...at);
      const last = Math.max(from, ...at);
      setSelected((current) => new Set([...current, ...ids.slice(first, last + 1)]));
      return;
    }
    anchor.current = picked[0];
    setSelected((current) => {
      const next = new Set(current);
      const all = picked.every((id) => next.has(id));
      for (const id of picked) {
        if (all) next.delete(id);
        else next.add(id);
      }
      return next;
    });
  }, []);

  useEffect(() => () => {
    clearTimeout(press.current?.timer);
    clearTimeout(press.current?.clear);
  }, []);

  /** A finger resting on a book chooses it, without opening it or the browser's menu for the link. */
  function pressStart(event) {
    if (event.pointerType === 'mouse' || !event.isPrimary) {
      press.current = null;
      return;
    }
    const id = event.target.closest('.tile-item')?.dataset.key;
    const entry = id && entriesRef.current.find((one) => one.key === id);
    if (!entry) return;
    clearTimeout(press.current?.timer);
    clearTimeout(press.current?.clear);
    const current = { id, x: event.clientX, y: event.clientY, fired: false };
    current.timer = setTimeout(() => {
      current.fired = true;
      navigator.vibrate?.(15);
      const ids = idsOf(entry);
      anchor.current = ids[0];
      setBatch(true);
      setSelected((selection) => new Set([...selection, ...ids]));
    }, LONG_PRESS_MS);
    press.current = current;
  }

  function pressMove(event) {
    const current = press.current;
    if (!current || current.fired) return;
    if (Math.hypot(event.clientX - current.x, event.clientY - current.y) > LONG_PRESS_SLOP) {
      clearTimeout(current.timer);
      press.current = null;
    }
  }

  function pressEnd() {
    const current = press.current;
    if (!current) return;
    if (!current.fired) {
      clearTimeout(current.timer);
      press.current = null;
    } else {
      // Clear if the browser does not synthesize a click after a long press, so the next tap is never swallowed.
      clearTimeout(current.clear);
      current.clear = setTimeout(() => { if (press.current === current) press.current = null; }, 400);
    }
  }

  // The click that ends a long press, and the menu a browser opens for it, are not taps.
  function pressClick(event) {
    if (!press.current?.fired) return;
    event.preventDefault();
    event.stopPropagation();
    clearTimeout(press.current.clear);
    press.current = null;
  }

  function pressMenu(event) {
    if (press.current && event.target.closest('.tile-item')) event.preventDefault();
  }

  const allShownSelected = visible.length > 0 && visible.every((book) => selected.has(book.id));

  function selectVisible() {
    setSelected(allShownSelected ? new Set() : new Set(visible.map((book) => book.id)));
  }

  /** Sends the selection to Kindle; the choosing ends, and the report tells what was not sent. */
  async function sendSelected() {
    const ids = selectedIds;
    endBatch();
    setKindle({ progress: { preparing: true, done: 0, total: ids.length } });
    let report;
    try {
      report = await sendToKindle(ids, (progress) => setKindle({ progress }));
    } catch (failure) {
      report = kindleFailure(ids, failure);
    }
    setKindle({ report, ids });
    onReload();
  }

  function endBatch() {
    const focused = document.activeElement?.closest?.('.tile-item')?.dataset.key;
    if (focused) refocus.current = focused;
    setBatch(false);
    setSelected(new Set());
    setHeld(null);
    anchor.current = null;
  }

  // In the order shown, so a batch series number follows the grid.
  const selectedIds = useMemo(() => {
    if (selected.size === 0) return [];
    const shown = [];
    const shownSet = new Set();
    for (const book of visible) {
      if (selected.has(book.id)) {
        shown.push(book.id);
        shownSet.add(book.id);
      }
    }
    for (const id of selected) {
      if (!shownSet.has(id)) shown.push(id);
    }
    return shown;
  }, [visible, selected]);

  /** Deleting moves the books to the Trash; the snackbar offers Undo. */
  async function trashSelected() {
    setNotice(null);
    try {
      await onTrash(selectedIds);
      endBatch();
    } catch (failure) {
      setNotice({ tone: 'danger', text: errorText(failure) });
    }
  }

  /**
   * Marks the books chosen read, abandoned or not read (their progress and
   * place go: they open from the start). The choosing goes on, so that they can
   * be marked again.
   */
  function finishSelected(status) {
    setNotice(null);
    const ids = selectedIds;
    const shown = new Set(visible.map((book) => book.id));
    setHeld((current) => new Set([...(current || []), ...ids.filter((id) => shown.has(id))]));
    // The books and the button show the new mark at once; the server's turns follow one another, and the last one reloads.
    setMarked((current) => {
      const next = new Map(current);
      for (const id of ids) next.set(id, status);
      return next;
    });
    const turn = ++markTurn.current;
    marks.current = marks.current.then(async () => {
      try {
        await markReading(ids, status);
      } catch (failure) {
        setNotice({ tone: 'danger', text: errorText(failure) });
      }
      if (turn !== markTurn.current) return;
      try {
        await onReload();
      } catch {
        // The library keeps what it had; the next reload brings the marks.
      }
      setMarked((current) => {
        const next = new Map(current);
        for (const id of ids) next.delete(id);
        return next;
      });
    });
  }

  /** Shares the selection: the phone's share menu, or a link to copy (see share.js). The choosing ends. */
  function shareSelected() {
    setNotice(null);
    if (selectedIds.length > SHARE_MAX_BOOKS) {
      setNotice({ tone: 'danger', text: t('share.limit', { max: SHARE_MAX_BOOKS }) });
      return;
    }
    setSharing(selectedIds.map((id) => byId.get(id)).filter(Boolean).map((book) => ({ id: book.id, title: book.title, authors: book.authors })));
    endBatch();
  }

  /** What the Edit dialog does as it closes: the library shows what was saved, or goes to a cover's history. */
  const editHandlers = (close) => ({
    onSaved: async (count) => { close(); await onReload(); setNotice(t('batch.done', { count })); },
    onClose: async (changed) => { close(); if (changed) await onReload(); },
    onLeave: (href) => { close(); location.hash = href; },
  });

  /** Edit on the books chosen, one or more; the choosing ends behind it. */
  function editSelected() {
    selectedIds.forEach(prefetchDetails);
    setDialog({ kind: 'edit', ids: selectedIds });
    endBatch();
  }

  // The filters on, by name: "Showing only: Reading, With series".
  const filters = [
    options.reading !== 'all' && t(`readingFilter.${options.reading}`),
    shelf && options.series !== 'all' && t(`seriesFilter.${options.series}`),
  ].filter(Boolean);
  const showAll = () => changeOptions({ ...options, reading: 'all', series: 'all' });

  const hasBooks = Boolean(books && books.length > 0);
  const organizeButton = hasBooks && html`<${OrganizeMenu} options=${options} onChange=${changeOptions} wide=${wide} />`;
  const searchButton = hasBooks && html`<${ChromeButton} icon="search" label=${t('library.searchLabel')} onClick=${toggleSearch} />`;
  const importButton = html`<${ChromeButton} icon="add" label=${t('library.import')} onClick=${pickFiles} />`;
  // On a computer the search is a field always open before Library, shaped as the account's pill; Esc empties it.
  // On an upright tablet it is the same field, before the header's buttons.
  const searchField = hasBooks && html`
    <label class="search-pill">
      <span class="icon icon-search" aria-hidden="true"></span>
      <input ref=${searchInput} type="search" value=${query} placeholder=${t('library.searchPlaceholder')} aria-label=${t('library.searchLabel')}
        autocomplete="off" spellcheck="false" onInput=${(event) => setQuery(event.currentTarget.value)}
        onKeyDown=${(event) => {
          if (event.key !== 'Escape') return;
          event.preventDefault();
          if (query) setQuery('');
          else event.currentTarget.blur();
        }} />
      ${query && html`
        <button type="button" class="search-pill-clear" aria-label=${t('library.clearSearch')} title=${t('library.clearSearch')}
          onClick=${() => { setQuery(''); searchInput.current?.focus(); }}>
          <span class="icon icon-close" aria-hidden="true"></span>
        </button>`}
    </label>`;
  // On a computer Import comes before the organizing (see WideChrome); on a tablet the search's field needs no button.
  const headerActions = wide ? html`${importButton}${organizeButton}`
    : roomy ? html`${organizeButton}${importButton}` : html`${organizeButton}${searchButton}${importButton}`;
  // Searching on a phone, the field takes the header's row, as choosing books does.
  const search = hasBooks && !roomy && searchOpen && {
    query,
    label: t('library.searchLabel'),
    placeholder: t('library.searchPlaceholder'),
    closeLabel: t('library.clearSearch'),
    inputRef: searchInput,
    onInput: setQuery,
    onClose: toggleSearch,
  };

  // While books are being chosen the header counts them and the bars hold what to do with them (see TopChrome).
  const none = selected.size === 0;
  const working = Boolean(kindle && kindle.progress) || Boolean(sharing);
  // Read; Abandoned when every book chosen is read already; Not read when every one is abandoned: the mark's turns.
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);
  const states = new Set(selectedIds.map((id) => (marked.has(id) ? marked.get(id) : readState(byId.get(id)))));
  const nextState = !none && states.size === 1 ? NEXT_READ_STATE[[...states][0]] : 'read';
  const nextAction = {
    read: { icon: 'done-outline', label: 'book.finished' },
    abandoned: { icon: 'abandoned', label: 'book.abandoned' },
    unread: { icon: 'remove-done', label: 'book.unfinished' },
  }[nextState];
  const selection = batch && {
    label: t('library.selectBooks'),
    title: none ? t('library.selectBooks') : t('batch.selected', { count: selected.size }),
    hint: t('batch.hint'),
    closeLabel: t('library.cancelBatch'),
    onClose: endBatch,
    all: {
      key: 'all', icon: 'select-all', label: t(allShownSelected ? 'batch.clearSelection' : 'batch.selectVisible'),
      labels: [t('batch.selectVisible'), t('batch.clearSelection')],
      pressed: allShownSelected, disabled: !visible.length, onClick: selectVisible,
    },
    actions: [
      { icon: 'edit', label: t(selected.size === 1 ? 'action.edit' : 'batch.edit'), short: t('action.edit'), disabled: none || working, onClick: editSelected },
      { icon: 'mail', label: t('kindle.button'), disabled: none || working, onClick: sendSelected },
      { icon: 'share', label: t('share.button'), disabled: none || working, onClick: shareSelected },
      {
        // On a computer it comes last: its word changes (Read, Abandoned, Unread) where nothing follows it.
        key: 'reading', icon: nextAction.icon, label: t(nextAction.label), last: true,
        labels: ['book.finished', 'book.abandoned', 'book.unfinished'].map((key) => t(key)),
        disabled: none || working, onClick: () => finishSelected(nextState),
      },
      { icon: 'delete', label: t('action.delete'), danger: true, disabled: none || working, onClick: trashSelected },
    ],
  };

  // A series' screen: its name, and Back to the library (on a computer, the header's Library).
  const seriesName = shelf ? null
    : (books || []).find((book) => hasSeries(book) && seriesKey(book) === foldSeries(series))?.seriesName.trim() || series;

  return html`
    <${TopChrome} title=${shelf ? 'Foliore' : seriesName} page=${shelf ? 'library' : 'series'} actions=${shelf ? headerActions : null}
      lead=${roomy && shelf ? searchField : null} selection=${selection || null} search=${(shelf && search) || null}
      backHref=${shelf ? null : seriesBack()} />
    <section class="page-body library">
      <input ref=${fileInput} type="file" multiple accept=".epub,.mobi,.azw3,application/epub+zip,application/x-mobipocket-ebook,application/vnd.amazon.ebook" class="visually-hidden"
        tabindex="-1" aria-hidden="true" onChange=${filesChosen} />
      ${banner}
      ${notice && html`<${Notice} tone=${notice.tone || 'success'}>${notice.text || notice}<//>`}
      ${error && html`
        <${Notice} tone="danger">
          <p>${errorText(error)}</p>
          <button type="button" class="button small" onClick=${onReload}>${t('action.retry')}</button>
        <//>`}
      ${!books && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${books && books.length === 0 && html`<${EmptyLibrary} onPick=${pickFiles} />`}

      ${hasBooks && html`
        ${filters.length > 0 && html`
          <p class="filters-line">
            ${t('library.filteredBy', { filters: filters.join(', ') })}
            <button type="button" class="link-button" onClick=${showAll}>
              ${t('library.clearFilters')}
            </button>
          </p>`}
        ${visible.length === 0
          ? html`<div class="no-results">
              <p>${t('library.noResults')}</p>
              <button type="button" class="button" onClick=${() => {
                setQuery('');
                showAll();
                // A series none of whose books are left: back to the library.
                if (!shelf && !(books || []).some((book) => hasSeries(book) && seriesKey(book) === foldSeries(series))) location.hash = '#/library';
              }}>
                ${t('library.showAll')}
              </button>
            </div>`
          : html`
            <ul class=${`book-grid ${gridLayout(options.columns).className} ${batch ? 'selecting' : ''}`} style=${gridLayout(options.columns).style}
              onPointerDown=${pressStart} onPointerMove=${pressMove} onPointerUp=${pressEnd} onPointerCancel=${pressEnd}
              onClickCapture=${pressClick} onContextMenu=${pressMenu}
              onMouseDown=${(event) => { if (event.shiftKey && event.target.closest('.tile')) event.preventDefault(); }}>
              ${entries.map((entry) => (entry.book
                ? html`
                  <${BookTile} key=${entry.key} book=${entry.book} showTitle=${options.showTitle} showAuthor=${options.showAuthor}
                    showSeries=${options.showSeries} showRating=${options.showRating}
                    rating=${rated.has(entry.book.id) ? rated.get(entry.book.id) : entry.book.rating ?? null}
                    state=${marked.has(entry.book.id) ? marked.get(entry.book.id) : readState(entry.book)}
                    inSeries=${!shelf} batch=${batch} selected=${selected.has(entry.book.id)}
                    away=${kept !== null && !kept.has(entry.book.id)} onPick=${pick} onRate=${rate} onFinish=${finish} />`
                : html`
                  <${StackTile} key=${entry.key} entry=${entry} showTitle=${options.showTitle} showAuthor=${options.showAuthor}
                    showSeries=${options.showSeries} batch=${batch} selected=${entry.series.books.every((book) => selected.has(book.id))}
                    away=${kept !== null && entry.series.books.every((book) => !kept.has(book.id))} onPick=${pick} />`))}
            </ul>`}`}

      ${kindle && kindle.progress && html`<${KindleProgress} progress=${kindle.progress} />`}
      ${kindle && kindle.report && (kindle.report.items.length === 1 || !kindle.report.emailCount && kindle.report.failure && kindle.report.failure.error
        ? html`<${KindleResult} report=${kindle.report} onClose=${() => setKindle(null)} />`
        : html`<${KindleBatchDialog} report=${kindle.report} onClose=${() => setKindle(null)}
            titles=${new Map((books || []).map((book) => [book.id, book.title]))} />`)}
      ${dialog && dialog.kind === 'edit' && (() => {
        const chosen = dialog.ids.map((id) => byId.get(id)).filter(Boolean);
        if (!chosen.length) return null;
        return html`<${EditDialog} books=${chosen} aiReady=${Boolean(ai && ai.hasApiKey)} coversReady=${Boolean(ai && ai.hasOpenAiKey)}
          ...${editHandlers(() => setDialog(null))} />`;
      })()}
      ${reopened && books && (() => {
        const byId = new Map(books.map((book) => [book.id, book]));
        const chosen = reopened.bookIds.map((id) => byId.get(id)).filter(Boolean);
        if (!chosen.length) return null;
        const close = () => setReopened(null);
        const done = (message) => async (count) => { close(); await onReload(); setNotice(t(message, { count })); };
        if (reopened.kind === 'edit') {
          return html`<${EditDialog} key=${reopened.id} books=${chosen} aiReady=${true} coversReady=${!ai || ai.hasOpenAiKey} conversationId=${reopened.id} ...${editHandlers(close)} />`;
        }
        return reopened.kind === 'batch'
          ? html`<${AiBatchFillDialog} key=${reopened.id} books=${chosen} conversationId=${reopened.id} onClose=${close} onDone=${done('batch.done')} />`
          : html`<${AiSeriesCoversDialog} key=${reopened.id} books=${chosen} conversationId=${reopened.id} onClose=${close} onDone=${done('aiBatch.coversDone')} />`;
      })()}
      ${sharing && html`
        <${ShareFlow} books=${sharing} onClose=${() => setSharing(null)} />`}
    </section>
    <${BottomBar} active="library" selection=${selection || null} />`;
}

// Dates, sizes and other values shown in the interface language.

import { apiUrl } from './api.js';
import { language, t } from './i18n.js';

const formatters = new Map();
function cachedFormatter(kind, locale, key, build) {
  const id = `${kind}:${locale}:${key}`;
  let formatter = formatters.get(id);
  if (!formatter) {
    formatter = build();
    if (formatters.size > 64) formatters.clear();
    formatters.set(id, formatter);
  }
  return formatter;
}

/** "2026-11-30T12:00:00Z" → "30 Nov 2026". */
export function formatDate(value) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const locale = language();
  return cachedFormatter('date', locale, 'medium', () => new Intl.DateTimeFormat(locale, { dateStyle: 'medium' })).format(date);
}

/** "2026-11-30T12:00:00Z" → "30 Nov 2026, 12:00". */
export function formatDateTime(value) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const locale = language();
  return cachedFormatter('datetime', locale, 'medium-short', () => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' })).format(date);
}

/** A publication date as stored (1990, 1990-05 or 1990-05-05), in words. */
export function formatPublished(value) {
  if (!value) return null;
  const match = /^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/.exec(value);
  if (!match) return value;
  const [, year, month, day] = match;
  if (!month) return year;
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day || 1)));
  const locale = language();
  const fmt = day
    ? cachedFormatter('pub', locale, 'ymd', () => new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeZone: 'UTC' }))
    : cachedFormatter('pub', locale, 'ym', () => new Intl.DateTimeFormat(locale, { year: 'numeric', month: 'long', timeZone: 'UTC' }));
  return fmt.format(date);
}

const BYTE_UNITS = ['byte', 'kilobyte', 'megabyte', 'gigabyte'];

export function formatBytes(bytes) {
  if (typeof bytes !== 'number') return null;
  let value = bytes;
  let unit = 0;
  while (value >= 1000 && unit < BYTE_UNITS.length - 1) {
    value /= 1000;
    unit += 1;
  }
  const locale = language();
  const fmt = cachedFormatter('bytes', locale, String(unit), () => new Intl.NumberFormat(locale, {
    style: 'unit', unit: BYTE_UNITS[unit], unitDisplay: 'short', maximumFractionDigits: unit < 2 ? 0 : 1,
  }));
  return fmt.format(value);
}

/** Series number without a needless ".0": 2 → "2", 2.5 → "2.5" (or "2,5"). */
export function formatSeriesIndex(value) {
  if (value === null || value === undefined || value === '') return null;
  const locale = language();
  return cachedFormatter('series', locale, '2', () => new Intl.NumberFormat(locale, { maximumFractionDigits: 2 })).format(Number(value));
}

export function seriesLabel(book) {
  const name = (book.seriesName || '').trim();
  if (!name) return null;
  const index = formatSeriesIndex(book.seriesIndex);
  return index ? t('book.seriesNumber', { series: name, number: index }) : name;
}

export function authorsLabel(authors) {
  const list = (authors || []).filter((author) => author.trim() !== '');
  if (!list.length) return t('book.unknownAuthor');
  try {
    const locale = language();
    return cachedFormatter('list', locale, 'conjunction', () => new Intl.ListFormat(locale, { type: 'conjunction' })).format(list);
  } catch {
    return list.join(', ');
  }
}

/** The address of a book's cover; the blob id makes a changed cover a new address. */
export function coverUrl(bookId, blobId, full = false) {
  if (!blobId) return null;
  return apiUrl('books/cover', { id: bookId, v: blobId, size: full ? 'full' : undefined });
}

/** Text the cover placeholder colours come from, so a book keeps its colour. */
export function placeholderTone(text) {
  let hash = 0;
  for (const char of String(text)) hash = (hash * 31 + char.codePointAt(0)) >>> 0;
  return hash % 5;
}

/** Splits "a, b,, c" into ["a", "b", "c"]. */
export function splitList(value) {
  return value.split(',').map((part) => part.trim()).filter(Boolean);
}

// Markup as the app detects it (ui/details/EditMetadataScreen.kt, HtmlMarkup).
const HTML_MARKUP = /<[a-zA-Z/!][^>]*>|&[a-zA-Z#][a-zA-Z0-9]*;/;
const BLOCKS = new Set(['ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'DD', 'DIV', 'DL', 'DT', 'FIGCAPTION', 'FIGURE', 'FOOTER',
  'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER', 'HR', 'LI', 'OL', 'P', 'PRE', 'SECTION', 'TABLE', 'TR', 'UL']);

// Where italics and bold begin and end, while the text is tidied: characters a description never holds.
const EM_ON = '\u0001';
const EM_OFF = '\u0002';
const STRONG_ON = '\u0003';
const STRONG_OFF = '\u0004';
const MARKS = /[\u0001-\u0004]/g;
const markedCache = new Map();

/**
 * The description as plain text with marks where italics and bold begin and
 * end. HTML from a book, a catalog or the AI becomes text with a blank line
 * between paragraphs and a line break for each <br>, as Android's
 * Html.fromHtml (legacy mode) gives. The markup is read by an inert parser:
 * nothing in it runs or loads.
 */
function markedDescription(raw) {
  const text = String(raw || '').trim();
  if (!text) return '';
  if (markedCache.has(text)) return markedCache.get(text);
  let marked = text;
  if (HTML_MARKUP.test(text)) {
    const body = new DOMParser().parseFromString(text, 'text/html').body;
    let out = '';
    const walk = (node) => {
      for (const child of node.childNodes) {
        if (child.nodeType === Node.TEXT_NODE) {
          out += child.data.replace(/[ \t\r\n\f]+/g, ' ').replace(MARKS, '');
        } else if (child.nodeType === Node.ELEMENT_NODE) {
          const name = child.nodeName;
          if (name === 'BR') {
            out += '\n';
          } else if (name === 'SCRIPT' || name === 'STYLE' || name === 'TEMPLATE') {
            // Not text.
          } else if (BLOCKS.has(name)) {
            out += '\n\n';
            walk(child);
            out += '\n\n';
          } else if (name === 'EM' || name === 'I' || name === 'CITE') {
            out += EM_ON;
            walk(child);
            out += EM_OFF;
          } else if (name === 'STRONG' || name === 'B') {
            out += STRONG_ON;
            walk(child);
            out += STRONG_OFF;
          } else {
            walk(child);
          }
        }
      }
    };
    walk(body);
    marked = out;
  } else {
    marked = text.replace(MARKS, '');
  }
  // Each line without spaces at its edges (marks stay), at most one blank line, none at the ends.
  const lines = marked.replace(/\u00a0/g, ' ').split('\n').map((line) => {
    const start = line.match(/^[\s\u0001-\u0004]*/)[0];
    const end = line.slice(start.length).match(/[\s\u0001-\u0004]*$/)[0];
    return start.replace(/\s/g, '') + line.slice(start.length, line.length - end.length) + end.replace(/\s/g, '');
  });
  const result = lines.join('\n')
    .replace(/\n(?:[\u0001-\u0004]*\n){2,}/g, (gap) => `\n\n${gap.replace(/\n/g, '')}`)
    .replace(/^[\s\u0001-\u0004]+|[\s\u0001-\u0004]+$/g, (edge) => edge.replace(/\s/g, ''));
  if (markedCache.size >= 64) markedCache.delete(markedCache.keys().next().value);
  markedCache.set(text, result);
  return result;
}

/** A description as the app shows it (toDisplayDescription): plain text, paragraphs kept. */
export function displayDescription(raw) {
  return markedDescription(raw).replace(MARKS, '');
}

/**
 * A description as the book's page shows it: runs of text, each with its
 * italics and bold, for the page to set as text (never as HTML).
 *
 * @returns {{ text: string, em: boolean, strong: boolean }[]}
 */
export function descriptionRuns(raw) {
  const runs = [];
  let em = 0;
  let strong = 0;
  for (const part of markedDescription(raw).split(/([\u0001-\u0004])/)) {
    if (part === EM_ON) em += 1;
    else if (part === EM_OFF) em = Math.max(0, em - 1);
    else if (part === STRONG_ON) strong += 1;
    else if (part === STRONG_OFF) strong = Math.max(0, strong - 1);
    else if (part) runs.push({ text: part, em: em > 0, strong: strong > 0 });
  }
  return runs;
}

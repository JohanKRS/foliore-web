// Dates, sizes and other values shown in the interface language.

import { apiUrl } from './api.js';
import { language, t } from './i18n.js';

/** "2026-11-30T12:00:00Z" → "30 Nov 2026". */
export function formatDate(value) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return new Intl.DateTimeFormat(language(), { dateStyle: 'medium' }).format(date);
}

/** "2026-11-30T12:00:00Z" → "30 Nov 2026, 12:00". */
export function formatDateTime(value) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return new Intl.DateTimeFormat(language(), { dateStyle: 'medium', timeStyle: 'short' }).format(date);
}

/** A publication date as stored (1990, 1990-05 or 1990-05-05), in words. */
export function formatPublished(value) {
  if (!value) return null;
  const match = /^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/.exec(value);
  if (!match) return value;
  const [, year, month, day] = match;
  if (!month) return year;
  const date = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day || 1)));
  const options = day ? { dateStyle: 'long', timeZone: 'UTC' } : { year: 'numeric', month: 'long', timeZone: 'UTC' };
  return new Intl.DateTimeFormat(language(), options).format(date);
}

export function formatBytes(bytes) {
  if (typeof bytes !== 'number') return null;
  const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte'];
  let value = bytes;
  let unit = 0;
  while (value >= 1000 && unit < units.length - 1) {
    value /= 1000;
    unit += 1;
  }
  return new Intl.NumberFormat(language(), {
    style: 'unit', unit: units[unit], unitDisplay: 'short', maximumFractionDigits: unit < 2 ? 0 : 1,
  }).format(value);
}

/** Series number without a needless ".0": 2 → "2", 2.5 → "2.5" (or "2,5"). */
export function formatSeriesIndex(value) {
  if (value === null || value === undefined || value === '') return null;
  return new Intl.NumberFormat(language(), { maximumFractionDigits: 2 }).format(Number(value));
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
    return new Intl.ListFormat(language(), { type: 'conjunction' }).format(list);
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

/**
 * A description as the app shows it (toDisplayDescription): HTML from a book
 * or a catalog becomes plain text, with a blank line between paragraphs and a
 * line break for each <br>, as Android's Html.fromHtml (legacy mode) gives.
 * The markup is read by an inert parser: nothing in it runs or loads.
 */
export function displayDescription(raw) {
  const text = String(raw || '').trim();
  if (!text) return '';
  let plain = text;
  if (HTML_MARKUP.test(text)) {
    const body = new DOMParser().parseFromString(text, 'text/html').body;
    let out = '';
    const walk = (node) => {
      for (const child of node.childNodes) {
        if (child.nodeType === Node.TEXT_NODE) {
          out += child.data.replace(/[ \t\r\n\f]+/g, ' ');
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
          } else {
            walk(child);
          }
        }
      }
    };
    walk(body);
    plain = out;
  }
  return plain.replace(/ /g, ' ')
    .split('\n').map((line) => line.trim()).join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

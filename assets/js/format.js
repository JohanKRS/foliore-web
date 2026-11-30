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

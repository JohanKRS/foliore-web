// What the statistics page counts, from the library's list and the hours spent
// reading (GET stats). Plain functions with no imports, so that the tests run
// them in Node: days are the browser's own, as Date sees them.

export const DAY_MS = 86_400_000;
const HOUR_MS = 3_600_000;
// From here on a book read this far is at its end (books.js, Reading::FINISHED).
const FINISHED = 0.995;

// The same reading states as books.js and the library's filters.
const finished = (book) => Boolean(book.reading && book.reading.finishedAt);
const abandoned = (book) => Boolean(book.reading && book.reading.abandonedAt);
const reread = (book) => finished(book) && book.reading.lastReadAt > book.reading.finishedAt && !(book.reading.fraction >= FINISHED);
const beingRead = (book) => Boolean(book.reading && book.reading.lastReadAt && !(book.reading.fraction >= FINISHED)
  && (!finished(book) || reread(book)) && !abandoned(book));

const pad = (value) => String(value).padStart(2, '0');

/** The browser's day of a time, as "2026-12-04". */
export function dayKey(ms) {
  const date = new Date(ms);
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** Midnight of the day, n days later (n may be negative): the calendar's days, whatever the clock changes. */
export function shiftDay(ms, n) {
  const date = new Date(ms);
  date.setHours(0, 0, 0, 0);
  date.setDate(date.getDate() + n);
  return date.getTime();
}

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').toLocaleLowerCase().trim().replace(/\s+/g, ' ');

/** The year a book was published, or null. */
export function publishedYear(book) {
  const match = /^(-?\d{1,4})/.exec(String(book.publishedDate || '').trim());
  return match ? Number(match[1]) : null;
}

/**
 * When the reading of a book read ended: the reader reached its end, or it was
 * marked read while being read here. A book marked read that was read
 * elsewhere or long ago has no such time (it counts as read, at no known date).
 */
export function finishedOn(book) {
  if (!finished(book) || !(book.reading.readOn > 0)) return null;
  return book.reading.readOn;
}

/**
 * When a book abandoned was left: the last time it was read here (none for a
 * book never opened here).
 */
export function leftOn(book) {
  if (!abandoned(book) || !(book.reading.lastReadAt > 0)) return null;
  return book.reading.lastReadAt;
}

/** Counts by key, largest first, then by name. @return list<{ key, label, count, books }> */
function ranked(groups, locale) {
  const collator = new Intl.Collator(locale);
  return [...groups.values()].sort((a, b) => b.count - a.count || collator.compare(a.label, b.label));
}

/**
 * Everything the page shows. time is GET stats' rows ([epoch hour, book id, seconds]),
 * now the current time, locale the interface language (for sorting names).
 */
export function libraryStats(books, time = [], now = Date.now(), locale = 'en') {
  const list = books || [];
  const byId = new Map(list.map((book) => [book.id, book]));

  // Authors, each book counting for each of its authors.
  const authors = new Map();
  for (const book of list) {
    const seen = new Set();
    for (const name of book.authors || []) {
      const label = String(name || '').trim();
      const key = fold(label);
      if (!key || seen.has(key)) continue;
      seen.add(key);
      const entry = authors.get(key) || { key, label, count: 0, read: 0, books: [] };
      entry.count += 1;
      if (finished(book)) entry.read += 1;
      entry.books.push(book);
      authors.set(key, entry);
    }
  }

  // Series, their books by volume.
  const series = new Map();
  for (const book of list) {
    const label = String(book.seriesName || '').trim().replace(/\s+/g, ' ');
    if (!label) continue;
    const key = fold(label);
    const entry = series.get(key) || { key, label, count: 0, read: 0, reading: 0, books: [] };
    entry.count += 1;
    if (finished(book) && !reread(book)) entry.read += 1;
    else if (beingRead(book)) entry.reading += 1;
    entry.books.push(book);
    series.set(key, entry);
  }
  const volume = (book) => (book.seriesIndex === null || book.seriesIndex === undefined || book.seriesIndex === '' ? Infinity : Number(book.seriesIndex));
  for (const entry of series.values()) entry.books.sort((a, b) => volume(a) - volume(b));
  // Being read first, then finished, then not started; the most advanced first.
  const seriesOrder = (entry) => (entry.reading > 0 || (entry.read > 0 && entry.read < entry.count) ? 0 : entry.read === entry.count ? 1 : 2);
  const collator = new Intl.Collator(locale);
  const seriesList = [...series.values()].sort((a, b) => seriesOrder(a) - seriesOrder(b)
    || (b.read / b.count) - (a.read / a.count) || collator.compare(a.label, b.label));

  // Languages and tags.
  const languages = new Map();
  const tags = new Map();
  for (const book of list) {
    const code = String(book.language || '').trim();
    if (code) {
      const key = code.toLowerCase();
      const entry = languages.get(key) || { key, label: code, count: 0 };
      entry.count += 1;
      languages.set(key, entry);
    }
    const seen = new Set();
    for (const tag of book.tags || []) {
      const label = String(tag || '').trim();
      const key = fold(label);
      if (!key || seen.has(key)) continue;
      seen.add(key);
      const entry = tags.get(key) || { key, label, count: 0 };
      entry.count += 1;
      tags.set(key, entry);
    }
  }

  // Books read to their end, by year and month.
  const finishedBooks = list.filter(finished);
  const dated = finishedBooks
    .map((book) => ({ book, at: finishedOn(book) }))
    .filter((entry) => entry.at !== null)
    .sort((a, b) => a.at - b.at);
  const years = new Map();
  for (const entry of dated) {
    const date = new Date(entry.at);
    const year = date.getFullYear();
    if (!years.has(year)) years.set(year, Array.from({ length: 12 }, () => []));
    years.get(year)[date.getMonth()].push(entry);
  }

  // Books abandoned, the last left first, and by the year and month they were left (when that is known).
  const abandonedBooks = list.filter(abandoned)
    .sort((a, b) => (b.reading.lastReadAt || 0) - (a.reading.lastReadAt || 0) || b.reading.abandonedAt - a.reading.abandonedAt);
  const left = new Map();
  for (const book of abandonedBooks) {
    const at = leftOn(book);
    if (at === null) continue;
    const date = new Date(at);
    const year = date.getFullYear();
    if (!left.has(year)) left.set(year, Array.from({ length: 12 }, () => []));
    left.get(year)[date.getMonth()].push({ book, at });
  }
  for (const months of left.values()) for (const month of months) month.sort((a, b) => a.at - b.at);

  // The hours read, by day, by hour of the day and by book.
  const days = new Map();
  const hours = Array.from({ length: 24 }, () => 0);
  const weekdays = Array.from({ length: 7 }, () => 0);
  const perBook = new Map();
  let total = 0;
  const lastWeekFrom = shiftDay(now, -6);
  let lastWeek = 0;
  for (const [hour, bookId, seconds] of time || []) {
    if (!(seconds > 0)) continue;
    const at = hour * HOUR_MS;
    const key = dayKey(at);
    const day = days.get(key) || { seconds: 0, books: new Map() };
    day.seconds += seconds;
    day.books.set(bookId, (day.books.get(bookId) || 0) + seconds);
    days.set(key, day);
    hours[new Date(at).getHours()] += seconds;
    weekdays[new Date(at).getDay()] += seconds;
    const book = perBook.get(bookId) || { seconds: 0, first: at, last: at };
    book.seconds += seconds;
    book.first = Math.min(book.first, at);
    book.last = Math.max(book.last, at);
    perBook.set(bookId, book);
    total += seconds;
    if (at >= lastWeekFrom && at <= now) lastWeek += seconds;
  }
  // Days known to have had reading from before the time was counted: a book opened or read to its end.
  const readDays = new Set(days.keys());
  for (const book of list) {
    if (book.reading && book.reading.lastReadAt > 0) readDays.add(dayKey(book.reading.lastReadAt));
    const end = finishedOn(book);
    if (end !== null) readDays.add(dayKey(end));
  }

  // Streaks of days with reading: the current one may wait for today.
  let current = 0;
  let cursor = readDays.has(dayKey(now)) ? now : shiftDay(now, -1);
  while (readDays.has(dayKey(cursor))) {
    current += 1;
    cursor = shiftDay(cursor, -1);
  }
  let longest = 0;
  let longestEnd = null;
  const sortedDays = [...readDays].sort();
  let run = 0;
  let previous = null;
  for (const key of sortedDays) {
    const at = new Date(`${key}T12:00:00`).getTime();
    run = previous !== null && dayKey(shiftDay(previous, 1)) === key ? run + 1 : 1;
    previous = at;
    if (run > longest) {
      longest = run;
      longestEnd = key;
    }
  }

  // How long the books read to their end took, from the first hour counted to the end.
  const spans = [];
  for (const { book, at } of dated) {
    const counted = perBook.get(book.id);
    if (!counted || counted.first > at) continue;
    spans.push(Math.max(1, Math.round((shiftDay(at, 0) - shiftDay(counted.first, 0)) / DAY_MS) + 1));
  }
  const thisYear = new Date(now).getFullYear();
  let yearSeconds = 0;
  for (const [hour, , seconds] of time || []) {
    if (seconds > 0 && new Date(hour * HOUR_MS).getFullYear() === thisYear) yearSeconds += seconds;
  }

  const rated = list.filter((book) => Number.isInteger(book.rating) && book.rating >= 1 && book.rating <= 5);
  const ratingCounts = [0, 0, 0, 0, 0];
  for (const book of rated) ratingCounts[book.rating - 1] += 1;

  const years_ = list.map((book) => ({ book, year: publishedYear(book) })).filter((entry) => entry.year !== null);

  return {
    total: list.length,
    finished: finishedBooks.length,
    undated: finishedBooks.length - dated.length,
    reading: list.filter(beingRead).sort((a, b) => b.reading.lastReadAt - a.reading.lastReadAt),
    abandoned: abandonedBooks,
    authors: ranked(authors, locale),
    series: seriesList,
    languages: ranked(languages, locale),
    tags: ranked(tags, locale),
    published: years_.sort((a, b) => a.year - b.year),
    years,
    left,
    time: {
      total,
      lastWeek,
      year: yearSeconds,
      days,
      readDays,
      hours,
      weekdays,
      perBook,
      current,
      longest,
      longestEnd,
      averageDays: spans.length ? spans.reduce((sum, value) => sum + value, 0) / spans.length : null,
    },
    ratings: {
      count: rated.length,
      average: rated.length ? rated.reduce((sum, book) => sum + book.rating, 0) / rated.length : null,
      counts: ratingCounts,
      best: rated.filter((book) => book.rating === 5),
    },
    byId,
  };
}

/** The books in their decades, oldest first: each decade's first year (start), its books and their years. */
function decades(entries) {
  const list = [];
  entries.forEach((entry, index) => {
    const start = Math.floor(entry.year / 10) * 10;
    let decade = list[list.length - 1];
    if (!decade || decade.start !== start) list.push((decade = { start, entries: [], years: [] }));
    decade.entries.push({ ...entry, index });
    if (decade.years[decade.years.length - 1] !== entry.year) decade.years.push(entry.year);
  });
  return list;
}

/**
 * The years of publication across a wide screen, decade by decade: a column for each year with books, the
 * decades side by side (each with room for a few columns at least, its name under its middle), a mark between
 * two decades in a row (seps) and a break where decades without books were left out (breaks); the decades
 * without books take no room, however many. Where things fall runs from 0 to 1; room is the columns' count.
 */
export function decadeScale(entries, { least = 3, breakRoom = 3 } = {}) {
  const list = decades(entries);
  const columns = new Map();
  const labels = [];
  const seps = [];
  const breaks = [];
  let room = 0;
  list.forEach((decade, i) => {
    if (i > 0 && decade.start - list[i - 1].start > 10) {
      breaks.push(room + breakRoom / 2);
      room += breakRoom;
    } else if (i > 0) {
      seps.push(room);
    }
    const width = Math.max(least, decade.years.length);
    const pad = (width - decade.years.length) / 2;
    decade.years.forEach((year, k) => columns.set(year, room + pad + k + 0.5));
    labels.push({ year: decade.start, at: room + width / 2 });
    room += width;
  });
  return {
    room,
    position: (year) => columns.get(year) / room,
    labels: labels.map((label) => ({ year: label.year, at: label.at / room })),
    seps: seps.map((at) => at / room),
    breaks: breaks.map((at) => at / room),
  };
}

/**
 * The years of publication down a phone's screen, as decadeScale has them across: a row for each year with
 * books (year), with its books, oldest first, and their place in the list (index), in their decades (decade,
 * named on its middle row: label); sep marks the first row of a decade that follows the one before it, and
 * a row with gap set stands where decades without books were left out.
 */
export function decadeRows(entries) {
  const rows = [];
  decades(entries).forEach((decade, i, list) => {
    const gap = i > 0 && decade.start - list[i - 1].start > 10;
    if (gap) rows.push({ gap: true, entries: [] });
    const middle = Math.floor((decade.years.length - 1) / 2);
    decade.years.forEach((year, k) => rows.push({
      year,
      decade: decade.start,
      label: k === middle,
      sep: k === 0 && i > 0 && !gap,
      entries: decade.entries.filter((entry) => entry.year === year),
    }));
  });
  return rows;
}

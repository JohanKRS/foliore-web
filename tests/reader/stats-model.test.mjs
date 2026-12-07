// What the statistics page counts (assets/js/stats-model.js), from the library's list and the
// hours read: the days are the browser's own, here São Paulo's.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

process.env.TZ = 'America/Sao_Paulo';
const source = readFileSync(new URL('../../assets/js/stats-model.js', import.meta.url), 'utf8');
const { libraryStats, publishedYear, dayKey, shiftDay, finishedOn, leftOn, decadeRows, decadeScale } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

const at = (year, month, day, hour = 12, minute = 0) => new Date(year, month - 1, day, hour, minute).getTime();
const hour = (ms) => Math.floor(ms / 3_600_000);

const books = [
  { id: 'a', title: 'A', authors: ['José Saramago'], language: 'pt', tags: ['Ficção'], publishedDate: '1995-01-01', rating: 5,
    reading: { fraction: 1, lastReadAt: at(2026, 11, 20, 21), finishedAt: at(2026, 11, 20, 21, 10), readOn: at(2026, 11, 20, 21, 10) } },
  { id: 'b', title: 'B', authors: ['jose saramago ', 'José Saramago'], language: 'PT', tags: ['ficção', 'Clássico'], publishedDate: '  1982', rating: 4,
    reading: { fraction: 0.4, lastReadAt: at(2026, 12, 3, 22), finishedAt: null } },
  // Marked read, read elsewhere: read, at no known date, though it was once opened here.
  { id: 'c', title: 'C', authors: ['Ursula K. Le Guin'], language: 'en', seriesName: 'Terramar', seriesIndex: 2,
    reading: { fraction: 1, lastReadAt: at(2026, 5, 2), finishedAt: at(2026, 6, 1), readOn: null } },
  { id: 'd', title: 'D', authors: ['Ursula K. Le Guin'], seriesName: ' Terramar ', seriesIndex: 1, reading: null },
  { id: 'e', title: 'E', authors: [], seriesName: 'terramar', seriesIndex: null, reading: null },
  // Read before, being read again.
  { id: 'f', title: 'F', authors: ['Ana'], rating: 6, publishedDate: 'sem data',
    reading: { fraction: 0.2, lastReadAt: at(2026, 12, 4, 10), finishedAt: at(2025, 1, 10), readOn: at(2025, 1, 10) } },
  { id: 'g', title: 'G', authors: ['Frank Herbert'], seriesName: 'Duna', seriesIndex: 1, rating: 5,
    reading: { fraction: 1, lastReadAt: at(2026, 3, 5, 20), finishedAt: at(2026, 3, 5, 20), readOn: at(2026, 3, 5, 20) } },
];

const time = [
  [hour(at(2025, 12, 31, 23)), 'f', 500],
  [hour(at(2026, 11, 1, 15)), 'a', 900],
  [hour(at(2026, 11, 20, 21)), 'a', 1200],
  [hour(at(2026, 12, 2, 7)), 'b', 300],
  [hour(at(2026, 12, 3, 22)), 'b', 1800],
  [hour(at(2026, 12, 3, 23)), 'b', 600],
  [hour(at(2026, 12, 4, 10)), 'f', 1200],
  [hour(at(2026, 12, 4, 11)), 'gone', 0],
];
const now = at(2026, 12, 4, 14, 30);

test('the books read, being read, and when they were read to their end', () => {
  const stats = libraryStats(books, time, now, 'pt-BR');
  assert.equal(stats.total, 7);
  assert.equal(stats.finished, 4);
  assert.equal(stats.undated, 1, 'c counts as read, at no known date');
  assert.equal(finishedOn(books[2]), null);
  assert.deepEqual(stats.reading.map((book) => book.id), ['f', 'b'], 'the last one opened first');
  assert.deepEqual([...stats.years.keys()], [2025, 2026]);
  assert.deepEqual(stats.years.get(2026).map((month) => month.map((entry) => entry.book.id)),
    [[], [], ['g'], [], [], [], [], [], [], [], ['a'], []]);
  assert.deepEqual(stats.years.get(2025)[0].map((entry) => entry.book.id), ['f']);
});

test('books abandoned: out of those being read, by the month they were left', () => {
  const left = [
    ...books,
    // Started here, then left.
    { id: 'h', title: 'H', authors: ['Ana'], reading: { fraction: 0.18, lastReadAt: at(2026, 3, 9, 21), finishedAt: null, abandonedAt: at(2026, 4, 1) } },
    { id: 'i', title: 'I', authors: [], reading: { fraction: 0.3, lastReadAt: at(2026, 11, 2), finishedAt: null, abandonedAt: at(2026, 11, 3) } },
    // Left elsewhere, never opened here: no month.
    { id: 'j', title: 'J', authors: [], reading: { fraction: 0, lastReadAt: 0, finishedAt: null, abandonedAt: at(2026, 12, 1) } },
  ];
  const stats = libraryStats(left, time, now, 'pt-BR');
  assert.equal(stats.finished, 4, 'not read');
  assert.deepEqual(stats.reading.map((book) => book.id), ['f', 'b'], 'not being read');
  assert.deepEqual(stats.abandoned.map((book) => book.id), ['i', 'h', 'j'], 'the last left first');
  assert.equal(leftOn(left[7]), at(2026, 3, 9, 21));
  assert.equal(leftOn(left[9]), null);
  assert.equal(leftOn(books[1]), null, 'only books abandoned');
  assert.deepEqual([...stats.left.keys()], [2026]);
  assert.deepEqual(stats.left.get(2026).map((month) => month.map((entry) => entry.book.id)),
    [[], [], ['h'], [], [], [], [], [], [], [], ['i'], []]);
  assert.deepEqual(stats.years.get(2026).map((month) => month.map((entry) => entry.book.id)),
    [[], [], ['g'], [], [], [], [], [], [], [], ['a'], []], 'the books read stay as they were');
  assert.deepEqual(libraryStats(books, time, now).abandoned, []);
  assert.equal(libraryStats(books, time, now).left.size, 0);
});

test('authors, series, languages and genres', () => {
  const stats = libraryStats(books, time, now, 'pt-BR');
  assert.deepEqual(stats.authors.map((entry) => [entry.label, entry.count, entry.read]),
    [['José Saramago', 2, 1], ['Ursula K. Le Guin', 2, 1], ['Ana', 1, 1], ['Frank Herbert', 1, 1]],
    'one name however it is written, each book once');
  assert.deepEqual(stats.series.map((entry) => [entry.label, entry.count, entry.read, entry.books.map((book) => book.id)]),
    [['Duna', 1, 1, ['g']], ['Terramar', 3, 1, ['d', 'c', 'e']]], 'the most complete first, its books by volume');
  assert.deepEqual(stats.languages.map((entry) => [entry.key, entry.count]), [['pt', 2], ['en', 1]]);
  assert.deepEqual(stats.tags.map((entry) => [entry.label, entry.count]), [['Ficção', 2], ['Clássico', 1]]);
  assert.deepEqual(stats.published.map((entry) => [entry.book.id, entry.year]), [['b', 1982], ['a', 1995]]);
});

test('series: the largest share read first, then the most books read, then one being read', () => {
  const read = { fraction: 1, lastReadAt: at(2026, 3, 1), finishedAt: at(2026, 3, 1), readOn: at(2026, 3, 1) };
  const open = { fraction: 0.3, lastReadAt: at(2026, 12, 1), finishedAt: null };
  const shelf = [];
  const add = (series, states) => states.forEach((reading, i) => shelf.push({ id: `${series}${i}`, title: `${series}${i}`, authors: [], seriesName: series, seriesIndex: i + 1, reading }));
  add('Half of four', [read, read, null, null]);
  add('All of two', [read, read]);
  add('All of three', [read, read, read]);
  add('Half of two', [read, null]);
  add('Two of three', [read, read, open]);
  add('Begun', [open, null]);
  add('Untouched', [null, null]);
  add('Also untouched', [null]);
  const { series } = libraryStats(shelf, [], now, 'pt-BR');
  assert.deepEqual(series.map((entry) => entry.label),
    ['All of three', 'All of two', 'Two of three', 'Half of four', 'Half of two', 'Begun', 'Also untouched', 'Untouched']);
});

test('the time read: by day, hour and weekday, the week and the year', () => {
  const { time: read } = libraryStats(books, time, now, 'pt-BR');
  assert.equal(read.total, 6500);
  assert.equal(read.year, 6000);
  assert.equal(read.lastWeek, 3900, 'today and the six days before');
  assert.equal(read.days.get('2026-12-03').seconds, 2400);
  assert.equal(read.days.get('2026-12-03').books.get('b'), 2400);
  assert.equal(read.days.has('2026-12-04'), true);
  assert.equal(read.hours[22], 1800);
  assert.equal(read.hours[23], 1100);
  assert.equal(read.weekdays[5], 2400, 'Fridays, the 20th and the 4th');
  assert.equal(read.weekdays.reduce((sum, seconds) => sum + seconds, 0), 6500);
  assert.deepEqual(read.perBook.get('a'), { seconds: 2100, first: hour(at(2026, 11, 1, 15)) * 3_600_000, last: hour(at(2026, 11, 20, 21)) * 3_600_000 });
  // a was first read on 1 November and finished on the 20th; f was finished before its time was counted.
  assert.equal(read.averageDays, 20);
  // Days known from before the time was counted: the last one opened, the one read to its end.
  assert.equal(read.readDays.has('2026-03-05'), true);
  assert.equal(read.readDays.has('2025-01-10'), true);
  assert.equal(read.readDays.has('2026-06-01'), false, 'c was marked read that day, not read');
  assert.equal(read.readDays.has('2026-05-02'), true, 'c was opened that day');
});

test('streaks of days with reading: the current one waits for today', () => {
  assert.equal(libraryStats(books, time, now).time.current, 3);
  assert.equal(libraryStats(books, time, at(2026, 12, 5, 9)).time.current, 3, 'nothing read yet today');
  assert.equal(libraryStats(books, time, at(2026, 12, 6, 9)).time.current, 0);
  const { longest, longestEnd } = libraryStats(books, time, now).time;
  assert.deepEqual([longest, longestEnd], [3, '2026-12-04']);
  assert.deepEqual(libraryStats([], [], now).time, {
    total: 0, lastWeek: 0, year: 0, days: new Map(), readDays: new Set(), hours: Array(24).fill(0), weekdays: Array(7).fill(0),
    perBook: new Map(), current: 0, longest: 0, longestEnd: null, averageDays: null,
  });
});

test('ratings: only the books with one', () => {
  const { ratings } = libraryStats(books, time, now);
  assert.equal(ratings.count, 3, 'a 6 is no rating');
  assert.equal(ratings.average, 14 / 3);
  assert.deepEqual(ratings.counts, [0, 0, 0, 1, 2]);
  assert.deepEqual(ratings.best.map((book) => book.id), ['a', 'g']);
  assert.equal(libraryStats([books[3]], [], now).ratings.average, null);
});

test('the year published, and the calendar days whatever the clock changes', () => {
  assert.equal(publishedYear({ publishedDate: '2001-09' }), 2001);
  assert.equal(publishedYear({ publishedDate: '-0400' }), -400);
  assert.equal(publishedYear({ publishedDate: '' }), null);
  assert.equal(publishedYear({}), null);
  process.env.TZ = 'America/New_York';
  try {
    // Clocks went forward on 8 March 2026 there: that day has 23 hours.
    assert.equal(shiftDay(new Date(2026, 2, 7, 23, 30).getTime(), 1), new Date(2026, 2, 8).getTime());
    assert.equal(shiftDay(new Date(2026, 2, 9, 0, 30).getTime(), -1), new Date(2026, 2, 8).getTime());
    assert.equal(dayKey(shiftDay(new Date(2026, 2, 8, 12).getTime(), 1)), '2026-03-09');
  } finally {
    process.env.TZ = 'America/Sao_Paulo';
  }
});

test('the years of publication across a wide screen: the years with books side by side, in their decades', () => {
  const entries = (years) => years.map((year, i) => ({ year, book: { id: String(i) } }));

  // One old book: the decades without books take no room, a break where they were.
  const scale = decadeScale(entries([1864, 1935, 1939, 1953, 1953, 1958, 1961, 2026]));
  // 1860s (3, at least), break (3), 1930s (3), break (3), 1950s (3), 1960s (3), break (3), 2020s (3).
  assert.equal(scale.room, 24);
  assert.equal(scale.position(1864), 1.5 / 24);
  assert.equal(scale.position(1935), 7 / 24);
  assert.equal(scale.position(1939), 8 / 24);
  assert.equal(scale.position(1953), 13 / 24);
  assert.equal(scale.position(1958), 14 / 24);
  assert.deepEqual(scale.labels.map((label) => label.year), [1860, 1930, 1950, 1960, 2020]);
  assert.deepEqual(scale.labels.map((label) => label.at * 24), [1.5, 7.5, 13.5, 16.5, 22.5]);
  assert.deepEqual(scale.seps.map((at) => at * 24), [15]);
  assert.deepEqual(scale.breaks.map((at) => at * 24), [4.5, 10.5, 19.5]);

  // A decade with many years: a column each, nothing in between.
  const busy = decadeScale(entries([2010, 2011, 2012, 2012, 2015, 2019, 2020]));
  assert.equal(busy.room, 8);
  assert.deepEqual([2010, 2011, 2012, 2015, 2019, 2020].map((year) => busy.position(year) * 8), [0.5, 1.5, 2.5, 3.5, 4.5, 6.5]);
  assert.deepEqual(busy.breaks, []);
});

test('the years of publication down a phone: a row for each year with books, in their decades', () => {
  const entries = (years) => years.map((year, i) => ({ year, book: { id: String(i) } }));

  const rows = decadeRows(entries([1864, 1935, 1939, 1953, 1953, 1958, 1961, 1962, 1967, 2026]));
  assert.deepEqual(rows.map((row) => (row.gap ? 'gap' : row.year)), [1864, 'gap', 1935, 1939, 'gap', 1953, 1958, 1961, 1962, 1967, 'gap', 2026]);
  assert.deepEqual(rows.filter((row) => row.label).map((row) => `${row.decade}:${row.year}`), ['1860:1864', '1930:1935', '1950:1953', '1960:1962', '2020:2026']);
  assert.deepEqual(rows.filter((row) => row.sep).map((row) => row.year), [1961]);
  assert.deepEqual(rows[5].entries.map((entry) => entry.index), [3, 4]);
  assert.deepEqual(rows[1].entries, []);
  assert.equal(rows[rows.length - 1].entries[0].index, 9);

  // From antiquity: no room for the centuries between.
  const ancient = decadeRows(entries([-750, 1605, 2020]));
  assert.deepEqual(ancient.map((row) => (row.gap ? 'gap' : row.decade)), [-750, 'gap', 1600, 'gap', 2020]);
});

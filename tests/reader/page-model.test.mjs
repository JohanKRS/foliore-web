// The page among all the book's pages (assets/js/reader/page-model.js), for Progress › Book:
// the chapters' pages added up, the ones not counted yet guessed from their size.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/reader/page-model.js', import.meta.url), 'utf8');
const { bookKey, bookPages, layoutKey } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

test('every chapter counted: the pages before it plus the page in it', () => {
  const counts = [1, 2, 10, 20, 5];
  const sizes = [100, 200, 1000, 2000, 500];
  assert.deepEqual(bookPages(counts, sizes, 3, { page: 4, pages: 20 }), { page: 17, pages: 38, exact: true });
  assert.deepEqual(bookPages(counts, sizes, 0, { page: 1, pages: 1 }), { page: 1, pages: 38, exact: true });
  assert.deepEqual(bookPages(counts, sizes, 4, { page: 5, pages: 5 }), { page: 38, pages: 38, exact: true });
});

test('the chapter being read has the frame\'s own numbers, even when its count differs', () => {
  // A window made narrower: the frame lays the chapter out in 25 pages before the counts catch up.
  const result = bookPages([1, 2, 10, 20, 5], [100, 200, 1000, 2000, 500], 3, { page: 25, pages: 25 });
  assert.deepEqual(result, { page: 38, pages: 43, exact: true });
});

test('chapters not counted yet are guessed at the pages per byte of the ones that are', () => {
  // 18 pages in 1800 bytes: the 2000-byte chapter not counted yet is about 20.
  const result = bookPages([1, 2, 10, null, 5], [100, 200, 1000, 2000, 500], 4, { page: 2, pages: 5 });
  assert.deepEqual(result, { page: 1 + 2 + 10 + 20 + 2, pages: 1 + 2 + 10 + 20 + 5, exact: false });
});

test('nothing counted yet: the chapter open gives the measure', () => {
  const result = bookPages([null, null, null], [1000, 1000, 2000], 1, { page: 3, pages: 10 });
  assert.deepEqual(result, { page: 13, pages: 40, exact: false });
});

test('a chapter just opened, before the frame laid it out: its count and how far into it', () => {
  const result = bookPages([4, 10, 6], [400, 1000, 600], 1, null, 0.5);
  assert.deepEqual(result, { page: 4 + 6, pages: 20, exact: true });
  assert.equal(bookPages([4, 10, 6], [400, 1000, 600], 1, null, 0).page, 5);
  assert.equal(bookPages([4, 10, 6], [400, 1000, 600], 1, null, 1).page, 14);
});

test('a place outside the book has no page', () => {
  assert.equal(bookPages([1, 2], [1, 2], 2, null), null);
  assert.equal(bookPages(null, [1, 2], 0, null), null);
});

test('the layout is named by what sets the text, not by its colours', () => {
  const prefs = { theme: 'paper', font: 'serif', fontSize: 20, lineHeight: 1.6, margin: 24, mode: 'pages', publisherStyles: false, justify: false, adaptIllustrations: true };
  const key = layoutKey(prefs, 800, 600, 2);
  assert.equal(layoutKey({ ...prefs, theme: 'dark', adaptIllustrations: false }, 800, 600, 2), key);
  assert.notEqual(layoutKey({ ...prefs, fontSize: 21 }, 800, 600, 2), key);
  assert.notEqual(layoutKey(prefs, 801, 600, 2), key);
  assert.notEqual(layoutKey({ ...prefs, justify: true }, 800, 600, 2), key);
});

test('a replaced file is another book for the counts', () => {
  const sections = [{ href: 'a.xhtml' }, { href: 'b.xhtml' }];
  assert.equal(bookKey('7', sections, [10, 20]), bookKey('7', sections, [10, 20]));
  assert.notEqual(bookKey('7', sections, [10, 21]), bookKey('7', sections, [10, 20]));
  assert.notEqual(bookKey('8', sections, [10, 20]), bookKey('7', sections, [10, 20]));
});

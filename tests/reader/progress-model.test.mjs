// How far through a book a place is (assets/js/reader/progress-model.js): each section
// weighs as much as its file, so short front matter does not count as chapters.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/reader/progress-model.js', import.meta.url), 'utf8');
const { bookFraction, placeAt, sectionWeights } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

// The reading order of a real Calibre EPUB (Consider Phlebas, 38 sections), by the bytes of each file:
// cover, praise, also by, copyright, epigraph, dedication, contents, prologue, then the chapters, and extras at the end.
const PHLEBAS = [820, 2596, 2135, 2078, 1127, 562, 6503, 6621, 18265, 46939, 37826, 77322, 28526, 106109, 98147,
  13767, 113351, 107677, 24228, 71250, 54116, 18711, 73581, 81536, 105120, 5344, 1159, 4793, 3712, 10717, 7696,
  2649, 708, 1515, 817, 17196, 557, 4736];

test('a few pages into the second chapter is a few percent, not a quarter of the book', () => {
  const weights = sectionWeights(PHLEBAS);
  // Where the old count put it: section 9 of 38, a third of the way in, was 24%.
  assert.equal(Math.floor(((9 + 0.3) / PHLEBAS.length) * 100), 24);
  const fraction = bookFraction(weights, 9, 0.3);
  assert.ok(fraction > 0.04 && fraction < 0.05, String(fraction));
  // The prologue starts once the front matter's few bytes are past.
  assert.ok(bookFraction(weights, 7, 0) < 0.015);
  // The story's last chapter ends near the end, before the appendices and extras.
  const story = bookFraction(weights, 25, 1);
  assert.ok(story > 0.94 && story < 0.96, String(story));
  // The Kindle's app counts the same, to the last bit (foliore-kindle, tests/progress.lua).
  assert.equal(fraction.toPrecision(17), '0.047210800060662875');
});

test('the ends of the book and of each section', () => {
  const weights = sectionWeights([100, 300, 600]);
  assert.equal(bookFraction(weights, 0, 0), 0);
  assert.equal(bookFraction(weights, 0, 1), 0.1);
  assert.equal(bookFraction(weights, 1, 0), 0.1);
  assert.equal(bookFraction(weights, 1, 0.5), 0.25);
  assert.equal(bookFraction(weights, 2, 0), 0.4);
  assert.equal(bookFraction(weights, 2, 1), 1);
  // A progression out of its range stays in the section.
  assert.equal(bookFraction(weights, 1, 2), 0.4);
  assert.equal(bookFraction(weights, 1, -1), 0.1);
  assert.equal(bookFraction(weights, 1, undefined), 0.1);
});

test('a section not in the book has no place', () => {
  const weights = sectionWeights([100, 300]);
  assert.equal(bookFraction(weights, -1, 0), null);
  assert.equal(bookFraction(weights, 2, 0), null);
  assert.equal(bookFraction(weights, 0.5, 0), null);
});

test('without sizes, or with a file missing, every section still has its place', () => {
  // None could be read: each section weighs the same, as before.
  const none = sectionWeights([0, 0, 0, 0]);
  assert.equal(bookFraction(none, 1, 0.5), 0.375);
  assert.equal(bookFraction(none, 3, 1), 1);
  // A file the archive does not have weighs nothing; the others share the book.
  const missing = sectionWeights([100, 0, 100]);
  assert.equal(bookFraction(missing, 1, 0.5), 0.5);
  assert.equal(bookFraction(missing, 2, 1), 1);
  assert.deepEqual(sectionWeights([NaN, -5, 10]).sizes, [0, 0, 10]);
});

test('a fraction of the book falls back on the place it was counted from', () => {
  const weights = sectionWeights(PHLEBAS);
  for (const [section, progression] of [[0, 0], [9, 0.3], [13, 0.75], [24, 0.5], [37, 1]]) {
    const place = placeAt(weights, bookFraction(weights, section, progression));
    assert.equal(place.section, section);
    assert.ok(Math.abs(place.progression - progression) < 1e-9, `${section} ${place.progression}`);
  }
  assert.deepEqual(placeAt(weights, 0), { section: 0, progression: 0 });
  assert.deepEqual(placeAt(weights, 2), { section: 37, progression: 1 });
});

test('a section of no size is never landed in', () => {
  const weights = sectionWeights([100, 0, 100]);
  assert.deepEqual(placeAt(weights, 0.5), { section: 2, progression: 0 });
  assert.equal(placeAt(sectionWeights([]), 0.5), null);
});

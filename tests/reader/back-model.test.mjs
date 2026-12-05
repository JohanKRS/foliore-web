// Where Back goes in the installed app (assets/js/back-model.js): which screen an address shows,
// and what a move to a screen becomes given the screens behind.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/back-model.js', import.meta.url), 'utf8');
const { LIBRARY, backPlan, layerPlan, layersClosed, screenOf } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

const base = 'https://books.example/foliore/index.php#/book/a';

test('the screen an address shows', () => {
  assert.equal(screenOf('https://books.example/foliore/index.php', base), LIBRARY);
  assert.equal(screenOf('https://books.example/foliore/', base), LIBRARY);
  assert.equal(screenOf('./#/', base), LIBRARY);
  assert.equal(screenOf('#/library', base), LIBRARY);
  assert.equal(screenOf('#/book/a%20b', base), '#/book/a b');
  assert.equal(screenOf('./#/book/a', base), '#/book/a');
  assert.equal(screenOf('index.php?read=a', base), 'read:a');
  assert.equal(screenOf('index.php?read=a&chat=1', base), 'read:a');
  assert.equal(screenOf('#/series/Duna', base), '#/series/Duna');
  assert.equal(screenOf('#/settings/kindle', base), '#/settings/kindle');
  // Not a screen of this Foliore.
  assert.equal(screenOf('https://other.example/foliore/', base), null);
  assert.equal(screenOf('https://books.example/other/', base), null);
  assert.equal(screenOf('index.php?api=books', base), null);
  assert.equal(screenOf('index.php?share=x', base), null);
  assert.equal(screenOf(null, base), null);
});

test('the library goes back to the first library behind, however far', () => {
  assert.deepEqual(backPlan([LIBRARY, '#/book/a'], 1, LIBRARY), { to: 0 });
  assert.deepEqual(backPlan([LIBRARY, '#/stats', '#/book/a', '#/settings'], 3, LIBRARY), { to: 0 });
  // A window's entry on the library (same address) is not the first one.
  assert.deepEqual(backPlan([LIBRARY, LIBRARY, '#/book/a'], 2, LIBRARY), { to: 0 });
  // Forward entries do not count.
  assert.deepEqual(backPlan([LIBRARY, '#/book/a', LIBRARY], 1, LIBRARY), { to: 0 });
  // No library behind (an app opened on a book): added as usual.
  assert.equal(backPlan(['#/book/a'], 0, LIBRARY), null);
  assert.equal(backPlan(['#/book/a', '#/settings'], 1, LIBRARY), null);
});

test('the screen just behind is gone back to', () => {
  assert.deepEqual(backPlan([LIBRARY, '#/stats', '#/book/a'], 2, '#/stats'), { to: 1 });
  assert.deepEqual(backPlan([LIBRARY, '#/series/Duna', '#/book/a'], 2, '#/series/Duna'), { to: 1 });
  assert.deepEqual(backPlan([LIBRARY, '#/book/a', 'read:a'], 2, '#/book/a'), { to: 1 });
  // Further behind, it is added: the way there is part of the way back.
  assert.equal(backPlan([LIBRARY, '#/stats', '#/book/a', '#/covers/a'], 3, '#/stats'), null);
  // An unknown entry behind is not matched.
  assert.equal(backPlan([LIBRARY, null, '#/book/a'], 2, '#/stats'), null);
});

test('the reader\'s way to a book it was not opened from takes its place', () => {
  assert.equal(backPlan([LIBRARY, 'read:a'], 1, '#/book/a'), 'replace');
  assert.equal(backPlan([LIBRARY, '#/conversations', 'read:a'], 2, '#/book/a'), 'replace');
});

test('new screens are added as a browser does', () => {
  assert.equal(backPlan([LIBRARY], 0, '#/book/a'), null);
  assert.equal(backPlan([LIBRARY, '#/book/a'], 1, '#/settings'), null);
  assert.equal(backPlan([LIBRARY, '#/book/a'], 1, 'read:a'), null);
  assert.equal(backPlan([LIBRARY, 'read:a'], 1, 'read:b'), null);
  assert.equal(backPlan([LIBRARY], 0, null), null);
});

test('Back closes the layers its entry does not have open', () => {
  assert.deepEqual(layersClosed([], ['search']), ['search']);
  assert.deepEqual(layersClosed(['search'], ['search', 'select']), ['select']);
  assert.deepEqual(layersClosed(['search', 'select'], ['search', 'select']), []);
  assert.deepEqual(layersClosed(['search'], []), []);
});

test('a layer opened gets an entry of its own', () => {
  assert.deepEqual(layerPlan([], ['search']), { replace: null, push: [['search']] });
  assert.deepEqual(layerPlan(['search'], ['search', 'select']), { replace: null, push: [['search', 'select']] });
  // Open as the screen opens (the search kept from before a book): one entry each, in their order.
  assert.deepEqual(layerPlan([], ['search', 'select']), { replace: null, push: [['search'], ['search', 'select']] });
  assert.deepEqual(layerPlan(['search'], ['search']), { replace: null, push: [] });
  assert.deepEqual(layerPlan([], []), { replace: null, push: [] });
});

test('a layer closed on the screen takes its entry out', () => {
  assert.equal(layerPlan(['search'], []), 'back');
  assert.equal(layerPlan(['search', 'select'], ['search']), 'back');
  // Back to an entry left from a search closed since: skipped.
  assert.equal(layerPlan(['search'], ['select']), 'back');
  // Closed under another layer: the entry forgets it (the one behind is skipped when Back gets there).
  assert.deepEqual(layerPlan(['search', 'select'], ['select']), { replace: ['select'], push: [] });
  // No entry behind to go back to: replaced.
  assert.deepEqual(layerPlan(['search'], [], false), { replace: [], push: [] });
  assert.deepEqual(layerPlan(['search'], ['select'], false), { replace: [], push: [['select']] });
});

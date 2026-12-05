// The reader's full screen on Android (assets/js/fullscreen-model.js): how long a page keeps its size while
// Android's bars go and come back.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/fullscreen-model.js', import.meta.url), 'utf8');
const { keepHeld } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

// A phone held upright: 412 × 839 with the status and navigation bars, 412 × 915 without them.
const held = { width: 412, height: 700, windowWidth: 412, windowHeight: 839 };

test('nothing held, nothing kept', () => {
  assert.equal(keepHeld(null, 412, 915, true), false);
});

test('in the full screen the page keeps its size, from the request until Android has hidden its bars', () => {
  assert.equal(keepHeld(held, 412, 839, true), true);
  assert.equal(keepHeld(held, 412, 863, true), true);
  assert.equal(keepHeld(held, 412, 915, true), true);
});

test('out of the full screen it keeps its size until the window is back to the size it had', () => {
  assert.equal(keepHeld(held, 412, 915, false), true);
  assert.equal(keepHeld(held, 412, 891, false), true);
  assert.equal(keepHeld(held, 412, 839, false), false);
  assert.equal(keepHeld(held, 412, 839.5, false), false);
});

test('a window smaller than when held lays the page out again', () => {
  assert.equal(keepHeld(held, 412, 600, true), false);
  assert.equal(keepHeld(held, 412, 600, false), false);
  assert.equal(keepHeld(held, 380, 915, true), false);
});

test('a turned screen lays the page out again, in the full screen or out of it', () => {
  assert.equal(keepHeld(held, 915, 412, true), false);
  assert.equal(keepHeld(held, 839, 412, false), false);
});

test('a tablet on its side keeps its page while the bars go', () => {
  const side = { width: 1280, height: 640, windowWidth: 1280, windowHeight: 752 };
  assert.equal(keepHeld(side, 1280, 800, true), true);
  assert.equal(keepHeld(side, 1280, 800, false), true);
  assert.equal(keepHeld(side, 1280, 752, false), false);
});

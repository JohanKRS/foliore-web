// The ends of a page pulled by a finger (assets/js/overscroll-model.js): how far it stretches, the refresh
// circle, and which pull a finger's moves make.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/overscroll-model.js', import.meta.url), 'utf8');
const model = await import(`data:text/javascript,${encodeURIComponent(source)}`);
const {
  ABSORB_MOST, ABSORB_RELAX, ABSORB_RISE, REFRESH_MOST, REFRESH_PLACE, REFRESH_PULL, STRETCH_MOST,
  absorbAt, absorbFrames, absorbOf, nextPull, refreshProgress, stretchOf, travelOf,
} = model;

/** The pull after a finger's moves (dy each), from none. */
function pullAfter(moves, place = {}) {
  let pull = null;
  for (const dy of moves) pull = nextPull(pull, { atTop: false, atBottom: false, fromTop: false, ...place, dy });
  return pull;
}

test('a pull stretches more the further it goes, never past the most', () => {
  assert.equal(stretchOf(0), 0);
  assert.equal(stretchOf(-20), 0);
  assert.ok(stretchOf(40) > 0);
  assert.ok(stretchOf(200) > stretchOf(100));
  assert.ok(stretchOf(5000) <= STRETCH_MOST);
  assert.ok(stretchOf(5000) > STRETCH_MOST * 0.99);
});

test('the refresh circle comes down at half the finger, then slows', () => {
  assert.equal(travelOf(0), 0);
  assert.equal(travelOf(REFRESH_PULL / 2), REFRESH_PLACE / 2);
  assert.equal(travelOf(REFRESH_PULL), REFRESH_PLACE);
  assert.ok(travelOf(REFRESH_PULL + 40) > REFRESH_PLACE);
  assert.ok(travelOf(REFRESH_PULL + 40) - REFRESH_PLACE < 20);
  assert.ok(travelOf(10000) <= REFRESH_MOST);
});

test('a reload is armed once the finger has gone far enough', () => {
  assert.equal(refreshProgress(0), 0);
  assert.equal(refreshProgress(REFRESH_PULL / 4), 0.25);
  assert.equal(refreshProgress(REFRESH_PULL - 1) < 1, true);
  assert.equal(refreshProgress(REFRESH_PULL), 1);
  assert.equal(refreshProgress(REFRESH_PULL * 3), 1);
});

test('a page flung into an end goes on into the stretch at its own speed, a slow one just stops', () => {
  const reach = 400;
  assert.equal(absorbOf(0, reach), null);
  assert.equal(absorbOf(0.2, reach), null);
  assert.equal(absorbOf(1, 0), null);
  const slow = absorbOf(0.5, reach);
  const fast = absorbOf(3, reach);
  assert.deepEqual(absorbOf(-3, reach), fast);
  // At first the page at reach moves at the speed it came with.
  assert.ok(Math.abs((absorbAt(fast, 0.01) * reach) / 0.01 - 3) < 0.01);
  assert.ok(Math.abs((absorbAt(slow, 0.01) * reach) / 0.01 - 0.5) < 0.01);
  // It slows down to its top, never past the most; faster, it tops sooner and higher.
  assert.ok(fast.peak <= ABSORB_MOST + 1e-9);
  assert.ok(fast.peak >= slow.peak);
  assert.ok(fast.rise < slow.rise);
  assert.ok(slow.rise <= ABSORB_RISE);
  assert.ok(Math.abs(absorbAt(fast, fast.rise) - fast.peak) < 1e-9);
  assert.ok(absorbAt(fast, fast.rise / 2) < fast.peak);
  assert.ok(fast.relax >= ABSORB_RELAX);
});

test('the stretch\'s keyframes go up to the top and back to nothing', () => {
  const motion = absorbOf(2, 400);
  const frames = absorbFrames(motion);
  assert.equal(frames[0].offset, 0);
  assert.equal(frames[0].amount, 0);
  assert.equal(frames.at(-1).offset, 1);
  assert.equal(frames.at(-1).amount, 0);
  const top = frames.at(-2);
  assert.equal(top.amount, motion.peak);
  assert.ok(Math.abs(top.offset - motion.rise / (motion.rise + motion.relax)) < 1e-9);
  for (let i = 1; i < frames.length - 1; i++) {
    assert.ok(frames[i].offset > frames[i - 1].offset);
    assert.ok(frames[i].amount > frames[i - 1].amount);
  }
});

test('in the middle of the page a finger only scrolls it', () => {
  assert.equal(pullAfter([10, 20, -15]), null);
});

test('down at the top: the reload circle when the finger found the page there, a stretch otherwise', () => {
  assert.deepEqual(pullAfter([12, 30], { atTop: true, fromTop: true }), { mode: 'refresh', amount: 42 });
  assert.deepEqual(pullAfter([12, 30], { atTop: true }), { mode: 'top', amount: 42 });
});

test('up at the end the page stretches up', () => {
  assert.deepEqual(pullAfter([-12, -30], { atBottom: true }), { mode: 'bottom', amount: -42 });
  // Up at the top and down at the end the page just scrolls.
  assert.equal(pullAfter([-12], { atTop: true, fromTop: true }), null);
  assert.equal(pullAfter([12], { atBottom: true }), null);
});

test('back the other way the pull eases, and ends where it began', () => {
  let pull = pullAfter([50], { atTop: true, fromTop: true });
  pull = nextPull(pull, { dy: -20, atTop: true, atBottom: false, fromTop: true });
  assert.deepEqual(pull, { mode: 'refresh', amount: 30 });
  assert.equal(nextPull(pull, { dy: -30, atTop: true, atBottom: false, fromTop: true }), null);
  let end = pullAfter([-50], { atBottom: true });
  end = nextPull(end, { dy: 50, atTop: false, atBottom: false, fromTop: false });
  assert.equal(end, null);
});

test('a stretch at the top grows only while the page is at its top', () => {
  let pull = pullAfter([40], { atTop: true });
  // The finger went up, the page scrolled a little; back down, the page comes back first.
  pull = nextPull(pull, { dy: -10, atTop: false, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 30 });
  pull = nextPull(pull, { dy: 10, atTop: false, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 30 });
  pull = nextPull(pull, { dy: 10, atTop: true, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 40 });
});

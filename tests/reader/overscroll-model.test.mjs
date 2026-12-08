// The ends of a page pulled by a finger (assets/js/overscroll-model.js): rubber-band pull, critically
// damped fling and release springs, the refresh circle, and which pull a finger's moves make.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/overscroll-model.js', import.meta.url), 'utf8');
const model = await import(`data:text/javascript,${encodeURIComponent(source)}`);
const {
  ABSORB_FROM, ABSORB_RISE, ABSORB_RISE_FAST, PULL_COEFF, REFRESH_MOST, REFRESH_PLACE, REFRESH_PULL,
  RELEASE_RISE, SETTLE_EPSILON, SPEED_SPAN, absorbLimit, absorbOf, nextPull, pullFromOffset, pullLimit,
  refreshProgress, releaseOf, rubberBand, rubberBandSlope, speedUntil, springAt, springFrames, travelOf,
} = model;

/** The pull after a finger's moves (dy each), from none. */
function pullAfter(moves, place = {}) {
  let pull = null;
  for (const dy of moves) pull = nextPull(pull, { atTop: false, atBottom: false, fromTop: false, ...place, dy });
  return pull;
}

// A phone's viewport height, in pixels.
const PHONE = 832;

test('a finger pull follows rubber-band resistance, never past its limit, and inverts cleanly', () => {
  const limit = pullLimit(PHONE);
  assert.ok(limit >= 110 && limit <= 180);
  assert.equal(rubberBand(0, limit), 0);
  assert.equal(rubberBand(-20, limit), 0);
  assert.equal(rubberBand(100, 0), 0);
  // Starts at PULL_COEFF of the finger's pace, then tightens smoothly.
  assert.ok(Math.abs(rubberBand(0.01, limit) / 0.01 - PULL_COEFF) < 0.001);
  assert.ok(Math.abs(rubberBandSlope(0, limit) - PULL_COEFF) < 1e-9);
  assert.ok(rubberBandSlope(200, limit) < rubberBandSlope(50, limit));
  assert.ok(rubberBand(200, limit) > rubberBand(100, limit));
  assert.ok(rubberBand(10000, limit) < limit);
  assert.ok(rubberBand(10000, limit) > limit * 0.95);
  // Exact inverse for catching an ongoing bounce without jumping.
  for (const offset of [5, 25, 60, 110]) {
    const pull = pullFromOffset(offset, limit);
    assert.ok(Math.abs(rubberBand(pull, limit) - offset) < 1e-9);
  }
  assert.equal(pullFromOffset(0, limit), 0);
  // Slope matches finite difference of rubberBand.
  const eps = 1e-4;
  const approx = (rubberBand(80 + eps, limit) - rubberBand(80 - eps, limit)) / (2 * eps);
  assert.ok(Math.abs(rubberBandSlope(80, limit) - approx) < 1e-6);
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

test('a page flung into an end enters a critically damped spring at its own speed, a very slow one stops', () => {
  assert.equal(absorbOf(0, PHONE), null);
  assert.equal(absorbOf(ABSORB_FROM * 0.5, PHONE), null);
  assert.equal(absorbOf(1, 0), null);
  const slow = absorbOf(0.5, PHONE);
  const fast = absorbOf(2.5, PHONE);
  assert.deepEqual(absorbOf(-2.5, PHONE), fast);
  assert.equal(slow.offset, 0);
  assert.equal(fast.offset, 0);
  // At impact (t = 0), the whole page continues moving at the exact incoming scroll speed.
  assert.ok(Math.abs(springAt(slow, 0.01) / 0.01 - 0.5) < 0.01);
  assert.ok(Math.abs(springAt(fast, 0.01) / 0.01 - 2.5) < 0.01);
  // Smoothly rises to peak at t = rise and returns monotonically along the same spring to 0.
  const limit = absorbLimit(PHONE);
  assert.ok(fast.peak < limit);
  assert.ok(fast.peak > slow.peak);
  assert.ok(fast.rise < slow.rise);
  assert.ok(slow.rise <= ABSORB_RISE);
  assert.ok(Math.abs(springAt(fast, fast.rise) - fast.peak) < 0.05);
  assert.ok(springAt(fast, fast.rise / 2) < fast.peak);
  assert.ok(springAt(fast, fast.rise * 2) < fast.peak);
  assert.equal(springAt(fast, fast.duration), 0);
  // Never overshoots below zero anywhere along the return.
  for (let t = 0; t <= fast.duration; t += 10) {
    assert.ok(springAt(fast, t) >= 0);
  }
});

test('the fling bounce grows proportionally with slow speed and cushions softly on hard flings', () => {
  const peakOf = (speed) => absorbOf(speed, PHONE).peak;
  const limit = absorbLimit(PHONE);
  // Proportional while slow: twice as fast, nearly twice as far.
  assert.ok(Math.abs(peakOf(0.4) / peakOf(0.2) - 2) < 0.15);
  assert.ok(Math.abs(peakOf(0.8) / peakOf(0.4) - 2) < 0.25);
  // Gentle cushion when slow; deep elastic soak on a hard fling, never reaching the limit.
  assert.ok(peakOf(0.15) < 6);
  assert.ok(peakOf(0.5) < 18);
  assert.ok(peakOf(5) > 65);
  let before = 0;
  for (const speed of [0.1, 0.2, 0.4, 0.8, 1.5, 3, 6, 12, 30]) {
    const { peak } = absorbOf(speed, PHONE);
    assert.ok(peak > before);
    assert.ok(peak < limit);
    before = peak;
  }
  assert.ok(peakOf(4) < 2 * peakOf(2));
});

test('a slow fling enters a soft spring, a fast one stiffens down to ABSORB_RISE_FAST', () => {
  assert.ok(Math.abs(absorbOf(0.2, PHONE).rise - ABSORB_RISE) < 6);
  assert.ok(absorbOf(2.5, PHONE).rise < ABSORB_RISE * 0.7);
  const hardest = absorbOf(30, PHONE);
  assert.equal(hardest.rise, ABSORB_RISE_FAST);
  assert.ok(hardest.velocity < 30);
  assert.ok(Math.abs(springAt(hardest, hardest.rise) - hardest.peak) < 0.05);
});

test('releasing a pulled page returns along a smooth critically damped spring without overshooting zero', () => {
  assert.equal(releaseOf(0, 0), null);
  assert.equal(releaseOf(SETTLE_EPSILON * 0.5, 0), null);
  // Released from rest: starts with zero velocity (no jerky snap) and monotonically returns to 0.
  const rest = releaseOf(50, 0);
  assert.equal(rest.offset, 50);
  assert.equal(rest.rise, RELEASE_RISE);
  assert.equal(rest.peak, 50);
  assert.ok(Math.abs((springAt(rest, 0.01) - 50) / 0.01) < 0.01);
  assert.equal(springAt(rest, rest.duration), 0);
  let prev = rest.offset;
  for (let t = 10; t <= rest.duration; t += 10) {
    const cur = springAt(rest, t);
    assert.ok(cur <= prev + 1e-9);
    assert.ok(cur >= 0);
    prev = cur;
  }
  // Released with outward flick momentum: glides slightly further past offset before returning.
  const outward = releaseOf(35, 0.5);
  assert.ok(outward.peak > 35);
  assert.ok(springAt(outward, 20) > 35);
  assert.equal(springAt(outward, outward.duration), 0);
  // Released with a hard inward flick back toward rest: returns briskly and never crosses below zero.
  const inward = releaseOf(40, -5);
  assert.equal(inward.peak, 40);
  for (let t = 0; t <= inward.duration; t += 10) {
    assert.ok(springAt(inward, t) >= 0);
  }
  assert.ok(springAt(inward, 50) < springAt(releaseOf(40, 0), 50));
});

test('a page\'s speed is measured over a moment, not over its last step', () => {
  const even = [0, 16, 32, 48, 64, 80].map((at) => ({ at, y: 1000 + at * 0.5 }));
  assert.ok(Math.abs(speedUntil(even, 5) - 0.5) < 1e-9);
  assert.ok(Math.abs(speedUntil(even.map(({ at, y }) => ({ at, y: 2000 - y })), 5) + 0.5) < 1e-9);
  // Its last scroll came early: one step alone would make it look four times as fast.
  const uneven = [...even.slice(0, 5), { at: 68, y: even[5].y }];
  assert.ok((uneven[5].y - uneven[4].y) / (uneven[5].at - uneven[4].at) > 1.9);
  assert.ok(speedUntil(uneven, 5) < 0.7);
  // Over SPEED_SPAN at most, from at least one step back.
  const long = [0, 100, 116].map((at) => ({ at, y: at }));
  assert.equal(speedUntil(long, 2), 1);
  assert.ok(SPEED_SPAN < 100);
  assert.equal(speedUntil(even, 0), 0);
  assert.equal(speedUntil([], 0), 0);
});

test('spring keyframes span 0..1 smoothly from initial offset through peak back to exact 0', () => {
  const fling = absorbOf(2, PHONE);
  const frames = springFrames(fling);
  assert.equal(frames[0].offset, 0);
  assert.equal(frames[0].amount, 0);
  assert.equal(frames.at(-1).offset, 1);
  assert.equal(frames.at(-1).amount, 0);
  let maxAmount = 0;
  for (let i = 1; i < frames.length; i++) {
    assert.ok(frames[i].offset > frames[i - 1].offset);
    assert.ok(frames[i].amount >= 0);
    if (frames[i].amount > maxAmount) maxAmount = frames[i].amount;
  }
  assert.ok(Math.abs(maxAmount - fling.peak) < 0.5);

  const rel = releaseOf(45, 0);
  const relFrames = springFrames(rel);
  assert.equal(relFrames[0].offset, 0);
  assert.equal(relFrames[0].amount, 45);
  assert.equal(relFrames.at(-1).offset, 1);
  assert.equal(relFrames.at(-1).amount, 0);
});

test('in the middle of the page a finger only scrolls it', () => {
  assert.equal(pullAfter([10, 20, -15]), null);
});

test('down at the top: the reload circle when the finger found the page there, an elastic pull otherwise', () => {
  assert.deepEqual(pullAfter([12, 30], { atTop: true, fromTop: true }), { mode: 'refresh', amount: 42 });
  assert.deepEqual(pullAfter([12, 30], { atTop: true }), { mode: 'top', amount: 42 });
});

test('up at the end the page shifts up', () => {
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

test('a pull at the top grows only while the page is at its top', () => {
  let pull = pullAfter([40], { atTop: true });
  // The finger went up, the page scrolled a little; back down, the page comes back first.
  pull = nextPull(pull, { dy: -10, atTop: false, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 30 });
  pull = nextPull(pull, { dy: 10, atTop: false, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 30 });
  pull = nextPull(pull, { dy: 10, atTop: true, atBottom: false, fromTop: false });
  assert.deepEqual(pull, { mode: 'top', amount: 40 });
});

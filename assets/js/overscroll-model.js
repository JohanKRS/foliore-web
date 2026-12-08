// The ends of a page pulled by a finger (overscroll.js), apart so that they can
// be tested without a browser:
//   node --test tests/reader/*.test.mjs

// A pull at an end stretches what is on the page by at most this much (a tenth more), and this many pixels
// of pull take it about two thirds of the way.
export const STRETCH_MOST = 0.1;
export const STRETCH_REACH = 360;

// A pull down at the top of a page reloads it once the finger has gone this far, as in Chrome: the circle
// follows at half the finger's pace to its place (REFRESH_PLACE), then more and more slowly to REFRESH_MOST.
export const REFRESH_PULL = 128;
export const REFRESH_PLACE = 64;
export const REFRESH_MOST = 104;

// A page flung into an end goes on into a stretch there as into a spring: at first at the speed it came with,
// slowing down to the top of the stretch in ABSORB_RISE milliseconds, so that the stretch grows with that
// speed and a page that comes slowly hardly stretches. Faster, the spring stiffens, as a rubber band does: the
// top nears ABSORB_MOST without getting there, sooner, in ABSORB_RISE_FAST at the soonest. Then it comes back
// in ABSORB_RELAX at least. Slower than ABSORB_FROM (pixels per millisecond) the page just stops.
export const ABSORB_FROM = 0.1;
export const ABSORB_MOST = 0.06;
export const ABSORB_RISE = 70;
export const ABSORB_RISE_FAST = 30;
export const ABSORB_RELAX = 320;

// A page's speed is measured over this many milliseconds of its scrolling, not one step: steps come unevenly,
// and a step that came early would make a slow page look fast.
export const SPEED_SPAN = 50;

/**
 * The speed of a page (pixels per millisecond, down positive) up to its position last in trail, a list of
 * its positions { at, y } as it scrolled, at at milliseconds: over the SPEED_SPAN before it, and at least
 * one step. 0 when there is no step before it.
 */
export function speedUntil(trail, last) {
  const end = trail[last];
  let first = last - 1;
  if (!end || first < 0) return 0;
  while (first > 0 && end.at - trail[first - 1].at <= SPEED_SPAN) first--;
  const time = end.at - trail[first].at;
  return time > 0 ? (end.y - trail[first].y) / time : 0;
}

/** How much a pull of distance pixels past an end stretches the page: 0, then up to STRETCH_MOST. */
export function stretchOf(distance) {
  if (!(distance > 0)) return 0;
  return STRETCH_MOST * (1 - Math.exp(-distance / STRETCH_REACH));
}

/** How far the refresh circle has come down from under the header for a pull of pull pixels. */
export function travelOf(pull) {
  if (!(pull > 0)) return 0;
  if (pull <= REFRESH_PULL) return pull * (REFRESH_PLACE / REFRESH_PULL);
  const room = REFRESH_MOST - REFRESH_PLACE;
  return REFRESH_PLACE + room * (1 - Math.exp(-(pull - REFRESH_PULL) / (room * 3)));
}

/** How near a pull is to reloading the page: 0 to 1, and 1 once letting go reloads it. */
export function refreshProgress(pull) {
  if (!(pull > 0)) return 0;
  return Math.min(1, pull / REFRESH_PULL);
}

/**
 * The stretch of a page flung into an end at speed pixels per millisecond, or null when it was slow. reach
 * is the page on screen, from that end to its far side, which goes on at the page's own speed at first and
 * slows down, as a spring would, to the top of the stretch. Returns { rate, rise, peak, relax }: the
 * stretch's speed at first (per millisecond), the milliseconds to its top, its top (0.05 is 5 % taller) and
 * the milliseconds back.
 */
export function absorbOf(speed, reach) {
  const pace = Math.abs(speed);
  if (!(pace >= ABSORB_FROM) || !(reach > 0)) return null;
  const rate = pace / reach;
  // A critically damped spring, rate · t · e^(-t / rise), tops at rise with rate · rise / e: in proportion to
  // the speed. The rubber band then gives less and less, and tops sooner, at the speed it came with as long
  // as it can.
  const free = (rate * ABSORB_RISE) / Math.E;
  const peak = ABSORB_MOST * (1 - Math.exp(-free / ABSORB_MOST));
  const rise = Math.max(ABSORB_RISE_FAST, (peak * Math.E) / rate);
  return { rate: (peak * Math.E) / rise, rise, peak, relax: Math.max(ABSORB_RELAX, rise * 4.5) };
}

/** How much the page is stretched t milliseconds into such a fling's stretch, on its way to the top. */
export function absorbAt(absorb, t) {
  const time = Math.min(Math.max(t, 0), absorb.rise);
  return absorb.rate * time * Math.exp(-time / absorb.rise);
}

/**
 * The stretch's keyframes: [{ offset, amount, easing }], from 0 up to the top, sampled in steps, then back
 * to 0, slow at first and at the end.
 */
export function absorbFrames(absorb, steps = 6) {
  const duration = absorb.rise + absorb.relax;
  const frames = [];
  for (let i = 0; i < steps; i++) {
    const t = (absorb.rise * i) / steps;
    frames.push({ offset: t / duration, amount: absorbAt(absorb, t), easing: 'linear' });
  }
  frames.push({ offset: absorb.rise / duration, amount: absorb.peak, easing: 'cubic-bezier(0.4, 0, 0.3, 1)' });
  frames.push({ offset: 1, amount: 0, easing: 'linear' });
  return frames;
}

/**
 * A finger's pull, one move at a time. pull is null before the finger has
 * reached an end, then { mode, amount }: mode 'refresh' (down from the top of
 * a page the finger started on at its top: the circle that reloads it), 'top'
 * (down past the top: the page stretches down) or 'bottom' (up past the end:
 * it stretches up), and amount how far past the end the finger is, in pixels
 * (negative at the bottom). move is { dy, atTop, atBottom, fromTop }: dy the
 * finger's move down since the last one, atTop and atBottom where the page is,
 * fromTop whether the finger started at the top and went down first and a
 * pull there may reload the page. Returns the pull after the move: null once
 * the finger is back where the page moves with it.
 */
export function nextPull(pull, move) {
  const { dy, atTop, atBottom, fromTop } = move;
  if (!pull) {
    if (atTop && dy > 0) return { mode: fromTop ? 'refresh' : 'top', amount: dy };
    if (atBottom && dy < 0) return { mode: 'bottom', amount: dy };
    return null;
  }
  if (pull.mode === 'refresh' || pull.mode === 'top') {
    // Back up, the pull eases; further down it grows only while the page is at its top (a page the finger
    // moves back down to is not pulled yet).
    const amount = dy < 0 || atTop || pull.mode === 'refresh' ? pull.amount + dy : pull.amount;
    return amount > 0 ? { mode: pull.mode, amount } : null;
  }
  const amount = dy > 0 || atBottom ? pull.amount + dy : pull.amount;
  return amount < 0 ? { mode: 'bottom', amount } : null;
}

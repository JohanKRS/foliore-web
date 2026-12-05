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

// A page flung into an end stretches for a moment; slower than this (pixels per millisecond) it just stops.
export const ABSORB_FROM = 0.4;
export const ABSORB_RATE = 0.012;
export const ABSORB_MOST = 0.06;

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

/** The stretch of a page flung into an end at speed pixels per millisecond: 0 when it was slow. */
export function absorbOf(speed) {
  const pace = Math.abs(speed);
  if (!(pace >= ABSORB_FROM)) return 0;
  return Math.min(ABSORB_MOST, pace * ABSORB_RATE);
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

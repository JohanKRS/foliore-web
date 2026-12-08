// The ends of a page pulled by a finger (overscroll.js), apart so that they can
// be tested without a browser:
//   node --test tests/reader/*.test.mjs

// A finger's pull past an end shifts the whole page uniformly like a rubber band
// (iOS UIScrollView formula: x * c * limit / (limit + c * x)): it starts at PULL_COEFF
// of the finger's pace and tightens smoothly toward a screen-scaled limit.
export const PULL_COEFF = 0.55;
export const PULL_LIMIT_RATIO = 0.2;
export const PULL_LIMIT_MIN = 110;
export const PULL_LIMIT_MAX = 180;

// A pull down at the top of a page reloads it once the finger has gone this far, as in Chrome: the circle
// follows at half the finger's pace to its place (REFRESH_PLACE), then more and more slowly to REFRESH_MOST.
export const REFRESH_PULL = 128;
export const REFRESH_PLACE = 64;
export const REFRESH_MOST = 104;

// A page flung into an end enters a critically damped spring, x(t) = v * t * e^(-t / rise), moving as one
// piece at the speed it came with and returning along the same curve with no kink at the peak. Slow arrivals
// barely cushion in a soft spring (ABSORB_RISE); faster flings stiffen smoothly down to ABSORB_RISE_FAST and
// asymptote toward a screen-scaled cap. Slower than ABSORB_FROM (pixels per millisecond) the page just stops.
export const ABSORB_FROM = 0.08;
export const ABSORB_RISE = 88;
export const ABSORB_RISE_FAST = 54;
export const ABSORB_LIMIT_RATIO = 0.105;
export const ABSORB_LIMIT_MIN = 64;
export const ABSORB_LIMIT_MAX = 96;

// Releasing a pulled page returns along the same critically damped spring equation with time constant
// RELEASE_RISE (ms), preserving any outward or inward release velocity without ever overshooting zero.
export const RELEASE_RISE = 68;
export const SETTLE_EPSILON = 0.25;

// A page's speed is measured over this many milliseconds of its scrolling, not one step: steps come unevenly,
// and a step that came early would make a slow page look fast.
export const SPEED_SPAN = 50;

/**
 * The speed of a page or finger (pixels per millisecond) up to position last in trail, a list of { at, y }
 * positions at at milliseconds: over the SPEED_SPAN before it, and at least one step. 0 with no prior step.
 */
export function speedUntil(trail, last) {
  const end = trail[last];
  let first = last - 1;
  if (!end || first < 0) return 0;
  while (first > 0 && end.at - trail[first - 1].at <= SPEED_SPAN) first--;
  const time = end.at - trail[first].at;
  return time > 0 ? (end.y - trail[first].y) / time : 0;
}

/** Asymptotic pixel limit for a finger pull on a viewport of height reach pixels. */
export function pullLimit(reach) {
  if (!(reach > 0)) return 0;
  return Math.min(PULL_LIMIT_MAX, Math.max(PULL_LIMIT_MIN, reach * PULL_LIMIT_RATIO));
}

/** Asymptotic pixel limit for a fling bounce on a viewport of height reach pixels. */
export function absorbLimit(reach) {
  if (!(reach > 0)) return 0;
  return Math.min(ABSORB_LIMIT_MAX, Math.max(ABSORB_LIMIT_MIN, reach * ABSORB_LIMIT_RATIO));
}

/** How far (in pixels) a pull of distance pixels past an end shifts the page: 0, tightening toward limit. */
export function rubberBand(distance, limit) {
  if (!(distance > 0) || !(limit > 0)) return 0;
  return (distance * PULL_COEFF * limit) / (limit + PULL_COEFF * distance);
}

/** Instantaneous slope of rubberBand at distance: converts finger velocity into page velocity on release. */
export function rubberBandSlope(distance, limit) {
  if (!(limit > 0)) return 0;
  const d = Math.max(0, distance);
  const denom = limit + PULL_COEFF * d;
  return (PULL_COEFF * limit * limit) / (denom * denom);
}

/** Exact inverse of rubberBand: the finger pull corresponding to an existing offset (for mid-flight catches). */
export function pullFromOffset(offset, limit) {
  if (!(offset > 0) || !(limit > 0)) return 0;
  const clamped = Math.min(offset, limit * 0.98);
  return (limit * clamped) / (PULL_COEFF * (limit - clamped));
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

function rawSpring(offset, velocity, rise, t) {
  return (offset + (velocity + offset / rise) * t) * Math.exp(-t / rise);
}

/** Milliseconds until a critically damped spring decays below SETTLE_EPSILON after its peak. */
function settleTime(offset, velocity, rise, peakAt) {
  const start = Math.max(0, peakAt);
  if (rawSpring(offset, velocity, rise, start) <= SETTLE_EPSILON) return Math.max(180, Math.round(start));
  let lo = start;
  let hi = Math.max(start + rise, rise);
  for (let i = 0; i < 16 && rawSpring(offset, velocity, rise, hi) > SETTLE_EPSILON; i++) {
    lo = hi;
    hi += rise;
  }
  for (let i = 0; i < 18; i++) {
    const mid = (lo + hi) / 2;
    if (rawSpring(offset, velocity, rise, mid) > SETTLE_EPSILON) lo = mid;
    else hi = mid;
  }
  return Math.min(720, Math.max(180, Math.round(hi)));
}

/**
 * The bounce of a page flung into an end at speed pixels per millisecond, or null when it was too slow.
 * reach is the viewport height in pixels. Returns { offset, velocity, rise, peak, duration } describing
 * a single critically damped spring from 0 up to peak (at t = rise) and smoothly back to 0.
 */
export function absorbOf(speed, reach) {
  const pace = Math.abs(speed);
  if (!(pace >= ABSORB_FROM) || !(reach > 0)) return null;
  const limit = absorbLimit(reach);
  // A critically damped spring, v * t * e^(-t / rise), peaks at rise with v * rise / e: proportional to speed.
  // Faster, the rubber band tightens toward limit and peaks sooner, matching speed as long as rise >= ABSORB_RISE_FAST.
  const free = (pace * ABSORB_RISE) / Math.E;
  const peak = limit * (1 - Math.exp(-free / limit));
  const rise = Math.max(ABSORB_RISE_FAST, (peak * Math.E) / pace);
  const velocity = (peak * Math.E) / rise;
  const duration = settleTime(0, velocity, rise, rise);
  return { offset: 0, velocity, rise, peak, duration };
}

/**
 * The return spring after releasing a pulled page at offset pixels with outward velocity (pixels per ms;
 * negative when flicked back toward rest), or null when already settled. Never overshoots zero.
 */
export function releaseOf(offset, velocity = 0) {
  if (!(offset > SETTLE_EPSILON)) return null;
  const rise = RELEASE_RISE;
  // Inward velocity below -offset / rise would cross zero; clamp so return stays monotonic.
  const minV = -offset / rise;
  const maxV = Math.max(1.2, offset / (rise * 0.4));
  const v = Math.min(maxV, Math.max(minV, Number.isFinite(velocity) ? velocity : 0));
  const denom = v + offset / rise;
  const peakAt = v > 0 && denom > 0 ? (rise * v) / denom : 0;
  const peak = peakAt > 0 ? rawSpring(offset, v, rise, peakAt) : offset;
  const duration = settleTime(offset, v, rise, peakAt);
  return { offset, velocity: v, rise, peak, duration };
}

/** Displacement in pixels at t milliseconds into a spring (exact offset & velocity at 0, exact 0 at duration). */
export function springAt(spring, t) {
  if (!(t > 0)) return spring.offset;
  if (t >= spring.duration) return 0;
  const tail = rawSpring(spring.offset, spring.velocity, spring.rise, spring.duration);
  const frac = t / spring.duration;
  return Math.max(0, rawSpring(spring.offset, spring.velocity, spring.rise, t) - tail * frac * frac);
}

/**
 * Sampled keyframes [{ offset, amount }] along the exact spring curve for compositor WAAPI animation.
 * Denser early in the animation (u^1.6) where curvature at impact and turnaround is highest.
 */
export function springFrames(spring, steps = 40) {
  const frames = [];
  for (let i = 0; i <= steps; i++) {
    const offset = i === steps ? 1 : (i / steps) ** 1.6;
    const t = offset * spring.duration;
    frames.push({ offset, amount: i === steps ? 0 : springAt(spring, t) });
  }
  return frames;
}

/**
 * A finger's pull, one move at a time. pull is null before the finger has
 * reached an end, then { mode, amount }: mode 'refresh' (down from the top of
 * a page the finger started on at its top: the circle that reloads it), 'top'
 * (down past the top: the page shifts down) or 'bottom' (up past the end:
 * it shifts up), and amount how far past the end the finger is, in pixels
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

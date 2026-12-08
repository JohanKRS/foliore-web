// The ends of a page on a phone or a tablet, as an app has them. The browser's
// own stretch or bounce at the ends is off (app.css, overscroll-behavior on
// html and body): it pulled the header and the bottom bar along with the books,
// and they should stay put. That also took the browser's pull to refresh away.
// Here, by finger, only what is between the bars moves:
// - pulled past its top or its end, the whole page's content shifts uniformly
//   with rubber-band resistance (no speed split or distortion), and springs
//   back when let go;
// - flung into an end, it glides smoothly into a critically damped spring at
//   the speed it came with and returns along the same curve;
// - pulled down where the finger found it at its top, a circle comes down from
//   under the header and, let go far enough, the page reloads, as in Chrome.
// Windows and sheets over the page, and lists that scroll inside it, keep their
// own. For people who ask for less motion nothing bounces; the reload stays.

import {
  ABSORB_FROM, REFRESH_PLACE, SPEED_SPAN, absorbOf, nextPull, pullFromOffset, pullLimit, refreshProgress,
  releaseOf, rubberBand, rubberBandSlope, speedUntil, springAt, springFrames, travelOf,
} from './overscroll-model.js';

// How far a finger moves before it is a pull and not a tap.
const SLOP = 8;
// What bounces: the page between the header and the bottom bar.
const PAGE = '.layout > .page-body, .layout > .book-page';
// Touches on these are theirs.
const OWN = 'dialog, [role="dialog"], .sheet-layer, .library-chat-layer, .lightbox, .reader, .drop-overlay, .upload-panel, .snackbar, '
  + 'input, textarea, select, [contenteditable]';
// A page flung into an end has stopped once no scroll came for this long (milliseconds).
const FLING_IDLE = 180;
// A finger held still this long before lifting releases with zero velocity.
const RELEASE_STILL = 55;

const lessMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

const atTop = () => window.scrollY <= 0.5;
const scrollEnd = () => Math.max(0, (document.scrollingElement || document.documentElement).scrollHeight - window.innerHeight);
const atEnd = () => window.scrollY >= scrollEnd() - 0.5;

/** The page cannot scroll now: a sheet or a dialog holds it, or it is zoomed in. */
function held() {
  if (window.visualViewport && window.visualViewport.scale > 1.01) return true;
  return getComputedStyle(document.documentElement).overflowY === 'hidden';
}

/** Whether target is in something on the page that scrolls up and down by itself. */
function inScroller(target) {
  for (let node = target; node && node !== document.body && node !== document.documentElement; node = node.parentElement) {
    if (node.scrollHeight > node.clientHeight + 1) {
      const overflow = getComputedStyle(node).overflowY;
      if (overflow === 'auto' || overflow === 'scroll') return true;
    }
  }
  return false;
}

/** The bottom of the header, where the refresh circle comes from. */
function headerBottom() {
  const header = document.querySelector('.top-chrome');
  return header ? Math.max(0, header.getBoundingClientRect().bottom) : 0;
}

/** A reload is not offered while books are being chosen: the choice would go. */
const refreshable = () => !document.querySelector('.top-chrome.selecting');

// ---- The elastic bounce ----

let bounce = null;
let preheated = null;

const translateOf = (edge, offset) => (
  offset > 0 ? `translate3d(0, ${(edge === 'top' ? offset : -offset).toFixed(2)}px, 0)` : ''
);

function preheat() {
  const page = document.querySelector(PAGE);
  if (!page || lessMotion.matches || preheated === page) return;
  unheat();
  page.style.willChange = 'transform';
  preheated = page;
}

function unheat() {
  if (!preheated) return;
  if (!bounce || bounce.page !== preheated) preheated.style.willChange = '';
  preheated = null;
}

function settle(page) {
  if (bounce && bounce.page === page) bounce = null;
  if (preheated === page) preheated = null;
  page.style.transform = '';
  page.style.willChange = '';
}

/** Exact current displacement in pixels, whether held by a finger or mid-spring. */
function currentOffset() {
  if (!bounce) return 0;
  if (!bounce.animation) return bounce.offset;
  const time = bounce.animation.currentTime;
  if (typeof time !== 'number' || time < 0) return 0;
  return springAt(bounce.spring, time);
}

/** Runs a critically damped spring on the compositor thread. startShift aligns startTime to impact (ms). */
function animateSpring(page, edge, spring, startShift = 0) {
  if (bounce && bounce.animation) bounce.animation.cancel();
  if (bounce && bounce.page !== page) settle(bounce.page);
  page.style.willChange = 'transform';
  page.style.transform = '';
  const sign = edge === 'top' ? 1 : -1;
  const frames = springFrames(spring).map((entry) => ({
    offset: entry.offset,
    transform: `translate3d(0, ${(sign * entry.amount).toFixed(2)}px, 0)`,
  }));
  const animation = page.animate(frames, { duration: spring.duration });
  const now = document.timeline.currentTime;
  if (typeof now === 'number' && startShift !== 0) animation.startTime = now + startShift;
  bounce = { page, edge, offset: 0, spring, animation };
  animation.onfinish = () => { if (bounce && bounce.animation === animation) settle(page); };
}

/** Shifts page uniformly by offset pixels from edge ('top' down, 'bottom' up), following the finger. */
function moveTo(page, edge, offset) {
  if (bounce && bounce.animation) {
    bounce.animation.cancel();
    bounce.animation = null;
    bounce.spring = null;
  }
  if (!bounce || bounce.page !== page || bounce.edge !== edge) {
    if (bounce && bounce.page !== page) settle(bounce.page);
    bounce = { page, edge, offset: 0, spring: null, animation: null };
    page.style.willChange = 'transform';
  }
  bounce.offset = offset;
  page.style.transform = translateOf(edge, offset);
}

/** Let go: the page springs smoothly back to rest, preserving release velocity (outward positive). */
function release(velocity = 0) {
  if (!bounce || bounce.animation) return;
  const { page, edge, offset } = bounce;
  if (!page.isConnected) {
    bounce = null;
    unheat();
    return;
  }
  const spring = releaseOf(offset, velocity);
  if (!spring) {
    settle(page);
    return;
  }
  animateSpring(page, edge, spring, 0);
}

/**
 * A page flung into edge at speed (pixels per millisecond) glides into a critically damped spring and
 * returns along the same curve. ahead is pixels still left to the end (starts slightly in the future on the
 * document timeline); ago is milliseconds since arrival when the scroll already clamped (starts slightly
 * into the curve so no frame is lost at the wall).
 */
function absorb(edge, speed, ahead, ago = 0) {
  const page = document.querySelector(PAGE);
  if (!page || lessMotion.matches || (bounce && bounce.animation === null)) {
    unheat();
    return;
  }
  const motion = absorbOf(speed, window.innerHeight);
  if (!motion) {
    unheat();
    return;
  }
  const startShift = ahead > 0 ? ahead / Math.abs(speed) : -ago;
  animateSpring(page, edge, motion, startShift);
}

function reset() {
  flinging = false;
  clearTimeout(flingTimer);
  unheat();
  if (bounce) {
    if (bounce.animation) bounce.animation.cancel();
    settle(bounce.page);
  }
  hideCircle(false);
}

// ---- The refresh circle ----

let circle = null;

function circleElement() {
  if (circle && circle.isConnected) return circle;
  circle = document.createElement('div');
  circle.className = 'pull-refresh';
  circle.hidden = true;
  circle.setAttribute('aria-hidden', 'true');
  circle.innerHTML = '<svg viewBox="0 0 24 24"><g class="pull-refresh-turn">'
    + '<circle class="pull-refresh-arc" cx="12" cy="12" r="7.5" pathLength="100" transform="rotate(-90 12 12)"/>'
    + '<path class="pull-refresh-head" d="M16.9 11.3h5.2L19.5 14.6z"/></g></svg>';
  document.body.append(circle);
  return circle;
}

/** The circle for a pull of pull pixels: down from under the header, its arc growing until a reload is armed. */
function showCircle(pull) {
  const node = circleElement();
  const progress = refreshProgress(pull);
  const length = 12 + 63 * progress;
  node.classList.remove('leaving', 'refreshing');
  node.classList.toggle('armed', progress >= 1);
  node.style.setProperty('--pull-top', `${headerBottom()}px`);
  node.style.setProperty('--pull-travel', `${travelOf(pull)}px`);
  node.style.setProperty('--pull-turn', `${Math.round(pull * 1.6)}deg`);
  node.style.setProperty('--pull-arc', `${length}`);
  node.style.setProperty('--pull-head', `${-90 + length * 3.6}deg`);
  node.style.setProperty('--pull-alpha', `${0.35 + 0.65 * progress}`);
  node.hidden = false;
}

function hideCircle(animated) {
  if (!circle || circle.hidden) return;
  if (!animated) {
    circle.hidden = true;
    return;
  }
  const node = circle;
  node.classList.add('leaving');
  node.style.setProperty('--pull-travel', '0px');
  setTimeout(() => {
    if (node.classList.contains('leaving')) {
      node.classList.remove('leaving');
      node.hidden = true;
    }
  }, 240);
}

function refresh() {
  const node = circleElement();
  node.classList.add('refreshing');
  node.style.setProperty('--pull-travel', `${REFRESH_PLACE}px`);
  // The circle turns once before the page goes.
  requestAnimationFrame(() => requestAnimationFrame(() => location.reload()));
  // Still here a while later (Leave the page? answered No): the circle goes.
  setTimeout(() => hideCircle(true), 8000);
}

// ---- The finger ----

let finger = null;
let fingers = 0;
let flinging = false;
let flingTimer = 0;
// The last scroll positions, { at, y }, and how long a frame takes.
const trail = [];
let frame = 16;

function endFling() {
  flinging = false;
  unheat();
}

function fingerVelocity(points, now) {
  const last = points.length - 1;
  if (last < 1 || now - points[last].at > RELEASE_STILL) return 0;
  return speedUntil(points, last);
}

function touchStart(event) {
  fingers = event.touches.length;
  flinging = false;
  clearTimeout(flingTimer);
  if (event.touches.length !== 1) {
    touchEnd(event);
    return;
  }
  const target = event.target instanceof Element ? event.target : null;
  const page = document.querySelector(PAGE);
  if (!page || !target || target.closest(OWN) || held() || inScroller(target)) {
    unheat();
    finger = null;
    return;
  }
  if (preheated && preheated !== page) unheat();
  // Catch a running bounce smoothly at its exact current pixel instead of snapping to zero.
  let caught = null;
  if (bounce && bounce.page === page) {
    const offset = currentOffset();
    if (bounce.animation) {
      bounce.animation.cancel();
      bounce.animation = null;
      bounce.spring = null;
    }
    if (offset > 1) {
      bounce.offset = offset;
      page.style.transform = translateOf(bounce.edge, offset);
      caught = { edge: bounce.edge, offset };
    } else {
      settle(page);
    }
  } else if (bounce) {
    if (bounce.animation) bounce.animation.cancel();
    settle(bounce.page);
  }
  const point = event.touches[0];
  finger = {
    page,
    x: point.clientX,
    y: point.clientY,
    last: point.clientY,
    top: atTop(),
    moving: false,
    fromTop: false,
    pull: null,
    caught,
    trail: [{ at: performance.now(), y: point.clientY }],
  };
}

function touchMove(event) {
  if (!finger) return;
  if (event.touches.length !== 1) {
    touchEnd(event);
    return;
  }
  const point = event.touches[0];
  const now = performance.now();
  finger.trail.push({ at: now, y: point.clientY });
  while (finger.trail.length > 2 && now - finger.trail[0].at > 2 * SPEED_SPAN) finger.trail.shift();
  if (!finger.moving) {
    const dx = point.clientX - finger.x;
    const dy = point.clientY - finger.y;
    if (Math.abs(dx) < SLOP && Math.abs(dy) < SLOP) return;
    // Sideways it is a row of covers or a back swipe, not this.
    if (Math.abs(dx) > Math.abs(dy)) {
      finger = null;
      release(0);
      return;
    }
    finger.moving = true;
    finger.fromTop = !finger.caught && finger.top && dy > 0 && refreshable();
    finger.last = finger.y + Math.sign(dy) * SLOP;
    if (finger.caught) {
      const limit = pullLimit(window.innerHeight);
      const seeded = pullFromOffset(finger.caught.offset, limit);
      finger.pull = { mode: finger.caught.edge, amount: finger.caught.edge === 'top' ? seeded : -seeded };
      finger.caught = null;
    }
  }
  const dy = point.clientY - finger.last;
  finger.last = point.clientY;
  // A page that moved away from its top under the finger is not reloaded by it any more.
  if (!atTop()) finger.fromTop = false;
  const before = finger.pull;
  const pull = nextPull(before, { dy, atTop: atTop(), atBottom: atEnd(), fromTop: finger.fromTop });
  finger.pull = pull;
  if (pull && pull.mode === 'refresh') {
    showCircle(pull.amount);
  } else if (before && before.mode === 'refresh') {
    hideCircle(false);
  }
  if (lessMotion.matches) return;
  if (pull && pull.mode !== 'refresh') {
    const limit = pullLimit(window.innerHeight);
    moveTo(finger.page, pull.mode, rubberBand(Math.abs(pull.amount), limit));
  } else if (before && before.mode !== 'refresh' && bounce && bounce.animation === null) {
    settle(finger.page);
  }
}

function touchEnd(event) {
  fingers = event.touches ? event.touches.length : 0;
  if (!finger) return;
  const { pull, moving, fromTop, trail: fingerTrail } = finger;
  finger = null;
  const now = performance.now();
  if (pull && pull.mode === 'refresh') {
    if (refreshProgress(pull.amount) >= 1) refresh();
    else hideCircle(true);
    return;
  }
  if (pull) {
    const limit = pullLimit(window.innerHeight);
    const vFinger = fingerVelocity(fingerTrail, now);
    const outward = pull.mode === 'top' ? vFinger : -vFinger;
    release(outward * rubberBandSlope(Math.abs(pull.amount), limit));
    return;
  }
  // Caught mid-bounce and lifted without dragging: let the spring finish returning cleanly.
  if (bounce && bounce.animation === null) {
    release(0);
    return;
  }
  // Let go while the page moves: it goes on by itself, maybe into an end.
  if (moving && fingers === 0) {
    // Handle the edge case where scroll clamped to the end right before touchend fired.
    const end = scrollEnd();
    if (end > 0 && !fromTop && (atTop() || atEnd())) {
      const at = trail.length - 1;
      const last = trail[at];
      if (last && now - last.at <= 2.5 * frame) {
        const edge = atTop() ? 'top' : 'bottom';
        const toward = edge === 'top' ? -1 : 1;
        const vFinger = fingerVelocity(fingerTrail, now);
        if (Math.sign(-vFinger) === toward) {
          let speed = speedUntil(trail, at - 1);
          if (Math.sign(speed) !== toward) speed = speedUntil(trail, at);
          if (Math.sign(speed) === toward && Math.abs(speed) >= ABSORB_FROM) {
            absorb(edge, speed, 0, Math.min(frame, Math.max(0, now - last.at)));
            return;
          }
        }
      }
    }
    flinging = true;
    clearTimeout(flingTimer);
    flingTimer = setTimeout(endFling, FLING_IDLE);
  } else {
    unheat();
  }
}

function scrolled() {
  const now = performance.now();
  const y = window.scrollY;
  const step = trail.length ? now - trail[trail.length - 1].at : Infinity;
  // After a pause it is a new move.
  if (step >= 120) trail.length = 0;
  if (step > 2 && step < 50) frame = 0.7 * frame + 0.3 * step;
  trail.push({ at: now, y });
  while (trail.length > 2 && now - trail[0].at > 2 * SPEED_SPAN) trail.shift();
  if (!flinging || fingers > 0) return;
  clearTimeout(flingTimer);
  flingTimer = setTimeout(endFling, FLING_IDLE);
  const at = trail.length - 1;
  if (at < 1) return;
  const prev = trail[at - 1];
  const toward = Math.sign(y - prev.y);
  if (toward === 0) return;
  // How far the page still goes to its end, and how far it was before this step.
  const end = scrollEnd();
  const left = toward < 0 ? y : end - y;
  const leftBefore = toward < 0 ? prev.y : end - prev.y;
  if (leftBefore <= 0.5) return;
  // The step that gets to the end stops short there: the speed the page came with is the one before it.
  let speed = left <= 0.5 ? speedUntil(trail, at - 1) : 0;
  if (Math.sign(speed) !== toward) speed = speedUntil(trail, at);
  if (Math.sign(speed) !== toward) return;
  const pace = Math.abs(speed);
  // Pre-promote the page layer before impact so the first bounce frame never hitches.
  if (left <= Math.max(240, pace * 160)) preheat();
  // Ask for the bounce slightly ahead on brisk flings so the compositor starts right as scrolling stops.
  const lookahead = pace >= 0.25 ? pace * frame * 1.5 + 0.5 : pace * frame * 0.5 + 0.5;
  if (left > lookahead) return;
  flinging = false;
  clearTimeout(flingTimer);
  let ago = 0;
  if (left <= 0.5 && pace > 0) {
    const elapsed = now - prev.at;
    ago = Math.min(frame, Math.max(0, elapsed - leftBefore / pace));
  }
  absorb(toward < 0 ? 'top' : 'bottom', speed, Math.max(left, 0), ago);
}

/** Installs the ends described above; on a computer's mouse and trackpad nothing changes. */
export function installOverscroll() {
  trail.push({ at: performance.now(), y: window.scrollY });
  document.addEventListener('touchstart', touchStart, { passive: true, capture: true });
  document.addEventListener('touchmove', touchMove, { passive: true, capture: true });
  document.addEventListener('touchend', touchEnd, { passive: true, capture: true });
  document.addEventListener('touchcancel', touchEnd, { passive: true, capture: true });
  window.addEventListener('scroll', scrolled, { passive: true });
  window.addEventListener('hashchange', reset);
}

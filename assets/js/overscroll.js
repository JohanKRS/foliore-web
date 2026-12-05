// The ends of a page on a phone or a tablet, as an app has them. The browser's
// own stretch at the ends is off (app.css, overscroll-behavior on html and
// body): it pulled the header and the bottom bar along with the books, and they
// should stay put. That also took the browser's pull to refresh away. Here, by
// finger, only what is between the bars moves:
// - pulled past its top or its end, the page's content stretches, and goes
//   back when let go;
// - flung into an end, it stretches for a moment, more the faster it went;
// - pulled down where the finger found it at its top, a circle comes down from
//   under the header and, let go far enough, the page reloads, as in Chrome.
// Windows and sheets over the page, and lists that scroll inside it, keep their
// own. For people who ask for less motion nothing stretches; the reload stays.

import { REFRESH_PLACE, absorbOf, nextPull, refreshProgress, stretchOf, travelOf } from './overscroll-model.js';

// How far a finger moves before it is a pull and not a tap.
const SLOP = 8;
// What stretches: the page between the header and the bottom bar.
const PAGE = '.layout > .page-body, .layout > .book-page';
// Touches on these are theirs.
const OWN = 'dialog, [role="dialog"], .sheet-layer, .library-chat-layer, .lightbox, .reader, .drop-overlay, .upload-panel, .snackbar, '
  + 'input, textarea, select, [contenteditable]';
// A page flung into an end has stopped once no scroll came for this long (milliseconds).
const FLING_IDLE = 180;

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

// ---- The stretch ----

let stretch = null;

/** The point of page that stays put while it stretches from edge ('top' or 'bottom'): the screen's edge. */
function originOf(page, edge) {
  const box = page.getBoundingClientRect();
  const y = edge === 'top' ? Math.max(0, headerBottom() - box.top) : window.innerHeight - box.top;
  return `50% ${Math.round(y)}px`;
}

function settle(page) {
  if (stretch && stretch.page === page) stretch = null;
  page.style.transform = '';
  page.style.transformOrigin = '';
  page.style.willChange = '';
}

/** Stretches page by amount (0.05 is 5 % taller) from its edge on screen, following the finger. */
function stretchTo(page, edge, amount) {
  // Caught again on its way back: the finger has it from where it is.
  if (stretch && stretch.animation) {
    stretch.animation.cancel();
    stretch.animation = null;
  }
  if (!stretch || stretch.page !== page || stretch.edge !== edge) {
    stretch = { page, edge, amount: 0, animation: null };
    page.style.transformOrigin = originOf(page, edge);
    page.style.willChange = 'transform';
  }
  stretch.amount = amount;
  page.style.transform = amount > 0 ? `scaleY(${1 + amount})` : '';
}

/** Let go: the stretch goes back. */
function release() {
  if (!stretch) return;
  const { page, amount } = stretch;
  if (!(amount > 0)) {
    settle(page);
    return;
  }
  page.style.transform = '';
  const animation = page.animate(
    [{ transform: `scaleY(${1 + amount})` }, { transform: 'scaleY(1)' }],
    { duration: 300 + Math.round(amount * 1600), easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' },
  );
  stretch.animation = animation;
  animation.onfinish = () => { if (stretch && stretch.animation === animation) settle(page); };
}

/** A page flung into edge at speed (pixels per millisecond) stretches a little there, and comes back. */
function absorb(edge, speed) {
  const amount = absorbOf(speed);
  const page = document.querySelector(PAGE);
  if (!amount || !page || lessMotion.matches || (stretch && stretch.animation === null)) return;
  if (stretch && stretch.animation) stretch.animation.cancel();
  stretch = { page, edge, amount: 0, animation: null };
  page.style.transformOrigin = originOf(page, edge);
  const animation = page.animate([
    { transform: 'scaleY(1)', easing: 'cubic-bezier(0.25, 0.8, 0.4, 1)' },
    { transform: `scaleY(${1 + amount})`, offset: 0.24, easing: 'cubic-bezier(0.35, 0, 0.25, 1)' },
    { transform: 'scaleY(1)' },
  ], { duration: 520 });
  stretch.animation = animation;
  animation.onfinish = () => { if (stretch && stretch.animation === animation) settle(page); };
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
const scroll = { y: 0, at: 0, speed: 0 };

function touchStart(event) {
  fingers = event.touches.length;
  flinging = false;
  if (event.touches.length !== 1) {
    touchEnd(event);
    return;
  }
  const target = event.target instanceof Element ? event.target : null;
  const page = document.querySelector(PAGE);
  if (!page || !target || target.closest(OWN) || held() || inScroller(target)) {
    finger = null;
    return;
  }
  const point = event.touches[0];
  finger = { page, x: point.clientX, y: point.clientY, last: point.clientY, top: atTop(), moving: false, fromTop: false, pull: null };
}

function touchMove(event) {
  if (!finger) return;
  if (event.touches.length !== 1) {
    touchEnd(event);
    return;
  }
  const point = event.touches[0];
  if (!finger.moving) {
    const dx = point.clientX - finger.x;
    const dy = point.clientY - finger.y;
    if (Math.abs(dx) < SLOP && Math.abs(dy) < SLOP) return;
    // Sideways it is a row of covers or a back swipe, not this.
    if (Math.abs(dx) > Math.abs(dy)) {
      finger = null;
      return;
    }
    finger.moving = true;
    finger.fromTop = finger.top && dy > 0 && refreshable();
    finger.last = finger.y + Math.sign(dy) * SLOP;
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
  if (pull && pull.mode !== 'refresh') stretchTo(finger.page, pull.mode, stretchOf(Math.abs(pull.amount)));
  else if (before && before.mode !== 'refresh' && stretch && stretch.animation === null) settle(finger.page);
}

function touchEnd(event) {
  fingers = event.touches ? event.touches.length : 0;
  if (!finger) return;
  const { pull, moving } = finger;
  finger = null;
  if (pull && pull.mode === 'refresh') {
    if (refreshProgress(pull.amount) >= 1) refresh();
    else hideCircle(true);
    return;
  }
  if (pull) {
    release();
    return;
  }
  // Let go while the page moves: it goes on by itself, maybe into an end.
  if (moving && fingers === 0) {
    flinging = true;
    clearTimeout(flingTimer);
    flingTimer = setTimeout(() => { flinging = false; }, FLING_IDLE);
  }
}

function scrolled() {
  const now = performance.now();
  const y = window.scrollY;
  const step = now - scroll.at;
  const was = scroll.y;
  const before = scroll.speed;
  scroll.speed = step > 0 && step < 120 ? 0.6 * ((y - was) / step) + 0.4 * before : 0;
  scroll.y = y;
  scroll.at = now;
  if (!flinging || fingers > 0) return;
  clearTimeout(flingTimer);
  flingTimer = setTimeout(() => { flinging = false; }, FLING_IDLE);
  const end = scrollEnd();
  // The last step stops short at the end: the speed it came with is the one before it.
  const speed = Math.abs(before) > Math.abs(scroll.speed) && Math.sign(before) === Math.sign(scroll.speed) ? before : scroll.speed;
  if (y <= 0.5 && was > 0.5 && speed < 0) {
    flinging = false;
    absorb('top', speed);
  } else if (end > 0 && y >= end - 0.5 && was < end - 0.5 && speed > 0) {
    flinging = false;
    absorb('bottom', speed);
  }
}

/** Installs the ends described above; on a computer's mouse and trackpad nothing changes. */
export function installOverscroll() {
  scroll.y = window.scrollY;
  scroll.at = performance.now();
  document.addEventListener('touchstart', touchStart, { passive: true, capture: true });
  document.addEventListener('touchmove', touchMove, { passive: true, capture: true });
  document.addEventListener('touchend', touchEnd, { passive: true, capture: true });
  document.addEventListener('touchcancel', touchEnd, { passive: true, capture: true });
  window.addEventListener('scroll', scrolled, { passive: true });
}

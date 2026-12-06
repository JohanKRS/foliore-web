// The app's move between the library and a book (navigation/FolioreNavHost.kt,
// routeEnterTransition and routeExitTransition): the new screen slides in from
// the side in 360 ms while it fades in, and the old one slides out the other way
// while it fades out. The bottom bar stays where it is: Library and the account
// move apart, the book in the middle stays (Continue becomes Read) and
// the book's other actions pop in beside it. The motion itself is in app.css
// (::view-transition-*); browsers without view transitions, and people who ask
// for less motion, change screens at once, as before.

let token = 0;
let waiting = null;
// How long the browser may take to start a slide before the screen changes without it.
const STUCK_MS = 1500;
let systemAnimates = false;

// A back swipe the browser animates itself should not be animated twice.
window.addEventListener('popstate', (event) => {
  systemAnimates = Boolean(event.hasUAVisualTransition);
});

/** Called by a screen once it shows what it is about, so the slide shows it too. */
export function pageReady() {
  if (waiting) waiting();
}

// From one book to the next or the previous one (the arrow keys on a book's page), the page slides the same way.
let sideways = null;

/** Called just before a book's page moves to the book after it ('next') or before it ('previous'). */
export function slideTo(direction) {
  sideways = direction;
}

/**
 * 'forward' from the library to a book, 'back' from a book to the library,
 * 'next' or 'previous' from a book to another (see slideTo), otherwise null.
 * On a phone Settings' list and each of its sections move the same way.
 */
export function routeDirection(from, to) {
  const side = sideways;
  sideways = null;
  // The library, a series' screen opened from its stack, then a book.
  const shelf = (route) => route.page === 'library' || route.page === 'series';
  if (from.page === 'library' && to.page === 'series') return 'forward';
  if (from.page === 'series' && to.page === 'library') return 'back';
  if (shelf(from) && to.page === 'book') return 'forward';
  if (from.page === 'book' && shelf(to)) return 'back';
  if (from.page === 'book' && to.page === 'book' && from.id !== to.id) return side;
  // Only where Settings is a list of pages (a phone): on a computer a section changes beside the list, in place.
  if (from.page === 'settings' && to.page === 'settings' && !from.id !== !to.id
    && document.querySelector('.settings-layout.paged')) return to.id ? 'forward' : 'back';
  return null;
}

/**
 * Runs update(), which shows the next screen, inside a view transition. The new
 * screen is captured once it calls pageReady(), or after 600 ms at most (a book
 * still loading then appears on its own, without the slide waiting for it).
 */
export function navigate(direction, update) {
  const animated = direction && !systemAnimates && typeof document.startViewTransition === 'function'
    && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  systemAnimates = false;
  if (!animated) {
    update();
    return;
  }
  if (waiting) waiting();
  const root = document.documentElement;
  const mine = ++token;
  root.dataset.navigation = direction;
  delete root.dataset.sliding;
  // The next screen shows once, whether the browser or the watch below shows it.
  let shown = false;
  const show = () => {
    if (shown) return;
    shown = true;
    update();
  };
  let transition;
  try {
    transition = document.startViewTransition(() => new Promise((resolve) => {
      // The browser has its picture of the old screen by now (the frame it took it in is shown as it is): from here the
      // bars may hand their tint to the slide's glass (see the bars' glass in app.css).
      if (token === mine) root.dataset.sliding = '';
      const done = () => {
        clearTimeout(timer);
        if (waiting === done) waiting = null;
        resolve();
      };
      const timer = setTimeout(done, 600);
      waiting = done;
      show();
    }));
  } catch {
    delete root.dataset.navigation;
    delete root.dataset.sliding;
    show();
    return;
  }
  // A browser that never gets to the slide (a page left half asleep in the background) must not keep the screen from
  // changing: after a moment it changes without the slide.
  const watch = setTimeout(() => {
    if (shown) return;
    transition.skipTransition();
    show();
  }, STUCK_MS);
  // Kept one frame past the slide: the bars' tint comes back from the slide's own glass in that frame, and
  // data-navigation keeps it from fading in as when books are chosen (see the bars' glass in app.css).
  transition.finished.finally(() => {
    clearTimeout(watch);
    if (token !== mine) return;
    requestAnimationFrame(() => {
      if (token !== mine) return;
      delete root.dataset.navigation;
      delete root.dataset.sliding;
    });
  });
}

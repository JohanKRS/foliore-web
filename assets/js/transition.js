// The app's move between the library and a book (navigation/FolioreNavHost.kt,
// routeEnterTransition and routeExitTransition): the new screen slides in from
// the side in 360 ms while it fades in, and the old one slides out the other way
// while it fades out. The bottom bar stays where it is; on a phone the book's
// actions rise into it, on a larger screen Library, Trash and Settings move to
// the left one after the other and the actions fade in. The motion itself is in
// app.css (::view-transition-*); browsers without view transitions, and people
// who ask for less motion, change screens at once, as before.

let token = 0;
let waiting = null;
let systemAnimates = false;

// A back swipe the browser animates itself should not be animated twice.
window.addEventListener('popstate', (event) => {
  systemAnimates = Boolean(event.hasUAVisualTransition);
});

/** Called by a screen once it shows what it is about, so the slide shows it too. */
export function pageReady() {
  if (waiting) waiting();
}

/** 'forward' from the library to a book, 'back' from a book to the library, otherwise null. */
export function routeDirection(from, to) {
  if (from.page === 'library' && to.page === 'book') return 'forward';
  if (from.page === 'book' && to.page === 'library') return 'back';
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
  const root = document.documentElement;
  const mine = ++token;
  root.dataset.navigation = direction;
  const transition = document.startViewTransition(() => new Promise((resolve) => {
    const done = () => {
      clearTimeout(timer);
      if (waiting === done) waiting = null;
      resolve();
    };
    const timer = setTimeout(done, 600);
    waiting = done;
    update();
  }));
  transition.finished.finally(() => {
    if (token === mine) delete root.dataset.navigation;
  });
}

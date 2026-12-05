// Back in the installed app, as in an app: it retraces the way to the library,
// step by step, and Back on the library closes the app. A browser keeps every
// screen seen in its history, so after ten books opened from the library and
// left for it again, Back went through all ten again. Here, in the installed
// app, a move to a screen that is already a step back goes back to it instead
// of adding it again:
// - the library (from Library, Foliore, Esc or a book's Back) goes back to the
//   first screen, the library the app opened on, and what came after is dropped
//   at the next screen opened;
// - a screen that is the one just before (a book's Back to its series or to the
//   statistics, the reader's Back to the book it was opened from) goes back to it;
// - the reader's Back to a book it was not opened from takes the reader's place.
// An app opened on another screen (a link to a book) gets the library before it
// at the first touch. The windows and sheets that Back closes keep their own
// entries. A browser's tab keeps its history as it was, and so do browsers
// without the Navigation API (it tells which screens are behind).

import { runsInstalled } from './pwa.js';
import { LIBRARY, backPlan, screenOf } from './back-model.js';

/**
 * The screen of a history entry. Foliore's pages send no referrer, so the
 * browser hides the address of another page's entries (the reader's, or the
 * library's from the reader): each entry also keeps its screen in its
 * Navigation API state.
 */
function screenOfEntry(entry, base) {
  if (entry.url) return screenOf(entry.url, base);
  let state = null;
  try {
    state = entry.getState();
  } catch {
    // Not readable: unknown.
  }
  return state && typeof state.foliore === 'string' ? state.foliore : null;
}

/** Installs the installed app's Back (see above); does nothing in a browser's tab. */
export function installAppBack() {
  const navigation = window.navigation;
  if (!navigation || typeof navigation.entries !== 'function' || typeof navigation.traverseTo !== 'function') return;
  const base = location.href;
  const reader = document.documentElement.dataset.page === 'reader';

  // Every entry of this page keeps its screen (above), in a browser's tab too: the app can be installed later.
  const mark = () => {
    const screen = screenOf(location.href, base);
    try {
      if (screen && navigation.currentEntry?.getState()?.foliore !== screen) navigation.updateCurrentEntry({ state: { foliore: screen } });
    } catch {
      // A page being left: its entry keeps what it had.
    }
  };
  mark();
  navigation.addEventListener('currententrychange', mark);

  navigation.addEventListener('navigate', (event) => {
    // A screen opened by a link or an address, not a window's own entry (history.pushState) nor Back itself.
    if (event.navigationType !== 'push' || !event.cancelable || !runsInstalled()) return;
    if (!event.hashChange && event.destination.sameDocument) return;
    if (event.downloadRequest != null || event.formData) return;
    const entries = navigation.entries();
    const current = navigation.currentEntry?.index ?? -1;
    if (current < 0) return;
    const plan = backPlan(entries.map((entry) => screenOfEntry(entry, base)), current, screenOf(event.destination.url, base));
    if (!plan) return;
    event.preventDefault();
    const url = event.destination.url;
    // After this navigation is let go.
    setTimeout(() => {
      if (plan === 'replace') location.replace(url);
      else {
        const { committed, finished } = navigation.traverseTo(entries[plan.to].key);
        committed.catch(() => {});
        finished.catch(() => {});
      }
    }, 0);
  });

  if (reader) return;
  // An app opened on a book (or any screen other than the library) gets the library behind it, so that Back goes
  // there before closing. At the first touch or key: an entry added before one, Chrome's Back would skip.
  const root = () => {
    window.removeEventListener('pointerup', root, true);
    window.removeEventListener('keydown', root, true);
    if (!runsInstalled() || navigation.currentEntry?.index !== 0) return;
    const here = screenOf(location.href, base);
    if (!here || here === LIBRARY || here.startsWith('read:')) return;
    const { state } = history;
    const address = location.href;
    history.replaceState(null, '', location.pathname);
    history.pushState(state, '', address);
  };
  window.addEventListener('pointerup', root, true);
  window.addEventListener('keydown', root, true);
}

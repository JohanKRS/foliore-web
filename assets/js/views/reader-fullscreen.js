// The reader's full screen in the installed app on a phone or tablet: from the
// first touch in the reader until it is left, the page has the whole screen,
// without Android's status and navigation bars (the Fullscreen API). The
// browser shows its notice on how to leave it once, as it starts, not each time
// the reader's bars come and go. Android's Back, and leaving the app, end it:
// the reader's bars come back if they were away, and the next touch starts it
// again.
//
// Browsers only grant the full screen to a tap or a key, so enter() is called
// from the gesture itself, not from an effect after it. A browser tab keeps its
// address bar, and iPhone and iPad are left out: Safari only puts videos in
// full screen on an iPhone, and puts a close button over the page on an iPad.

import { useEffect, useRef } from '../lib.js';
import { isApple, runsInstalled } from '../pwa.js';

/** True where the reader takes the whole screen: the installed app, on a touch screen, outside Apple's. */
export function systemFullscreenHere() {
  return runsInstalled() && !isApple() && window.matchMedia('(hover: none)').matches
    && Boolean(document.fullscreenEnabled) && typeof document.documentElement.requestFullscreen === 'function';
}

/**
 * immersive: the reader's bars are away. onLeft: the system ended the full
 * screen (Back) with them away, so they come back.
 * Returns enter(), for the gestures in the reader.
 */
export function useSystemFullscreen({ immersive, onLeft }) {
  const state = useRef({ on: false });
  Object.assign(state.current, { immersive, onLeft });

  const enter = useRef(() => {
    const now = state.current;
    if (now.on || document.fullscreenElement) return;
    // The end of a scroll is no gesture the browser grants it to.
    if (navigator.userActivation && !navigator.userActivation.isActive) return;
    if (!systemFullscreenHere()) return;
    now.on = true;
    try {
      Promise.resolve(document.documentElement.requestFullscreen({ navigationUI: 'hide' })).catch(() => { now.on = false; });
    } catch {
      now.on = false;
    }
  }).current;

  useEffect(() => {
    const now = state.current;
    const changed = () => {
      if (document.fullscreenElement || !now.on) return;
      now.on = false;
      if (now.immersive) now.onLeft();
    };
    const refused = () => { now.on = false; };
    // A touch around the book (the book's own frame passes its touches on), except on a link that leaves the reader.
    const touched = (event) => {
      if (event.pointerType !== 'mouse' && !event.target.closest?.('a[href]')) enter();
    };
    document.addEventListener('fullscreenchange', changed);
    document.addEventListener('fullscreenerror', refused);
    window.addEventListener('pointerup', touched, true);
    return () => {
      document.removeEventListener('fullscreenchange', changed);
      document.removeEventListener('fullscreenerror', refused);
      window.removeEventListener('pointerup', touched, true);
      if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    };
  }, []);

  return enter;
}

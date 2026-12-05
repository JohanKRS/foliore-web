// The reader's full screen in the installed app on a phone or tablet: when the
// reader's bars go away (a tap in the middle of the page, F or the full-screen
// button), Android's status and navigation bars go too, through the Fullscreen
// API, and they come back with the reader's bars. Android's Back, which leaves
// the full screen first, brings the reader's bars back as well.
//
// Browsers only grant the full screen to a tap or a key, so enter() is called
// from the gesture itself, not from an effect after it. A browser tab keeps its
// address bar, and iPhone and iPad are left out: Safari only puts videos in
// full screen on an iPhone, and puts a close button over the page on an iPad.
//
// The window grows when Android's bars go, and the pages would be laid out
// again for it, moving the text to other pages: with pages, the page keeps the
// size it had (held) until Android's bars are back. A scroll just shows more.

import { useEffect, useRef, useState } from '../lib.js';
import { isApple, runsInstalled } from '../pwa.js';
import { keepHeld } from '../fullscreen-model.js';

/** True where hiding the reader's bars also hides the system's: the installed app, on a touch screen, outside Apple's. */
export function systemFullscreenHere() {
  return runsInstalled() && !isApple() && window.matchMedia('(hover: none)').matches
    && Boolean(document.fullscreenEnabled) && typeof document.documentElement.requestFullscreen === 'function';
}

function leave() {
  if (!document.fullscreenElement) return;
  try {
    document.exitFullscreen()?.catch?.(() => {});
  } catch {
    // Already left.
  }
}

/**
 * immersive: the reader's bars are away. holdPages: the book is laid out in
 * pages. page: the element the book is laid out in. onLeft: the system left the
 * full screen on its own (Back), so the reader's bars come back.
 * Returns { enter, held }: enter() from the gesture that hides the bars, and the
 * size the page is held at, or null.
 */
export function useSystemFullscreen({ immersive, holdPages, page, onLeft }) {
  const [held, setHeld] = useState(null);
  const state = useRef({ on: false });
  Object.assign(state.current, { immersive, holdPages, onLeft, held });

  const enter = useRef(() => {
    const now = state.current;
    if (now.on || document.fullscreenElement || !systemFullscreenHere()) return;
    const box = now.holdPages ? page.current?.getBoundingClientRect() : null;
    if (box?.width && box.height) {
      setHeld({ width: box.width, height: box.height, windowWidth: window.innerWidth, windowHeight: window.innerHeight });
    }
    now.on = true;
    const failed = () => {
      now.on = false;
      setHeld(null);
    };
    try {
      Promise.resolve(document.documentElement.requestFullscreen({ navigationUI: 'hide' })).catch(failed);
    } catch {
      failed();
    }
  }).current;

  // The reader's bars back, from anywhere (a tap, Esc, the conversation): Android's come back with them.
  useEffect(() => {
    if (!immersive) leave();
  }, [immersive]);

  useEffect(() => {
    const now = state.current;
    let timer = 0;
    const release = () => {
      clearTimeout(timer);
      timer = 0;
      setHeld(null);
    };
    // Asked for and not there yet counts as in it: Android can resize the window before the browser says so.
    const measure = () => {
      if (now.held && !keepHeld(now.held, window.innerWidth, window.innerHeight, now.on || Boolean(document.fullscreenElement))) release();
    };
    const changed = () => {
      if (document.fullscreenElement) {
        // The bars were asked back before the full screen came.
        if (!now.immersive) leave();
        return;
      }
      if (!now.on) return;
      now.on = false;
      if (now.immersive) now.onLeft();
      // The page keeps its size until the window is back to its own, or a second at most.
      clearTimeout(timer);
      timer = setTimeout(release, 1000);
      measure();
    };
    const refused = () => {
      now.on = false;
      release();
    };
    document.addEventListener('fullscreenchange', changed);
    document.addEventListener('fullscreenerror', refused);
    window.addEventListener('resize', measure);
    return () => {
      document.removeEventListener('fullscreenchange', changed);
      document.removeEventListener('fullscreenerror', refused);
      window.removeEventListener('resize', measure);
      clearTimeout(timer);
      leave();
    };
  }, []);

  return { enter, held };
}

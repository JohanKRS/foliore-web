// Preact and htm, vendored so the app needs no build step and loads nothing
// from other sites.
import { h, render, Fragment, Component, createContext } from '../vendor/preact/preact.module.js';
import { useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext } from '../vendor/preact/hooks.module.js';
import htm from '../vendor/htm/htm.module.js';

export const html = htm.bind(h);
export { h, render, Fragment, createContext, useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext };

/**
 * A computer (a mouse) or a tablet turned sideways: the navigation is at the top and a thin strip at the
 * bottom. A tablet held upright keeps the app's bars. Kept the same as the "desktop" queries in app.css.
 */
export const WIDE = '(min-width: 840px) and (hover: hover), (min-width: 840px) and (orientation: landscape)';

/**
 * A tablet held upright, and anything wider: what the header opens opens under it, as on a computer (the
 * AI's list, the library's filters, the conversation about the library as a column, the search as a field
 * always open). Narrower, a phone, it rises from the bottom. The bottom bar is the app's below WIDE.
 */
export const ROOMY = '(min-width: 840px)';

/** A computer: a mouse or a trackpad, which can hover. A phone or a tablet answers no, even turned sideways. */
export const MOUSE = '(hover: hover) and (pointer: fine)';

/** True while the media query matches, kept up to date as the window turns or changes size. */
export function useMedia(query) {
  const [matches, setMatches] = useState(() => window.matchMedia(query).matches);
  useEffect(() => {
    const list = window.matchMedia(query);
    const change = () => setMatches(list.matches);
    list.addEventListener('change', change);
    change();
    return () => list.removeEventListener('change', change);
  }, [query]);
  return matches;
}

/** Shallow prop memoization that also invalidates automatically on interface language change. */
export function memo(fn, comparer) {
  return class Memo extends Component {
    shouldComponentUpdate(next) {
      const lang = document.documentElement.lang;
      if (this._lang !== lang) {
        this._lang = lang;
        return true;
      }
      if (comparer) return !comparer(this.props, next);
      const prev = this.props;
      for (const k in prev) if (!(k in next)) return true;
      for (const k in next) if (prev[k] !== next[k]) return true;
      return false;
    }

    render(props) {
      this._lang = document.documentElement.lang;
      return h(fn, props);
    }
  };
}

// The app's paper and its dark backgrounds, as in app.css and app/src/Pwa.php.
const PAPER = '#F8F3EA';
const DARK = '#111411';
const DARKER = '#0B0C0B';

export function applyTheme(theme, darkBackground) {
  const root = document.documentElement;
  root.dataset.theme = ['light', 'dark'].includes(theme) ? theme : 'system';
  // The dark theme's background: the standard one, or a darker one (not black). Left as it is when not given.
  if (darkBackground !== undefined) root.dataset.dark = darkBackground === 'darker' ? 'darker' : 'standard';
  const dark = root.dataset.dark === 'darker' ? DARKER : DARK;
  setThemeColor(root.dataset.theme === 'dark' ? dark : PAPER, root.dataset.theme === 'light' ? PAPER : dark);
}

// The installed app's status bar on Android, where the browser paints it (app/src/Pwa.php).
const STATUS_BAR = '#000000';
const installed = window.matchMedia('(display-mode: standalone)');
const isAndroid = /Android/i.test(navigator.userAgent);
let asked = null;
let shown = '';

/** How far the page runs under the status bar: 0 unless the browser draws the installed app from edge to edge. */
function safeAreaTop() {
  const probe = document.createElement('div');
  probe.style.setProperty('position', 'fixed');
  probe.style.setProperty('visibility', 'hidden');
  probe.style.setProperty('height', 'env(safe-area-inset-top, 0px)');
  (document.body || document.documentElement).append(probe);
  const height = probe.getBoundingClientRect().height;
  probe.remove();
  return height;
}

/**
 * True when Android paints the installed app's status bar itself, in the
 * page's theme colour. The bar is black then, since it cannot be the header's
 * glass. When the browser draws the page under the status bar, the header
 * reaches the top of the screen and the theme colour only picks the colour of
 * the clock, so it stays the page's.
 */
function paintedStatusBar() {
  return isAndroid && installed.matches && safeAreaTop() === 0;
}

/**
 * The colour of the browser's bars, and of the installed app's title and
 * status bars: one colour, or one for the light and one for the dark system
 * theme.
 */
export function setThemeColor(light, dark = light) {
  asked = [light, dark];
  if (paintedStatusBar()) light = dark = STATUS_BAR;
  if (shown === `${light} ${dark}`) return;
  shown = `${light} ${dark}`;
  document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => meta.remove());
  const add = (color, media) => {
    const meta = document.createElement('meta');
    meta.name = 'theme-color';
    meta.content = color;
    if (media) meta.media = media;
    document.head.append(meta);
  };
  if (light === dark) {
    add(light);
  } else {
    add(light, '(prefers-color-scheme: light)');
    add(dark, '(prefers-color-scheme: dark)');
  }
}

// Installing the app, turning the screen or a browser that starts drawing under the status bar changes who paints it.
let resizeTimer = 0;
const repaint = () => { if (asked) setThemeColor(...asked); };
installed.addEventListener?.('change', repaint);
if (isAndroid) {
  window.addEventListener('resize', () => {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(repaint, 120);
  }, { passive: true });
}

/**
 * The address of a file under assets/ with the page's asset stamp, which
 * changes with each update, so a host's cache never serves an old copy.
 */
export function assetUrl(path) {
  const stamp = document.documentElement.dataset.assets;
  return stamp ? `${path}?v=${encodeURIComponent(stamp)}` : path;
}

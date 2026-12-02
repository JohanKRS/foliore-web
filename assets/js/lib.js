// Preact and htm, vendored so the app needs no build step and loads nothing
// from other sites.
import { h, render, Fragment, createContext } from '../vendor/preact/preact.module.js';
import { useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext } from '../vendor/preact/hooks.module.js';
import htm from '../vendor/htm/htm.module.js';

export const html = htm.bind(h);
export { h, render, Fragment, createContext, useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext };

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
  return /Android/i.test(navigator.userAgent) && installed.matches && safeAreaTop() === 0;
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
const repaint = () => { if (asked) setThemeColor(...asked); };
installed.addEventListener?.('change', repaint);
window.addEventListener('resize', repaint);

/**
 * The address of a file under assets/ with the page's asset stamp, which
 * changes with each update, so a host's cache never serves an old copy.
 */
export function assetUrl(path) {
  const stamp = document.documentElement.dataset.assets;
  return stamp ? `${path}?v=${encodeURIComponent(stamp)}` : path;
}

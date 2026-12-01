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

/**
 * The colour of the browser's bars, and of the installed app's title and
 * status bars: one colour, or one for the light and one for the dark system
 * theme.
 */
export function setThemeColor(light, dark = light) {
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

/**
 * The address of a file under assets/ with the page's asset stamp, which
 * changes with each update, so a host's cache never serves an old copy.
 */
export function assetUrl(path) {
  const stamp = document.documentElement.dataset.assets;
  return stamp ? `${path}?v=${encodeURIComponent(stamp)}` : path;
}

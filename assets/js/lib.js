// Preact and htm, vendored so the app needs no build step and loads nothing
// from other sites.
import { h, render, Fragment, createContext } from '../vendor/preact/preact.module.js';
import { useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext } from '../vendor/preact/hooks.module.js';
import htm from '../vendor/htm/htm.module.js';

export const html = htm.bind(h);
export { h, render, Fragment, createContext, useState, useEffect, useLayoutEffect, useRef, useCallback, useMemo, useId, useContext };

export function applyTheme(theme, darkBackground) {
  const root = document.documentElement;
  root.dataset.theme = ['light', 'dark'].includes(theme) ? theme : 'system';
  // The dark theme's background: the standard one, or a darker one (not black). Left as it is when not given.
  if (darkBackground !== undefined) root.dataset.dark = darkBackground === 'darker' ? 'darker' : 'standard';
}

/**
 * The address of a file under assets/ with the page's asset stamp, which
 * changes with each update, so a host's cache never serves an old copy.
 */
export function assetUrl(path) {
  const stamp = document.documentElement.dataset.assets;
  return stamp ? `${path}?v=${encodeURIComponent(stamp)}` : path;
}

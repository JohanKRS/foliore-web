// On a phone and a tablet, Back first closes what is open on the screen, as in
// an app: the library's search, then the choosing of books, before it leaves
// the screen (or, on the library of the installed app, closes the app). Each
// has an entry of its own in the history, added as it opens and taken out as
// it is closed on the screen (its X, Esc, the last book unchosen, an action
// that ends the choosing); Back goes to the entry before it, which closes it.
// An entry left from a layer closed since (the search cleared on another
// screen) is skipped. A computer keeps its browser's Back for screens.

import { useEffect, useMedia, useRef } from '../lib.js';
import { layerPlan, layersClosed } from '../back-model.js';

/** A phone, a tablet either way up, or a window as narrow as a phone's. */
export const BACK_CLOSES = '(max-width: 839.98px), (hover: none)';

const KEY = 'folioreLayers';

/** The layers the history's current entry has open; null when the entry is another's (a menu's, a card's). */
function listed() {
  const { state } = history;
  if (state === null || state === undefined) return [];
  return Array.isArray(state[KEY]) ? state[KEY] : null;
}

// A Back of ours on its way (an entry taken out as its layer closed on the screen): its popstate is not the
// person's Back. Told apart before the screens' own listeners hear it, this one being added first.
let ours = false;
let oursTimer = 0;
let lastWasOurs = false;
window.addEventListener('popstate', () => {
  lastWasOurs = ours;
  ours = false;
  clearTimeout(oursTimer);
});

function goBack() {
  ours = true;
  clearTimeout(oursTimer);
  oursTimer = setTimeout(() => { ours = false; }, 1000);
  history.back();
}

/** Brings the history in line with the layers open (names, in the order they opened). */
function follow(open) {
  if (ours) return;
  const layers = listed();
  if (layers === null) return;
  const plan = layerPlan(layers, open, window.navigation?.canGoBack ?? true);
  if (plan === 'back') {
    goBack();
    return;
  }
  if (plan.replace) history.replaceState(plan.replace.length ? { [KEY]: plan.replace } : null, '');
  for (const entry of plan.push) history.pushState({ [KEY]: entry }, '');
}

/**
 * Lets Back close a screen's layers: [{ name, open, close }], in the order
 * they open (the search before the choosing). close() closes the layer on the
 * screen without touching the history.
 */
export function useBackLayers(layers) {
  const enabled = useMedia(BACK_CLOSES);
  const latest = useRef(null);
  latest.current = { layers, enabled };
  const openNow = () => (latest.current.enabled ? latest.current.layers.filter((layer) => layer.open).map((layer) => layer.name) : []);
  const open = openNow().join(' ');

  useEffect(() => {
    follow(openNow());
  }, [open]);

  useEffect(() => {
    // A link to another screen fires popstate too, on its way out: the layers stay as they are for Back to it.
    const address = location.href;
    const back = () => {
      if (location.href !== address) return;
      const now = openNow();
      if (lastWasOurs) {
        follow(now);
        return;
      }
      const layers = listed();
      if (layers === null) return;
      const closed = layersClosed(layers, now);
      for (const name of closed) latest.current.layers.find((layer) => layer.name === name)?.close();
      follow(now.filter((name) => !closed.includes(name)));
    };
    window.addEventListener('popstate', back);
    return () => window.removeEventListener('popstate', back);
  }, []);
}

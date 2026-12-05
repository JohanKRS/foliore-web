// Which screen an address shows and where a move goes in the installed app's
// history (app-back.js), apart so that it can be tested without a browser:
//   node --test tests/reader/*.test.mjs

export const LIBRARY = '#/library';

/**
 * The screen an address shows in this Foliore (base is its folder's address):
 * '#/library', another screen's '#/...', 'read:<book>' for the reader, or null
 * for anything else (another site, a download, the API).
 */
export function screenOf(href, base) {
  let url;
  let root;
  try {
    url = new URL(href, base);
    root = new URL('./', base);
  } catch {
    return null;
  }
  if (url.origin !== root.origin) return null;
  if (url.pathname !== root.pathname && url.pathname !== `${root.pathname}index.php`) return null;
  const params = new URLSearchParams(url.search);
  if (params.has('read')) return `read:${params.get('read')}`;
  if ([...params.keys()].length) return null;
  let hash = url.hash;
  try {
    hash = decodeURIComponent(hash);
  } catch {
    // Kept as it is.
  }
  return hash === '' || hash === '#' || hash === '#/' ? LIBRARY : hash;
}

/**
 * What a move to destination becomes, given the history's screens (entries,
 * oldest first, with current the index of the screen shown): { to: index } to
 * go back to that screen, 'replace' to take the current one's place, or null
 * to add it as a browser does.
 */
export function backPlan(entries, current, destination) {
  if (!destination || destination.startsWith('read:')) return null;
  if (destination === LIBRARY) {
    const first = entries.slice(0, current).findIndex((screen) => screen === LIBRARY);
    return first === -1 ? null : { to: first };
  }
  if (current > 0 && entries[current - 1] === destination) return { to: current - 1 };
  if (entries[current]?.startsWith('read:')) return 'replace';
  return null;
}

/**
 * What Back closes on a screen whose layers (the library's search, the
 * choosing of books) each have an entry in the history: the layers open now
 * (open, in the order they opened) that the entry Back went to (listed, the
 * layers it has open) does not have.
 */
export function layersClosed(listed, open) {
  return open.filter((name) => !listed.includes(name));
}

/**
 * How the history follows the layers open on a screen, so that Back closes the
 * one opened last: listed are the layers the current entry has open, open those
 * open now, in the order they opened. 'back' when the entry's last layer was
 * closed on the screen (its entry goes, and then the same again from the entry
 * before it); otherwise { replace, push }: the current entry's layers without
 * those closed (null when none was), and the entries to add, one for each
 * layer opened. With no entry behind, nothing goes back: the entry is replaced.
 */
export function layerPlan(listed, open, canGoBack = true) {
  const last = listed[listed.length - 1];
  if (last !== undefined && !open.includes(last) && canGoBack) return 'back';
  const kept = listed.filter((name) => open.includes(name));
  const push = [];
  let layers = kept;
  for (const name of open) {
    if (layers.includes(name)) continue;
    layers = [...layers, name];
    push.push(layers);
  }
  return { replace: kept.length === listed.length ? null : kept, push };
}

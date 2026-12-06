// A page opened before an update of the server goes on running the scripts of
// the version it was opened with, against a server that now runs another. In
// the installed app the page can stay open for days, so it changes over by
// itself: every answer of the server names its version (X-Foliore-Version),
// and once it is not the page's own, the next move to another screen loads the
// page again, on that screen, with the new version's scripts.

const VERSION_HEADER = 'X-Foliore-Version';
// The version a reload was asked for, once per version: a page that comes back old (a cache in the way) is left.
const RELOADED_KEY = 'foliore.reloadedFor';

const own = document.documentElement.dataset.version || null;
const ownAssets = document.documentElement.dataset.assets || null;
let server = null;
// The service worker of other files took over (it says so as it starts, see pwa.js).
let assetsChanged = false;

/** Notes the version the server named in an answer (api.js calls it for every answer). */
export function noteServerVersion(response) {
  const version = response?.headers?.get(VERSION_HEADER);
  if (version) server = version;
}

/** Notes the files the service worker that took over keeps (their stamp). */
export function noteAssets(stamp) {
  if (stamp && ownAssets && stamp !== ownAssets) assetsChanged = true;
}

/** True once the server has said it runs a version other than this page's, or its files changed. */
export function outdated() {
  return Boolean(own && server && server !== own) || assetsChanged;
}

/**
 * Loads the page again, with the server's version, if this one is outdated:
 * true when it does. Called where the screen changes anyway, so nothing typed
 * on the screen being left is lost by it.
 */
export function reloadIfOutdated() {
  if (!outdated() || navigator.onLine === false) return false;
  return reloadOnce(server && server !== own ? server : `${own}:${ownAssets}`);
}

/**
 * A screen's script that cannot be loaded, usually a page older than the
 * server's files (or half the old version, half the new): loaded again, once.
 */
export function reloadAfterFailedImport() {
  if (navigator.onLine === false) return false;
  return reloadOnce(`${own}:${ownAssets}:import`);
}

function reloadOnce(mark) {
  try {
    if (sessionStorage.getItem(RELOADED_KEY) === mark) return false;
    sessionStorage.setItem(RELOADED_KEY, mark);
  } catch {
    // Without a way to tell whether it already tried, it does not try.
    return false;
  }
  location.reload();
  return true;
}

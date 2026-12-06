import { html, useCallback, useEffect, useMemo, useRef, useState } from '../lib.js';
import { DATA_PROBE_TEXT, api, isPubliclyReadable, onSignedOut as whenSignedOut } from '../api.js';
import { language, t } from '../i18n.js';
import { ebookFormat, useUploads } from '../uploads.js';
import { navigate, routeDirection } from '../transition.js';
import { reloadAfterFailedImport, reloadIfOutdated } from '../version.js';
import { shortcut } from '../keys.js';
import { coverUrl } from '../format.js';
import { forgetBooks, forgetDetails, loadList, rememberSummaries } from '../books.js';
import { resetConversations } from '../conversations.js';
import { resetAiStatus } from './ai.js';
import { resetCoverChoices } from './ai-covers.js';
import { Notice, PhpMissingNotice, Snackbar } from './common.js';
import { ChromeContext, openSettingsAt } from './chrome.js';
import { BookView } from './book.js';
import {
  LibraryView, booksBeingRead, cameFromStats, coverShape, forgetLibraryPlace, forgetSeriesHome, libraryNeighbours, openingBook, returningFrom,
} from './library.js';
import { DuplicatesDialog, UploadPanel } from './import.js';
import { useShortcutsList } from './shortcuts.js';
import { LibraryChatHost } from './library-chat.js';

const PAGES = ['library', 'stats', 'settings', 'trash', 'covers', 'conversations'];

// Secondary pages are loaded on demand so opening the library does not parse Settings, Updates, Covers or Trash.
const lazyViews = { stats: null, settings: null, trash: null, covers: null, conversations: null };
let resetSettings = null;
let resetStats = null;
const lazyLoaders = {
  settings: () => import('./settings.js').then((m) => {
    lazyViews.settings = m.SettingsView;
    resetSettings = m.resetSettingsSection;
    return m.SettingsView;
  }),
  stats: () => import('./stats.js').then((m) => {
    lazyViews.stats = m.StatsView;
    resetStats = m.forgetStats;
    return m.StatsView;
  }),
  trash: () => import('./trash.js').then((m) => { lazyViews.trash = m.TrashView; return m.TrashView; }),
  covers: () => import('./covers.js').then((m) => { lazyViews.covers = m.CoversView; return m.CoversView; }),
  conversations: () => import('./conversations.js').then((m) => { lazyViews.conversations = m.ConversationsView; return m.ConversationsView; }),
};

function safeDecode(value) {
  try {
    return decodeURIComponent(value);
  } catch {
    return null;
  }
}

/**
 * #/library, #/series/<name>, #/stats, #/settings, #/settings/<section>, #/trash, #/covers, #/covers/<id>, #/conversations
 * and #/book/<id>.
 */
function routeFromHash() {
  const path = location.hash.replace(/^#\/?/, '');
  if (path.startsWith('settings/')) {
    const id = safeDecode(path.slice(9));
    return id ? { page: 'settings', id } : { page: 'settings' };
  }
  if (path.startsWith('series/')) {
    const name = safeDecode(path.slice(7));
    return name && name.trim() ? { page: 'series', id: name } : { page: 'library' };
  }
  if (path.startsWith('book/')) {
    const id = safeDecode(path.slice(5));
    return id ? { page: 'book', id } : { page: 'library' };
  }
  if (path.startsWith('covers/')) {
    const id = safeDecode(path.slice(7));
    return id ? { page: 'covers', id } : { page: 'covers' };
  }
  return { page: PAGES.includes(path) ? path : 'library' };
}

/** The book being read: the one opened last that is not finished. For the bottom bar's Continue. */
function bookBeingRead(books) {
  const [book] = booksBeingRead(books);
  if (!book) return null;
  return {
    id: book.id, title: book.title, cover: coverUrl(book.id, book.cover), shape: coverShape(book.cover), fraction: book.reading.fraction ?? null,
  };
}

/** Files dropped on the page, folders included (their EPUBs, at any depth). */
async function droppedFiles(dataTransfer) {
  const entries = [...(dataTransfer.items || [])]
    .map((item) => (item.kind === 'file' && item.webkitGetAsEntry ? item.webkitGetAsEntry() : null));
  if (!entries.length || entries.some((entry) => entry === null)) return [...dataTransfer.files];
  const files = [];
  const readAll = (reader) => new Promise((resolve, reject) => {
    const all = [];
    const next = () => reader.readEntries((batch) => (batch.length ? (all.push(...batch), next()) : resolve(all)), reject);
    next();
  });
  async function walk(entry, depth) {
    if (entry.isFile) {
      const file = await new Promise((resolve, reject) => entry.file(resolve, reject));
      // Inside folders only books count; a single dropped file is always tried, to say why it failed.
      if (depth === 0 || ebookFormat(file.name) !== null) files.push(file);
    } else if (entry.isDirectory && depth < 8) {
      for (const child of await readAll(entry.createReader())) await walk(child, depth + 1);
    }
  }
  for (const entry of entries) await walk(entry, 0);
  return files;
}

export function SignedInView({ state, onSignedOut, onLanguage }) {
  const [route, setRoute] = useState(routeFromHash());
  const [, setLazyReady] = useState(0);
  // The account as the page shows it: a photo chosen in Settings appears at once.
  const [account, setAccount] = useState(state.account);
  const [dataExposed, setDataExposed] = useState(false);
  // A newer version on GitHub, for the dot on Settings (administrators only).
  const [update, setUpdate] = useState(state.update || null);
  const [books, setBooks] = useState(null);
  const [trashCount, setTrashCount] = useState(0);
  // The books just moved to the Trash, for the snackbar's Undo.
  const [trashed, setTrashed] = useState(null);
  const [booksError, setBooksError] = useState(null);
  const [dragging, setDragging] = useState(false);
  const [reviewing, setReviewing] = useState(false);
  // "?" lists the keyboard shortcuts.
  const [shortcutsList] = useShortcutsList();
  const reloadTimer = useRef(null);
  const reloading = useRef(null);
  const loadedAt = useRef(0);

  useEffect(() => {
    const loader = lazyLoaders[route.page];
    if (!loader || lazyViews[route.page]) return undefined;
    let alive = true;
    // A screen's script that cannot load (a page from before an update, half old and half new) loads the page again.
    loader().then(() => { if (alive) setLazyReady((v) => v + 1); }, () => { if (alive) reloadAfterFailedImport(); });
    return () => { alive = false; };
  }, [route.page]);

  const loadBooks = useCallback(async (first = false) => {
    try {
      // The first list may already be on its way, asked for as the page started (see books.js).
      const result = await (first === true ? loadList() : api('books'));
      loadedAt.current = Date.now();
      rememberSummaries(result.books);
      setBooks(result.books);
      setTrashCount(result.trash || 0);
      setBooksError(null);
    } catch (failure) {
      if (failure.code !== 'not_signed_in') setBooksError(failure);
    }
  }, []);

  // Books imported close together share one fetch of the list.
  const reloadBooks = useCallback(() => {
    if (reloadTimer.current) return reloading.current;
    reloading.current = new Promise((resolve) => {
      reloadTimer.current = setTimeout(async () => {
        await loadBooks();
        reloadTimer.current = null;
        resolve();
      }, 400);
    });
    return reloading.current;
  }, [loadBooks]);

  // A change made here: show it.
  const changed = reloadBooks;

  const uploads = useUploads(changed);

  /** Deleting moves books to the Trash, with an Undo for a few seconds. */
  const moveToTrash = useCallback(async (ids) => {
    const result = await api('books/trash', { ids });
    ids.forEach(forgetDetails);
    await changed();
    setTrashed({ ids, count: result.trashed });
  }, [changed]);

  async function undoTrash() {
    const ids = trashed.ids;
    setTrashed(null);
    await api('books/restore', { ids });
    await changed();
  }

  useEffect(() => {
    if (!trashed) return undefined;
    const timer = setTimeout(() => setTrashed(null), 8000);
    return () => clearTimeout(timer);
  }, [trashed]);

  useEffect(() => {
    whenSignedOut(onSignedOut);
    loadBooks(true);
    return () => {
      clearTimeout(reloadTimer.current);
      reloadTimer.current = null;
      whenSignedOut(null);
      // Whoever signs in next starts from nothing.
      forgetBooks();
      forgetLibraryPlace();
      resetAiStatus();
      resetCoverChoices();
      resetConversations();
      resetSettings?.();
      resetStats?.();
    };
  }, []);

  // Back to this tab or app: the books may have been read, added or changed in another browser meanwhile.
  useEffect(() => {
    const back = () => {
      if (document.visibilityState !== 'visible' || navigator.onLine === false) return;
      if (Date.now() - loadedAt.current < 15000) return;
      loadedAt.current = Date.now();
      loadBooks();
    };
    document.addEventListener('visibilitychange', back);
    window.addEventListener('focus', back);
    return () => {
      document.removeEventListener('visibilitychange', back);
      window.removeEventListener('focus', back);
    };
  }, [loadBooks]);

  // The screen shown, for the hash listener (the library and a book slide into each other).
  const shown = useRef(route);
  shown.current = route;

  useEffect(() => {
    const update = () => {
      // The server was updated since this page opened: the next screen comes with the new version's scripts.
      if (reloadIfOutdated()) return;
      const next = routeFromHash();
      const shelf = (page) => page === 'library' || page === 'series';
      if (shown.current.page === 'book' && shelf(next.page)) returningFrom(shown.current.id);
      // From the list, the book opened; from anywhere else (the statistics, Conversations), none.
      if (next.page === 'book' && shown.current.page !== 'book') openingBook(shelf(shown.current.page) ? next.id : null);
      // A book opened from another screen goes back to the library, not to a series seen before.
      if (next.page !== 'book' && next.page !== 'library' && next.page !== 'series') forgetSeriesHome();
      // A book or a series opened from the statistics goes back there (and to the place there it was opened from)
      // while the way goes through books, series and covers; the library or another screen ends that.
      if (shown.current.page === 'stats' && (next.page === 'book' || next.page === 'series')) cameFromStats(true);
      else if (!['book', 'series', 'covers', 'stats'].includes(next.page)) cameFromStats(false);
      navigate(routeDirection(shown.current, next), () => setRoute(next));
    };
    window.addEventListener('hashchange', update);
    return () => window.removeEventListener('hashchange', update);
  }, []);

  // Esc goes back a step from the Trash and the covers: to the book whose covers they are, or to the library.
  // A book's page has its own keys (book.js), Settings none: its forms would lose what was typed.
  useEffect(() => {
    if (route.page !== 'trash' && route.page !== 'covers') return undefined;
    const key = (event) => {
      if (event.key !== 'Escape' || !shortcut(event)) return;
      event.preventDefault();
      location.hash = route.page === 'covers' && route.id ? `#/book/${encodeURIComponent(route.id)}` : '#/library';
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [route.page, route.id]);

  useEffect(() => {
    // Re-checked on every visit: a server move or a new web server can expose the data folder.
    if (state.dataProbeUrl) {
      isPubliclyReadable(state.dataProbeUrl, DATA_PROBE_TEXT).then(setDataExposed);
    }
  }, [state.dataProbeUrl]);

  useEffect(() => {
    // The daily check for a new version, in the background: the server asks GitHub at most once a day.
    if (state.updateCheckDue) api('updates/daily', {}).then((answer) => setUpdate(answer.update || null), () => {});
  }, [state.updateCheckDue]);

  const lang = language();
  useEffect(() => {
    if (route.page === 'series') document.title = `${route.id} · Foliore`;
    else if (route.page !== 'book') document.title = `${t(`nav.${route.page}`)} · Foliore`;
  }, [route.page, route.id, lang]);

  useEffect(() => {
    let depth = 0;
    const hasFiles = (event) => [...(event.dataTransfer?.types || [])].includes('Files');
    const enter = (event) => {
      if (!hasFiles(event)) return;
      depth += 1;
      setDragging(true);
    };
    const over = (event) => {
      if (!hasFiles(event)) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'copy';
    };
    const leave = (event) => {
      if (!hasFiles(event)) return;
      depth = Math.max(0, depth - 1);
      if (depth === 0) setDragging(false);
    };
    const drop = async (event) => {
      if (!hasFiles(event)) return;
      event.preventDefault();
      depth = 0;
      setDragging(false);
      uploads.add(await droppedFiles(event.dataTransfer));
    };
    window.addEventListener('dragenter', enter);
    window.addEventListener('dragover', over);
    window.addEventListener('dragleave', leave);
    window.addEventListener('drop', drop);
    return () => {
      window.removeEventListener('dragenter', enter);
      window.removeEventListener('dragover', over);
      window.removeEventListener('dragleave', leave);
      window.removeEventListener('drop', drop);
    };
  }, [uploads.add]);

  // Shown under each screen's title: problems with this server that need a look.
  const phpMissing = state.phpMissing || [];
  const phpTurnedOff = state.phpTurnedOff || [];
  const banner = useMemo(() => (dataExposed || (!state.https && !state.localNetwork) || phpMissing.length > 0 || phpTurnedOff.length > 0) && html`
    <div class="banners">
      ${phpMissing.length > 0 && html`<${PhpMissingNotice} missing=${phpMissing} />`}
      ${phpTurnedOff.length > 0 && html`
        <${Notice} tone="warning" title=${t('php.turnedOffTitle')}>
          ${t('php.turnedOff', { list: phpTurnedOff.join(', '), count: phpTurnedOff.length })}
          <a class="link-button" href="#/settings/updates" onClick=${(event) => { event.preventDefault(); openSettingsAt('updates'); }}>
            ${t('php.seeInstallation')}
          </a>
        <//>`}
      ${dataExposed && html`
        <${Notice} tone="danger" title=${t('security.dataExposedTitle')}>${t('security.dataExposed')}<//>`}
      ${!state.https && !state.localNetwork && html`
        <${Notice} tone="warning" title=${t('security.httpTitle')}>${t('security.httpPublic')}<//>`}
    </div>`, [dataExposed, state.https, state.localNetwork, phpMissing, phpTurnedOff, lang]);

  // The books before and after the one shown, in the library's order, for its arrow keys.
  const neighbours = useMemo(() => (route.page === 'book' ? libraryNeighbours(books, route.id) : null), [books, route.page, route.id]);
  const reading = useMemo(() => bookBeingRead(books), [books]);
  const updateAccount = useCallback((changes) => setAccount((current) => ({ ...current, ...changes })), []);

  // For the header and the bottom bar or strip: the account's menu, the Trash's count, the version, the book being read
  // and the books, for the AI's work.
  const chrome = useMemo(() => ({
    account, trashCount, version: state.version, update, onUpdate: setUpdate, onSignedOut, reading, books,
    onAccount: updateAccount,
  }), [account, trashCount, state.version, update, onSignedOut, reading, books, updateAccount]);

  const StatsView = lazyViews.stats;
  const TrashView = lazyViews.trash;
  const CoversView = lazyViews.covers;
  const ConversationsView = lazyViews.conversations;
  const SettingsView = lazyViews.settings;

  return html`
    <${ChromeContext.Provider} value=${chrome}>
    <div class="layout">
      ${(route.page === 'library' || route.page === 'series') && html`
        <${LibraryView} key=${route.page === 'series' ? `series:${route.id}` : 'library'} series=${route.page === 'series' ? route.id : null}
          books=${books} error=${booksError} onReload=${changed} onImport=${uploads.add} banner=${banner}
          trashCount=${trashCount} onTrash=${moveToTrash} />`}
      ${route.page === 'book' && html`
        <${BookView} key=${route.id} id=${route.id} neighbours=${neighbours} onChanged=${changed} onTrash=${moveToTrash} banner=${banner} />`}
      ${route.page === 'stats' && StatsView && html`<${StatsView} books=${books} banner=${banner} />`}
      ${route.page === 'trash' && TrashView && html`<${TrashView} books=${books} onChanged=${changed} banner=${banner} />`}
      ${route.page === 'covers' && CoversView && html`
        <${CoversView} key=${route.id || ''} bookId=${route.id || null} books=${books} onChanged=${changed} banner=${banner} />`}
      ${route.page === 'conversations' && ConversationsView && html`<${ConversationsView} books=${books} banner=${banner} />`}
      ${route.page === 'settings' && SettingsView && html`
        <${SettingsView} section=${route.id || null} banner=${banner} bookCount=${books ? books.length : 0} trashCount=${trashCount}
          onSignedOut=${onSignedOut} onLanguage=${onLanguage} />`}
      ${trashed && html`
        <${Snackbar} onClose=${() => setTrashed(null)}>
          <p>${t('trash.moved', { count: trashed.count })}</p>
          <div class="snackbar-actions">
            <button type="button" class="button small" onClick=${undoTrash}>${t('trash.undo')}</button>
            ${route.page !== 'trash' && html`<a class="button small quiet" href="#/trash" onClick=${() => setTrashed(null)}>${t('trash.open')}</a>`}
          </div>
        <//>`}
      ${shortcutsList}
      <${LibraryChatHost} books=${books} onChanged=${changed} />
      <${UploadPanel} uploads=${uploads} onReview=${() => setReviewing(true)} />
      ${reviewing && uploads.reviews.length > 0 && html`
        <${DuplicatesDialog} reviews=${uploads.reviews} onResolve=${uploads.resolve} onClose=${() => setReviewing(false)} />`}
      ${dragging && html`
        <div class="drop-overlay" aria-hidden="true">
          <div class="drop-target">
            <span class="icon icon-upload"></span>
            <strong>${t('library.dropTitle')}</strong>
            <span>${t('library.dropBody')}</span>
          </div>
        </div>`}
    </div>
    <//>`;
}

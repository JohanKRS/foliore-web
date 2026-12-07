// The reader (index.php?read=<book>), after ReaderScreen.kt in the app: the
// book in a frame laid out by the app's reader script, with the same bars,
// table of contents, search, bookmarks and reading options. Positions and
// bookmarks are kept on the server; the book itself is also kept in this
// browser (assets/js/offline.js), so it opens again without a connection.
// A book read further in another browser opens there, and a reader left open
// moves there when its tab is shown again.
// With an OpenAI key, a conversation about the book (reader-chat.js) opens
// beside it, from the bar or from a passage selected.
// On a computer the full-screen button gives the book the whole screen, the
// browser's own full screen; Esc gives the window back. A phone or a tablet has
// no such button: a tap in the middle of the page hides the bars, and the
// system's full screen stays off there (its notice got in the way, 0.34.3).

import { MOUSE, assetUrl, html, setThemeColor, useEffect, useMedia, useMemo, useRef, useState } from '../lib.js';
import { ApiError, api, apiKeepalive } from '../api.js';
import { keepBook, keptBook, placeHere, placeToOpen, rememberPlace, sendPending, touchBook, useOnline } from '../offline.js';
import { errorText, t } from '../i18n.js';
import { ChoiceGroup, Dialog, Notice, Snackbar } from './common.js';
import { Publication, parseBookLink } from '../reader/publication.js';
import { loadReading } from '../books.js';
import { ReaderFrame } from '../reader/frame.js';
import { PageCounter } from '../reader/page-count.js';
import { bookPages } from '../reader/page-model.js';
import { BookTools } from '../reader/book-tools.js';
import { useAiStatus } from './ai.js';
import { useChatBeside } from './ai-chat.js';
import { ReaderChat } from './reader-chat.js';
import { dialogOpen, typing } from '../keys.js';
import { useShortcutsList } from './shortcuts.js';
import { DictionaryCard, DictionarySheet, WordMark } from './dictionary.js';
import { EdgeBar } from './reader-edge.js';

const PREFERENCES_KEY = 'foliore.reader.preferences';
// Progress › Book or Chapter: what the footer's page and percent count. Kept apart from the
// options that lay the text out, which the frame compares to lay the chapter out again.
const SCOPE_KEY = 'foliore.reader.progress';
// Reading options › Progress bar, at the page's edge when scrolling: on unless turned off.
const EDGE_KEY = 'foliore.reader.progressBar';
const COUNT_PAUSE_MS = 300;
const SAVE_DELAY_MS = 1500;
// Time spent reading, for the statistics: counted while the page is in view and the person moved in
// the book (or touched the page) within the last few minutes; a sleeping computer adds nothing.
const READ_TICK_MS = 5000;
const READ_IDLE_MS = 5 * 60 * 1000;
const MAX_READ_SECONDS = 3600;
const DEFAULTS = {
  theme: 'paper', font: 'serif', fontSize: 20, lineHeight: 1.6, margin: 24, mode: 'pages',
  publisherStyles: false, justify: false, adaptIllustrations: true, plainLinks: false,
};
const PAPER = { paper: '#f7f2e8', light: '#ffffff', dark: '#191c1b' };
// The dark page with the darker background chosen in Settings; the same as runtime.js.
const DARKER_PAPER = '#0f1110';
const SCRIPTS = () => [assetUrl('assets/reader/image-tones.js'), assetUrl('assets/reader/runtime.js')];

let scriptTexts = null;

/**
 * The reader's scripts with their text, read once by this page: through its
 * service worker, so they are there without a connection too (the frame's
 * own requests would not reach it).
 */
function readerScripts() {
  scriptTexts ??= Promise.all(SCRIPTS().map(async (src) => {
    const response = await fetch(src, { credentials: 'same-origin' });
    if (!response.ok) throw new ApiError(response.status, 'file_missing');
    return { src, text: await response.text() };
  })).catch((error) => {
    scriptTexts = null;
    throw error;
  });
  return scriptTexts;
}

/** ReaderPreferences.normalized(). */
function normalize(value) {
  const p = { ...DEFAULTS, ...(value && typeof value === 'object' ? value : {}) };
  const clamp = (number, min, max, fallback) => (Number.isFinite(Number(number)) ? Math.min(max, Math.max(min, Number(number))) : fallback);
  return {
    theme: ['paper', 'light', 'dark'].includes(p.theme) ? p.theme : 'paper',
    font: ['serif', 'sans-serif', 'monospace'].includes(p.font) ? p.font : 'serif',
    fontSize: Math.round(clamp(p.fontSize, 12, 36, 20)),
    lineHeight: Math.round(clamp(p.lineHeight, 1.2, 2.2, 1.6) * 10) / 10,
    margin: Math.round(clamp(p.margin, 8, 64, 24)),
    mode: ['pages', 'scroll'].includes(p.mode) ? p.mode : 'pages',
    publisherStyles: p.publisherStyles === true,
    justify: p.justify === true,
    adaptIllustrations: p.adaptIllustrations !== false,
    plainLinks: p.plainLinks === true,
  };
}

function loadPreferences() {
  try {
    return normalize(JSON.parse(localStorage.getItem(PREFERENCES_KEY) || 'null'));
  } catch {
    return normalize(null);
  }
}

function loadScope() {
  try {
    return localStorage.getItem(SCOPE_KEY) === 'chapter' ? 'chapter' : 'book';
  } catch {
    return 'book';
  }
}

function saveScope(value) {
  try {
    localStorage.setItem(SCOPE_KEY, value);
  } catch {
    // As with the options: it holds until the page closes.
  }
}

function loadEdge() {
  try {
    return localStorage.getItem(EDGE_KEY) !== 'off';
  } catch {
    return true;
  }
}

function saveEdge(value) {
  try {
    localStorage.setItem(EDGE_KEY, value ? 'on' : 'off');
  } catch {
    // As with the options.
  }
}

function savePreferences(value) {
  try {
    localStorage.setItem(PREFERENCES_KEY, JSON.stringify(value));
  } catch {
    // Private windows may refuse storage; the options still apply until the page closes.
  }
}

const startOf = (href, progression = 0) => ({ href, progression, textOffset: 0, quote: '' });

/** Where the reader is in the whole book, as its footer counts it; null before the book is open. */
function wholeBook({ publication, nav, locator }) {
  if (!publication?.sections?.length || !nav) return null;
  return publication.fraction(nav.section, locator?.progression || 0);
}
const offlineError = (error) => error instanceof ApiError && error.status === 0;
/** How far into the book a place is, as the footer counts it; null for a place not in it. */
function along(publication, locator) {
  const section = publication.sectionIndex(locator?.href);
  return section < 0 ? null : publication.fraction(section, locator.progression || 0);
}
const percentOf = (fraction) => Math.floor(fraction * 100);
// The kinds of device the server names for a place (GET reading's position.from).
const FROM = new Set(['phone', 'tablet', 'computer', 'kindle']);

let tokens = 0;
const navigation = (section, locator, fragment = null, user = false) => ({ section, locator, fragment, user, token: (tokens += 1) });
const escapeRegExp = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const samePlace = (a, b) => Boolean(a && b) && a.href === b.href && a.textOffset === b.textOffset
  && Math.abs((a.progression || 0) - (b.progression || 0)) < 1e-6;

/** index.php?read=<book>&chat=1: the reader opened for its conversation, from the Conversations page. */
const openedForChat = (() => {
  const params = new URLSearchParams(location.search);
  if (!params.has('chat')) return false;
  params.delete('chat');
  history.replaceState(history.state, '', `${location.pathname}?${params}${location.hash}`);
  return true;
})();

/** index.php?read=<book>&start=1: a book read to its end, read again from its start (Read again, on its page). */
const openedFromStart = (() => {
  const params = new URLSearchParams(location.search);
  if (!params.has('start')) return false;
  params.delete('start');
  history.replaceState(history.state, '', `${location.pathname}?${params}${location.hash}`);
  return true;
})();

export function ReaderView({ id, account: who }) {
  const account = who?.id || null;
  const [book, setBook] = useState(null);
  const [publication, setPublication] = useState(null);
  const [failure, setFailure] = useState(null);
  const [nav, setNav] = useState(null);
  const [locator, setLocator] = useState(null);
  const [pageInfo, setPageInfo] = useState({ page: 1, pages: 1, href: null });
  const [prefs, setPrefs] = useState(loadPreferences);
  const [scope, setScope] = useState(loadScope);
  const [edge, setEdge] = useState(loadEdge);
  // Each chapter's pages, for Progress › Book (page-count.js); null where not counted yet.
  const [counts, setCounts] = useState(null);
  const [bookmarks, setBookmarks] = useState([]);
  const [chrome, setChrome] = useState(true);
  const computer = useMedia(MOUSE);
  const [fullscreen, setFullscreen] = useState(() => Boolean(document.fullscreenElement));
  const [dialog, setDialog] = useState(null);
  const [linkText, setLinkText] = useState(null);
  const [highlight, setHighlight] = useState('');
  const [slider, setSlider] = useState(null);
  const [offline, setOffline] = useState(false);
  const online = useOnline();
  const [attempt, setAttempt] = useState(0);
  // The conversation: open or not, kept once opened (at once when the page was opened for it, from the
  // Conversations page); the passage selected, and the one asked about.
  const [chatOpen, setChatOpen] = useState(openedForChat);
  const [chatKept, setChatKept] = useState(openedForChat);
  const [selection, setSelection] = useState(null);
  // The word for the dictionary: double-clicked (a card under it) or held on a touch screen (marked, with a sheet);
  // shown is what the sheet looks up, which follows the mark when its handles are let go.
  const [word, setWord] = useState(null);
  const [shownWord, setShownWord] = useState(null);
  const [asked, setAsked] = useState(null);
  const [focusChat, setFocusChat] = useState(0);
  const [bars, setBars] = useState({ top: 0, bottom: 0 });
  // Moved to where another browser left the book: where this one was, to go back.
  const [moved, setMoved] = useState(null);
  // A place read elsewhere that is behind this one: asked about, until answered.
  const [asking, setAsking] = useState(null);
  const ai = useAiStatus();
  const beside = useChatBeside();
  // "?" lists the keyboard shortcuts; readerKey passes it on, also from the book's frame.
  const [shortcutsList, openShortcuts] = useShortcutsList({ listen: false });
  const tools = useMemo(() => (publication ? new BookTools(publication) : null), [publication]);
  // The furthest place reached while the book is open: going back to a passage does not take the AI's limit back with it.
  const furthest = useRef(null);
  const topBar = useRef(null);
  const bottomBar = useRef(null);
  const host = useRef(null);
  const frame = useRef(null);
  const counter = useRef(null);
  // The progress bar's ear for the scroll, each frame (reader-edge.js).
  const scrollFeed = useRef(null);
  const latest = useRef({});
  const pending = useRef({ locator: null, fraction: null, timer: null });
  // The reading time not yet sent, in milliseconds, and when the person last moved in the book.
  const readTime = useRef({ ms: 0, moved: Date.now(), tick: Date.now(), shown: true });
  // The server's place as this reader knows it: the newest clock seen, the last place it sent and when it last asked.
  const known = useRef({ clock: 0, sent: null, asked: 0 });
  // The text the book opened in (GET reading's contentHash): places read in it are sent with it, so that
  // a place read in a file the book no longer has (it was replaced, see Library\FileReplacer) is not kept.
  const text = useRef(null);
  const scripts = useRef(null);

  latest.current = { publication, nav, locator, prefs, highlight, pageInfo, dialog, chrome, selection, chatOpen, word };

  // The browser's full screen ended (Esc, or its own way out): the bars come back with the window.
  useEffect(() => {
    const changed = () => {
      const on = Boolean(document.fullscreenElement);
      setFullscreen(on);
      if (!on) setChrome(true);
    };
    document.addEventListener('fullscreenchange', changed);
    return () => {
      document.removeEventListener('fullscreenchange', changed);
      if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    };
  }, []);

  /**
   * The full-screen button, on a computer: the bars go and the browser gives
   * the page the whole screen, or the window comes back. Where the browser
   * refuses, the bars still go, as before.
   */
  function toggleFullscreen() {
    if (document.fullscreenElement) {
      document.exitFullscreen().catch(() => {});
      return;
    }
    setChrome(false);
    frame.current?.focus();
    if (!document.fullscreenEnabled) return;
    try {
      Promise.resolve(document.documentElement.requestFullscreen({ navigationUI: 'hide' })).catch(() => {});
    } catch {
      // An older browser without the promise, or one that throws: the bars are away all the same.
    }
  }

  useEffect(() => {
    document.documentElement.dataset.theme = prefs.theme === 'dark' ? 'dark' : 'light';
    // The browser's bar takes the page's colour, as the app's status bar does.
    setThemeColor(prefs.theme === 'dark' && document.documentElement.dataset.dark === 'darker' ? DARKER_PAPER : PAPER[prefs.theme]);
    savePreferences(prefs);
  }, [prefs]);

  // Opens the book: the EPUB the server says to read (the copy kept here when
  // it is the same version, or the one kept here when there is no connection)
  // and where it was left. One request says all that (books/read, started with
  // the page); the kept copy and the reader's scripts are read meanwhile.
  useEffect(() => {
    let cancelled = false;
    let opened = null;
    setFailure(null);
    (async () => {
      if (typeof DecompressionStream === 'undefined') {
        setFailure('unsupported');
        return;
      }
      try {
        // Places read here offline go to the server meanwhile; the newer of the
        // server's place and the one kept here wins below either way.
        sendPending(account);
        const loading = readerScripts().catch(() => SCRIPTS());
        const keeping = keptBook(account, id);
        let details;
        let bytes;
        let saved = null;
        let away = false;
        try {
          const open = await (attempt === 0 ? loadReading(id) : api('books/read', undefined, { id }));
          details = open.book;
          saved = open.reading;
          const kept = await keeping;
          if (kept && kept.version === open.version) {
            bytes = kept.bytes;
            touchBook(account, id);
          } else {
            const response = await fetch(open.file, { credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new ApiError(response.status, 'file_missing');
            bytes = await response.arrayBuffer();
            keepBook(account, { ...details, contentHash: saved?.contentHash }, open.version, bytes);
          }
        } catch (error) {
          // Without a connection, the copy kept in this browser.
          const kept = offlineError(error) ? await keeping : null;
          if (!kept) throw error;
          details = kept.book;
          bytes = kept.bytes;
          away = true;
          touchBook(account, id);
        }
        if (cancelled) return;
        text.current = (away ? details.contentHash : saved?.contentHash) || null;
        setBook(details);
        setOffline(away);
        document.title = `${details.title} · Foliore`;
        const opening = await Publication.open(bytes);
        scripts.current = await loading;
        if (cancelled) {
          opening.close();
          return;
        }
        opened = opening;
        // The server's place, the latest from any browser, unless this one read further offline.
        const server = saved?.position;
        // A place left here in another text of the book (its file was replaced since) is no place in this one.
        const here = placeHere(account, id);
        const left = here?.contentHash && text.current && here.contentHash !== text.current ? null : here;
        // Read again, the book opens at its start, whatever place it was left at.
        let stored = openedFromStart ? null : placeToOpen(left, server);
        let ask = null;
        // The server's place is behind the one left here: the book opens here and asks.
        if (!openedFromStart && server?.locator && stored === server.locator && left?.locator && !samePlace(left.locator, server.locator)) {
          const there = along(opening, server.locator);
          const mine = along(opening, left.locator);
          if (there !== null && mine !== null && percentOf(there) < percentOf(mine)) {
            stored = left.locator;
            ask = { from: server.from, section: opening.sectionIndex(server.locator.href), locator: server.locator, percent: percentOf(there) };
          }
        }
        known.current = { clock: server?.clock || 0, sent: stored, asked: Date.now() };
        setMoved(null);
        setAsking(ask);
        const section = Math.max(0, opening.sectionIndex(stored?.href));
        const start = stored && stored.href === opening.sections[section].href ? stored : startOf(opening.sections[section].href);
        furthest.current = null;
        setPublication(opening);
        setBookmarks(saved?.bookmarks || []);
        setLocator(start);
        setNav(navigation(section, start));
      } catch (error) {
        if (!cancelled) setFailure(error);
      }
    })();

    return () => {
      cancelled = true;
      opened?.close();
    };
  }, [id, attempt]);

  // The frame, once the book is open.
  useEffect(() => {
    if (!publication || !host.current) return undefined;
    const controller = new ReaderFrame(host.current, publication, scripts.current || SCRIPTS(), {
      onPosition: (value, page, pages, user, token) => position(value, page, pages, user, token),
      onChapter: (direction) => chapter(direction),
      onToggleChrome: () => setChrome((value) => !value),
      onLink: (href) => openLink(href),
      onKey: (event) => readerKey(event),
      onError: (error) => setFailure(error),
      onSelection: (passage) => setSelection(passage),
      onWord: (found) => openWord(found),
      onWordMoved: (found) => setWord((now) => (now ? { ...now, ...found } : now)),
      onScroll: (href, value) => scrollFeed.current?.(href, value),
      onPress: () => {
        if (!latest.current.word) return false;
        closeWord();
        return true;
      },
    }, { title: book?.title || t('reader.title') });
    frame.current = controller;
    return () => {
      controller.dispose();
      frame.current = null;
    };
  }, [publication]);

  // The pages of the whole book, counted beside the frame while the book is read in pages.
  useEffect(() => {
    if (!publication || !host.current) return undefined;
    const controller = new PageCounter(host.current, publication, scripts.current || SCRIPTS(), { book: id, onCounts: setCounts });
    counter.current = controller;
    return () => {
      controller.dispose();
      counter.current = null;
      setCounts(null);
    };
  }, [publication]);

  useEffect(() => {
    if (!counter.current) return undefined;
    const wanted = prefs.mode === 'pages' && scope === 'book' ? prefs : null;
    // A size dragged along its slider counts once it settles.
    const timer = setTimeout(() => counter.current?.count(wanted), wanted ? COUNT_PAUSE_MS : 0);
    return () => clearTimeout(timer);
  }, [prefs, scope, publication]);

  useEffect(() => saveScope(scope), [scope]);
  useEffect(() => saveEdge(edge), [edge]);
  // The browser's own scrollbar gives way to the progress bar.
  useEffect(() => {
    frame.current?.scrollbar(edge && prefs.mode === 'scroll');
  }, [edge, prefs.mode, publication]);

  useEffect(() => {
    if (nav && frame.current) frame.current.navigate(nav, prefs, highlight);
    setSelection(null);
    closeWord();
  }, [nav && nav.token, publication]);

  // The bars' heights, so the conversation's header and box line up with them.
  useEffect(() => {
    if (typeof ResizeObserver === 'undefined') return undefined;
    const measure = () => {
      const top = topBar.current?.offsetHeight || 0;
      const bottom = bottomBar.current?.offsetHeight || 0;
      setBars((prev) => (prev.top === top && prev.bottom === bottom ? prev : { top, bottom }));
    };
    const watch = new ResizeObserver(measure);
    if (topBar.current) watch.observe(topBar.current);
    if (bottomBar.current) watch.observe(bottomBar.current);
    measure();
    return () => watch.disconnect();
  }, [Boolean(publication && nav)]);

  const appliedPrefs = useRef(prefs);
  useEffect(() => {
    const prev = appliedPrefs.current;
    appliedPrefs.current = prefs;
    const sliderOnly = prev.theme === prefs.theme && prev.font === prefs.font && prev.mode === prefs.mode
      && prev.publisherStyles === prefs.publisherStyles && prev.justify === prefs.justify
      && prev.adaptIllustrations === prefs.adaptIllustrations && prev.plainLinks === prefs.plainLinks;
    if (!sliderOnly) {
      frame.current?.updateSettings(prefs, latest.current.nav?.locator);
      return undefined;
    }
    const timer = setTimeout(() => {
      frame.current?.updateSettings(prefs, latest.current.nav?.locator);
    }, 60);
    return () => clearTimeout(timer);
  }, [prefs]);

  // The reading time: what passed while the book was shown and used in the last few minutes,
  // counted every few seconds and as the place is sent.
  function countReadTime() {
    const clock = readTime.current;
    const now = Date.now();
    if (clock.shown && now - clock.moved <= READ_IDLE_MS) clock.ms += Math.max(0, Math.min(now - clock.tick, READ_TICK_MS * 2));
    clock.tick = now;
  }

  useEffect(() => {
    const clock = readTime.current;
    clock.moved = Date.now();
    clock.tick = Date.now();
    clock.shown = document.visibilityState === 'visible';
    const timer = setInterval(countReadTime, READ_TICK_MS);
    const touched = () => { clock.moved = Date.now(); };
    // Hidden, the stretch before counts; shown again, the count starts over from now.
    const visibility = () => {
      countReadTime();
      clock.shown = document.visibilityState === 'visible';
      if (clock.shown) clock.moved = Date.now();
    };
    window.addEventListener('pointerdown', touched);
    window.addEventListener('keydown', touched);
    window.addEventListener('wheel', touched, { passive: true });
    document.addEventListener('visibilitychange', visibility);
    return () => {
      clearInterval(timer);
      window.removeEventListener('pointerdown', touched);
      window.removeEventListener('keydown', touched);
      window.removeEventListener('wheel', touched);
      document.removeEventListener('visibilitychange', visibility);
    };
  }, [id]);

  /** The whole seconds read since the last time they were sent; the rest waits for the next. */
  function takeReadTime() {
    countReadTime();
    const clock = readTime.current;
    const seconds = Math.min(MAX_READ_SECONDS, Math.floor(clock.ms / 1000));
    clock.ms = Math.max(0, clock.ms - seconds * 1000);
    return seconds;
  }

  // Leaving: the last position is saved, even as the page closes.
  useEffect(() => {
    const leave = () => {
      frame.current?.flush();
      clearTimeout(pending.current.timer);
      const last = pending.current.locator;
      pending.current.locator = null;
      pending.current.fraction = null;
      const fraction = wholeBook(latest.current);
      const seconds = takeReadTime();
      if (!last && fraction === null && !seconds) return;
      const away = navigator.onLine === false;
      rememberPlace(account, id, { locator: last, fraction, seconds, contentHash: text.current }, away);
      if (!away) {
        if (last) known.current.sent = last;
        apiKeepalive('reading/position', { id, ...(text.current && { contentHash: text.current }), ...(last && { locator: last }), ...(fraction !== null && { fraction }), ...(seconds && { seconds }) });
      }
    };
    const visibility = () => {
      if (document.visibilityState === 'hidden') leave();
      else catchUp();
    };
    window.addEventListener('pagehide', leave);
    document.addEventListener('visibilitychange', visibility);
    // Two windows side by side: coming back to this one is a focus, not a change of visibility.
    window.addEventListener('focus', catchUp);
    return () => {
      window.removeEventListener('pagehide', leave);
      document.removeEventListener('visibilitychange', visibility);
      window.removeEventListener('focus', catchUp);
    };
  }, [id, account]);

  /**
   * Back to this tab: the book may have been read further in another browser
   * meanwhile (a phone, another computer). The server keeps the latest place
   * saved anywhere; when it is newer than any this reader saw and is not this
   * reader's own, the book moves there, with a way back for a few seconds.
   * A place behind this page is asked about instead: stay here or go there.
   */
  async function catchUp() {
    const { publication: opened, nav: current, locator: here } = latest.current;
    if (!opened || !current || navigator.onLine === false || pending.current.locator) return;
    // The focus and the visibility come together; once is enough.
    if (Date.now() - known.current.asked < 2000) return;
    known.current.asked = Date.now();
    let state;
    try {
      state = await api('reading', undefined, { id });
    } catch {
      return;
    }
    if (Array.isArray(state?.bookmarks)) setBookmarks(state.bookmarks);
    const server = state?.position;
    if (!server || !(server.clock > known.current.clock)) return;
    known.current.clock = server.clock;
    // This reader's own place (sent as the tab was hidden), or a move made while the answer came: stay.
    if (samePlace(server.locator, known.current.sent) || pending.current.locator || latest.current.nav !== current) return;
    const section = opened.sectionIndex(server.locator.href);
    if (section < 0) return;
    // Behind this page (read further here before it came): asked, unless both show the same percent.
    const there = along(opened, server.locator);
    const mine = wholeBook(latest.current);
    if (mine !== null && section + (server.locator.progression || 0) < current.section + ((here || current.locator)?.progression || 0)) {
      if (percentOf(there) < percentOf(mine)) {
        setMoved(null);
        setAsking({ from: server.from, section, locator: server.locator, percent: percentOf(there) });
      } else {
        keepHere();
      }
      return;
    }
    setAsking(null);
    known.current.sent = server.locator;
    setMoved({ section: current.section, locator: here || current.locator });
    setLocator(server.locator);
    setNav(navigation(section, server.locator));
  }

  /** This page stays: sent now as the newest place, ahead of the one read elsewhere. */
  function keepHere() {
    setAsking(null);
    const here = latest.current.locator;
    if (!here) return;
    clearTimeout(pending.current.timer);
    pending.current.locator = here;
    pending.current.fraction = wholeBook(latest.current);
    sendPlace();
  }

  /** To the place read elsewhere, which the server already has. */
  function goThere() {
    const there = asking;
    setAsking(null);
    if (!there) return;
    known.current.sent = there.locator;
    setLocator(there.locator);
    setNav(navigation(there.section, there.locator));
  }

  /** Back to where this reader was before it moved to the other browser's place. */
  function moveBack() {
    const back = moved;
    setMoved(null);
    if (back) go(back.section, back.locator);
  }

  useEffect(() => {
    if (!moved) return undefined;
    const timer = setTimeout(() => setMoved(null), 8000);
    return () => clearTimeout(timer);
  }, [moved]);

  // The keys, from the page or from the book's frame (whose script turns the pages itself, see frame.js).
  useEffect(() => {
    const keys = (event) => readerKey(event);
    window.addEventListener('keydown', keys);
    return () => window.removeEventListener('keydown', keys);
  }, []);

  /**
   * Arrows, Page Up and Page Down, and Space (Shift+Space back) turn the page;
   * F hides the bars or shows them again; / searches the book; ? lists the
   * keys. Esc steps back
   * one thing at a time: the bars come back, then the passage selected is let
   * go, then the conversation closes, then the reader goes back to the book's page.
   * In the browser's full screen Esc is the browser's: it ends the full screen.
   */
  function readerKey(event) {
    const now = latest.current;
    if (event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return;
    if (now.dialog || dialogOpen() || typing(event.target)) return;
    const turn = (direction) => {
      event.preventDefault();
      frame.current?.step(direction);
    };
    switch (event.key) {
      case 'ArrowRight':
      case 'PageDown':
        turn(1);
        break;
      case 'ArrowLeft':
      case 'PageUp':
        turn(-1);
        break;
      case ' ':
        // A button with the focus answers Space itself.
        if (!event.target.closest?.('button, a[href]')) turn(event.shiftKey ? -1 : 1);
        break;
      case 'f':
      case 'F':
        if (!now.publication) break;
        event.preventDefault();
        setChrome(!now.chrome);
        if (now.chrome) frame.current?.focus();
        break;
      case '/':
        if (!now.publication) break;
        event.preventDefault();
        setDialog('search');
        break;
      case '?':
        event.preventDefault();
        openShortcuts();
        break;
      case 'Escape':
        event.preventDefault();
        if (document.fullscreenElement) break;
        if (now.word) closeWord();
        else if (!now.chrome) setChrome(true);
        else if (now.selection) {
          frame.current?.clearSelection();
          setSelection(null);
        } else if (now.chatOpen) setChatOpen(false);
        else location.href = `./#/book/${encodeURIComponent(id)}`;
        break;
      default:
    }
  }

  /** A place the frame measured; token is the navigation it was showing, so a report from before the latest one is dropped. */
  function position(value, page, pages, user, token) {
    const current = latest.current.nav;
    const opened = latest.current.publication;
    const sections = opened?.sections;
    if (!current || !sections || (token !== undefined && token !== current.token)) return;
    // Scrolling joins the chapters into one document: the one being read becomes the current section.
    const section = value.href === current.locator.href ? current.section : opened.sectionIndex(value.href);
    if (section < 0) return;
    setLocator(value);
    setPageInfo({ page, pages, href: value.href });
    const fixedSection = sections[section]?.fixed;
    const reached = { section, offset: value.textOffset, fraction: latest.current.prefs.mode === 'pages' && !fixedSection && pages > 1 ? page / pages : 0 };
    const before = furthest.current;
    if (!before || section > before.section || (section === before.section && reached.offset > before.offset)) furthest.current = reached;
    // A page turned leaves the passage selected behind, and the word looked up.
    if (user) {
      setSelection(null);
      if (latest.current.word) closeWord();
    }
    // Every measured place counts for the library's progress, as in the app; only the person's moves are positions.
    pending.current.fraction = opened.fraction(section, value.progression);
    if (user || section !== current.section) {
      latest.current.nav = { ...current, section, locator: value, fragment: null, user: false };
      setNav((state) => (state && state.token === current.token ? { ...state, section, locator: value, fragment: null, user: false } : state));
    }
    if (user) {
      pending.current.locator = value;
      readTime.current.moved = Date.now();
    }
    clearTimeout(pending.current.timer);
    pending.current.timer = setTimeout(sendPlace, SAVE_DELAY_MS);
  }

  /** Sends the place waiting (and the time read), or keeps it in this browser without a connection. */
  function sendPlace() {
    const { locator: last, fraction } = pending.current;
    pending.current.locator = null;
    pending.current.fraction = null;
    if (!last && fraction === null) return;
    const seconds = takeReadTime();
    if (navigator.onLine === false) {
      rememberPlace(account, id, { locator: last, fraction, seconds, contentHash: text.current }, true);
      return;
    }
    rememberPlace(account, id, { locator: last, fraction, contentHash: text.current }, false);
    if (last) known.current.sent = last;
    api('reading/position', { id, ...(text.current && { contentHash: text.current }), ...(last && { locator: last }), ...(fraction !== null && { fraction }), ...(seconds && { seconds }) }).then((result) => {
      setOffline(false);
      // The clock of this place; a send without one answers with another browser's newer place, still to catch up with.
      if (last && typeof result?.clock === 'number') known.current.clock = Math.max(known.current.clock, result.clock);
    }, (error) => {
      if (offlineError(error)) {
        // The connection went: the place waits in this browser.
        rememberPlace(account, id, { locator: last, fraction, seconds, contentHash: text.current }, true);
        setOffline(true);
        return;
      }
      pending.current.locator ??= last;
      pending.current.fraction ??= fraction;
      readTime.current.ms += seconds * 1000;
    });
  }

  function go(section, target = null, fragment = null) {
    const sections = latest.current.publication?.sections;
    if (!sections || section < 0 || section >= sections.length) return;
    const destination = target || startOf(sections[section].href);
    setLocator(destination);
    setNav(navigation(section, destination, fragment, true));
  }

  function chapter(direction) {
    const current = latest.current.nav;
    const sections = latest.current.publication?.sections;
    if (!current || !sections) return;
    const next = current.section + direction;
    if (next < 0 || next >= sections.length) return;
    go(next, startOf(sections[next].href, direction < 0 ? 1 : 0));
  }

  /**
   * Where the reader is, for the conversation: the section and how far in,
   * and up to where the AI may look, the furthest place reached.
   */
  function where() {
    const { publication: opened, nav: current, locator: place, prefs: options, pageInfo: shown } = latest.current;
    const index = current?.section || 0;
    const section = opened?.sections[index];
    const fraction = wholeBook(latest.current) ?? 0;
    const paged = options.mode === 'pages' && !section?.fixed;
    const here = { section: index, offset: place?.textOffset || 0, fraction: paged && shown.pages > 1 ? shown.page / shown.pages : 0 };
    const far = furthest.current;
    const limit = far && (far.section > here.section || (far.section === here.section && far.offset > here.offset)) ? far : here;
    return { section: index, title: section?.title || '', percent: Math.floor(fraction * 100), readTo: limit.section, limit };
  }

  function openChat() {
    setChrome(true);
    setChatKept(true);
    setChatOpen(true);
    setFocusChat((n) => n + 1);
  }

  /** A word double-clicked or held: the dictionary opens on it. */
  function openWord(found) {
    setSelection(null);
    setWord({ ...found, touch: Boolean(frame.current?.touchWords) });
    setShownWord({ ...found, lang: found.lang || latest.current.bookLanguage || '' });
  }

  function closeWord() {
    if (!latest.current.word) return;
    setWord(null);
    setShownWord(null);
    frame.current?.clearMark();
    if (!frame.current?.touchWords) frame.current?.clearSelection();
  }

  /** An edge of the marked word pulled: the mark follows the finger, and the sheet the passage once it is let go. */
  function moveWord(edge, x, y) {
    const next = frame.current?.moveMark(edge, x, y);
    if (next) setWord((now) => (now ? { ...now, ...next } : now));
  }

  /** "Ask the AI" on a passage selected: it goes above the box, and the conversation opens. */
  function askAbout(passage) {
    const opened = latest.current.publication;
    const sections = opened?.sections || [];
    const index = opened ? opened.sectionIndex(passage.href) : -1;
    if (index < 0) return;
    setAsked({ text: passage.text.slice(0, 1000), section: index, offset: passage.offset, title: sections[index].title || '' });
    setSelection(null);
    if (latest.current.word) {
      setWord(null);
      setShownWord(null);
      frame.current?.clearMark();
    }
    // A phone's own menu for the selection would stay over the sheet.
    if (!beside) frame.current?.clearSelection();
    openChat();
  }

  /** A passage the AI pointed to, marked in the book; on a phone the sheet steps aside. */
  function showPassage(passage) {
    const sections = latest.current.publication?.sections;
    if (!sections?.[passage.section]) return;
    setHighlight(passage.quote);
    go(passage.section, { href: sections[passage.section].href, progression: 0, textOffset: passage.offset, quote: passage.quote.slice(0, 100) });
    if (!beside) setChatOpen(false);
  }

  async function openLink(href) {
    const opened = latest.current.publication;
    const inside = parseBookLink(href);
    if (inside) {
      const [path, fragment] = inside;
      const section = opened.sectionIndex(path);
      if (section >= 0) {
        go(section, null, fragment);
      } else {
        setLinkText(await opened.linkedText(path, fragment).catch(() => null));
        setDialog('note');
      }
    } else if (/^(https?:|mailto:)/i.test(href)) {
      setLinkText(href);
      setDialog('external');
    }
  }

  if (failure) {
    return html`
      <main class="center-page">
        <section class="card narrow">
          <${Notice} tone=${offlineError(failure) ? 'warning' : 'danger'}>${failure === 'unsupported' ? t('reader.unsupported')
            : offlineError(failure) ? t('offline.notKept')
            : failure.code === 'book_not_found' ? t('book.notFound') : t('reader.openFailed')}<//>
          ${failure !== 'unsupported' && failure.code && failure.code !== 'book_not_found' && !offlineError(failure) && html`<p class="muted small">${errorText(failure)}</p>`}
          <div class="actions">
            ${failure !== 'unsupported' && html`
              <button type="button" class="button primary" onClick=${() => { setPublication(null); setAttempt((n) => n + 1); }}>${t('action.retry')}</button>`}
            <a class="button" href=${`./#/book/${encodeURIComponent(id)}`}>${t('reader.back')}</a>
          </div>
        </section>
      </main>`;
  }

  const sections = publication?.sections || [];
  const section = nav ? nav.section : 0;
  const fixed = Boolean(sections[section]?.fixed);
  const paginated = prefs.mode === 'pages' && !fixed;
  const progression = locator?.progression || 0;
  const overall = sections.length ? percentOf(publication.fraction(section, progression) ?? 0) : 0;
  // The frame's page and pages, once it laid out the section being read; a chapter just opened has none yet.
  const here = pageInfo.href && pageInfo.href === sections[section]?.href ? pageInfo : null;
  const whole = paginated && scope === 'book' && counts ? bookPages(counts, publication.weights.sizes, section, here, progression) : null;
  const pageText = whole ? t('reader.page', { page: whole.page, pages: whole.pages })
    : paginated ? t('reader.page', { page: pageInfo.page, pages: pageInfo.pages })
    : t('reader.chapter', { chapter: section + 1, chapters: sections.length });
  const ofChapter = paginated ? (pageInfo.pages > 0 ? Math.floor((pageInfo.page / pageInfo.pages) * 100) : 0) : percentOf(progression);
  const percentText = scope === 'chapter' ? t('reader.ofChapter', { text: t('reader.percent', { percent: ofChapter }) })
    : t('reader.percent', { percent: overall });
  const ready = Boolean(publication && nav);
  const edgeShown = ready && edge && prefs.mode === 'scroll' && !fixed;
  const canAsk = ready && Boolean(ai?.hasOpenAiKey) && Boolean(tools);
  const chatShown = canAsk && chatOpen && chrome;
  latest.current.bookLanguage = book?.language || '';
  const askWord = canAsk && word ? () => askAbout(word) : null;

  return html`
    <div class=${`reader theme-${prefs.theme} ${chrome ? '' : 'immersive'} ${paginated ? 'paginated' : 'flowing'} ${chatShown && beside ? 'with-chat' : ''}`}
      style=${{ '--reader-paper': prefs.theme === 'dark' && document.documentElement.dataset.dark === 'darker' ? DARKER_PAPER : PAPER[prefs.theme],
        '--reader-top': `${bars.top}px`, '--reader-bottom': `${bars.bottom}px` }}>
      <header class="reader-bar top" inert=${!chrome} ref=${topBar}>
        <a class="icon-button" href=${`./#/book/${encodeURIComponent(id)}`} aria-label=${t('reader.back')} title=${t('reader.back')}>
          <span class="icon icon-back" aria-hidden="true"></span>
        </a>
        <h1 class="reader-title">${book?.title || t('reader.title')}</h1>
        ${(offline || !online) && html`
          <span class="icon icon-cloud-off reader-offline" role="img" aria-label=${t('offline.reading')} title=${t('offline.reading')}></span>`}
        ${canAsk && html`
          <button type="button" class=${`icon-button reader-ai ${chatShown ? 'on' : ''}`} aria-label=${t('reader.chatOpen')} title=${t('reader.chatOpen')}
            aria-pressed=${chatShown} onClick=${() => (chatShown ? setChatOpen(false) : openChat())}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
          </button>`}
        <${BarButton} icon="search" label=${t('reader.search')} disabled=${!ready} onClick=${() => setDialog('search')} />
        <${BarButton} icon="text" label=${t('reader.settings')} onClick=${() => setDialog('settings')} />
        ${computer && html`
          <${BarButton} icon=${fullscreen ? 'fullscreen-exit' : 'fullscreen'} label=${fullscreen ? t('reader.exitFullscreen') : t('reader.fullscreen')}
            disabled=${!ready} onClick=${toggleFullscreen} />`}
      </header>

      <div class="reader-page">
        <div class="reader-host" ref=${host}></div>
        ${!ready && html`<div class="reader-loading" role="status"><span class="spinner" aria-hidden="true"></span><span>${t('reader.loading')}</span></div>`}
        ${canAsk && selection && !word && html`<${AskButton} passage=${selection} width=${host.current?.clientWidth || 0} onAsk=${() => askAbout(selection)} />`}
        ${word?.touch && html`<${WordMark} word=${word} onMove=${moveWord}
          onMoved=${() => setShownWord((now) => (now ? { ...latest.current.word, lang: now.lang } : now))} />`}
        ${word && !word.touch && shownWord && html`
          <${DictionaryCard} word=${shownWord} host=${host.current} admin=${who?.role === 'admin'} onAsk=${askWord} onClose=${closeWord} />`}
        ${edgeShown && html`
          <${EdgeBar} publication=${publication} section=${section} progression=${progression} scope=${scope} chrome=${chrome} feed=${scrollFeed}
            onGo=${(place) => go(place.section, startOf(sections[place.section].href, place.progression))}
            onSeek=${(value) => frame.current?.seek(value)} />`}
      </div>
      ${word?.touch && shownWord && html`
        <${DictionarySheet} word=${shownWord} admin=${who?.role === 'admin'} onAsk=${askWord} onClose=${closeWord} />`}

      <footer class="reader-bar bottom" inert=${!chrome} ref=${bottomBar}>
        ${ready && html`
          <div class="reader-status">
            <span class="reader-section">${sections[section]?.title || ''}</span>
            <span>${pageText} · ${percentText}</span>
          </div>
          <div class="reader-controls">
            <${BarButton} icon="contents" label=${t('reader.contents')} onClick=${() => setDialog('toc')} />
            <${BarButton} icon="prev" label=${t('reader.previous')}
              disabled=${!(section > 0 || (paginated ? pageInfo.page > 1 : progression > 0))} onClick=${() => frame.current?.step(-1)} />
            <input type="range" class="reader-slider" min="0" max="1000" step="1" aria-label=${t('reader.pageProgress')}
              value=${Math.round((slider ?? progression) * 1000)}
              onInput=${(event) => setSlider(Number(event.currentTarget.value) / 1000)}
              onChange=${(event) => { frame.current?.seek(Number(event.currentTarget.value) / 1000); setSlider(null); }} />
            <${BarButton} icon="next" label=${t('reader.next')}
              disabled=${!(section < sections.length - 1 || (paginated ? pageInfo.page < pageInfo.pages : progression < 1))} onClick=${() => frame.current?.step(1)} />
            <${BarButton} icon="bookmarks" label=${t('reader.bookmarks')} onClick=${() => setDialog('bookmarks')} />
          </div>`}
      </footer>

      ${asking && html`
        <${Snackbar}>
          <p>${t(`reader.elsewhere.${FROM.has(asking.from) ? asking.from : 'other'}`, { percent: t('reader.percent', { percent: asking.percent }) })}</p>
          <div class="snackbar-actions">
            <button type="button" class="button small" onClick=${keepHere}>${t('reader.stayAt', { percent: t('reader.percent', { percent: overall }) })}</button>
            <button type="button" class="button small" onClick=${goThere}>${t('reader.goTo', { percent: t('reader.percent', { percent: asking.percent }) })}</button>
          </div>
        <//>`}

      ${moved && !asking && html`
        <${Snackbar} onClose=${() => setMoved(null)}>
          <p>${t('reader.movedHere')}</p>
          <div class="snackbar-actions">
            <button type="button" class="button small" onClick=${moveBack}>${t('reader.moveBack')}</button>
          </div>
        <//>`}

      ${canAsk && chatKept && html`
        <${ReaderChat} id=${id} tools=${tools} where=${where} attachment=${asked} onAttachment=${setAsked} onGo=${showPassage}
          onClose=${() => setChatOpen(false)} focus=${beside ? focusChat : 0} beside=${beside} open=${chatShown} active=${chatOpen} voice=${ai?.inUse?.voice} />`}

      ${dialog === 'toc' && html`
        <${Dialog} title=${t('reader.contents')} onClose=${() => setDialog(null)} className="reader-dialog">
          <ul class="reader-list toc">
            ${publication.toc.map((entry) => html`
              <li style=${{ '--depth': entry.depth }}>
                <button type="button" class=${entry.href === locator?.href ? 'current' : ''}
                  onClick=${() => { go(publication.sectionIndex(entry.href), null, entry.fragment); setDialog(null); }}>
                  ${entry.title || '—'}
                </button>
              </li>`)}
          </ul>
        <//>`}

      ${dialog === 'bookmarks' && html`
        <${BookmarksDialog} id=${id} bookmarks=${bookmarks} locator=${locator} title=${sections[section]?.title || ''}
          onChange=${setBookmarks} onClose=${() => setDialog(null)}
          onOpen=${(bookmark) => {
            go(publication.sectionIndex(bookmark.locator.href), bookmark.locator);
            setDialog(null);
          }} />`}

      ${dialog === 'search' && html`
        <${SearchDialog} publication=${publication} onClose=${() => setDialog(null)}
          onClear=${() => { setHighlight(''); frame.current?.highlight(''); }}
          onOpen=${(result) => {
            setHighlight(result.query);
            go(result.section, { href: sections[result.section].href, progression: 0, textOffset: result.offset, quote: result.query });
            setDialog(null);
          }} />`}

      ${dialog === 'settings' && html`
        <${SettingsDialog} value=${prefs} fixed=${fixed} scope=${scope} onScope=${setScope} edge=${edge} onEdge=${setEdge}
          onChange=${(next) => setPrefs(normalize(next))} onClose=${() => setDialog(null)} />`}

      ${dialog === 'note' && html`
        <${Dialog} title=${t('reader.note')} onClose=${() => setDialog(null)} className="reader-dialog small">
          <p class="reader-note">${linkText || t('reader.linkUnavailable')}</p>
        <//>`}

      ${dialog === 'external' && html`
        <${Dialog} title=${t('reader.externalLink')} onClose=${() => setDialog(null)} className="reader-dialog small">
          <p class="reader-link">${linkText}</p>
          <div class="actions end">
            <a class="button primary" href=${linkText} target="_blank" rel="noopener noreferrer" onClick=${() => setDialog(null)}>${t('reader.openLink')}</a>
          </div>
        <//>`}

      ${shortcutsList}
    </div>`;
}

/**
 * "Ask the AI" by a passage selected: above it, or under it on a touch
 * screen, where the phone's own menu is above.
 */
function AskButton({ passage, width, onAsk }) {
  const touch = window.matchMedia('(pointer: coarse)').matches;
  const below = touch || passage.top < 56;
  const top = below ? passage.bottom + 12 : passage.top - 50;
  const middle = (passage.left + passage.right) / 2;
  const left = Math.max(90, Math.min(width - 90, middle));
  return html`
    <button type="button" class=${`reader-ask ${below ? 'below' : 'above'}`} style=${{ top: `${top}px`, left: `${left}px`, '--arrow': `${middle - left}px` }}
      onMouseDown=${(event) => event.preventDefault()} onClick=${onAsk}>
      <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('reader.ask')}
    </button>`;
}

function BarButton({ icon, label, onClick, disabled = false }) {
  return html`
    <button type="button" class="icon-button" aria-label=${label} title=${label} disabled=${disabled} onClick=${onClick}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
    </button>`;
}

function BookmarksDialog({ id, bookmarks, locator, title, onChange, onOpen, onClose }) {
  const [error, setError] = useState(null);
  const run = async (action) => {
    setError(null);
    try {
      onChange((await action()).bookmarks);
    } catch (failure) {
      setError(failure);
    }
  };
  return html`
    <${Dialog} title=${t('reader.bookmarks')} onClose=${onClose} className="reader-dialog">
      <div class="reader-add">
        <button type="button" class="button" disabled=${!locator}
          onClick=${() => run(() => api('reading/bookmark', { id, locator, title }))}>
          <span class="icon icon-bookmark-add" aria-hidden="true"></span>${t('reader.addBookmark')}
        </button>
      </div>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${bookmarks.length === 0 && html`<p class="muted">${t('reader.noBookmarks')}</p>`}
      <ul class="reader-list bookmarks">
        ${bookmarks.map((bookmark) => html`
          <li key=${bookmark.id}>
            <button type="button" class="bookmark" onClick=${() => onOpen(bookmark)}>
              <strong>${bookmark.title}</strong>
              <span class="muted">${bookmark.locator.quote.trim()
                || t('reader.percent', { percent: Math.floor(bookmark.locator.progression * 100) })}</span>
            </button>
            <button type="button" class="icon-button" aria-label=${t('reader.deleteBookmark')} title=${t('reader.deleteBookmark')}
              onClick=${() => run(() => api('reading/bookmark-delete', { id, bookmark: bookmark.id }))}>
              <span class="icon icon-delete" aria-hidden="true"></span>
            </button>
          </li>`)}
      </ul>
    <//>`;
}

/** ReaderViewModel.search: up to 250 matches, case-insensitive, with their offsets in the chapter's text. */
function SearchDialog({ publication, onOpen, onClear, onClose }) {
  const [query, setQuery] = useState('');
  const [state, setState] = useState({ results: [], searching: false, failed: false });
  const run = useRef(0);

  useEffect(() => {
    const token = (run.current += 1);
    const needle = query.trim().slice(0, 160);
    if (needle.length < 2) {
      setState({ results: [], searching: false, failed: false });
      return undefined;
    }
    setState({ results: [], searching: true, failed: false });
    const timer = setTimeout(async () => {
      try {
        const results = [];
        const pattern = new RegExp(escapeRegExp(needle), 'gi');
        for (let index = 0; index < publication.sections.length && results.length < 250; index += 1) {
          const text = await publication.text(index);
          if (run.current !== token) return;
          pattern.lastIndex = 0;
          for (let match = pattern.exec(text); match && results.length < 250; match = pattern.exec(text)) {
            const offset = match.index;
            results.push({
              section: index,
              offset,
              query: match[0],
              excerpt: text.slice(Math.max(0, offset - 45), Math.min(text.length, offset + needle.length + 80)).replace(/\s+/g, ' '),
            });
          }
        }
        if (run.current === token) setState({ results, searching: false, failed: false });
      } catch {
        if (run.current === token) setState({ results: [], searching: false, failed: true });
      }
    }, 300);
    return () => {
      run.current += 1;
      clearTimeout(timer);
    };
  }, [query]);

  return html`
    <${Dialog} title=${t('reader.search')} onClose=${onClose} className="reader-dialog">
      <div class="field search-field">
        <input type="text" enterkeyhint="search" value=${query} placeholder=${t('reader.searchHint')} aria-label=${t('reader.searchHint')} autofocus
          maxlength="160" onInput=${(event) => setQuery(event.currentTarget.value)} />
        ${query && html`
          <button type="button" class="icon-button" aria-label=${t('reader.clearSearch')} title=${t('reader.clearSearch')}
            onClick=${() => { setQuery(''); onClear(); }}>
            <span class="icon icon-close" aria-hidden="true"></span>
          </button>`}
      </div>
      ${state.searching && html`<div class="progress indeterminate" role="progressbar" aria-label=${t('reader.search')}><span></span></div>`}
      ${!state.searching && state.failed && html`<p class="muted small">${t('reader.searchFailed')}</p>`}
      ${!state.searching && !state.failed && query.trim().length >= 2 && html`
        <p class="muted small">${state.results.length ? t('reader.results', { count: state.results.length }) : t('reader.noResults')}</p>`}
      <ul class="reader-list results">
        ${state.results.map((result) => html`
          <li>
            <button type="button" onClick=${() => onOpen(result)}>
              <strong>${publication.sections[result.section].title}</strong>
              <span>${result.excerpt}</span>
            </button>
          </li>`)}
      </ul>
    <//>`;
}

function SettingsDialog({ value, fixed, scope, onScope, edge, onEdge, onChange, onClose }) {
  const set = (changes) => onChange({ ...value, ...changes });
  const editable = !value.publisherStyles && !fixed;
  return html`
    <${Dialog} title=${t('reader.settings')} onClose=${onClose} className="reader-dialog settings">
      <${ChoiceGroup} name="reader-theme" label=${t('reader.theme')} value=${value.theme} onChange=${(theme) => set({ theme })}
        options=${[['paper', 'reader.themePaper'], ['light', 'reader.themeLight'], ['dark', 'reader.themeDark']].map(([v, key]) => ({ value: v, label: t(key) }))} />
      <${Toggle} label=${t('reader.adaptIllustrations')} checked=${value.adaptIllustrations} onChange=${(adaptIllustrations) => set({ adaptIllustrations })} />
      <${ChoiceGroup} name="reader-mode" label=${t('reader.mode')} value=${value.mode} disabled=${fixed} onChange=${(mode) => set({ mode })}
        options=${[['pages', 'reader.pages'], ['scroll', 'reader.scroll']].map(([v, key]) => ({ value: v, label: t(key) }))} />
      <${ChoiceGroup} name="reader-progress" label=${t('reader.progressScope')} value=${scope} onChange=${onScope}
        options=${[['book', 'reader.scopeBook'], ['chapter', 'reader.scopeChapter']].map(([v, key]) => ({ value: v, label: t(key) }))} />
      ${value.mode === 'scroll' && !fixed && html`
        <${Toggle} label=${t('reader.progressBar')} checked=${edge} onChange=${onEdge} />`}
      <${Toggle} label=${t('reader.publisherStyles')} checked=${value.publisherStyles} disabled=${fixed} onChange=${(publisherStyles) => set({ publisherStyles })} />
      ${fixed && html`<p class="hint">${t('reader.fixedLayout')}</p>`}
      <${ChoiceGroup} name="reader-font" label=${t('reader.font')} value=${value.font} disabled=${!editable} onChange=${(font) => set({ font })}
        options=${[['serif', 'reader.fontSerif'], ['sans-serif', 'reader.fontSans'], ['monospace', 'reader.fontMono']].map(([v, key]) => ({ value: v, label: t(key) }))} />
      <${Range} label=${t('reader.fontSize')} min="12" max="36" step="1" value=${value.fontSize} disabled=${!editable} display=${`${value.fontSize}px`}
        onChange=${(fontSize) => set({ fontSize })} />
      <${Range} label=${t('reader.lineHeight')} min="1.2" max="2.2" step="0.1" value=${value.lineHeight} disabled=${!editable} display=${value.lineHeight.toFixed(1)}
        onChange=${(lineHeight) => set({ lineHeight })} />
      <${Range} label=${t('reader.margins')} min="8" max="64" step="1" value=${value.margin} disabled=${fixed} display=${`${value.margin}px`}
        onChange=${(margin) => set({ margin })} />
      <${Toggle} label=${t('reader.justify')} checked=${value.justify} disabled=${!editable} onChange=${(justify) => set({ justify })} />
      <${Toggle} label=${t('reader.plainLinks')} checked=${value.plainLinks} onChange=${(plainLinks) => set({ plainLinks })} />
      <p class="hint">${t('reader.settingsNote')}</p>
      <div class="actions">
        <button type="button" class="button" onClick=${() => { onChange(DEFAULTS); onScope('book'); onEdge(true); }}>${t('reader.resetSettings')}</button>
      </div>
    <//>`;
}

function Toggle({ label, checked, onChange, disabled = false }) {
  return html`
    <label class=${`toggle ${disabled ? 'disabled' : ''}`}>
      <span>${label}</span>
      <input type="checkbox" role="switch" checked=${checked} disabled=${disabled} onChange=${(event) => onChange(event.currentTarget.checked)} />
    </label>`;
}

function Range({ label, min, max, step, value, display, onChange, disabled = false }) {
  return html`
    <label class=${`range ${disabled ? 'disabled' : ''}`}>
      <span class="range-label"><span>${label}</span><span class="muted">${display}</span></span>
      <input type="range" min=${min} max=${max} step=${step} value=${value} disabled=${disabled}
        onInput=${(event) => onChange(Number(event.currentTarget.value))} />
    </label>`;
}

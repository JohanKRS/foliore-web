// The AI's work while its dialogs are closed (see conversations.js): a button
// in the header with a ring of how far it is and a dot for something new; on
// a computer or a tablet it opens a list under it, on a phone a sheet from the
// bottom. Each conversation opens again where it was had.

import { WIDE, html, useEffect, useMedia, useMemo, useRef, useState } from '../lib.js';
import { apiUrl } from '../api.js';
import { language, t } from '../i18n.js';
import { activityKind } from '../edit-activity.js';
import { coverUrl, placeholderTone } from '../format.js';
import { conversationHref, isNew, markAllSeen, openConversation, stopConversation, useConversations } from '../conversations.js';
import { useAiStatus } from './ai.js';
import { openLibraryChat } from './library-chat.js';
import { SHEET_TIME, useSheetDrag } from './sheet.js';
import { usePopover } from './popover.js';

const KIND_LABELS = {
  covers: 'conversations.kindCovers',
  'series-covers': 'conversations.kindSeries',
  metadata: 'conversations.kindMetadata',
  batch: 'conversations.kindBatch',
  reader: 'conversations.kindReader',
  edit: 'conversations.kindEdit',
  library: 'conversations.kindLibrary',
};

export const activityLabel = (conversation) => t(KIND_LABELS[activityKind(conversation)]);

/** The books of a conversation that are still in the library. */
export const booksOf = (conversation, byId) => conversation.bookIds.map((id) => byId.get(id)).filter(Boolean);

/** What a conversation is about: the book's title, or the series and how many books. */
export function titleOf(conversation, byId) {
  // The library's: what the person asked first.
  if (conversation.kind === 'library') return conversation.summary?.title || t('libraryChat.title');
  const books = booksOf(conversation, byId);
  if (conversation.kind === 'covers' || conversation.kind === 'metadata' || conversation.kind === 'reader' || conversation.bookIds.length === 1) {
    return books[0] ? books[0].title : t('conversations.bookGone');
  }
  const count = t('conversations.books', { count: conversation.bookIds.length });
  const series = books.find((book) => book.seriesName)?.seriesName;
  return series ? `${series} · ${count}` : count;
}

/** Whether it can open: its book, or some of its books, are still in the library. */
export const canOpen = (conversation, byId) => conversation.kind === 'library' || booksOf(conversation, byId).length > 0;

/** How far the AI is, from 0 to 1, or null when it cannot tell. */
export function fractionOf(conversation) {
  const { done, total } = conversation.progress || {};
  return typeof total === 'number' && total > 0 ? Math.min(1, (done || 0) / total) : null;
}

/** What the AI is doing now, in a few words. */
function workingText(conversation) {
  const progress = conversation.progress || {};
  const counted = typeof progress.total === 'number' && progress.total > 0;
  // The one under way, counting from 1: "Drawing 1 of 2" while the first ones are drawn.
  const at = counted ? { done: Math.min((progress.done || 0) + 1, progress.total), total: progress.total } : null;
  switch (progress.what) {
    case 'brief': return t('conversations.research');
    case 'research': return at ? t('conversations.researchOf', at) : t('conversations.research');
    case 'themes': return t('conversations.themes');
    case 'planning': return t('conversations.planning');
    case 'drawing': return at ? t('conversations.drawing', at) : t('conversations.drawingStart');
    case 'filling': return at ? t('conversations.filling', at) : t('conversations.preview');
    case 'preview': return t('conversations.preview');
    case 'chat': return t('conversations.answering');
    case 'look': return t('conversations.looking');
    default: return t('conversations.working');
  }
}

/**
 * The conversation's line under its title: what the AI does now, or the
 * last thing said ({ text, busy, mine, failed }).
 */
export function lineOf(conversation) {
  if (conversation.status === 'working') return { text: workingText(conversation), busy: true };
  const summary = conversation.summary || {};
  if (summary.failed) return { text: t('conversations.failed'), failed: true };
  if (summary.who === 'me' && summary.text) return { text: summary.text, mine: true };
  if (summary.text) return { text: summary.text };
  if (typeof summary.drawn === 'number') return { text: t('conversations.drawn', { count: summary.drawn }) };
  if (typeof summary.sets === 'number') return { text: t('conversations.sets', { count: summary.sets }) };
  if (typeof summary.filled === 'number') return { text: t('conversations.filled', { count: summary.filled }) };
  if (summary.preview) return { text: t('conversations.previewReady') };
  return { text: '' };
}

/** The line, with "You:" before what the person said and a turning mark while the AI works. */
export function Line({ conversation, className = 'last' }) {
  const line = lineOf(conversation);
  if (!line.text) return null;
  return html`
    <span class=${`${className} ${line.busy ? 'busy' : ''} ${line.failed ? 'failed' : ''}`}>
      ${line.busy && html`<i class="conv-spin" aria-hidden="true"></i>`}
      ${line.mine && html`<b>${t('conversations.you')} </b>`}${line.text}
    </span>`;
}

// Covers that did not load (deleted since the list came, say): left out, so that no broken image shows.
const missing = new Set();

/**
 * Up to three covers: the ones the AI drew (a series' books, a book's
 * versions) that are still kept, else the books' own; fanned when there are
 * several, the first on top.
 */
export function Thumbs({ conversation, byId }) {
  const [, setMissed] = useState(0);
  if (conversation.kind === 'library') {
    return html`<span class="conv-thumbs library" aria-hidden="true"><span class="icon icon-collection"></span></span>`;
  }
  const shown = (list) => list.filter((src) => src && !missing.has(src));
  const drawn = shown((conversation.summary?.covers || []).map((id) => apiUrl('covers/image', { id })));
  const books = booksOf(conversation, byId);
  const own = shown(books.slice(0, 3).map((book) => coverUrl(book.id, book.cover)));
  const covers = drawn.length ? drawn : own;
  const img = (src) => html`<img key=${src} src=${src} alt="" loading="lazy" onError=${() => { missing.add(src); setMissed((n) => n + 1); }} />`;
  if (covers.length > 1) {
    return html`<span class="conv-thumbs fan" aria-hidden="true">${covers.slice(0, 3).reverse().map(img)}</span>`;
  }
  if (covers.length === 1) return html`<span class="conv-thumbs one" aria-hidden="true">${img(covers[0])}</span>`;
  // A book without a cover: the library's placeholder, in the book's own colour.
  const book = books[0];
  return html`
    <span class="conv-thumbs one" aria-hidden="true">
      <span class=${`conv-blank ${book ? `tone-${placeholderTone(book.id)}` : ''}`}>${book ? book.title : ''}</span>
    </span>`;
}

/** A ring around the ✦: how far the AI is, or a turning arc when it cannot tell. */
function Ring({ fraction }) {
  const length = 2 * Math.PI * 15;
  return html`
    <svg class=${`ai-ring ${fraction === null ? 'unknown' : ''}`} viewBox="0 0 34 34" aria-hidden="true">
      <circle class="track" cx="17" cy="17" r="15" />
      <circle class="bar" cx="17" cy="17" r="15" stroke-dasharray=${`${length * (fraction ?? 0.25)} ${length}`} />
    </svg>`;
}

/** How far the work of every conversation at work is, together. */
function fractionOfAll(working) {
  let done = 0;
  let total = 0;
  for (const conversation of working) {
    const progress = conversation.progress || {};
    if (typeof progress.total === 'number' && progress.total > 0) {
      done += Math.min(progress.done || 0, progress.total);
      total += progress.total;
    }
  }
  return total > 0 ? done / total : null;
}

/** The conversations shown first: at work, then with something new, then the latest. */
function shownFirst(list, most) {
  const working = list.filter((one) => one.status === 'working');
  const fresh = list.filter((one) => one.status !== 'working' && isNew(one));
  const rest = list.filter((one) => one.status !== 'working' && !isNew(one));
  return [...working, ...fresh, ...rest].slice(0, Math.max(most, working.length + fresh.length));
}

/** The header's and the sheet's list: each conversation, its state, and Stop while the AI works. */
function WorkList({ conversations, byId, onOpen }) {
  const [stopping, setStopping] = useState(() => new Set());
  async function stop(id) {
    setStopping((now) => new Set([...now, id]));
    try {
      await stopConversation(id);
    } finally {
      setStopping((now) => new Set([...now].filter((one) => one !== id)));
    }
  }
  return html`
    <ul class="ai-works-list">
      ${conversations.map((conversation) => {
        const working = conversation.status === 'working';
        const fraction = fractionOf(conversation);
        const fresh = !working && isNew(conversation);
        const line = lineOf(conversation);
        return html`
          <li key=${conversation.id} class="ai-work">
            <button type="button" class="ai-work-open" disabled=${!canOpen(conversation, byId)} onClick=${() => onOpen(conversation)}>
              <${Thumbs} conversation=${conversation} byId=${byId} />
              <span class="ai-work-text">
                <span class="kind">${activityLabel(conversation)}</span>
                <span class="title">${titleOf(conversation, byId)}</span>
                ${line.text && html`
                  <span class=${`status ${fresh ? 'ready' : ''} ${line.failed ? 'failed' : ''}`}>
                    ${fresh && html`<span class="dot" aria-hidden="true"></span>`}
                    ${line.mine && html`<b>${t('conversations.you')} </b>`}<span class="status-text">${line.text}</span>
                  </span>`}
                ${working && fraction !== null && html`<span class="bar" aria-hidden="true"><i style=${{ width: `${Math.round(fraction * 100)}%` }}></i></span>`}
              </span>
              ${!working && html`<span class="icon icon-chevron-right go" aria-hidden="true"></span>`}
            </button>
            ${working && html`
              <button type="button" class="ai-work-stop" aria-label=${t('ai.chatStop')} title=${t('ai.chatStop')}
                disabled=${stopping.has(conversation.id)} onClick=${() => stop(conversation.id)}>
                <span class="icon icon-stop" aria-hidden="true"></span>
              </button>`}
          </li>`;
      })}
    </ul>`;
}

/** The first line of the list: the conversation about the whole library. */
function LibraryEntry({ onOpen }) {
  return html`
    <ul class="ai-works-list">
      <li class="ai-work ai-work-library">
        <button type="button" class="ai-work-open" onClick=${onOpen}>
          <span class="lib-entry-icon" aria-hidden="true"><span class="icon icon-forum"></span></span>
          <span class="ai-work-text"><span class="title">${t('libraryChat.open')}</span></span>
          <span class="icon icon-chevron-right go" aria-hidden="true"></span>
        </button>
      </li>
    </ul>`;
}

/** Whether something came in a conversation that the person has not seen: the ✦'s dot. */
export const anyNew = (list) => (list || []).some((one) => one.status !== 'working' && isNew(one));

/** The list's foot: the way to every conversation and, while something is new, ✓✓ to see it all as read. */
function Foot({ onGo, fresh }) {
  return html`
    <div class="ai-works-foot">
      <a class="ai-works-all" href="#/conversations" onClick=${(event) => { event.preventDefault(); onGo(); }}>
        <span>${t('conversations.all')}</span><span class="icon icon-chevron-right" aria-hidden="true"></span>
      </a>
      ${fresh && html`
        <button type="button" class="ai-works-read" aria-label=${t('conversations.readAll')} data-tip=${t('conversations.readAll')} onClick=${() => markAllSeen()}>
          <span class="icon icon-done-all" aria-hidden="true"></span>
        </button>`}
    </div>`;
}

const goToAll = () => {
  if (location.hash !== '#/conversations') location.hash = '#/conversations';
};

/**
 * Opens a conversation; a screen that asks before it is left (a book with
 * unsaved changes) asks first, and the conversation opens on the screen it
 * then goes to.
 */
export function openFrom(conversation, onLeave) {
  const href = conversationHref(conversation);
  if (onLeave && href.startsWith('#') && href !== location.hash && onLeave(href)) {
    openConversation(conversation, false);
    return;
  }
  openConversation(conversation);
}

// On a phone the ✦ is in the header, whose glass would hold a sheet drawn inside it to the header's
// own box: the sheet is drawn by AiSheet, beside the bottom bar, and the ✦ asks it to open.
const sheetOpeners = new Set();
const openSheet = () => sheetOpeners.forEach((open) => open(true));
// Whether that sheet is open, for the ✦ to take its color meanwhile.
const sheetWatchers = new Set();
let sheetShown = false;
function showSheet(shown) {
  sheetShown = shown;
  sheetWatchers.forEach((watch) => watch(shown));
}
function useSheetShown() {
  const [shown, setShown] = useState(sheetShown);
  useEffect(() => {
    sheetWatchers.add(setShown);
    setShown(sheetShown);
    return () => sheetWatchers.delete(setShown);
  }, []);
  return shown;
}

/**
 * The header's ✦: a ring while the AI works, a dot when something came that
 * the person has not seen, and the list it opens under it (on a computer,
 * before the account; on an upright tablet, before the screen's actions) or,
 * with sheet (a phone), the sheet (see AiSheet). Shown once there is a
 * conversation.
 */
export function AiActivity({ books, onLeave, sheet = false }) {
  const ai = useAiStatus();
  const list = useConversations() || [];
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);
  // On an upright tablet, touched: the tap outside only closes the list, and Back closes it too.
  const touch = !useMedia(WIDE);
  const close = usePopover(open && !sheet, setOpen, root, touch);
  const sheetOpen = useSheetShown();

  // With an API key it is always there: the conversation about the library starts from it.
  if (!ai?.hasApiKey) return null;
  const working = list.filter((one) => one.status === 'working');
  const fresh = anyNew(list);
  const label = working.length ? t('conversations.activityWorking', { count: working.length }) : t('conversations.activity');
  // Brass only while in use: its list or sheet open, or the AI at work; otherwise in the header's other icons' color.
  const inUse = (sheet ? sheetOpen : open) || working.length > 0;

  /** Closes the list (taking its entry out of the history), then does then() once that is done. */
  function closeThen(then) {
    if (!touch) {
      setOpen(false);
      then();
      return;
    }
    // Back takes the list's entry out first; a move to another screen then adds its own.
    window.addEventListener('popstate', () => setTimeout(then, 0), { once: true });
    close();
  }

  function all() {
    closeThen(() => {
      if (!(onLeave && onLeave('#/conversations'))) goToAll();
    });
  }

  return html`
    <div class="ai-activity-menu" ref=${root}>
      <button type="button" class=${`ai-activity ${open ? 'open' : ''} ${inUse ? 'in-use' : ''}`} aria-haspopup="dialog" aria-expanded=${sheet ? undefined : open}
        aria-label=${label} title=${label} onClick=${() => (sheet ? openSheet() : open ? close() : setOpen(true))}>
        ${working.length > 0 && html`<${Ring} fraction=${fractionOfAll(working)} />`}
        <span class="icon icon-auto-awesome" aria-hidden="true"></span>
        ${fresh && html`<span class="new-dot" aria-hidden="true"></span>`}
      </button>
      ${open && !sheet && html`
        <div class="ai-works" role="dialog" aria-label=${t('conversations.activity')}>
          <${LibraryEntry} onOpen=${() => closeThen(() => openLibraryChat())} />
          ${list.length > 0 && html`
            <${WorkList} conversations=${shownFirst(list, 4)} byId=${byId}
              onOpen=${(conversation) => closeThen(() => openFrom(conversation, onLeave))} />
            <${Foot} onGo=${all} fresh=${fresh} />`}
        </div>`}
    </div>`;
}

/** On a phone or an upright tablet, the sheet the header's ✦ opens; drawn with the bottom bar. */
export function AiSheet({ books, onLeave }) {
  const list = useConversations();
  const [open, setOpen] = useState(false);
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);
  useEffect(() => {
    sheetOpeners.add(setOpen);
    return () => sheetOpeners.delete(setOpen);
  }, []);
  useEffect(() => {
    showSheet(open);
    return () => { if (open) showSheet(false); };
  }, [open]);
  if (!open) return null;
  return html`
    <${WorkSheet} conversations=${shownFirst(list || [], 4)} fresh=${anyNew(list)} byId=${byId} onClose=${() => setOpen(false)}
      onOpen=${(conversation) => openFrom(conversation, onLeave)} onLeave=${onLeave} />`;
}

/** The sheet from the header's ✦ on a phone: every conversation at work or with something new, the latest, and the way to all of them. */
function WorkSheet({ conversations, fresh, byId, onOpen, onClose, onLeave }) {
  const ended = useRef(false);
  const leaving = useRef(null);
  const sheet = useRef(null);
  const [closing, setClosing] = useState(false);
  useSheetDrag(sheet, () => close());

  useEffect(() => {
    // An entry in the history of its own, so that Back closes the sheet and stays on the screen.
    history.pushState({ folioreMenu: true }, '');
    let closeTimer = 0;
    const back = () => {
      ended.current = true;
      const then = leaving.current;
      leaving.current = null;
      setClosing(true);
      closeTimer = setTimeout(() => {
        onClose();
        if (then) then();
      }, SHEET_TIME);
    };
    const key = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        close();
      }
    };
    window.addEventListener('popstate', back);
    document.addEventListener('keydown', key, true);
    return () => {
      clearTimeout(closeTimer);
      window.removeEventListener('popstate', back);
      document.removeEventListener('keydown', key, true);
      if (!ended.current && history.state?.folioreMenu) {
        ended.current = true;
        history.back();
      }
    };
  }, []);

  /** Closes the sheet (taking its entry out of the history), then does then(). */
  function close(then = null) {
    if (ended.current) return;
    ended.current = true;
    leaving.current = then;
    history.back();
  }

  return html`
    <div class=${`sheet-layer phone ai-sheet-layer ${closing ? 'closing' : ''}`}>
      <div class="sheet-scrim" onClick=${() => close()}></div>
      <div class="account-sheet ai-sheet" role="dialog" aria-label=${t('conversations.activity')} ref=${sheet}>
        <div class="sheet-handle" aria-hidden="true"></div>
        <${LibraryEntry} onOpen=${() => close(() => openLibraryChat())} />
        ${conversations.length > 0 && html`
          <${WorkList} conversations=${conversations} byId=${byId} onOpen=${(conversation) => close(() => onOpen(conversation))} />
          <${Foot} fresh=${fresh} onGo=${() => close(() => { if (!(onLeave && onLeave('#/conversations'))) goToAll(); })} />`}
      </div>
    </div>`;
}

const timeFormats = new Map();

/** A time of day, as the interface's language writes it. */
export const timeOf = (seconds) => {
  const locale = language();
  let fmt = timeFormats.get(locale);
  if (!fmt) {
    fmt = new Intl.DateTimeFormat(locale, { timeStyle: 'short' });
    timeFormats.set(locale, fmt);
  }
  return fmt.format(new Date(seconds * 1000));
};

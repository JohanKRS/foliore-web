// The AI's work while its dialogs are closed (see conversations.js): on a
// computer, a button in the header with a ring of how far it is and a dot for
// something new, and the list it opens; on a phone or an upright tablet, a
// small bar over the bottom bar while the AI works or has something new, and
// the sheet it opens. Each conversation opens again where it was had.

import { html, useEffect, useMemo, useRef, useState } from '../lib.js';
import { apiUrl } from '../api.js';
import { language, t } from '../i18n.js';
import { coverUrl, placeholderTone } from '../format.js';
import { conversationHref, isNew, markSeen, openConversation, stopConversation, useConversations } from '../conversations.js';

export const KIND_LABELS = {
  covers: 'conversations.kindCovers',
  'series-covers': 'conversations.kindSeries',
  metadata: 'conversations.kindMetadata',
  batch: 'conversations.kindBatch',
  reader: 'conversations.kindReader',
  edit: 'conversations.kindEdit',
};

/** The books of a conversation that are still in the library. */
export const booksOf = (conversation, byId) => conversation.bookIds.map((id) => byId.get(id)).filter(Boolean);

/** What a conversation is about: the book's title, or the series and how many books. */
export function titleOf(conversation, byId) {
  const books = booksOf(conversation, byId);
  if (conversation.kind === 'covers' || conversation.kind === 'metadata' || conversation.kind === 'reader' || conversation.bookIds.length === 1) {
    return books[0] ? books[0].title : t('conversations.bookGone');
  }
  const count = t('conversations.books', { count: conversation.bookIds.length });
  const series = books.find((book) => book.seriesName)?.seriesName;
  return series ? `${series} · ${count}` : count;
}

/** Whether it can open: its book, or some of its books, are still in the library. */
export const canOpen = (conversation, byId) => booksOf(conversation, byId).length > 0;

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

/**
 * Up to three covers: the ones the AI drew (a series' books, a book's
 * versions), else the books' own; fanned when there are several, the first on top.
 */
export function Thumbs({ conversation, byId }) {
  const drawn = (conversation.summary?.covers || []).map((id) => apiUrl('covers/image', { id }));
  const books = booksOf(conversation, byId);
  const own = books.slice(0, 3).map((book) => coverUrl(book.id, book.cover)).filter(Boolean);
  const covers = drawn.length ? drawn : own;
  if (covers.length > 1) {
    return html`<span class="conv-thumbs fan" aria-hidden="true">${covers.slice(0, 3).reverse().map((src) => html`<img key=${src} src=${src} alt="" loading="lazy" />`)}</span>`;
  }
  if (covers.length === 1) return html`<span class="conv-thumbs one" aria-hidden="true"><img src=${covers[0]} alt="" loading="lazy" /></span>`;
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
                <span class="kind">${t(KIND_LABELS[conversation.kind])}</span>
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

function AllLink({ onGo }) {
  return html`
    <a class="ai-works-foot" href="#/conversations" onClick=${(event) => { event.preventDefault(); onGo(); }}>
      <span>${t('conversations.all')}</span><span class="icon icon-chevron-right" aria-hidden="true"></span>
    </a>`;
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

/**
 * The wide header's ✦, before the account: a ring while the AI works, a dot
 * when something came that the person has not seen, and the list it opens.
 * Shown once there is a conversation.
 */
export function AiActivity({ books, onLeave }) {
  const list = useConversations();
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);

  useEffect(() => {
    if (!open) return undefined;
    const away = (event) => {
      if (!root.current?.contains(event.target)) setOpen(false);
    };
    const key = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        setOpen(false);
        root.current?.querySelector('.ai-activity')?.focus();
      }
    };
    document.addEventListener('pointerdown', away);
    document.addEventListener('keydown', key, true);
    return () => {
      document.removeEventListener('pointerdown', away);
      document.removeEventListener('keydown', key, true);
    };
  }, [open]);

  if (!list || list.length === 0) return null;
  const working = list.filter((one) => one.status === 'working');
  const fresh = list.some((one) => one.status !== 'working' && isNew(one));
  const label = working.length ? t('conversations.activityWorking', { count: working.length }) : t('conversations.activity');

  function all() {
    setOpen(false);
    if (!(onLeave && onLeave('#/conversations'))) goToAll();
  }

  return html`
    <div class="ai-activity-menu" ref=${root}>
      <button type="button" class=${`ai-activity ${open ? 'open' : ''}`} aria-expanded=${open} aria-label=${label} title=${label}
        onClick=${() => setOpen(!open)}>
        ${working.length > 0 && html`<${Ring} fraction=${fractionOfAll(working)} />`}
        <span class="icon icon-auto-awesome" aria-hidden="true"></span>
        ${fresh && html`<span class="new-dot" aria-hidden="true"></span>`}
      </button>
      ${open && html`
        <div class="ai-works" role="dialog" aria-label=${t('conversations.activity')}>
          <${WorkList} conversations=${shownFirst(list, 4)} byId=${byId}
            onOpen=${(conversation) => { setOpen(false); openFrom(conversation, onLeave); }} />
          <${AllLink} onGo=${all} />
        </div>`}
    </div>`;
}

/**
 * On a phone or an upright tablet: a small bar over the bottom bar while the
 * AI works or has something new, with how many more there are. A tap opens
 * the only one, or the sheet with all of them; when nothing works, × puts
 * what is new away.
 */
export function AiMiniBar({ books, onLeave }) {
  const list = useConversations();
  const [sheet, setSheet] = useState(false);
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);
  const shown = (list || []).filter((one) => one.status === 'working' || isNew(one));
  // The screen leaves room under its end for the bar.
  const showing = shown.length > 0;
  useEffect(() => {
    document.body.classList.toggle('with-ai-mini', showing);
    return () => document.body.classList.remove('with-ai-mini');
  }, [showing]);
  if (!shown.length && !sheet) return null;
  const working = shown.filter((one) => one.status === 'working');
  const first = working[0] || shown[0];

  const open = (conversation) => openFrom(conversation, onLeave);

  return html`
    ${first && html`
      <div class="ai-mini" role="status">
        <button type="button" class="ai-mini-open" onClick=${() => (shown.length === 1 ? open(first) : setSheet(true))}>
          <${Thumbs} conversation=${first} byId=${byId} />
          <span class="ai-mini-text">
            <span class="title">${t(KIND_LABELS[first.kind])} · ${titleOf(first, byId)}</span>
            <${Line} conversation=${first} className="status" />
          </span>
          ${shown.length > 1 && html`<span class="more">+${shown.length - 1}</span>`}
        </button>
        ${working.length > 0
          ? html`
            <span class="ai-mini-ring" aria-hidden="true">
              <${Ring} fraction=${fractionOfAll(working)} /><span class="icon icon-auto-awesome"></span>
            </span>`
          : html`
            <button type="button" class="ai-mini-dismiss" aria-label=${t('conversations.dismiss')} title=${t('conversations.dismiss')}
              onClick=${() => markSeen(shown.map((one) => one.id))}>
              <span class="icon icon-close" aria-hidden="true"></span>
            </button>`}
      </div>`}
    ${sheet && html`
      <${WorkSheet} conversations=${shownFirst(list || [], 4)} byId=${byId} onClose=${() => setSheet(false)}
        onOpen=${open} onLeave=${onLeave} />`}`;
}

/** The sheet from the bar: every conversation at work or with something new, the latest, and the way to all of them. */
function WorkSheet({ conversations, byId, onOpen, onClose, onLeave }) {
  const ended = useRef(false);
  const leaving = useRef(null);
  const [closing, setClosing] = useState(false);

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
      }, 180);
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
      <div class="account-sheet ai-sheet" role="dialog" aria-label=${t('conversations.activity')}>
        <div class="sheet-handle" aria-hidden="true"></div>
        <${WorkList} conversations=${conversations} byId=${byId} onOpen=${(conversation) => close(() => onOpen(conversation))} />
        <${AllLink} onGo=${() => close(() => { if (!(onLeave && onLeave('#/conversations'))) goToAll(); })} />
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

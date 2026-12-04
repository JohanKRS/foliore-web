// The conversation about the whole library (LibraryWork on the server),
// opened from the ✦: questions about the books and the person's taste, and
// changes to many books at once (every publication year checked, say). The
// AI sees every book's line and reads a book's whole details when it needs
// them; what it would change comes as a list the person applies, or not, and
// can undo. On a computer it is a column at the right, under the header,
// beside the library; on a phone or an upright tablet a sheet that fills the
// screen, dragged down by its handle to close. Its work goes on on the
// server while it is closed, as in every conversation with the AI.

import { html, useEffect, useMemo, useRef, useState } from '../lib.js';
import { language, t } from '../i18n.js';
import { coverUrl, formatPublished, formatSeriesIndex, placeholderTone, displayDescription } from '../format.js';
import { languageName } from '../languages.js';
import { booksChanged } from '../books.js';
import { asError, useConversation, useOpening } from '../conversations.js';
import { AiChat, NewChatButton } from './ai-chat.js';
import { AiDataNotice, useAiStatus } from './ai.js';

// A computer, or a tablet turned sideways: the column. Kept the same as chrome.js's WIDE.
const WIDE = '(min-width: 840px) and (hover: hover), (min-width: 840px) and (orientation: landscape)';
/** Books of a list of changes shown before "Show all". */
const FIRST_BOOKS = 6;
/** How far the sheet is dragged down, or how fast, to close. */
const CLOSE_DRAG = 120;
const CLOSE_SPEED = 0.6;

/** What the person can ask to start: each fills the box and goes. */
const STARTERS = [
  { icon: 'calendar', text: 'libraryChat.startDates' },
  { icon: 'star', text: 'libraryChat.startTaste' },
  { icon: 'tag', text: 'libraryChat.startMissing' },
  { icon: 'read', text: 'libraryChat.startNext' },
];

// The conversation to show, asked for from the ✦, the Conversations page or a link; the host shows it.
const showers = new Set();

/** Opens the conversation about the library: the one named, or the newest (a new one when there is none). */
export function openLibraryChat(id = null) {
  for (const show of showers) show({ id, at: Date.now() });
}

function useWideQuery() {
  const [wide, setWide] = useState(() => window.matchMedia(WIDE).matches);
  useEffect(() => {
    const query = window.matchMedia(WIDE);
    const change = () => setWide(query.matches);
    query.addEventListener('change', change);
    return () => query.removeEventListener('change', change);
  }, []);
  return wide;
}

/**
 * Where the conversation is shown, on every screen of the signed-in app:
 * nothing until it is opened. books are the library's lines; onChanged
 * loads them again once changes are applied.
 */
export function LibraryChatHost({ books, onChanged }) {
  const [shown, setShown] = useState(null);
  const ai = useAiStatus();
  useEffect(() => {
    showers.add(setShown);
    return () => showers.delete(setShown);
  }, []);
  useOpening((conversation) => conversation.kind === 'library', (conversation) => openLibraryChat(conversation.id));
  if (!shown || !ai?.hasApiKey) return null;
  return html`<${LibraryChat} key=${shown.at} id=${shown.id} books=${books} onChanged=${onChanged} onClose=${() => setShown(null)} />`;
}

/** **Bold** in the AI's words, the rest as it is. */
function inline(text) {
  return text.split(/(\*\*[^*]+\*\*)/g).map((part) => (part.startsWith('**') && part.endsWith('**') && part.length > 4
    ? html`<strong>${part.slice(2, -2)}</strong>` : part));
}

/** The AI's words: paragraphs, and lists where its lines start with "-" or a number. */
export function Reply({ text }) {
  const parts = [];
  for (const block of String(text || '').trim().split(/\n\s*\n/)) {
    let run = null;
    for (const line of block.split('\n').map((one) => one.trim()).filter(Boolean)) {
      const bullet = /^[-•*]\s+/.exec(line);
      const number = /^\d+[.)]\s+/.exec(line);
      const kind = bullet ? 'ul' : number ? 'ol' : 'p';
      const words = (bullet || number) ? line.slice((bullet || number)[0].length) : line;
      if (!run || run.kind !== kind) {
        run = { kind, lines: [] };
        parts.push(run);
      }
      run.lines.push(words);
    }
  }
  return parts.map((part, index) => {
    if (part.kind === 'ul') return html`<ul key=${index}>${part.lines.map((line) => html`<li>${inline(line)}</li>`)}</ul>`;
    if (part.kind === 'ol') return html`<ol key=${index}>${part.lines.map((line) => html`<li>${inline(line)}</li>`)}</ol>`;
    return html`<p key=${index}>${part.lines.map((line, at) => html`${at > 0 && html`<br />`}${inline(line)}`)}</p>`;
  });
}

/** A book's cover, or the library's placeholder in its colour. */
function Cover({ book, id }) {
  const src = book ? coverUrl(book.id, book.cover) : null;
  if (src) return html`<img src=${src} alt="" loading="lazy" />`;
  return html`<span class=${`conv-blank tone-${placeholderTone(id)}`} aria-hidden="true">${book ? book.title : ''}</span>`;
}

/** The books an answer points to: their covers in a row, each opening its page. */
function BookRow({ ids, byId, onOpen }) {
  const shown = ids.filter((id) => byId.has(id));
  if (!shown.length) return null;
  return html`
    <div class="lib-books">
      ${shown.map((id) => {
        const book = byId.get(id);
        return html`
          <a key=${id} class="lib-book" href=${`#/book/${encodeURIComponent(id)}`} title=${book.title} onClick=${onOpen}>
            <${Cover} book=${book} id=${id} /><span>${book.title}</span>
          </a>`;
      })}
    </div>`;
}

/** A field's value as the person reads it. */
function shownValue(field, value) {
  if (value === null || value === undefined || value === '' || (Array.isArray(value) && !value.length)) return '';
  switch (field) {
    case 'authors':
    case 'tags': return value.join(', ');
    case 'language': return languageName(value) || value;
    case 'publishedDate': return formatPublished(value) || value;
    case 'seriesIndex': return formatSeriesIndex(value);
    case 'description': return displayDescription(value);
    default: return String(value);
  }
}

const FIELD_LABELS = { seriesName: 'series' };

function ChangeLine({ change }) {
  const [open, setOpen] = useState(false);
  const label = t(`edit.field.${FIELD_LABELS[change.field] || change.field}`);
  const from = shownValue(change.field, change.from);
  const to = shownValue(change.field, change.to);
  if (change.field === 'description') {
    return html`
      <div class=${`lib-change-field long ${open ? 'open' : ''}`}>
        <span class="name">${label}</span>
        <span class="to" onClick=${() => setOpen(!open)}>${to || t('libraryChat.cleared')}</span>
      </div>`;
  }
  return html`
    <div class="lib-change-field">
      <span class="name">${label}</span>
      ${from && html`<del>${from}</del><span class="arrow" aria-hidden="true">→</span>`}
      <span class="to">${to || t('libraryChat.cleared')}</span>
    </div>`;
}

/**
 * What an answer would change, by book: each change from what it is to what
 * it would be, chosen by default; Apply saves the chosen ones in the books,
 * and Undo puts back what they were.
 */
function Changes({ entry, byId, onApply, onUndo, onOpen }) {
  const changes = entry.changes;
  const applied = entry.applied;
  const [chosen, setChosen] = useState(() => new Set(changes.map((_, index) => index)));
  const [all, setAll] = useState(false);
  const [working, setWorking] = useState(false);
  const books = useMemo(() => {
    const order = [];
    const byBook = new Map();
    changes.forEach((change, index) => {
      if (!byBook.has(change.bookId)) {
        byBook.set(change.bookId, []);
        order.push(change.bookId);
      }
      byBook.get(change.bookId).push({ ...change, index });
    });
    return order.map((id) => ({ id, changes: byBook.get(id) }));
  }, [changes]);
  const kept = applied ? books.filter((book) => book.changes.some((change) => applied.includes(change.index))) : books;
  const shown = all ? kept : kept.slice(0, FIRST_BOOKS);
  const count = applied ? applied.length : chosen.size;

  async function run(action) {
    setWorking(true);
    try {
      await action();
    } finally {
      setWorking(false);
    }
  }
  const toggleBook = (book) => {
    const next = new Set(chosen);
    const on = book.changes.every((change) => next.has(change.index));
    book.changes.forEach((change) => (on ? next.delete(change.index) : next.add(change.index)));
    setChosen(next);
  };
  const everything = chosen.size === changes.length;

  return html`
    <div class=${`lib-changes ${applied ? 'applied' : ''}`}>
      <div class="lib-changes-head">
        <span>${t('libraryChat.changes', { count: applied ? applied.length : changes.length })}</span>
        ${!applied && changes.length > 1 && html`
          <button type="button" class="link-button" onClick=${() => setChosen(everything ? new Set() : new Set(changes.map((_, index) => index)))}>
            ${t(everything ? 'libraryChat.chooseNone' : 'libraryChat.chooseAll')}
          </button>`}
      </div>
      <ul>
        ${shown.map((book) => {
          const line = byId.get(book.id);
          const on = book.changes.every((change) => chosen.has(change.index));
          const lines = applied ? book.changes.filter((change) => applied.includes(change.index)) : book.changes;
          return html`
            <li key=${book.id} class="lib-change">
              <${Cover} book=${line} id=${book.id} />
              <div class="lib-change-text">
                <a class="lib-change-title" href=${`#/book/${encodeURIComponent(book.id)}`} onClick=${onOpen}>${line ? line.title : t('conversations.bookGone')}</a>
                ${lines.map((change) => html`<${ChangeLine} key=${change.index} change=${change} />`)}
              </div>
              ${!applied && html`
                <input type="checkbox" checked=${on} disabled=${working || !line} aria-label=${line ? line.title : ''} onChange=${() => toggleBook(book)} />`}
            </li>`;
        })}
      </ul>
      ${kept.length > FIRST_BOOKS && !all && html`
        <button type="button" class="lib-changes-more" onClick=${() => setAll(true)}>
          ${t('libraryChat.showAll', { count: kept.length })}
        </button>`}
      <div class="lib-changes-foot">
        ${applied
          ? html`
            <span class="done"><span class="icon icon-done" aria-hidden="true"></span>${t('libraryChat.applied')}</span>
            <button type="button" class="button quiet" disabled=${working} onClick=${() => run(onUndo)}>${t('libraryChat.undo')}</button>`
          : html`
            <button type="button" class="button primary" disabled=${working || count === 0}
              onClick=${() => run(() => onApply([...chosen].sort((a, b) => a - b)))}>
              ${t('libraryChat.apply', { count })}
            </button>`}
      </div>
    </div>`;
}

/** What the AI answered: its words, the books it means, and what it would change. */
function Answer({ entry, byId, onApply, onUndo, onOpen }) {
  return html`
    <${Reply} text=${entry.text} />
    ${entry.bookIds?.length > 0 && html`<${BookRow} ids=${entry.bookIds} byId=${byId} onOpen=${onOpen} />`}
    ${entry.changes?.length > 0 && html`
      <${Changes} key=${`${entry.key}:${entry.applied ? 'a' : 'n'}`} entry=${entry} byId=${byId} onOpen=${onOpen}
        onApply=${(indices) => onApply(entry, indices)} onUndo=${() => onUndo(entry)} />`}`;
}

/** Drags the sheet down by its handle and its head; far or fast enough, it closes. */
function useDragToClose(sheet, onClose) {
  const drag = useRef(null);
  const start = (event) => {
    if (event.button !== undefined && event.button !== 0) return;
    if (!event.target.closest('.library-chat-grip, .ai-chat-head') || event.target.closest('button, a, input, textarea')) return;
    drag.current = { y: event.clientY, at: performance.now(), dy: 0 };
    event.currentTarget.setPointerCapture?.(event.pointerId);
    sheet.current?.classList.add('dragging');
  };
  const move = (event) => {
    if (!drag.current || !sheet.current) return;
    drag.current.dy = Math.max(0, event.clientY - drag.current.y);
    sheet.current.style.transform = `translateY(${drag.current.dy}px)`;
  };
  const end = () => {
    const now = drag.current;
    drag.current = null;
    const element = sheet.current;
    if (!now || !element) return;
    element.classList.remove('dragging');
    const speed = now.dy / Math.max(1, performance.now() - now.at);
    if (now.dy > CLOSE_DRAG || (now.dy > 24 && speed > CLOSE_SPEED)) {
      element.classList.add('settling');
      element.style.transform = 'translateY(100%)';
      setTimeout(onClose, 190);
      return;
    }
    element.classList.add('settling');
    element.style.transform = '';
    setTimeout(() => element.classList.remove('settling'), 220);
  };
  return { onPointerDown: start, onPointerMove: move, onPointerUp: end, onPointerCancel: end };
}

function LibraryChat({ id, books, onChanged, onClose }) {
  const wide = useWideQuery();
  const { conversation, view, act, restart, loading } = useConversation('library', [], { id });
  const [draft, setDraft] = useState('');
  const [error, setError] = useState(null);
  const [closing, setClosing] = useState(false);
  const [focus, setFocus] = useState(1);
  const [top, setTop] = useState(62);
  const sheet = useRef(null);
  const ended = useRef(false);
  const byId = useMemo(() => new Map((books || []).map((book) => [book.id, book])), [books]);
  const log = view?.log || [];
  const busy = Boolean(view?.busy);

  /** Closes it, moving away, then does then() (a book's page opened from it). */
  function close() {
    if (ended.current) return;
    ended.current = true;
    setClosing(true);
    setTimeout(onClose, 170);
  }
  const closeRef = useRef(close);
  closeRef.current = close;

  // The column starts under the header, whatever its height.
  useEffect(() => {
    if (!wide) return undefined;
    const measure = () => {
      const header = document.querySelector('.top-chrome');
      if (header) setTop(Math.round(header.getBoundingClientRect().bottom));
    };
    measure();
    window.addEventListener('resize', measure);
    return () => window.removeEventListener('resize', measure);
  }, [wide]);

  // On a phone the sheet is the screen: the library under it stays still, and Back closes it.
  useEffect(() => {
    if (wide) return undefined;
    const root = document.documentElement;
    root.classList.add('sheet-open');
    history.pushState({ folioreMenu: true }, '');
    const back = () => {
      ended.current = true;
      setClosing(true);
      setTimeout(onClose, 170);
    };
    window.addEventListener('popstate', back);
    return () => {
      root.classList.remove('sheet-open');
      window.removeEventListener('popstate', back);
      if (history.state?.folioreMenu) history.back();
    };
  }, [wide]);

  // Esc closes it, wherever the focus is.
  useEffect(() => {
    const key = (event) => {
      if (event.key !== 'Escape' || document.querySelector('dialog[open]')) return;
      event.preventDefault();
      event.stopPropagation();
      closeRef.current();
    };
    document.addEventListener('keydown', key, true);
    return () => document.removeEventListener('keydown', key, true);
  }, []);

  // A message the server could not answer comes back to the box.
  const returned = view?.returned;
  useEffect(() => {
    if (returned && returned.text) setDraft((now) => now || returned.text);
  }, [returned?.key]);

  async function send(text) {
    setDraft('');
    setError(null);
    try {
      await act('ask', { text });
    } catch (failure) {
      setDraft(text);
      setError(failure);
    }
  }

  async function apply(entry, indices) {
    setError(null);
    try {
      await act('apply', { key: entry.key, changes: indices });
      booksChanged([...new Set(indices.map((index) => entry.changes[index].bookId))]);
      onChanged?.();
    } catch (failure) {
      setError(failure);
    }
  }

  async function undo(entry) {
    setError(null);
    try {
      await act('undo', { key: entry.key });
      booksChanged([...new Set(entry.changes.map((change) => change.bookId))]);
      onChanged?.();
    } catch (failure) {
      setError(failure);
    }
  }

  const stop = () => act('stop').catch(setError);
  const fresh = () => {
    restart();
    setDraft('');
    setError(null);
    setFocus((now) => now + 1);
  };
  // A book opened from the conversation: on a phone the sheet makes way for its page.
  const opened = () => {
    if (!wide) close();
  };

  const messages = log.map((entry) => {
    if (entry.kind === 'user') return { key: entry.key, who: 'me', content: entry.text };
    if (entry.kind === 'look') {
      return {
        key: entry.key,
        who: 'ai',
        content: html`<p class="chat-step"><span class="icon icon-read" aria-hidden="true"></span><span>${t('libraryChat.looked', { count: entry.bookIds.length })}</span></p>`,
      };
    }
    return { key: entry.key, who: 'ai', content: html`<${Answer} entry=${entry} byId=${byId} onApply=${apply} onUndo=${undo} onOpen=${opened} />` };
  });
  const failure = error || asError(view?.chatError) || null;
  const empty = !loading && log.length === 0 && !busy;
  const drag = useDragToClose(sheet, () => {
    if (history.state?.folioreMenu) history.back();
    else onClose();
  });

  const head = html`
    <${AiDataNotice} compact />
    <${NewChatButton} disabled=${!conversation || busy} onClick=${fresh} />`;
  const starters = empty && html`
    <div class="library-chat-start">
      ${STARTERS.map((starter) => html`
        <button key=${starter.text} type="button" onClick=${() => send(t(starter.text))}>
          <span class=${`icon icon-${starter.icon}`} aria-hidden="true"></span>${t(starter.text)}
        </button>`)}
    </div>`;

  const chat = html`
    <${AiChat} className="library-ai-chat" beside messages=${messages} sending=${busy} canSend=${!loading}
      error=${failure} placeholder=${t('libraryChat.placeholder')} draft=${draft} onDraft=${setDraft}
      onSend=${send} onClose=${() => (wide ? close() : history.back())} head=${head} focus=${focus} busy=${busy}
      onStop=${stop} empty=${starters} title=${t('libraryChat.title')} />`;

  return html`
    <div class=${`library-chat-layer ${closing ? 'closing' : ''}`} lang=${language()}>
      ${!wide && html`<div class="sheet-scrim" onClick=${() => history.back()}></div>`}
      <section ref=${sheet} class=${`library-chat ${wide ? 'beside' : 'sheet'}`} style=${wide ? { '--library-chat-top': `${top}px` } : null}
        role="dialog" aria-modal=${wide ? undefined : 'true'} aria-label=${t('libraryChat.title')} ...${wide ? {} : drag}>
        ${!wide && html`<div class="library-chat-grip" aria-hidden="true"><span></span></div>`}
        ${chat}
      </section>
    </div>`;
}

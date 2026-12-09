// #/conversations: every conversation with the AI, the newest first, by day,
// to open again where it was had (see conversations.js) or to delete. The
// AI's work in them goes on while they are closed.

import { html, useEffect, useRef, useState } from '../lib.js';
import { language, t } from '../i18n.js';
import { deleteConversation, isNew, markAllSeen, refreshConversations, useConversations } from '../conversations.js';
import { ConfirmDialog } from './common.js';
import { BottomBar, TopChrome } from './chrome.js';
import { KIND_LABELS, Line, Thumbs, anyNew, canOpen, openFrom, timeOf, titleOf } from './ai-activity.js';

const FILTERS = [
  { key: 'all', label: 'conversations.filterAll', kinds: null },
  { key: 'covers', label: 'conversations.filterCovers', kinds: ['covers', 'series-covers', 'edit'] },
  { key: 'metadata', label: 'conversations.filterMetadata', kinds: ['metadata', 'batch', 'edit'] },
  { key: 'reader', label: 'conversations.filterReader', kinds: ['reader'] },
  { key: 'library', label: 'conversations.filterLibrary', kinds: ['library'] },
];

const LONG_PRESS_MS = 550;

/** The day a conversation last changed: Today, Yesterday, or the date. */
function dayOf(seconds) {
  const date = new Date(seconds * 1000);
  const today = new Date();
  const start = (day) => new Date(day.getFullYear(), day.getMonth(), day.getDate()).getTime();
  const days = Math.round((start(today) - start(date)) / 86400000);
  if (days === 0) return t('conversations.today');
  if (days === 1) return t('conversations.yesterday');
  const options = date.getFullYear() === today.getFullYear() ? { day: 'numeric', month: 'long' } : { dateStyle: 'long' };
  return new Intl.DateTimeFormat(language(), options).format(date);
}

/** The conversations in groups of one day each, in the order given. */
function byDay(list) {
  const days = [];
  for (const conversation of list) {
    const day = dayOf(conversation.updatedAt);
    if (days.length && days[days.length - 1].day === day) days[days.length - 1].list.push(conversation);
    else days.push({ day, list: [conversation] });
  }
  return days;
}

function Row({ conversation, byId, onDelete }) {
  const working = conversation.status === 'working';
  const press = useRef(null);
  const pressed = useRef(false);

  // On a touch screen a finger resting on the row asks to delete it.
  function pressStart(event) {
    if (event.pointerType !== 'touch' || working) return;
    pressed.current = false;
    press.current = setTimeout(() => {
      pressed.current = true;
      if (navigator.vibrate) navigator.vibrate(10);
      onDelete();
    }, LONG_PRESS_MS);
  }
  function pressEnd() {
    clearTimeout(press.current);
    press.current = null;
  }
  useEffect(() => pressEnd, []);

  function open(event) {
    if (pressed.current) {
      pressed.current = false;
      event.preventDefault();
      return;
    }
    openFrom(conversation);
  }

  return html`
    <li class=${`conv-row ${working ? 'working' : ''}`}>
      <button type="button" class="conv-open" disabled=${!canOpen(conversation, byId)} onClick=${open}
        onPointerDown=${pressStart} onPointerUp=${pressEnd} onPointerLeave=${pressEnd} onPointerCancel=${pressEnd}
        onContextMenu=${(event) => { if (press.current !== null || pressed.current) event.preventDefault(); }}>
        <${Thumbs} conversation=${conversation} byId=${byId} />
        <span class="conv-text">
          <span class="kind">${t(KIND_LABELS[conversation.kind])}</span>
          <span class="title">${titleOf(conversation, byId)}</span>
          <${Line} conversation=${conversation} />
        </span>
        <span class="conv-side">
          ${!working && isNew(conversation) && html`<span class="new" role="img" aria-label=${t('conversations.new')}></span>`}
          <span>${timeOf(conversation.updatedAt)}</span>
        </span>
      </button>
      ${working
        ? html`<span class="conv-trash" aria-hidden="true"></span>`
        : html`
          <button type="button" class="conv-trash" aria-label=${t('conversations.delete')} title=${t('conversations.delete')} onClick=${onDelete}>
            <span class="icon icon-delete" aria-hidden="true"></span>
          </button>`}
    </li>`;
}

export function ConversationsView({ books, banner }) {
  const list = useConversations();
  const [filter, setFilter] = useState('all');
  const [deleting, setDeleting] = useState(null);
  const byId = new Map((books || []).map((book) => [book.id, book]));
  const kinds = FILTERS.find((one) => one.key === filter).kinds;
  const shown = (list || []).filter((conversation) => !kinds || kinds.includes(conversation.kind));

  // The list is asked for again as the page opens, for what changed while it was away.
  useEffect(() => {
    refreshConversations();
  }, []);

  // While something came that the person has not seen: see it all as read, and the ✦'s dot goes.
  const actions = anyNew(list) && html`
    <button type="button" class="chrome-button" aria-label=${t('conversations.readAll')} data-tip=${t('conversations.readAll')} onClick=${() => markAllSeen()}>
      <span class="icon icon-done-all" aria-hidden="true"></span>
    </button>`;

  return html`
    <${TopChrome} title=${t('nav.conversations')} actions=${actions || null} page="conversations" />
    <section class="page-body conversations">
      ${banner}
      ${list === null && html`<p class="muted">${t('status.loading')}</p>`}
      ${list && list.length === 0 && html`
        <div class="empty">
          <span class="icon icon-forum empty-icon" aria-hidden="true"></span>
          <h2>${t('conversations.empty')}</h2>
        </div>`}
      ${list && list.length > 0 && html`
        <div class="conv-filters" role="group" aria-label=${t('conversations.filter')}>
          ${FILTERS.map((one) => html`
            <button key=${one.key} type="button" class="conv-filter" aria-pressed=${filter === one.key} onClick=${() => setFilter(one.key)}>
              ${t(one.label)}
            </button>`)}
        </div>
        ${byDay(shown).map(({ day, list: group }) => html`
          <h2 key=${`h${day}`} class="conv-day">${day}</h2>
          <ul key=${`l${day}`} class="conv-list">
            ${group.map((conversation) => html`
              <${Row} key=${conversation.id} conversation=${conversation} byId=${byId} onDelete=${() => setDeleting(conversation)} />`)}
          </ul>`)}`}
      ${deleting && html`
        <${ConfirmDialog} title=${t('conversations.deleteTitle')} body=${t('conversations.deleteBody')}
          confirmLabel=${t('conversations.deleteConfirm')} onClose=${() => setDeleting(null)}
          onConfirm=${async () => { await deleteConversation(deleting.id); setDeleting(null); }} />`}
    </section>
    <${BottomBar} active="conversations" />`;
}

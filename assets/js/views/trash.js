// The Trash (docs/trash.md): books deleted from the library stay here for
// 30 days and can come back.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { authorsLabel, coverUrl, formatDate } from '../format.js';
import { ConfirmDialog, Notice } from './common.js';
import { BottomBar, ChromeButton, TopChrome } from './chrome.js';
import { Cover } from './library.js';

const DAY = 24 * 60 * 60 * 1000;

/** How long until a book is deleted for good. */
function remaining(book) {
  if (book.deleteAt == null) return null;
  const days = Math.ceil((book.deleteAt - Date.now()) / DAY);
  // The server deletes those books before listing them.
  if (days <= 0) return null;
  return t('trash.daysLeft', { count: days });
}

function TrashRow({ book, busy, onRestore, onDelete }) {
  const authors = authorsLabel(book.authors);
  const left = remaining(book);
  return html`
    <li class="trash-row">
      <div class="trash-cover">
        <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
      </div>
      <div class="trash-text">
        <strong>${book.title}</strong>
        ${authors && html`<span class="muted">${authors}</span>`}
        <span class="muted small">
          ${[book.trashedAt && t('trash.movedOn', { date: formatDate(book.trashedAt) }), left].filter(Boolean).join(' · ')}
        </span>
      </div>
      <div class="trash-actions">
        <button type="button" class="button small" disabled=${busy} onClick=${onRestore}>
          <span class="icon icon-restore-from-trash" aria-hidden="true"></span>${t('trash.restore')}
        </button>
        <button type="button" class="button small quiet danger" disabled=${busy} onClick=${onDelete}>
          <span class="icon icon-delete-forever" aria-hidden="true"></span>${t('trash.deleteForever')}
        </button>
      </div>
    </li>`;
}

/** #/trash. `books` is the library list; a new one (after a restore, say) reloads the Trash too. */
export function TrashView({ books, onChanged, banner }) {
  const [trash, setTrash] = useState(null);
  const [error, setError] = useState(null);
  const [actionError, setActionError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [dialog, setDialog] = useState(null);
  const [busy, setBusy] = useState(false);
  const loadSeq = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  async function load() {
    const seq = ++loadSeq.current;
    try {
      const result = await api('trash');
      if (!alive.current || seq !== loadSeq.current) return;
      setTrash(result);
      setError(null);
    } catch (failure) {
      if (!alive.current || seq !== loadSeq.current) return;
      setError(failure);
    }
  }

  useEffect(() => {
    load();
  }, [books]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(null), 6000);
    return () => clearTimeout(timer);
  }, [notice]);

  async function act(work) {
    setBusy(true);
    setActionError(null);
    setNotice(null);
    try {
      setNotice(await work());
      // onChanged reloads `books`, which triggers the [books] load effect once.
      await onChanged();
    } catch (failure) {
      if (alive.current) setActionError(failure);
    } finally {
      if (alive.current) setBusy(false);
    }
  }

  const restore = (book) => act(async () => {
    const result = await api('books/restore', { ids: [book.id] });
    return t('trash.restored', { count: result.restored });
  });

  async function deleteForever(ids) {
    const result = ids === null ? await api('trash/empty', {}) : await api('books/delete', { ids });
    setDialog(null);
    await act(async () => t('trash.deleted', { count: result.deleted }));
  }

  const list = trash ? trash.books : [];
  const actions = list.length > 0 && html`
    <${ChromeButton} icon="delete-forever" label=${t('trash.empty')} disabled=${busy} onClick=${() => setDialog({ empty: true })} />`;

  return html`
    <${TopChrome} title=${t('nav.trash')} actions=${actions} page="trash" />
    <section class="page-body trash">
      ${banner}
      ${notice && html`<${Notice} tone="success">${notice}<//>`}
      ${(error || actionError) && html`<${Notice} tone="danger">${errorText(error || actionError)}<//>`}
      ${!trash && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${trash && list.length === 0 && html`
        <div class="empty">
          <span class="icon icon-delete empty-icon" aria-hidden="true"></span>
          <h2>${t('trash.emptyTitle')}</h2>
          <p>${t('trash.emptyBody')}</p>
          <p><a class="button" href="#/library">${t('trash.backToLibrary')}</a></p>
        </div>`}
      ${list.length > 0 && html`
        <p class="hint">${t('trash.hint')}</p>
        <ul class="trash-list">
          ${list.map((book) => html`
            <${TrashRow} key=${book.id} book=${book} busy=${busy}
              onRestore=${() => restore(book)} onDelete=${() => setDialog({ book })} />`)}
        </ul>
        <div class="actions end">
          <button type="button" class="button danger" disabled=${busy} onClick=${() => setDialog({ empty: true })}>
            <span class="icon icon-delete-forever" aria-hidden="true"></span>${t('trash.empty')}
          </button>
        </div>`}

      ${dialog && dialog.book && html`
        <${ConfirmDialog} title=${t('trash.deleteTitle', { title: dialog.book.title })} body=${t('trash.deleteBody')}
          confirmLabel=${t('trash.deleteForever')} onClose=${() => setDialog(null)}
          onConfirm=${() => deleteForever([dialog.book.id])} />`}
      ${dialog && dialog.empty && html`
        <${ConfirmDialog} title=${t('trash.emptyConfirmTitle', { count: list.length })} body=${t('trash.emptyConfirmBody')}
          confirmLabel=${t('trash.empty')} onClose=${() => setDialog(null)}
          onConfirm=${() => deleteForever(null)} />`}
    </section>
    <${BottomBar} active="trash" />`;
}

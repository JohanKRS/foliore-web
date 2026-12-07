// Import books (the library's +): books dropped on it or picked from the
// device, or the books of a Foliore share link pasted in it (from this
// server or another), which the server fetches and imports itself.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { droppedFiles } from '../uploads.js';
import { authorsLabel } from '../format.js';
import { Dialog, Notice } from './common.js';
import { inField, inThisDialog, useDialogDrop } from './cover-drop.js';

/** Whether a text holds a share link (its token): what is pasted is looked up as soon as it does. */
const SHARE = /[?&]share=[A-Za-z0-9_-]{16,64}/;
export const hasShareLink = (text) => SHARE.test(String(text || ''));

export function ImportPanel({ onImport, onClose }) {
  const body = useRef(null);
  const input = useRef(null);
  const field = useRef(null);
  const [link, setLink] = useState('');
  const [found, setFound] = useState(null);
  const [checking, setChecking] = useState(false);
  const [error, setError] = useState(null);
  const asked = useRef(0);

  const files = (list) => {
    if (!list.length) return;
    onImport(list);
    onClose();
  };
  const over = useDialogDrop(body, true, async (transfer) => files(await droppedFiles(transfer)));

  async function check(text) {
    const ask = ++asked.current;
    setFound(null);
    setError(null);
    if (!hasShareLink(text)) return;
    setChecking(true);
    try {
      const { books } = await api('uploads/link', { url: text.trim() });
      if (ask === asked.current) setFound({ url: text.trim(), books });
    } catch (failure) {
      if (ask === asked.current) setError(failure);
    }
    if (ask === asked.current) setChecking(false);
  }
  const typed = (text) => {
    setLink(text);
    check(text);
  };

  // A link pasted anywhere in the panel goes in its box.
  useEffect(() => {
    const paste = (event) => {
      const dialog = body.current && body.current.closest('dialog');
      if (event.defaultPrevented || inField(event.target) || !inThisDialog(event, dialog)) return;
      const text = event.clipboardData?.getData('text') || '';
      if (!hasShareLink(text)) return;
      event.preventDefault();
      typed(text.trim());
      field.current?.focus();
    };
    document.addEventListener('paste', paste);
    return () => document.removeEventListener('paste', paste);
  }, []);

  const books = found ? found.books : [];
  const start = () => {
    onImport(books, found.url);
    onClose();
  };
  return html`
    <${Dialog} title=${t('library.import')} onClose=${onClose} className="import-panel">
      <div ref=${body} class=${`cover-drop-zone import-drop-zone ${over ? 'over' : ''}`}>
        <span class="icon icon-upload" aria-hidden="true"></span>
        <strong class="cover-drop-ways">${t('importPanel.drop')}</strong>
        <div class="cover-drop-buttons">
          <button type="button" class="button" onClick=${() => input.current.click()}>
            <span class="icon icon-folder" aria-hidden="true"></span>${t('importPanel.choose')}
          </button>
        </div>
      </div>
      <form class="import-link" onSubmit=${(event) => { event.preventDefault(); if (books.length) start(); }}>
        <label class="import-link-field">
          <span class="icon icon-link" aria-hidden="true"></span>
          <input ref=${field} type="url" inputmode="url" value=${link} placeholder=${t('importPanel.linkPlaceholder')} aria-label=${t('importPanel.linkPlaceholder')}
            autocomplete="off" spellcheck="false" onInput=${(event) => typed(event.currentTarget.value)} />
        </label>
        <button type="submit" class="button primary" disabled=${!books.length || checking}>
          ${checking ? t('importPanel.checking') : books.length > 1 ? t('importPanel.importBooks', { count: books.length }) : t('importPanel.importOne')}
        </button>
      </form>
      ${link && !checking && !error && !hasShareLink(link) && html`<p class="hint import-link-note">${t('importPanel.notALink')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${books.length > 0 && html`
        <ul class="import-link-books">
          ${books.map((book) => html`
            <li key=${book.position}>
              <span class="icon icon-read" aria-hidden="true"></span>
              <span class="import-link-book"><strong>${book.title}</strong>${book.authors.length > 0 && html`<span>${authorsLabel(book.authors)}</span>`}</span>
            </li>`)}
        </ul>`}
      <input ref=${input} type="file" multiple accept=".epub,.mobi,.azw3,application/epub+zip,application/x-mobipocket-ebook,application/vnd.amazon.ebook"
        class="visually-hidden" tabindex="-1" aria-hidden="true"
        onChange=${(event) => { const list = [...event.currentTarget.files]; event.currentTarget.value = ''; files(list); }} />
    <//>`;
}

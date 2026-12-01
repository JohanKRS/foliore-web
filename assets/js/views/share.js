// Sharing books with someone.
//
// Where the system's share menu takes EPUB files (Safari on iPhone, iPad and
// Mac), the files themselves go to it. Chrome's menu takes only pictures, PDF,
// audio, video and text, whatever the file is called, so there the server makes
// a link that downloads the books for a week (app/src/Sharing/Shares.php) and
// the link goes to the menu: WhatsApp, e-mail, a message. On a computer the
// link is shown to copy. Settings lists the account's links and ends them.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { authorsLabel, formatDate } from '../format.js';
import { ConfirmDialog, Dialog, Notice, Snackbar } from './common.js';
import { useWide } from './chrome.js';

/** As many books as one link holds (Shares::MAX_BOOKS). */
export const SHARE_MAX_BOOKS = 50;
// Files are fetched whole before the menu opens: a long list or a heavy one goes as a link instead.
const FILES_MAX = 10;
const FILES_MAX_BYTES = 150 * 1024 * 1024;
const EPUB = 'application/epub+zip';

/** True where the system's share menu takes EPUB files. */
function takesEpubFiles() {
  try {
    return Boolean(navigator.canShare && navigator.canShare({ files: [new File(['.'], 'book.epub', { type: EPUB })] }));
  } catch {
    return false;
  }
}

/** The books' EPUBs as files for the share menu. Throws when they cannot go that way. */
async function prepareFiles(books, onProgress) {
  const files = [];
  let bytes = 0;
  for (const [index, book] of books.entries()) {
    onProgress(index);
    const result = await api('books/export', { id: book.id });
    const response = await fetch(result.download, { credentials: 'same-origin', cache: 'no-store' });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    const blob = await response.blob();
    bytes += blob.size;
    if (bytes > FILES_MAX_BYTES) throw new Error('too large for the share menu');
    files.push(new File([blob], result.fileName, { type: EPUB }));
  }
  if (!navigator.canShare({ files })) throw new Error('the share menu refuses these files');
  return { kind: 'files', data: { files } };
}

/** A link that downloads the books, with the words that go with it. */
async function prepareLink(books, onProgress) {
  // Each book is made ready by a request of its own, so no request runs long on a slow host.
  if (books.length > 1) {
    for (const [index, book] of books.entries()) {
      onProgress(index);
      await api('books/open', { id: book.id });
    }
  }
  const result = await api('shares/create', { ids: books.map((book) => book.id) });
  const url = new URL(result.url, location.href).href;
  const first = books[0];
  const authors = (first.authors || []).filter((author) => author.trim() !== '');
  const text = books.length > 1 ? t('sharePage.books', { count: books.length })
    : authors.length ? t('share.message', { title: first.title, author: authorsLabel(authors) }) : first.title;
  return { kind: 'link', url, expiresAt: result.share.expiresAt, text, data: { title: text, text, url } };
}

async function prepare(books, onProgress) {
  if (books.length <= FILES_MAX && takesEpubFiles()) {
    try {
      return await prepareFiles(books, onProgress);
    } catch (failure) {
      // Signed out is the same either way; anything else may still go as a link.
      if (failure.code === 'not_signed_in') throw failure;
    }
  }
  return prepareLink(books, onProgress);
}

/**
 * Opens the system's share menu. 'done' when it opened (sent or closed, which
 * the browser does not tell apart reliably), 'tap' when the browser wants a
 * fresh tap first, 'refused' when it will not take this at all.
 */
async function present(prepared) {
  try {
    await navigator.share(prepared.data);
    return 'done';
  } catch (failure) {
    if (failure.name === 'AbortError') return 'done';
    return failure.name === 'NotAllowedError' ? 'tap' : 'refused';
  }
}

async function copyText(text, input) {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    // Plain HTTP has no clipboard API: the old way, from the field itself.
    try {
      input.focus();
      input.select();
      return document.execCommand('copy');
    } catch {
      return false;
    }
  }
}

/**
 * Shares books ({ id, title, authors }), from the tap that asked for it to
 * the end: a short "preparing" note, then the system's menu on a phone or
 * tablet, or the link to copy on a computer (and wherever the menu did not
 * open by itself). onClose(true) when the books went to the menu or the link
 * was copied.
 */
export function ShareFlow({ books, onClose }) {
  const wide = useWide();
  const [stage, setStage] = useState('preparing');
  const [done, setDone] = useState(0);
  const [error, setError] = useState(null);
  const [copied, setCopied] = useState(false);
  const prepared = useRef(null);
  const used = useRef(false);
  const input = useRef(null);

  /** The menu for what is ready; what it refuses as files goes as a link. */
  async function open() {
    let outcome = await present(prepared.current);
    if (outcome === 'refused' && prepared.current.kind === 'files') {
      setStage('preparing');
      prepared.current = await prepareLink(books, setDone);
      outcome = navigator.userActivation && !navigator.userActivation.isActive ? 'tap' : await present(prepared.current);
    }
    if (outcome === 'done') {
      onClose(true);
      return;
    }
    setStage('ready');
  }

  useEffect(() => {
    let stopped = false;
    (async () => {
      try {
        prepared.current = await prepare(books, (index) => !stopped && setDone(index));
        if (stopped) return;
        // On a phone the menu opens at once, while the tap that asked still counts for the browser.
        const active = navigator.userActivation ? navigator.userActivation.isActive : true;
        if (!wide && navigator.share && active) await open();
        else setStage('ready');
      } catch (failure) {
        if (!stopped) {
          setError(failure);
          setStage('error');
        }
      }
    })();
    return () => {
      stopped = true;
    };
  }, []);

  const again = async () => {
    try {
      await open();
    } catch (failure) {
      setError(failure);
      setStage('error');
    }
  };

  if (stage === 'preparing') {
    return html`
      <${Snackbar}>
        <p>${books.length > 1 ? t('share.preparingCount', { done: Math.min(done + 1, books.length), total: books.length }) : t('share.preparing')}</p>
      <//>`;
  }
  if (stage === 'error') {
    return html`<${Snackbar} tone="danger" onClose=${() => onClose(false)}><p>${errorText(error)}</p><//>`;
  }

  const ready = prepared.current;
  const close = () => onClose(used.current);
  if (ready.kind === 'files') {
    return html`
      <${Dialog} title=${t('share.button')} onClose=${close} className="small">
        <p>${t('share.ready')}</p>
        <div class="actions end">
          <button type="button" class="button" onClick=${close}>${t('action.cancel')}</button>
          <button type="button" class="button primary" autofocus onClick=${again}>
            <span class="icon icon-share" aria-hidden="true"></span>${t('share.button')}
          </button>
        </div>
      <//>`;
  }

  const copy = async () => {
    if (await copyText(ready.url, input.current)) {
      used.current = true;
      setCopied(true);
      setTimeout(() => setCopied(false), 2500);
    }
  };
  return html`
    <${Dialog} title=${t('share.button')} onClose=${close} className="share-dialog">
      <p class="share-what">${ready.text}</p>
      <div class="share-link">
        <input ref=${input} type="text" readonly value=${ready.url} aria-label=${t('share.link')} spellcheck="false"
          onFocus=${(event) => event.currentTarget.select()} />
        <button type="button" class=${`button ${navigator.share && !wide ? '' : 'primary'}`} onClick=${copy}>
          <span class=${`icon icon-${copied ? 'check' : 'copy'}`} aria-hidden="true"></span>
          <span role="status">${copied ? t('share.copied') : t('share.copy')}</span>
        </button>
      </div>
      <p class="hint">${t('share.linkHint', { date: formatDate(ready.expiresAt * 1000) })}</p>
      <div class="actions end">
        <button type="button" class="button" onClick=${close}>${t('action.close')}</button>
        ${navigator.share && html`
          <button type="button" class=${`button ${wide ? '' : 'primary'}`} onClick=${again}>
            <span class="icon icon-share" aria-hidden="true"></span>${wide ? t('share.system') : t('share.button')}
          </button>`}
      </div>
    <//>`;
}

/** Settings > Sharing: the account's links, each with what it holds, until when it works, and a way to end it. */
export function SharesSection() {
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [ending, setEnding] = useState(null);

  const load = () => api('shares').then(setData, setError);
  useEffect(() => {
    load();
  }, []);

  const name = (share) => {
    const [first, ...rest] = share.books;
    if (!first) return '';
    return rest.length ? t('shares.more', { title: first.title, count: rest.length }) : first.title;
  };

  return html`
    <section class="settings-section" id="sharing-settings">
      <h2 class="section-title">${t('shares.title')}</h2>
      <p class="muted">${t('shares.intro', { days: data ? data.days : 7 })}</p>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${data && data.shares.length === 0 && html`<p class="shares-none">${t('shares.none')}</p>`}
      ${data && data.shares.length > 0 && html`
        <ul class="shares-list">
          ${data.shares.map((share) => html`
            <li key=${share.id}>
              <span class="icon icon-share" aria-hidden="true"></span>
              <div class="shares-text">
                <strong>${name(share)}</strong>
                <span>${t('shares.until', { created: formatDate(share.createdAt * 1000), date: formatDate(share.expiresAt * 1000) })}</span>
              </div>
              <button type="button" class="button small" onClick=${() => setEnding(share)}>${t('shares.end')}</button>
            </li>`)}
        </ul>`}
      ${ending && html`
        <${ConfirmDialog} title=${t('shares.endTitle')} body=${t('shares.endBody')} confirmLabel=${t('shares.end')}
          onClose=${() => setEnding(null)}
          onConfirm=${async () => {
            await api('shares/delete', { id: ending.id });
            setEnding(null);
            await load();
          }} />`}
    </section>`;
}

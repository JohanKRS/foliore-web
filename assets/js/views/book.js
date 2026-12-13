import { html, useEffect, useId, useLayoutEffect, useRef, useState } from '../lib.js';
import { pageReady, slideTo } from '../transition.js';
import { api, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { coverUrl, descriptionRuns, formatBytes, formatDate, formatDateTime, seriesLabel } from '../format.js';
import { ConfirmDialog, Dialog, Notice, Progress } from './common.js';
import { BackChrome, BottomBar, ChromeButton, Ornament, useWide } from './chrome.js';
import { MetaRow, draftFrom, metadataFrom } from './edit.js';
import { EditDialog } from './edit-books.js';
import { MetadataLookupDialog, applyLookup } from './lookup.js';
import { applyPreview, useAiStatus } from './ai.js';
import { AiCoverDialog } from './ai-covers.js';
import { useOpening } from '../conversations.js';
import { Cover, coverShape, libraryHome } from './library.js';
import { sendToKindle } from '../kindle.js';
import { KindleProgress, KindleResult, kindleFailure } from './kindle.js';
import { ShareFlow } from './share.js';
import { isReread, knownBook, loadDetails, markReading, onBooksChanged, prefetchDetails, rateBooks, readState, rememberDetails, setReadOn } from '../books.js';
import { RatingInput } from './rating.js';
import { ReadMark } from './read-on.js';
import { dialogOpen, nothingFocused, shortcut, typing, usingKeyboard } from '../keys.js';
import { ebookFormat, uploadBook } from '../uploads.js';

/** Goes to a screen of this page (#/...) or to the reader, a page of its own; replace keeps the history as it is. */
function follow(href, replace = false) {
  if (replace) location.replace(href);
  else if (href.startsWith('#')) location.hash = href;
  else location.href = href;
}

function download(url, fileName) {
  const link = document.createElement('a');
  link.href = url;
  link.download = fileName;
  document.body.append(link);
  link.click();
  link.remove();
}

/** TabletInfoRow: a line of the File section. */
function InfoRow({ icon, label, value, tone }) {
  return html`
    <div class="info-row">
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
      <span class="info-label">${label}</span>
      <span class=${`info-value ${tone || ''}`}>${value}</span>
    </div>`;
}

function TechnicalDialog({ book, onClose }) {
  const technical = book.technical || {};
  const warnings = technical.warnings || [];
  const errors = technical.errors || [];
  const rows = [
    [t('book.epubVersion'), technical.epubVersion],
    [t('book.opfPath'), technical.opfPath, 'mono'],
    [t('book.navPath'), technical.navPath, 'mono'],
    [t('book.ncxPath'), technical.ncxPath, 'mono'],
    [t('book.manifestItems'), technical.manifestItemCount],
    [t('book.spineItems'), technical.spineItemCount],
    [t('book.identifiers'), Object.entries(book.identifiers || {}).map(([scheme, value]) => `${scheme}: ${value}`).join('\n'), 'pre'],
    [t('book.source'), book.source],
    [t('book.lastPrepared'), formatDateTime(book.lastPreparedAt)],
    [t('book.lastExported'), formatDateTime(book.lastExportedAt)],
  ].filter(([, value]) => value !== null && value !== undefined && value !== '');
  return html`
    <${Dialog} title=${t('book.technical')} onClose=${onClose}>
      <dl class="details">
        ${rows.map(([label, value, className]) => html`<div class=${`detail ${className || ''}`}><dt>${label}</dt><dd>${value}</dd></div>`)}
      </dl>
      ${errors.length > 0 && html`<${Notice} tone="danger" title=${t('book.errors')}><ul>${errors.map((item) => html`<li>${item}</li>`)}</ul><//>`}
      ${warnings.length > 0 && html`<${Notice} tone="warning" title=${t('book.warnings')}><ul>${warnings.map((item) => html`<li>${item}</li>`)}</ul><//>`}
    <//>`;
}

function OriginalsDialog({ book, onChanged, onClose }) {
  const [deleting, setDeleting] = useState(null);
  const originals = book.originals || [];
  return html`
    <${Dialog} title=${t('book.originals')} onClose=${onClose}>
      <p class="muted">${t('book.originalsBody')}</p>
      ${originals.length === 0 && html`<p class="muted">${t('book.noOriginals')}</p>`}
      <ul class="file-list">
        ${originals.map((original) => html`
          <li key=${original.id}>
            <span class="file-name" title=${original.name}>${original.name}</span>
            <span class="muted small">${original.format} · ${formatBytes(original.size)}</span>
            <span class="file-actions">
              <a class="button small" href=${apiUrl('books/original', { id: book.id, original: original.id })} download=${original.name}>
                <span class="icon icon-download" aria-hidden="true"></span>${t('book.originalSave')}
              </a>
              <button type="button" class="button small danger" onClick=${() => setDeleting(original)}>${t('action.delete')}</button>
            </span>
          </li>`)}
      </ul>
      ${deleting && html`
        <${ConfirmDialog} title=${t('book.originalDeleteTitle')} body=${t('book.originalDeleteBody', { name: deleting.name })}
          confirmLabel=${t('action.delete')} onClose=${() => setDeleting(null)}
          onConfirm=${async () => {
            const result = await api('books/delete-original', { id: book.id, original: deleting.id });
            setDeleting(null);
            onChanged(result.book);
          }} />`}
    <//>`;
}

/**
 * Replaces the book's file with one chosen on this device: the text becomes
 * the new file's, and the cover, the details and where it was left stay
 * (Library\FileReplacer). The file goes up as an import does (uploads.js).
 */
function ReplaceFileDialog({ book, file, onReplaced, onClose }) {
  const [progress, setProgress] = useState(null);
  const [error, setError] = useState(null);
  const working = progress !== null;
  async function replace() {
    setError(null);
    setProgress(0);
    try {
      const result = await uploadBook(file, { replace: book.id, onProgress: (value) => setProgress(value) });
      if (result.status === 'replaced') {
        onReplaced(result.book);
        return;
      }
      setError(result.reason ? { code: `upload.reason.${result.reason}`, details: result } : { code: 'unknown' });
    } catch (failure) {
      setError(failure);
    }
    setProgress(null);
  }
  const reason = error && error.code.startsWith('upload.reason.') ? t(error.code, error.details || {}) : error && errorText(error);
  return html`
    <${Dialog} title=${t('book.replaceFile')} onClose=${working ? () => {} : onClose} className="small replace-file" dismissable=${!working}>
      <ul class="file-list">
        <li>
          <span class="file-name" title=${file.name}>${file.name}</span>
          <span class="muted small">${(ebookFormat(file.name) || '').toUpperCase()} · ${formatBytes(file.size)}</span>
        </li>
      </ul>
      <p>${t('book.replaceBody')}</p>
      ${working && html`<${Progress} value=${progress < 1 ? progress : null} label=${t('book.replacing')} />`}
      ${error && html`<${Notice} tone="danger">${reason}<//>`}
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose} disabled=${working}>${t('action.cancel')}</button>
        <button type="button" class="button primary" onClick=${replace} disabled=${working} autofocus>
          ${working ? t('book.replacing') : t('book.replaceConfirm')}
        </button>
      </div>
    <//>`;
}

/**
 * Clean EPUB: what the book's file has that a reader doesn't need, or that
 * is broken, as the server finds it (books/clean-check), one kind a line,
 * each ticked; the kinds left unticked stay as they are (books/clean's
 * skip). The cleaned file becomes the book's, as a replaced one does.
 */
function CleanFileDialog({ book, onCleaned, onClose }) {
  const [found, setFound] = useState(null);
  const [error, setError] = useState(null);
  const [working, setWorking] = useState(false);
  const [skipped, setSkipped] = useState(() => new Set());
  useEffect(() => {
    let live = true;
    api('books/clean-check', { id: book.id }).then((answer) => live && setFound(answer), (failure) => live && setError(failure));
    return () => { live = false; };
  }, [book.id]);
  async function clean() {
    setError(null);
    setWorking(true);
    try {
      const answer = await api('books/clean', { id: book.id, skip: [...skipped] });
      onCleaned(answer.book);
      return;
    } catch (failure) {
      setError(failure);
    }
    setWorking(false);
  }
  const toggle = (kind, on) => {
    const next = new Set(skipped);
    if (on) next.delete(kind); else next.add(kind);
    setSkipped(next);
  };
  const nothing = found && found.findings.length === 0;
  const chosen = found ? found.findings.filter((item) => !skipped.has(item.kind)).length : 0;
  return html`
    <${Dialog} title=${t('book.cleanFile')} onClose=${working ? () => {} : onClose} className="small clean-file" dismissable=${!working}>
      ${!found && !error && html`<${Progress} value=${null} label=${t('book.cleanChecking')} />`}
      ${nothing && html`<p>${t('book.cleanNothing')}</p>`}
      ${found && !nothing && html`
        <ul class="clean-list">
          ${found.findings.map((item) => html`
            <li key=${item.kind}>
              <label class="check-row">
                <input type="checkbox" checked=${!skipped.has(item.kind)} disabled=${working}
                  onChange=${(event) => toggle(item.kind, event.currentTarget.checked)} />
                <span>${t(`clean.${item.kind}`, { count: item.count })}${item.bytes ? html` <span class="muted">${formatBytes(item.bytes)}</span>` : null}</span>
              </label>
            </li>`)}
        </ul>
        <p class="muted small clean-size">${formatBytes(found.size)} → ${formatBytes(found.cleanedSize)}</p>
        <p>${t('book.replaceBody')}</p>`}
      ${working && html`<${Progress} value=${null} label=${t('book.cleaning')} />`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions end">
        ${nothing || (error && !found) ? html`
          <button type="button" class="button primary" onClick=${onClose} autofocus>${t('action.close')}</button>` : html`
          <button type="button" class="button" onClick=${onClose} disabled=${working}>${t('action.cancel')}</button>
          <button type="button" class="button primary" onClick=${clean} disabled=${!found || working || chosen === 0} autofocus>
            ${working ? t('book.cleaning') : t('book.cleanConfirm')}
          </button>`}
      </div>
    <//>`;
}

/**
 * A book's page: the cover (which opens the reader) and the headline, what
 * the book is about, its metadata, and the file. Edit opens the Edit dialog
 * (edit-books.js), where the details and the cover are changed and saved. On
 * a phone or tablet the bottom bar holds Kindle, Read and Share between
 * Library and the account, and Export is with the file; on a computer Kindle,
 * Share and Export are in the header and Read is the book standing in the
 * middle of the strip at the bottom, as on the phone's bar.
 *
 * From the keyboard, the arrows go to the book before or after this one in
 * the library's order (neighbours: { previous, next }), Esc back to the
 * library and Enter to the reader.
 */
/**
 * A book's page. open, the route of #/book/<id>/cover (each time the link
 * is followed), opens Edit on its covers with the panel for a new one, once
 * the book is here whole.
 */
export function BookView({ id, open = null, neighbours, onChanged, onTrash, banner }) {
  const wide = useWide();
  // The page shows at once what is known (see books.js): the book's details
  // from a moment ago, or its line from the library, marked partial, until
  // the details arrive. The view is keyed by the book, so this runs once per book.
  const [known] = useState(() => knownBook(id));
  const [book, setBook] = useState(known.book);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(null);
  const [notice, setNotice] = useState(null);
  // What the file's own actions did (Replace EPUB), shown with the file, at the page's end where they are.
  const [fileNotice, setFileNotice] = useState(null);
  const [actionError, setActionError] = useState(null);
  const [dialog, setDialog] = useState(null);
  // A conversation about the book's covers or details opened again from the AI's list, once the book is here whole.
  const [pendingConversation, setPendingConversation] = useState(null);
  const [reopened, setReopened] = useState(null);
  const conversationId = reopened?.id ?? null;
  const [kindle, setKindle] = useState(null);
  // The book as it goes to share.js, from the tap on Share until its menu or dialog closes.
  const [sharing, setSharing] = useState(null);
  const ai = useAiStatus();
  const aiReady = Boolean(ai && ai.hasApiKey);
  // The book's own conversations: Edit's (its details and covers), and those of before it, about one or the other.
  useOpening((conversation) => conversation.bookIds[0] === id
    && (conversation.kind === 'covers' || conversation.kind === 'metadata' || (conversation.kind === 'edit' && conversation.bookIds.length === 1)), setPendingConversation);
  useLayoutEffect(() => {
    if (!pendingConversation || !book || book.partial || book.trashedAt) return;
    setReopened(pendingConversation);
    setDialog({ covers: 'covers', edit: 'edit' }[pendingConversation.kind] || 'lookup');
    setPendingConversation(null);
  }, [pendingConversation, book]);
  // The link for a new cover: the address becomes the book's own first, so that the panel and Edit close back to the book.
  const opened = useRef(null);
  useEffect(() => {
    if (!open || open.open !== 'cover' || opened.current === open || !book || book.partial || book.trashedAt) return;
    opened.current = open;
    history.replaceState(history.state, '', `#/book/${encodeURIComponent(id)}`);
    setDialog('edit-cover');
  }, [open, book]);
  const closeAi = () => {
    setDialog(null);
    setReopened(null);
  };
  const ids = useId();

  useLayoutEffect(() => {
    window.scrollTo(0, 0);
  }, [id]);

  const shown = useRef(book);
  shown.current = book;

  useEffect(() => {
    if (known.fresh) return undefined;
    let alive = true;
    loadDetails(id).then((next) => {
      if (!alive) return;
      setBook(next);
    }, (failure) => {
      if (!alive) return;
      // What the page shows from before stays, unless it was only the library's line or the book is gone.
      if (!shown.current || shown.current.partial || failure.code === 'book_not_found') setError(failure);
    });
    return () => { alive = false; };
  }, [id]);

  // Changed away from this page (the conversation about the library): shown as it is now.
  useEffect(() => onBooksChanged((changed) => {
    if (changed.includes(id)) loadDetails(id).then(setBook, () => {});
  }), [id]);

  // Every version of the book from the server is remembered, for the next visit.
  useEffect(() => {
    if (book && !book.partial && book !== known.book) rememberDetails(book);
  }, [book]);

  // The slide from the library waits for the book (see transition.js).
  useLayoutEffect(() => {
    if (book || error) pageReady();
  }, [Boolean(book || error)]);

  useEffect(() => {
    if (book) document.title = `${book.title} · Foliore`;
  }, [book && book.title]);

  // Read by the keys below, which are set up once.
  const keys = useRef({});
  keys.current = { neighbours, canRead: Boolean(book && !book.trashedAt && !error), readHref: `index.php?read=${encodeURIComponent(id)}` };

  useEffect(() => {
    const go = (href, slide = null, replace = false) => {
      if (slide) slideTo(slide);
      follow(href, replace);
    };
    const key = (event) => {
      const now = keys.current;
      // Esc in a box leaves the box; the next Esc goes back.
      if (event.key === 'Escape' && typing(event.target) && !dialogOpen() && !event.defaultPrevented) {
        event.target.blur();
        return;
      }
      if (!shortcut(event)) return;
      if ((event.key === 'ArrowLeft' || event.key === 'ArrowRight') && !event.shiftKey) {
        event.preventDefault();
        const next = event.key === 'ArrowRight';
        const other = next ? now.neighbours?.next : now.neighbours?.previous;
        // Held down, the arrow runs through the books without the slide. Back still goes to the library.
        if (other) go(`#/book/${encodeURIComponent(other)}`, event.repeat ? null : next ? 'next' : 'previous', true);
      } else if (event.key === 'Escape') {
        event.preventDefault();
        go(libraryHome());
      } else if (/^[0-5]$/.test(event.key) && !event.repeat && now.rate && !event.shiftKey) {
        // 1 to 5 give the book that many stars (the same number again takes them away), 0 takes them away.
        event.preventDefault();
        const stars = Number(event.key) || null;
        now.rate(stars === now.rating ? null : stars);
      } else if (event.key === 'Enter' && !event.repeat && nothingFocused(event) && now.canRead) {
        event.preventDefault();
        go(now.readHref);
      }
    };
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [id]);

  // Going through the books from the keyboard, the ones on either side load meanwhile.
  useEffect(() => {
    if (!usingKeyboard() || !neighbours) return;
    if (neighbours.next) prefetchDetails(neighbours.next);
    if (neighbours.previous) prefetchDetails(neighbours.previous);
  }, [neighbours && neighbours.previous, neighbours && neighbours.next]);

  function updated(next, message) {
    setBook(next);
    setActionError(null);
    setNotice(message || null);
    onChanged();
  }

  async function run(name, action) {
    setBusy(name);
    setActionError(null);
    setNotice(null);
    setFileNotice(null);
    try {
      await action();
    } catch (failure) {
      setActionError(failure);
    } finally {
      setBusy(null);
    }
  }

  const downloadEpub = () => run('download', async () => {
    const result = await api('books/export', { id });
    updated(result.book);
    download(result.download, result.fileName);
  });

  /** The details chosen in a conversation from before Edit (a book's AI details, or the catalogues), saved at once. */
  const saveDetails = (next, applied = null) => run('save', async () => {
    const result = await api('books/update', { id: book.id, metadata: metadataFrom(next, book) });
    if (applied) applied();
    updated(result.book, t('edit.saved'));
  });

  /** The phone's share menu, or a link to copy (see share.js). */
  function share() {
    setNotice(null);
    setActionError(null);
    setSharing([{
      id,
      title: book.title,
      authors: book.authors || [],
    }]);
  }

  async function sendKindle() {
    setBusy('kindle');
    setNotice(null);
    setActionError(null);
    setKindle({ progress: { preparing: true, done: 0, total: 1 } });
    let report;
    try {
      report = await sendToKindle([id], (progress) => setKindle({ progress }));
    } catch (failure) {
      report = kindleFailure([id], failure);
    }
    setKindle({ report });
    setBusy(null);
    try {
      setBook(await loadDetails(id));
      onChanged();
    } catch {
      // The page keeps the book as it was; the next visit shows it current.
    }
  }

  /** The book as Edit left it: its details again, with what was saved. */
  async function edited(message) {
    try {
      const next = await loadDetails(id);
      setBook(next);
      setActionError(null);
      setNotice(message || null);
      onChanged();
    } catch (failure) {
      setActionError(failure);
    }
  }

  const replaceInput = useRef(null);
  /** Replace EPUB: the system's file picker first, then the dialog with the file chosen. */
  function chooseReplacement() {
    setNotice(null);
    setFileNotice(null);
    setActionError(null);
    replaceInput.current?.click();
  }

  /** Deleting moves the book to the Trash; the library's snackbar offers Undo. */
  const moveToTrash = () => run('trash', async () => {
    await onTrash([id]);
    location.hash = libraryHome();
  });

  const restore = () => run('restore', async () => {
    await api('books/restore', { ids: [id] });
    const restored = await loadDetails(id);
    setBook(restored);
    await onChanged();
  });

  if (error || !book || (pendingConversation && book.partial && !book.trashedAt)) {
    return html`
      <${BackChrome} title=${t('edit.title')} backHref=${libraryHome()} />
      <section class="page-body">
        ${error
          ? html`<${Notice} tone=${error.code === 'book_not_found' ? 'info' : 'danger'}>
              ${error.code === 'book_not_found' ? t('book.notFound') : errorText(error)}
            <//>`
          : html`<p class="muted">${t('status.loading')}</p>`}
      </section>
      <${BottomBar} active="library" actions=${error ? null : []} />`;
  }

  if (book.trashedAt) {
    return html`
      <${BackChrome} title=${t('edit.title')} backHref=${libraryHome()} />
      <section class="page-body">
        ${actionError && html`<${Notice} tone="danger">${errorText(actionError)}<//>`}
        <${Notice} tone="info" title=${book.title}>
          <p>${t('trash.bookInTrash')}</p>
          <div class="actions">
            <button type="button" class="button primary" disabled=${busy !== null} onClick=${restore}>
              <span class="icon icon-restore-from-trash" aria-hidden="true"></span>${t('trash.restore')}
            </button>
            <a class="button" href="#/trash">${t('trash.open')}</a>
          </div>
        <//>
      </section>
      <${BottomBar} active="library" />`;
  }

  // The details as shown. Until they arrive the page shows the library's values and Edit waits.
  const draft = draftFrom(book);
  const partial = Boolean(book.partial);
  // The props every row takes: its value as text.
  const row = (name) => ({ id: `${ids}-${name}`, value: draft[name] });

  const firstAuthor = draft.authors.split(',').map((name) => name.trim()).find(Boolean);
  const seriesIndex = Number(draft.seriesIndex.trim().replace(',', '.'));
  const series = seriesLabel({ seriesName: draft.seriesName, seriesIndex: draft.seriesIndex.trim() !== '' && Number.isFinite(seriesIndex) ? seriesIndex : null });
  const coverSrc = coverUrl(book.id, book.coverFull, true) || coverUrl(book.id, book.cover);
  const working = busy !== null || Boolean(sharing) || partial;
  // Italics and bold of the description stay; everything else of its HTML shows as text.
  const description = descriptionRuns(draft.description).map((run) => {
    const text = run.em ? html`<em>${run.text}</em>` : run.text;
    return run.strong ? html`<strong>${text}</strong>` : text;
  });
  // Read, abandoned or not, by hand: not read, its progress and its place go, and it opens from the start;
  // abandoned, it keeps them.
  const state = readState(book);
  const finished = state === 'read';
  const markAs = (status) => run('finished', async () => {
    const reading = await markReading([book.id], status);
    updated({ ...book, reading: reading[book.id] || null });
  });
  // When the reading ended: the day the person gives, or no known date.
  const changeReadOn = (readOn) => run('readOn', async () => {
    const reading = await setReadOn(book.id, readOn);
    updated({ ...book, reading });
  });
  // The rating shows at once; it goes back if the server refuses it.
  async function rate(rating) {
    const before = book.rating ?? null;
    setBook((current) => ({ ...current, rating }));
    setActionError(null);
    try {
      await rateBooks([book.id], rating);
      onChanged();
    } catch (failure) {
      setBook((current) => ({ ...current, rating: before }));
      setActionError(failure);
    }
  }
  keys.current.rate = rate;
  keys.current.rating = book.rating ?? null;
  // A book abandoned goes on from where it was left, if it was opened here.
  const resumable = book.reading?.fraction != null
    && (state === 'abandoned' ? book.reading.lastReadAt > 0 : !finished || isReread(book));
  // A book read to its end, and not opened again since, is read again from its start.
  const again = finished && !resumable;
  // Start reading, Continue reading or Read again in the strip at the bottom on a computer; in the bar of a phone,
  // where five labels share the width, one or two words: Start, Continue (as on the library's bar) or Read again.
  const way = resumable ? 'continue' : again ? 'again' : 'start';
  const readKey = { start: 'nav.startReading', continue: 'nav.continueReading', again: 'nav.readAgain' }[way];
  const barReadKey = { start: 'book.startReading', continue: 'book.continueReading', again: 'book.readAgain' }[way];
  const readHref = `index.php?read=${encodeURIComponent(book.id)}${again ? '&start=1' : ''}`;
  keys.current.readHref = readHref;
  const exportLabel = busy === 'download' ? t('book.preparing') : t('book.export');
  // A book read, or abandoned, shows no progress around its cover, as in the library.
  const progress = finished && !isReread(book) || state === 'abandoned' ? null : book.reading?.fraction ?? null;

  // The bottom bar, between Library and the account: Kindle, Read and Share.
  const barActions = [
    { icon: 'mail', label: t('kindle.button'), onClick: sendKindle, disabled: working },
    { icon: 'read', label: t(barReadKey), href: readHref, primary: true, cover: coverUrl(book.id, book.cover), progress },
    { icon: 'share', label: t('share.button'), onClick: share, disabled: working },
  ];
  // On a computer the book stands in the middle of the strip at the bottom, where the book being read is on the other screens.
  const stripBook = {
    id: book.id, title: book.title, cover: coverUrl(book.id, book.cover), shape: coverShape(book.cover), fraction: progress, href: readHref,
    label: readKey,
  };

  // On a computer the rest are icons after Library: read or not, then sending it out, from Kindle to the file itself.
  // Read, wherever it stands: a book read opens its day there, one abandoned its other marks.
  const readMark = {
    state, value: book.reading?.readOn ?? null, leftOn: book.reading?.lastReadAt || null, disabled: working, onMark: markAs, onChange: changeReadOn,
  };
  const headerActions = html`
    <${ReadMark} variant="header" ...${readMark} />
    <${ChromeButton} icon="mail" label=${t('kindle.button')} disabled=${working} onClick=${sendKindle} />
    <${ChromeButton} icon="share" label=${t('share.button')} disabled=${working} onClick=${share} />
    <${ChromeButton} icon="download" label=${exportLabel} disabled=${working} onClick=${downloadEpub} />`;

  return html`
    <${BackChrome} title=${t('edit.title')} backHref=${libraryHome()} actions=${wide ? headerActions : null} />
    <div class="book-page">
      <div class="book-side">
        <a class="book-cover" href=${readHref} aria-label=${t('book.openReader', { title: book.title })}>
          <${Cover} title=${book.title} authors=${book.authors} src=${coverSrc}
            toneKey=${book.id} large=${true} alt=${t('book.coverOf', { title: book.title })} />
        </a>
        <div class=${wide ? 'book-headline' : 'book-headline-row'} style=${wide ? undefined : { '--rows': series ? 4 : 3 }}>
          <div class=${wide ? undefined : 'book-headline'}>
            <h2 class="headline-title">${draft.title.trim() || book.title}</h2>
            <p class="headline-author">${firstAuthor || t('book.unknownAuthor')}</p>
            ${series && html`
              <p class="headline-series">
                <span class="icon icon-bookmark" aria-label=${t('edit.field.series')}></span><span>${series}</span>
              </p>`}
            <${RatingInput} className="headline-rating" value=${book.rating ?? null} onChange=${rate} />
            ${wide && state !== 'unread' && html`<${ReadMark} variant="line" ...${readMark} />`}
          </div>
          ${!wide && html`<${ReadMark} variant="toggle" ...${readMark} />`}
        </div>
      </div>

      <div class="book-main">
        ${banner}
        ${notice && html`<${Notice} tone="success">${notice}<//>`}
        ${actionError && html`<${Notice} tone="danger">${errorText(actionError)}<//>`}
        ${book.status === 'NEEDS_REVIEW' && !book.coverFull && html`<${Notice} tone="warning">${t('book.needsCover')}<//>`}
        ${book.technicalStatus && html`<${Notice} tone="danger" title=${t('book.errors')}>${book.technicalStatus}<//>`}

        <section class="book-section about">
          <${Ornament} />
          <div class="section-head">
            <h2 class="section-heading accent">${t('book.about')}</h2>
            <button type="button" class="chrome-button accent" aria-label=${t('book.editDescription')} title=${t('book.editDescription')}
              disabled=${partial} onClick=${() => setDialog('edit')}>
              <span class="icon icon-edit" aria-hidden="true"></span>
            </button>
          </div>
          ${partial
            ? html`<p class="description muted">${t('status.loading')}</p>`
            : description.length
              ? html`<p class="description">${description}</p>`
              : html`<p class="description muted">${t('book.noDescription')}</p>`}
        </section>

        <section class="book-section metadata">
          <div class="section-head">
            <h2 class="section-heading">${t('book.metadata')}</h2>
            <button type="button" class="edit-toggle" disabled=${partial} onClick=${() => setDialog('edit')}>
              <span class="icon icon-edit" aria-hidden="true"></span>${t('action.edit')}
            </button>
          </div>
          <${Ornament} />
          <div class="meta-rows reading">
            <${MetaRow} ...${row('title')} icon="read" label=${t('edit.field.title')} />
            <${MetaRow} ...${row('subtitle')} icon="short-text" label=${t('edit.field.subtitle')} />
            <${MetaRow} ...${row('authors')} icon="person" label=${t('edit.field.authors')} />
            <${MetaRow} ...${row('sortAuthor')} icon="sort" label=${t('edit.field.sortAuthor')} />
            <${MetaRow} ...${row('seriesName')} icon="bookmark" label=${t('edit.field.series')} />
            <${MetaRow} ...${row('seriesIndex')} icon="numbers" label=${t('edit.field.seriesIndex')} />
            <${MetaRow} ...${row('language')} icon="language" label=${t('edit.field.language')} />
            <${MetaRow} ...${row('publisher')} icon="business" label=${t('edit.field.publisher')} />
            <${MetaRow} ...${row('publishedDate')} icon="calendar" label=${t('edit.field.publishedDate')} />
            <${MetaRow} ...${row('tags')} icon="tag" label=${t('edit.field.tags')} />
            <${MetaRow} ...${row('isbn')} icon="description" label=${t('edit.field.isbn')} />
          </div>
        </section>

        <section class="book-section file-info">
          <h2 class="section-heading">${t('book.fileSection')}</h2>
          <${Ornament} />
          <div class="info-rows">
            <${InfoRow} icon="description" label=${t('book.revision')} value=${`${book.revision} · ${formatDateTime(book.updatedAt)}`} />
            <${InfoRow} icon="folder" label=${t('book.fileSize')} value=${partial ? '…' : formatBytes(book.fileSizeBytes)} />
            <${InfoRow} icon="calendar" label=${t('book.importedAt')} value=${formatDate(book.importedAt)} />
          </div>
          ${!wide && html`
            <div class="actions">
              <button type="button" class="button" disabled=${working} onClick=${downloadEpub}>
                <span class="icon icon-download" aria-hidden="true"></span>${exportLabel}
              </button>
            </div>`}
          ${!partial && html`<p class="hint">${t('book.downloadHint', { name: book.exportFileName })}</p>`}
          ${fileNotice && html`<${Notice} tone="success">${fileNotice}<//>`}
        </section>

        <p class="book-footer">
          <button type="button" class="footer-link" disabled=${partial} onClick=${() => setDialog('originals')}>${t('book.originals')}</button>
          <button type="button" class="footer-link" disabled=${partial || working} onClick=${() => { setNotice(null); setFileNotice(null); setActionError(null); setDialog({ kind: 'clean' }); }}>${t('book.cleanFile')}</button>
          <button type="button" class="footer-link" disabled=${partial || working} onClick=${chooseReplacement}>${t('book.replaceFile')}</button>
          <button type="button" class="footer-link" disabled=${partial} onClick=${() => setDialog('technical')}>${t('book.technical')}</button>
          <button type="button" class="footer-link danger" disabled=${working} onClick=${moveToTrash}>${t('book.moveToTrash')}</button>
        </p>
      </div>
    </div>
    ${kindle && kindle.progress && html`<${KindleProgress} progress=${kindle.progress} />`}
    ${kindle && kindle.report && html`<${KindleResult} report=${kindle.report} onClose=${() => setKindle(null)} />`}
    ${sharing && html`<${ShareFlow} books=${sharing} onClose=${() => setSharing(null)} />`}
    <${BottomBar} active="library" actions=${barActions} book=${stripBook} />

    ${dialog === 'lookup' && html`
      <${MetadataLookupDialog} bookId=${book.id} draft=${metadataFrom(draft, book)} aiReady=${aiReady || conversationId !== null}
        conversationId=${conversationId} onClose=${closeAi}
        onCoverChanged=${(next) => updated(next, t('book.coverUpdated'))}
        onApply=${(metadata, chosen) => saveDetails(applyLookup(draft, metadata, chosen))}
        onApplyPreview=${(preview, saved) => saveDetails(applyPreview(draft, preview), saved)} />`}
    ${dialog === 'covers' && html`
      <${AiCoverDialog} bookId=${book.id} draft=${metadataFrom(draft, book)} coverSrc=${coverSrc} conversationId=${conversationId} onClose=${closeAi}
        onUsed=${(next) => updated(next, t('book.coverUpdated'))} />`}
    ${(dialog === 'edit' || dialog === 'edit-cover') && html`
      <${EditDialog} key=${conversationId} books=${[book]} aiReady=${aiReady || conversationId !== null} coversReady=${!ai || ai.canDraw}
        reopened=${reopened} startAdding=${dialog === 'edit-cover'}
        onSaved=${() => { closeAi(); edited(t('edit.saved')); }}
        onChanged=${(next) => updated(next, t('book.coverUpdated'))}
        onClose=${(changed) => { closeAi(); if (changed) edited(); }}
        onLeave=${(href) => { closeAi(); follow(href); }} />`}
    ${dialog === 'originals' && html`
      <${OriginalsDialog} book=${book} onClose=${() => setDialog(null)} onChanged=${(next) => (next ? updated(next) : onChanged())} />`}
    ${dialog === 'technical' && html`<${TechnicalDialog} book=${book} onClose=${() => setDialog(null)} />`}
    ${dialog && dialog.kind === 'replace' && html`
      <${ReplaceFileDialog} book=${book} file=${dialog.file} onClose=${() => setDialog(null)}
        onReplaced=${(next) => { setDialog(null); updated(next); setFileNotice(t('book.replaced')); }} />`}
    ${dialog && dialog.kind === 'clean' && html`
      <${CleanFileDialog} book=${book} onClose=${() => setDialog(null)}
        onCleaned=${(next) => { setDialog(null); updated(next); setFileNotice(t('book.cleaned')); }} />`}
    <input ref=${replaceInput} type="file" hidden accept=".epub,.mobi,.azw3,application/epub+zip"
      onChange=${(event) => {
        const [file] = event.target.files || [];
        event.target.value = '';
        if (file) setDialog({ kind: 'replace', file });
      }} />`;
}

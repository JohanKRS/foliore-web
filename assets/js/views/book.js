import { html, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from '../lib.js';
import { pageReady, slideTo } from '../transition.js';
import { api, apiBinary, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { coverUrl, descriptionRuns, displayDescription, formatBytes, formatDate, formatDateTime, seriesLabel } from '../format.js';
import { ConfirmDialog, Dialog, Notice } from './common.js';
import { BackChrome, BottomBar, ChromeButton, ChromeTextButton, Ornament, useWide } from './chrome.js';
import { LanguageList, draftFrom, fieldOf, metadataFrom } from './edit.js';
import { MetadataLookupDialog, applyLookup } from './lookup.js';
import { applyPreview, useAiStatus } from './ai.js';
import { AiCoverDialog } from './ai-covers.js';
import { useOpening } from '../conversations.js';
import { Cover } from './library.js';
import { sendToKindle } from '../kindle.js';
import { KindleProgress, KindleResult, kindleFailure } from './kindle.js';
import { ShareFlow } from './share.js';
import { isFinished, isReread, knownBook, loadDetails, markFinished, opensEditing, prefetchDetails, rememberDetails } from '../books.js';
import { dialogOpen, nothingFocused, shortcut, typing, usingKeyboard } from '../keys.js';

// Covers go up as JPEG no larger than the server keeps (2560 × 3840,
// CoverImage), so a photo from a phone fits any host's upload limit.
const COVER_WIDTH = 2560;
const COVER_HEIGHT = 3840;

async function coverForUpload(file) {
  let bitmap;
  try {
    bitmap = await createImageBitmap(file);
  } catch {
    // A format this browser cannot draw: the server decides.
    return file;
  }
  const canvas = document.createElement('canvas');
  try {
    const scale = Math.min(1, COVER_WIDTH / bitmap.width, COVER_HEIGHT / bitmap.height);
    if (scale === 1 && file.type === 'image/jpeg' && file.size <= 4 * 1024 * 1024) {
      return file;
    }
    canvas.width = Math.max(1, Math.round(bitmap.width * scale));
    canvas.height = Math.max(1, Math.round(bitmap.height * scale));
    const context = canvas.getContext('2d');
    if (!context) return file;
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    return await new Promise((resolve) => canvas.toBlob((blob) => resolve(blob || file), 'image/jpeg', 0.92));
  } finally {
    bitmap.close();
    canvas.width = 0;
    canvas.height = 0;
  }
}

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

/**
 * TabletMetadataField: the field's icon and name on the left, then its value
 * as text, or the box to change it while the metadata is being edited.
 */
function MetaRow({ id, icon, label, error, editing, value, children }) {
  const shown = (value || '').trim();
  if (!editing) {
    return html`
      <div class="meta-row reading">
        <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
        <span class="meta-label">${label}</span>
        <span class=${`meta-value ${shown ? '' : 'blank'}`}>${shown || '—'}</span>
      </div>`;
  }
  return html`
    <div class=${`meta-row ${error ? 'invalid' : ''}`}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
      <label for=${id}>${label}</label>
      <div class="meta-input">
        ${children}
        ${error && html`<p class="hint error-text">${error}</p>`}
      </div>
    </div>`;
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

/** DescriptionEditorDialog: the description is long, so it is edited on its own. */
function DescriptionDialog({ value, onApply, onClose }) {
  // Edited as the text it shows, as in the app; unchanged, it keeps its HTML (italics and bold).
  const [text, setText] = useState(() => displayDescription(value));
  const id = useId();
  return html`
    <${Dialog} title=${t('book.editDescription')} onClose=${onClose} className="wide">
      <div class="field">
        <label for=${id} class="visually-hidden">${t('edit.field.description')}</label>
        <textarea id=${id} rows="14" value=${text} autofocus onInput=${(event) => setText(event.currentTarget.value)}></textarea>
      </div>
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose}>${t('action.cancel')}</button>
        <button type="button" class="button primary" onClick=${() => { onApply(text === displayDescription(value) ? value : text); onClose(); }}>
          ${t('action.apply')}
        </button>
      </div>
    <//>`;
}

/** The details that just arrived, keeping what was typed into the fields meanwhile. */
function keepEdits(current, before, after) {
  const next = { ...after };
  for (const key of Object.keys(current)) {
    if (JSON.stringify(current[key]) !== JSON.stringify(before[key])) next[key] = current[key];
  }
  return next;
}

/** The unsaved-changes question the app asks before leaving a book. */
function LeaveDialog({ saving, onSave, onDiscard, onClose }) {
  return html`
    <${Dialog} title=${t('book.unsavedTitle')} onClose=${saving ? () => {} : onClose} className="small">
      <p>${t('book.unsavedBody')}</p>
      <div class="actions end">
        <button type="button" class="button" disabled=${saving} onClick=${onDiscard}>${t('book.discard')}</button>
        <button type="button" class="button primary" disabled=${saving} onClick=${onSave} autofocus>
          ${saving ? t('status.saving') : t('action.save')}
        </button>
      </div>
    <//>`;
}

/**
 * A book's page, as the app's "Edit book" screen: the cover (which opens the
 * reader) and the headline, what the book is about, its metadata in place,
 * and the file. On a phone or tablet the bottom bar holds Kindle, Read (Save
 * while there are changes) and Share between Library and the account, and
 * Export is with the file; on a computer they are all in the header.
 *
 * From the keyboard, the arrows go to the book before or after this one in
 * the library's order (neighbours: { previous, next }), Esc back to the
 * library, Enter to the reader, and Ctrl+S saves.
 */
export function BookView({ id, neighbours, onChanged, onTrash, banner }) {
  const wide = useWide();
  // The page shows at once what is known (see books.js): the book's details
  // from a moment ago, or its line from the library, marked partial, until
  // the details arrive. The view is keyed by the book, so this runs once per book.
  const [known] = useState(() => knownBook(id));
  const [book, setBook] = useState(known.book);
  const [draft, setDraft] = useState(() => (known.book ? draftFrom(known.book) : null));
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(null);
  const [notice, setNotice] = useState(null);
  const [actionError, setActionError] = useState(null);
  const [saveError, setSaveError] = useState(null);
  const [dialog, setDialog] = useState(null);
  // A conversation about the book's covers or details opened again from the AI's list, once the book is here whole.
  const [reopen, setReopen] = useState(null);
  const [conversationId, setConversationId] = useState(null);
  const [leaving, setLeaving] = useState(null);
  const [kindle, setKindle] = useState(null);
  // The book as it goes to share.js, from the tap on Share until its menu or dialog closes.
  const [sharing, setSharing] = useState(null);
  // The metadata shows as text; Edit opens the boxes, and saving closes them again. Edit in the library on this book alone opens them.
  const [editing, setEditing] = useState(() => opensEditing(id));
  const editingFirst = useRef(editing);
  const ai = useAiStatus();
  const aiReady = Boolean(ai && ai.hasApiKey);
  useOpening((conversation) => (conversation.kind === 'covers' || conversation.kind === 'metadata') && conversation.bookIds[0] === id, setReopen);
  useEffect(() => {
    if (!reopen || !book || book.partial || book.trashedAt) return;
    setConversationId(reopen.id);
    setDialog(reopen.kind === 'covers' ? 'covers' : 'lookup');
    setReopen(null);
  }, [reopen, book]);
  const closeAi = () => {
    setDialog(null);
    setConversationId(null);
  };
  const coverInput = useRef(null);
  // A preview of the AI applied to the boxes: once the book is saved with it, its conversation keeps that it was applied.
  const appliedPreview = useRef(null);
  const ids = useId();
  const fieldId = (name) => `${ids}-${name}`;
  const formId = `${ids}-form`;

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
      const before = shown.current;
      setBook(next);
      setDraft((current) => (current && before ? keepEdits(current, draftFrom(before), draftFrom(next)) : draftFrom(next)));
    }, (failure) => {
      if (!alive) return;
      // What the page shows from before stays, unless it was only the library's line or the book is gone.
      if (!shown.current || shown.current.partial || failure.code === 'book_not_found') setError(failure);
    });
    return () => { alive = false; };
  }, [id]);

  // Every version of the book from the server is remembered, for the next visit.
  useEffect(() => {
    if (book && !book.partial && book !== known.book) rememberDetails(book);
  }, [book]);

  // The slide from the library waits for the book (see transition.js).
  useLayoutEffect(() => {
    if (book || error) pageReady();
  }, [Boolean(book || error)]);

  // Opened to edit on a phone or tablet, the boxes under the cover come in sight once the cover has its size.
  useEffect(() => {
    if (!book || book.partial || !editingFirst.current) return undefined;
    editingFirst.current = false;
    if (wide) return undefined;
    const show = () => document.getElementById(formId)?.scrollIntoView({ block: 'start' });
    const image = document.querySelector('.book-cover img');
    if (!image || image.complete) {
      show();
      return undefined;
    }
    image.addEventListener('load', show, { once: true });
    image.addEventListener('error', show, { once: true });
    return () => {
      image.removeEventListener('load', show);
      image.removeEventListener('error', show);
    };
  }, [book]);

  useEffect(() => {
    if (book) document.title = `${book.title} · Foliore`;
  }, [book && book.title]);

  const savedDraftJson = useMemo(() => (book ? JSON.stringify(draftFrom(book)) : null), [book]);
  const dirty = Boolean(savedDraftJson && draft && JSON.stringify(draft) !== savedDraftJson);
  // Set once the unsaved-changes question was answered: the reader then opens without the browser asking again.
  const answered = useRef(false);

  useEffect(() => {
    if (!dirty) return undefined;
    const warn = (event) => {
      if (answered.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  /** Moving to another screen: a book with unsaved changes asks first. */
  function leave(href) {
    if (!dirty) return false;
    setLeaving(href);
    return true;
  }

  // Read by the keys below, which are set up once.
  const keys = useRef({});
  keys.current = { dirty, busy, neighbours, canRead: Boolean(book && !book.trashedAt && !error), leave, save };

  useEffect(() => {
    const go = (href, slide = null, replace = false) => {
      if (keys.current.leave(href)) return;
      if (slide) slideTo(slide);
      follow(href, replace);
    };
    const key = (event) => {
      const now = keys.current;
      // Ctrl+S (Cmd+S) saves the changes, also while typing in a box; never the browser's "Save page".
      if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 's') {
        if (dialogOpen()) return;
        event.preventDefault();
        if (now.dirty && now.busy === null) now.save();
        return;
      }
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
        go('#/library');
      } else if (event.key === 'Enter' && !event.repeat && nothingFocused(event) && now.canRead) {
        event.preventDefault();
        go(`index.php?read=${encodeURIComponent(id)}`);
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
    try {
      await action();
    } catch (failure) {
      setActionError(failure);
    } finally {
      setBusy(null);
    }
  }

  async function save(event) {
    if (event) event.preventDefault();
    if (draft.title.trim() === '') {
      setSaveError({ code: 'title_required' });
      setEditing(true);
      return false;
    }
    setBusy('save');
    setSaveError(null);
    setNotice(null);
    try {
      const result = await api('books/update', { id: book.id, metadata: metadataFrom(draft, book) });
      const applied = appliedPreview.current;
      appliedPreview.current = null;
      if (applied) applied();
      setBook(result.book);
      setDraft(draftFrom(result.book));
      setEditing(false);
      setNotice(t('edit.saved'));
      onChanged();
      return true;
    } catch (failure) {
      setSaveError(failure);
      // A field the server refused opens the boxes, to show the error under it.
      if (fieldOf(failure)) setEditing(true);
      return false;
    } finally {
      setBusy(null);
    }
  }

  // Export, Share and Kindle take the book as it is on the screen, as in the app: unsaved changes are saved first.
  const downloadEpub = async () => {
    if (dirty && !(await save())) return;
    await run('download', async () => {
      const result = await api('books/export', { id });
      updated(result.book);
      download(result.download, result.fileName);
    });
  };

  /** The phone's share menu, or a link to copy (see share.js). */
  async function share() {
    if (dirty && !(await save())) return;
    setNotice(null);
    setActionError(null);
    setSharing([{
      id,
      title: draft.title.trim() || book.title,
      authors: draft.authors.split(',').map((name) => name.trim()).filter(Boolean),
    }]);
  }

  async function sendKindle() {
    if (dirty && !(await save())) return;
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

  const replaceCover = (file) => run('cover', async () => {
    const result = await apiBinary('books/cover', { id }, await coverForUpload(file));
    updated(result.book, t('book.coverUpdated'));
  });

  // Every cover the book has had or could have, the EPUB's own among them: on a page of its own.
  const coverHistory = (event) => {
    if (leave(event.currentTarget.getAttribute('href'))) event.preventDefault();
  };

  const back = (event) => {
    if (leave('#/library')) event.preventDefault();
  };

  /** Deleting moves the book to the Trash (unsaved changes are dropped); the library's snackbar offers Undo. */
  const moveToTrash = () => run('trash', async () => {
    await onTrash([id]);
    setDraft(draftFrom(book));
    location.hash = '#/library';
  });

  const restore = () => run('restore', async () => {
    await api('books/restore', { ids: [id] });
    const restored = await loadDetails(id);
    setBook(restored);
    setDraft(draftFrom(restored));
    await onChanged();
  });

  if (error || !book) {
    return html`
      <${BackChrome} title=${t('edit.title')} />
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
      <${BackChrome} title=${t('edit.title')} />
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

  const set = (name) => (event) => {
    const value = event.currentTarget.value;
    setDraft((current) => ({ ...current, [name]: value }));
  };
  // Until the details arrive the fields show the library's values and cannot change yet.
  const partial = Boolean(book.partial);
  const bind = (name) => ({ id: fieldId(name), value: draft[name], onInput: set(name), readOnly: partial });
  // The props every row takes: its value as text, or its box while editing.
  const row = (name) => ({ id: fieldId(name), editing, value: draft[name], error: fieldError(name) });
  const errorField = fieldOf(saveError);
  const fieldError = (name) => (errorField === name ? errorText(saveError) : null);

  const readHref = `index.php?read=${encodeURIComponent(book.id)}`;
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
  // Read or not, by hand: not read, its progress and its place go, and it opens from the start.
  const finished = isFinished(book);
  const toggleFinished = () => run('finished', async () => {
    const reading = await markFinished([book.id], !finished);
    updated({ ...book, reading: reading[book.id] || null });
  });
  const finishedLabel = t(finished ? 'book.markUnread' : 'book.markRead');
  const readLabel = t(book.reading?.fraction != null && (!finished || isReread(book)) ? 'book.continueReading' : 'reader.read');
  const saveLabel = busy === 'save' ? t('status.saving') : t('action.save');
  const exportLabel = busy === 'download' ? t('book.preparing') : t('book.export');

  // The bottom bar, between Library and the account: Kindle, Read (Save while there are changes) and Share.
  const barActions = [
    { icon: 'mail', label: t('kindle.button'), onClick: sendKindle, disabled: working },
    dirty
      ? { icon: 'save', label: t('action.save'), form: formId, primary: true, disabled: working }
      : {
        icon: 'read', label: readLabel, href: readHref, primary: true, cover: coverUrl(book.id, book.cover),
        // A book read shows no progress around its cover, as in the library.
        progress: finished && !isReread(book) ? null : book.reading?.fraction ?? null,
      },
    { icon: 'share', label: t('share.button'), onClick: share, disabled: working },
  ];

  // On a computer Read (or Save) stands in the middle of the header, where the library's search is, and the rest
  // are icons after Library: Read or not, then sending it out, from Kindle to the file itself.
  const headerRead = dirty
    ? html`<${ChromeTextButton} icon="save" label=${saveLabel} form=${formId} disabled=${working} pill />`
    : html`<${ChromeTextButton} icon="read" label=${readLabel} href=${readHref} pill />`;
  const headerActions = html`
    <${ChromeButton} icon=${finished ? 'done' : 'done-outline'} label=${finishedLabel} pressed=${finished}
      disabled=${working} onClick=${toggleFinished} />
    <${ChromeButton} icon="mail" label=${t('kindle.button')} disabled=${working} onClick=${sendKindle} />
    <${ChromeButton} icon="share" label=${t('share.button')} disabled=${working} onClick=${share} />
    <${ChromeButton} icon="download" label=${exportLabel} disabled=${working} onClick=${downloadEpub} />`;

  return html`
    <${BackChrome} title=${t('edit.title')} onBack=${back} actions=${wide ? headerActions : null} lead=${wide ? headerRead : null}
      onLeave=${leave} />
    <div class="book-page">
      <div class="book-side">
        <a class="book-cover" href=${readHref} aria-label=${t('book.openReader', { title: book.title })}>
          <${Cover} title=${book.title} authors=${book.authors} src=${coverSrc}
            toneKey=${book.id} large=${true} alt=${t('book.coverOf', { title: book.title })} />
        </a>
        <div class=${wide ? 'book-headline' : 'book-headline-row'}>
          <div class=${wide ? undefined : 'book-headline'}>
            <h2 class="headline-title">${draft.title.trim() || book.title}</h2>
            <p class="headline-author">${firstAuthor || t('book.unknownAuthor')}</p>
            ${series && html`
              <p class="headline-series">
                <span class="icon icon-bookmark" aria-label=${t('edit.field.series')}></span><span>${series}</span>
              </p>`}
          </div>
          ${!wide && html`
            <button type="button" class="done-toggle" aria-pressed=${finished} title=${finishedLabel}
              disabled=${working} onClick=${toggleFinished}>
              <span class=${`icon icon-${finished ? 'done' : 'done-outline'}`} aria-hidden="true"></span>${t('book.finished')}
            </button>`}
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
              disabled=${partial} onClick=${() => setDialog('description')}>
              <span class="icon icon-edit" aria-hidden="true"></span>
            </button>
          </div>
          ${partial
            ? html`<p class="description muted">${t('status.loading')}</p>`
            : description.length
              ? html`<p class="description">${description}</p>`
              : html`<p class="description muted">${t('book.noDescription')}</p>`}
        </section>

        <form id=${formId} class="book-section metadata" onSubmit=${save} novalidate>
          <div class="section-head">
            <h2 class="section-heading">${t('book.metadata')}</h2>
            <button type="button" class="edit-toggle" aria-pressed=${editing} disabled=${partial}
              onClick=${() => setEditing((value) => !value)}>
              <span class=${`icon icon-${editing ? 'check' : 'edit'}`} aria-hidden="true"></span>${editing ? t('action.done') : t('action.edit')}
            </button>
          </div>
          <${Ornament} />
          ${editing && html`
            <button type="button" class="button lookup" disabled=${working || draft.title.trim() === ''} onClick=${() => setDialog('lookup')}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('lookup.button')}
            </button>`}
          ${editing && html`<div class="cover-actions">
            <input ref=${coverInput} type="file" accept="image/*" class="visually-hidden" tabindex="-1" aria-hidden="true"
              onChange=${(event) => { const file = event.currentTarget.files[0]; event.currentTarget.value = ''; if (file) replaceCover(file); }} />
            <button type="button" class="button" disabled=${working} onClick=${() => coverInput.current?.click()}>
              <span class="icon icon-image" aria-hidden="true"></span>${busy === 'cover' ? t('status.saving') : t('book.replaceCover')}
            </button>
            ${aiReady && html`
              <button type="button" class="button" disabled=${working || draft.title.trim() === ''} onClick=${() => setDialog('covers')}>
                <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.coverButton')}
              </button>`}
            <a class="button quiet" href=${`#/covers/${encodeURIComponent(id)}`} onClick=${coverHistory} title=${t('book.coverHistoryHint')}>
              <span class="icon icon-image" aria-hidden="true"></span>${t('book.coverHistory')}
            </a>
          </div>`}
          <div class=${`meta-rows ${editing ? 'editing' : 'reading'}`}>
            <${MetaRow} ...${row('title')} icon="read" label=${t('edit.field.title')}>
              <input ...${bind('title')} required maxlength="1000" />
            <//>
            <${MetaRow} ...${row('subtitle')} icon="short-text" label=${t('edit.field.subtitle')}>
              <input ...${bind('subtitle')} maxlength="1000" />
            <//>
            <${MetaRow} ...${row('authors')} icon="person" label=${t('edit.field.authors')}>
              <input ...${bind('authors')} title=${t('edit.authorsHint')} />
            <//>
            <${MetaRow} ...${row('sortAuthor')} icon="sort" label=${t('edit.field.sortAuthor')}>
              <input ...${bind('sortAuthor')} maxlength="1000" placeholder=${firstAuthor || ''} title=${t('edit.sortAuthorHint')} />
            <//>
            <${MetaRow} ...${row('seriesName')} icon="bookmark" label=${t('edit.field.series')}>
              <input ...${bind('seriesName')} maxlength="1000" />
            <//>
            <${MetaRow} ...${row('seriesIndex')} icon="numbers" label=${t('edit.field.seriesIndex')}>
              <input ...${bind('seriesIndex')} inputmode="decimal" maxlength="16" />
            <//>
            <${MetaRow} ...${row('language')} icon="language" label=${t('edit.field.language')}>
              <input ...${bind('language')} list=${fieldId('languages')} autocomplete="off" title=${t('edit.languageHint')} />
              <${LanguageList} id=${fieldId('languages')} />
            <//>
            <${MetaRow} ...${row('publisher')} icon="business" label=${t('edit.field.publisher')}>
              <input ...${bind('publisher')} maxlength="1000" />
            <//>
            <${MetaRow} ...${row('publishedDate')} icon="calendar" label=${t('edit.field.publishedDate')}>
              <input ...${bind('publishedDate')} maxlength="64" placeholder="1899-03-01" title=${t('edit.publishedDateHint')} />
            <//>
            <${MetaRow} ...${row('tags')} icon="tag" label=${t('edit.field.tags')}>
              <input ...${bind('tags')} title=${t('edit.tagsHint')} />
            <//>
            <${MetaRow} ...${row('isbn')} icon="description" label=${t('edit.field.isbn')}>
              <input ...${bind('isbn')} inputmode="numeric" maxlength="64" />
            <//>
          </div>
          ${saveError && !errorField && html`<${Notice} tone="danger">${errorText(saveError)}<//>`}
        </form>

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
        </section>

        <p class="book-footer">
          <button type="button" class="footer-link" disabled=${partial} onClick=${() => setDialog('originals')}>${t('book.originals')}</button>
          <button type="button" class="footer-link" disabled=${partial} onClick=${() => setDialog('technical')}>${t('book.technical')}</button>
          <button type="button" class="footer-link danger" disabled=${working} onClick=${moveToTrash}>${t('book.moveToTrash')}</button>
        </p>
      </div>
    </div>
    ${kindle && kindle.progress && html`<${KindleProgress} progress=${kindle.progress} />`}
    ${kindle && kindle.report && html`<${KindleResult} report=${kindle.report} onClose=${() => setKindle(null)} />`}
    ${sharing && html`<${ShareFlow} books=${sharing} onClose=${() => setSharing(null)} />`}
    <${BottomBar} active="library" actions=${barActions} onLeave=${leave} />

    ${dialog === 'lookup' && html`
      <${MetadataLookupDialog} bookId=${book.id} draft=${metadataFrom(draft, book)} aiReady=${aiReady || conversationId !== null}
        conversationId=${conversationId} onClose=${closeAi}
        onCoverChanged=${(next) => updated(next, t('book.coverUpdated'))}
        onApply=${(metadata, chosen) => { setDraft((current) => applyLookup(current, metadata, chosen)); setEditing(true); }}
        onApplyPreview=${(preview, saved) => { setDraft((current) => applyPreview(current, preview)); setEditing(true); appliedPreview.current = saved; }} />`}
    ${dialog === 'covers' && html`
      <${AiCoverDialog} bookId=${book.id} draft=${metadataFrom(draft, book)} coverSrc=${coverSrc} conversationId=${conversationId} onClose=${closeAi}
        onUsed=${(next) => updated(next, t('book.coverUpdated'))} />`}
    ${dialog === 'description' && html`
      <${DescriptionDialog} value=${draft.description} onClose=${() => setDialog(null)}
        onApply=${(description) => setDraft((current) => ({ ...current, description }))} />`}
    ${dialog === 'originals' && html`
      <${OriginalsDialog} book=${book} onClose=${() => setDialog(null)} onChanged=${(next) => (next ? updated(next) : onChanged())} />`}
    ${dialog === 'technical' && html`<${TechnicalDialog} book=${book} onClose=${() => setDialog(null)} />`}
    ${leaving && html`
      <${LeaveDialog} saving=${busy === 'save'} onClose=${() => setLeaving(null)}
        onDiscard=${() => { const href = leaving; setLeaving(null); setDraft(draftFrom(book)); appliedPreview.current = null; answered.current = true; follow(href); }}
        onSave=${async () => { const href = leaving; if (await save()) { setLeaving(null); answered.current = true; follow(href); } else setLeaving(null); }} />`}`;
}

import { html, useEffect, useRef, useState } from '../lib.js';
import { api, apiBinary, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { languageName } from '../languages.js';
import {
  authorsLabel, coverUrl, formatBytes, formatDate, formatDateTime, formatPublished, seriesLabel,
} from '../format.js';
import { ConfirmDialog, Notice } from './common.js';
import { MetadataForm } from './edit.js';
import { Cover } from './library.js';

// Covers go up as JPEG no larger than the server keeps (1400 × 2100), so a
// photo from a phone fits any host's upload limit.
const COVER_WIDTH = 1400;
const COVER_HEIGHT = 2100;

async function coverForUpload(file) {
  let bitmap;
  try {
    bitmap = await createImageBitmap(file);
  } catch {
    // A format this browser cannot draw: the server decides.
    return file;
  }
  const scale = Math.min(1, COVER_WIDTH / bitmap.width, COVER_HEIGHT / bitmap.height);
  if (scale === 1 && file.type === 'image/jpeg' && file.size <= 4 * 1024 * 1024) {
    bitmap.close();
    return file;
  }
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(bitmap.height * scale));
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.imageSmoothingQuality = 'high';
  context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close();
  return new Promise((resolve) => canvas.toBlob((blob) => resolve(blob || file), 'image/jpeg', 0.92));
}

function download(url, fileName) {
  const link = document.createElement('a');
  link.href = url;
  link.download = fileName;
  document.body.append(link);
  link.click();
  link.remove();
}

function Detail({ label, value, className = '' }) {
  if (value === null || value === undefined || value === '' || (Array.isArray(value) && !value.length)) return null;
  return html`<div class=${`detail ${className}`}><dt>${label}</dt><dd>${value}</dd></div>`;
}

function Technical({ book }) {
  const technical = book.technical || {};
  const warnings = technical.warnings || [];
  const errors = technical.errors || [];
  return html`
    <details class="card section technical">
      <summary><h2>${t('book.technical')}</h2></summary>
      <dl class="details">
        <${Detail} label=${t('book.epubVersion')} value=${technical.epubVersion} />
        <${Detail} label=${t('book.opfPath')} value=${technical.opfPath} className="mono" />
        <${Detail} label=${t('book.navPath')} value=${technical.navPath} className="mono" />
        <${Detail} label=${t('book.ncxPath')} value=${technical.ncxPath} className="mono" />
        <${Detail} label=${t('book.manifestItems')} value=${technical.manifestItemCount} />
        <${Detail} label=${t('book.spineItems')} value=${technical.spineItemCount} />
        <${Detail} label=${t('book.identifiers')}
          value=${Object.entries(book.identifiers || {}).map(([scheme, value]) => `${scheme}: ${value}`).join('\n')} className="pre" />
        <${Detail} label=${t('book.source')} value=${book.source} />
      </dl>
      ${errors.length > 0 && html`<${Notice} tone="danger" title=${t('book.errors')}><ul>${errors.map((item) => html`<li>${item}</li>`)}</ul><//>`}
      ${warnings.length > 0 && html`<${Notice} tone="warning" title=${t('book.warnings')}><ul>${warnings.map((item) => html`<li>${item}</li>`)}</ul><//>`}
    </details>`;
}

function Originals({ book, onChanged }) {
  const [deleting, setDeleting] = useState(null);
  if (!book.originals || !book.originals.length) return null;
  return html`
    <section class="card section originals">
      <h2>${t('book.originals')}</h2>
      <p class="muted">${t('book.originalsBody')}</p>
      <ul class="file-list">
        ${book.originals.map((original) => html`
          <li key=${original.id}>
            <span class="file-name" title=${original.name}>${original.name}</span>
            <span class="muted small">${original.format} · ${formatBytes(original.size)}</span>
            <span class="file-actions">
              <a class="button small" href=${apiUrl('books/original', { id: book.id, original: original.id })} download=${original.name}>
                ${t('book.originalSave')}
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
    </section>`;
}

export function BookView({ id, onChanged }) {
  const [book, setBook] = useState(null);
  const [error, setError] = useState(null);
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(null);
  const [notice, setNotice] = useState(null);
  const [actionError, setActionError] = useState(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const coverInput = useRef(null);

  useEffect(() => {
    window.scrollTo(0, 0);
    api('books/get', undefined, { id }).then((result) => setBook(result.book), setError);
  }, [id]);

  useEffect(() => {
    if (book) document.title = `${book.title} · Foliore`;
  }, [book && book.title]);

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

  const downloadEpub = () => run('download', async () => {
    const result = await api('books/export', { id });
    updated(result.book);
    download(result.download, result.fileName);
  });

  const replaceCover = (file) => run('cover', async () => {
    const result = await apiBinary('books/cover', { id }, await coverForUpload(file));
    updated(result.book, t('book.coverUpdated'));
  });

  const recoverCover = () => run('recover', async () => {
    updated((await api('books/recover-cover', { id })).book, t('book.coverRecovered'));
  });

  if (error) {
    return html`
      <section class="page">
        <a class="back-link" href="#/library">${t('book.back')}</a>
        <${Notice} tone=${error.code === 'book_not_found' ? 'info' : 'danger'}>
          ${error.code === 'book_not_found' ? t('book.notFound') : errorText(error)}
        <//>
      </section>`;
  }
  if (!book) return html`<section class="page"><p class="muted">${t('status.loading')}</p></section>`;

  const series = seriesLabel(book);
  const statusLabel = t(`bookStatus.${book.status}`);
  const coverSrc = coverUrl(book.id, book.coverFull, true) || coverUrl(book.id, book.cover);

  return html`
    <section class="page book-page">
      <a class="back-link" href="#/library">${t('book.back')}</a>
      <div class="book-hero">
        <div class="book-cover">
          <${Cover} title=${book.title} authors=${book.authors} src=${coverSrc} toneKey=${book.id} large=${true}
            alt=${t('book.coverOf', { title: book.title })} />
          <input ref=${coverInput} type="file" accept="image/*" class="visually-hidden" tabindex="-1" aria-hidden="true"
            onChange=${(event) => { const file = event.currentTarget.files[0]; event.currentTarget.value = ''; if (file) replaceCover(file); }} />
          <div class="cover-actions">
            <button type="button" class="button small" disabled=${busy !== null} onClick=${() => coverInput.current?.click()}>
              ${busy === 'cover' ? t('status.saving') : t('book.replaceCover')}
            </button>
            <button type="button" class="button small" disabled=${busy !== null} onClick=${recoverCover} title=${t('book.recoverCoverHint')}>
              ${busy === 'recover' ? t('status.saving') : t('book.recoverCover')}
            </button>
          </div>
        </div>
        <div class="book-heading">
          <h1>${book.title}</h1>
          ${book.subtitle && html`<p class="subtitle">${book.subtitle}</p>`}
          <p class="authors">${authorsLabel(book.authors)}</p>
          ${series && html`<p class="series">${series}</p>`}
          <p class="chips">
            <span class=${`chip status-${book.status.toLowerCase()}`}>${statusLabel}</span>
            ${book.language && html`<span class="chip">${languageName(book.language)}</span>`}
            ${book.publishedDate && html`<span class="chip">${formatPublished(book.publishedDate)}</span>`}
          </p>
          <div class="actions">
            <a class="button primary" href=${`index.php?read=${encodeURIComponent(book.id)}`}>
              <span class="icon icon-read" aria-hidden="true"></span>${t(book.reading?.fraction != null ? 'book.continueReading' : 'reader.read')}
            </a>
            <button type="button" class="button" disabled=${busy !== null} onClick=${downloadEpub}>
              <span class="icon icon-download" aria-hidden="true"></span>
              ${busy === 'download' ? t('book.preparing') : t('book.download')}
            </button>
            <button type="button" class="button" disabled=${busy !== null || editing} onClick=${() => setEditing(true)}>
              <span class="icon icon-edit" aria-hidden="true"></span>${t('action.edit')}
            </button>
            <button type="button" class="button danger" disabled=${busy !== null} onClick=${() => setConfirmDelete(true)}>
              ${t('book.delete')}
            </button>
          </div>
          <p class="hint">${t('book.downloadHint', { name: book.exportFileName })}</p>
          ${notice && html`<${Notice} tone="success">${notice}<//>`}
          ${actionError && html`<${Notice} tone="danger">${errorText(actionError)}<//>`}
          ${book.status === 'NEEDS_REVIEW' && !book.coverFull && html`<${Notice} tone="warning">${t('book.needsCover')}<//>`}
          ${book.technicalStatus && html`<${Notice} tone="danger" title=${t('book.errors')}>${book.technicalStatus}<//>`}
        </div>
      </div>

      ${editing
        ? html`<${MetadataForm} book=${book} onCancel=${() => setEditing(false)}
            onCoverChanged=${(next) => updated(next, t('book.coverUpdated'))}
            onSaved=${(next) => { setEditing(false); updated(next, t('edit.saved')); window.scrollTo(0, 0); }} />`
        : html`
          <section class="card section">
            <h2>${t('book.about')}</h2>
            ${book.description ? html`<p class="description">${book.description}</p>` : html`<p class="muted">${t('book.noDescription')}</p>`}
          </section>
          <section class="card section">
            <h2>${t('book.details')}</h2>
            <dl class="details">
              <${Detail} label=${t('edit.field.authors')} value=${(book.authors || []).join(', ')} />
              <${Detail} label=${t('edit.field.sortAuthor')} value=${book.sortAuthor} />
              <${Detail} label=${t('edit.field.series')} value=${series} />
              <${Detail} label=${t('edit.field.publisher')} value=${book.publisher} />
              <${Detail} label=${t('edit.field.publishedDate')} value=${formatPublished(book.publishedDate)} />
              <${Detail} label=${t('edit.field.language')} value=${book.language ? languageName(book.language) : null} />
              <${Detail} label=${t('edit.field.isbn')} value=${book.isbn} className="mono" />
              <${Detail} label=${t('edit.field.tags')} value=${(book.tags || []).join(', ')} />
              <${Detail} label=${t('book.status')} value=${statusLabel} />
              <${Detail} label=${t('book.syncStatus')} value=${t(`syncStatus.${book.syncStatus}`)} />
              <${Detail} label=${t('book.revision')} value=${book.revision} />
              <${Detail} label=${t('book.fileSize')} value=${formatBytes(book.fileSizeBytes)} />
              <${Detail} label=${t('book.importedAt')} value=${formatDate(book.importedAt)} />
              <${Detail} label=${t('book.updatedAt')} value=${formatDateTime(book.updatedAt)} />
              <${Detail} label=${t('book.lastPrepared')} value=${formatDateTime(book.lastPreparedAt)} />
              <${Detail} label=${t('book.lastExported')} value=${formatDateTime(book.lastExportedAt)} />
              <${Detail} label=${t('book.lastSynced')} value=${formatDateTime(book.lastSyncedAt)} />
            </dl>
          </section>
          <${Originals} book=${book} onChanged=${(next) => (next ? updated(next) : onChanged())} />
          <${Technical} book=${book} />`}

      ${confirmDelete && html`
        <${ConfirmDialog} title=${t('book.deleteTitle')} body=${t('book.deleteBody')} confirmLabel=${t('action.delete')}
          onClose=${() => setConfirmDelete(false)}
          onConfirm=${async () => {
            await api('books/delete', { ids: [id] });
            await onChanged();
            location.hash = '#/library';
          }} />`}
    </section>`;
}

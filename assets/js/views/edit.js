import { html, memo } from '../lib.js';
import { languageChoices, languageFromName, languageName } from '../languages.js';
import { splitList } from '../format.js';

// Covers go up as JPEG no larger than the server keeps (2560 × 3840,
// CoverImage), so a photo from a phone fits any host's upload limit.
const COVER_WIDTH = 2560;
const COVER_HEIGHT = 3840;

export async function coverForUpload(file) {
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

/** The suggestions under every language field, in the interface language. */
export const LanguageList = memo(function LanguageList({ id }) {
  return html`<datalist id=${id}>${languageChoices().map((name) => html`<option value=${name} />`)}</datalist>`;
});

/**
 * TabletMetadataField: the field's icon and name on the left, then its value
 * as text, or the box to change it while the metadata is being edited.
 */
export function MetaRow({ id, icon, label, error, editing, value, children }) {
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

const asText = (value) => (value === null || value === undefined ? '' : String(value));

/** A book's metadata as the editor's fields hold it: text as typed. */
export function draftFrom(book) {
  return {
    title: asText(book.title),
    subtitle: asText(book.subtitle),
    authors: (book.authors || []).join(', '),
    sortAuthor: asText(book.sortAuthor),
    seriesName: asText(book.seriesName),
    seriesIndex: asText(book.seriesIndex),
    language: book.language ? languageName(book.language) : '',
    publisher: asText(book.publisher),
    publishedDate: asText(book.publishedDate),
    isbn: asText(book.isbn),
    tags: (book.tags || []).join(', '),
    description: asText(book.description),
    identifiers: { ...(book.identifiers || {}) },
  };
}

const orNull = (value) => (value.trim() === '' ? null : value.trim());

/** The draft as the metadata the server takes. */
export function metadataFrom(draft, book) {
  return {
    title: draft.title.trim(),
    subtitle: orNull(draft.subtitle),
    authors: splitList(draft.authors),
    sortAuthor: orNull(draft.sortAuthor),
    seriesName: orNull(draft.seriesName),
    seriesIndex: orNull(draft.seriesIndex),
    language: draft.language.trim() === '' ? null : languageFromName(draft.language, book.language),
    publisher: orNull(draft.publisher),
    publishedDate: orNull(draft.publishedDate),
    isbn: orNull(draft.isbn),
    tags: splitList(draft.tags),
    description: orNull(draft.description),
    identifiers: draft.identifiers,
  };
}

/** Which field an error from the server is about, to show it there. */
export function fieldOf(error) {
  if (!error) return null;
  if (error.code === 'title_required') return 'title';
  return error.details?.field || null;
}

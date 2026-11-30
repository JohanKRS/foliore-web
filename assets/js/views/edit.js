import { html, useEffect, useId, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { languageChoices, languageFromName, languageName } from '../languages.js';
import { splitList } from '../format.js';
import { Dialog, Notice } from './common.js';
import { MetadataLookupDialog, applyLookup } from './lookup.js';

/** The suggestions under every language field, in the interface language. */
function LanguageList({ id }) {
  return html`<datalist id=${id}>${languageChoices().map((name) => html`<option value=${name} />`)}</datalist>`;
}

function Field({ id, label, hint, error, children }) {
  return html`
    <div class=${`field ${error ? 'invalid' : ''}`}>
      <label for=${id}>${label}</label>
      ${children}
      ${(error || hint) && html`<p class=${error ? 'hint error-text' : 'hint'}>${error || hint}</p>`}
    </div>`;
}

const asText = (value) => (value === null || value === undefined ? '' : String(value));

function draftFrom(book) {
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
function metadataFrom(draft, book) {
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
function fieldOf(error) {
  if (!error) return null;
  if (error.code === 'title_required') return 'title';
  return error.details?.field || null;
}

/** Edits one book's metadata, like the app's "Edit book" screen. */
export function MetadataForm({ book, onSaved, onCancel, onCoverChanged }) {
  const [draft, setDraft] = useState(() => draftFrom(book));
  const [busy, setBusy] = useState(false);
  const [lookup, setLookup] = useState(false);
  const [error, setError] = useState(null);
  const ids = useId();
  const id = (name) => `${ids}-${name}`;
  const initial = JSON.stringify(draftFrom(book));
  const dirty = JSON.stringify(draft) !== initial;

  useEffect(() => {
    if (!dirty) return undefined;
    const warn = (event) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const bind = (name) => ({
    id: id(name),
    value: draft[name],
    onInput: (event) => setDraft((current) => ({ ...current, [name]: event.currentTarget.value })),
  });

  async function save(event) {
    event.preventDefault();
    if (draft.title.trim() === '') {
      setError({ code: 'title_required' });
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const result = await api('books/update', { id: book.id, metadata: metadataFrom(draft, book) });
      onSaved(result.book);
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  const errorField = fieldOf(error);
  const fieldError = (name) => (errorField === name ? errorText(error) : null);

  return html`
    <form class="card section metadata-form" onSubmit=${save} novalidate>
      <div class="section-heading">
        <h2>${t('edit.title')}</h2>
        <button type="button" class="button small" disabled=${busy || draft.title.trim() === ''} onClick=${() => setLookup(true)}>
          <span class="icon icon-search" aria-hidden="true"></span>${t('lookup.button')}
        </button>
      </div>
      <${Field} id=${id('title')} label=${`${t('edit.field.title')} *`} error=${fieldError('title')}>
        <input ...${bind('title')} required maxlength="1000" autofocus />
      <//>
      <${Field} id=${id('subtitle')} label=${t('edit.field.subtitle')} error=${fieldError('subtitle')}>
        <input ...${bind('subtitle')} maxlength="1000" />
      <//>
      <div class="field-row">
        <${Field} id=${id('authors')} label=${t('edit.field.authors')} hint=${t('edit.authorsHint')} error=${fieldError('authors')}>
          <input ...${bind('authors')} />
        <//>
        <${Field} id=${id('sortAuthor')} label=${t('edit.field.sortAuthor')} hint=${t('edit.sortAuthorHint')} error=${fieldError('sortAuthor')}>
          <input ...${bind('sortAuthor')} maxlength="1000" />
        <//>
      </div>
      <div class="field-row series">
        <${Field} id=${id('seriesName')} label=${t('edit.field.series')} error=${fieldError('seriesName')}>
          <input ...${bind('seriesName')} maxlength="1000" />
        <//>
        <${Field} id=${id('seriesIndex')} label=${t('edit.field.seriesIndex')} error=${fieldError('seriesIndex')}>
          <input ...${bind('seriesIndex')} inputmode="decimal" maxlength="16" />
        <//>
      </div>
      <div class="field-row">
        <${Field} id=${id('language')} label=${t('edit.field.language')} hint=${t('edit.languageHint')} error=${fieldError('language')}>
          <input ...${bind('language')} list=${id('languages')} autocomplete="off" />
          <${LanguageList} id=${id('languages')} />
        <//>
        <${Field} id=${id('publishedDate')} label=${t('edit.field.publishedDate')} hint=${t('edit.publishedDateHint')} error=${fieldError('publishedDate')}>
          <input ...${bind('publishedDate')} maxlength="64" />
        <//>
      </div>
      <div class="field-row">
        <${Field} id=${id('publisher')} label=${t('edit.field.publisher')} error=${fieldError('publisher')}>
          <input ...${bind('publisher')} maxlength="1000" />
        <//>
        <${Field} id=${id('isbn')} label=${t('edit.field.isbn')} error=${fieldError('isbn')}>
          <input ...${bind('isbn')} inputmode="numeric" maxlength="64" />
        <//>
      </div>
      <${Field} id=${id('tags')} label=${t('edit.field.tags')} hint=${t('edit.tagsHint')} error=${fieldError('tags')}>
        <input ...${bind('tags')} />
      <//>
      <${Field} id=${id('description')} label=${t('edit.field.description')} error=${fieldError('description')}>
        <textarea ...${bind('description')} rows="8"></textarea>
      <//>
      ${error && !errorField && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions sticky-actions">
        <button type="button" class="button" onClick=${onCancel} disabled=${busy}>${t('action.cancel')}</button>
        <button type="submit" class="button primary" disabled=${busy || !dirty}>${busy ? t('status.saving') : t('action.save')}</button>
      </div>
    </form>
    ${lookup && html`
      <${MetadataLookupDialog} bookId=${book.id} draft=${metadataFrom(draft, book)} onClose=${() => setLookup(false)}
        onCoverChanged=${onCoverChanged}
        onApply=${(metadata, chosen) => setDraft((current) => applyLookup(current, metadata, chosen))} />`}`;
}

/** Sets the same values on many books. Empty fields change nothing. */
export function BatchEditDialog({ ids, onDone, onClose }) {
  const [draft, setDraft] = useState({ authors: '', sortAuthor: '', language: '', publisher: '', tags: '', seriesName: '', seriesIndexStart: '' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const prefix = useId();
  const id = (name) => `${prefix}-${name}`;
  const bind = (name) => ({
    id: id(name),
    value: draft[name],
    onInput: (event) => setDraft((current) => ({ ...current, [name]: event.currentTarget.value })),
  });

  async function apply(event) {
    event.preventDefault();
    const patch = {};
    if (draft.authors.trim()) patch.authors = splitList(draft.authors);
    if (draft.tags.trim()) patch.tags = splitList(draft.tags);
    for (const name of ['sortAuthor', 'publisher', 'seriesName', 'seriesIndexStart']) {
      if (draft[name].trim()) patch[name] = draft[name].trim();
    }
    if (draft.language.trim()) patch.language = languageFromName(draft.language, null);
    if (!Object.keys(patch).length) {
      setError({ code: 'batch_no_changes' });
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const result = await api('books/update-batch', { ids, patch });
      onDone(result.updated);
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  const errorField = fieldOf(error);
  const fieldError = (name) => (errorField === name ? errorText(error) : null);

  return html`
    <${Dialog} title=${t('batch.dialogTitle', { count: ids.length })} onClose=${busy ? () => {} : onClose} dismissable=${false}>
      <form onSubmit=${apply} novalidate>
        <p class="muted">${t('batch.dialogBody')}</p>
        <${Field} id=${id('authors')} label=${t('edit.field.authors')} hint=${t('edit.authorsHint')} error=${fieldError('authors')}>
          <input ...${bind('authors')} autofocus />
        <//>
        <${Field} id=${id('sortAuthor')} label=${t('edit.field.sortAuthor')} error=${fieldError('sortAuthor')}>
          <input ...${bind('sortAuthor')} maxlength="1000" />
        <//>
        <${Field} id=${id('language')} label=${t('edit.field.language')} error=${fieldError('language')}>
          <input ...${bind('language')} list=${id('languages')} autocomplete="off" />
          <${LanguageList} id=${id('languages')} />
        <//>
        <${Field} id=${id('publisher')} label=${t('edit.field.publisher')} error=${fieldError('publisher')}>
          <input ...${bind('publisher')} maxlength="1000" />
        <//>
        <${Field} id=${id('tags')} label=${t('edit.field.tags')} hint=${t('batch.tagsHint')} error=${fieldError('tags')}>
          <input ...${bind('tags')} />
        <//>
        <div class="field-row series">
          <${Field} id=${id('seriesName')} label=${t('edit.field.series')} error=${fieldError('seriesName')}>
            <input ...${bind('seriesName')} maxlength="1000" />
          <//>
          <${Field} id=${id('seriesIndexStart')} label=${t('batch.seriesStart')} error=${fieldError('seriesIndexStart')}>
            <input ...${bind('seriesIndexStart')} inputmode="decimal" maxlength="16" />
          <//>
        </div>
        <p class="hint">${t('batch.seriesStartHint')}</p>
        ${error && !errorField && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions end">
          <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
          <button type="submit" class="button primary" disabled=${busy}>${busy ? t('status.saving') : t('batch.apply')}</button>
        </div>
      </form>
    <//>`;
}

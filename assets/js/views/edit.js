import { html, memo, useId, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { languageChoices, languageFromName, languageName } from '../languages.js';
import { splitList } from '../format.js';
import { Dialog, Notice } from './common.js';

/** The suggestions under every language field, in the interface language. */
export const LanguageList = memo(function LanguageList({ id }) {
  return html`<datalist id=${id}>${languageChoices().map((name) => html`<option value=${name} />`)}</datalist>`;
});

function Field({ id, label, hint, error, children }) {
  return html`
    <div class=${`field ${error ? 'invalid' : ''}`}>
      <label for=${id}>${label}</label>
      ${children}
      ${(error || hint) && html`<p class=${error ? 'hint error-text' : 'hint'}>${error || hint}</p>`}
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

/**
 * Sets the same values on many books. Empty fields change nothing. With an
 * OpenAI API key, two buttons on top fill in every field of every book with
 * the AI, or draw covers for them in one look (see ai-batch.js).
 */
export function BatchEditDialog({ ids, aiReady = false, coversReady = aiReady, onAi, onDone, onClose }) {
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
        ${aiReady && html`
          <div class="batch-ai">
            <button type="button" class="button" disabled=${busy} onClick=${() => onAi('fill')}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('batch.aiFill')}
            </button>
            ${coversReady && html`
              <button type="button" class="button" disabled=${busy} onClick=${() => onAi('covers')}>
                <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('batch.aiCovers')}
              </button>`}
          </div>
          <p class="hint">${t('batch.aiHint')}</p>`}
        <p class="muted">${t('batch.dialogBody')}</p>
        <${Field} id=${id('authors')} label=${t('edit.field.authors')} hint=${t('edit.authorsHint')} error=${fieldError('authors')}>
          <input ...${bind('authors')} autofocus=${!aiReady} />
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

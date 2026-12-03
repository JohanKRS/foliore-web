import { html, useEffect, useId, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { languageName } from '../languages.js';
import { authorsLabel, displayDescription, formatSeriesIndex } from '../format.js';
import { Dialog, Notice, Progress } from './common.js';
import { SourceSwitch } from './ai.js';
import { AiMetadataDialog } from './ai-metadata.js';

// The app's MetadataField, in its order. The cover is only taken when ticked.
export const LOOKUP_FIELDS = ['title', 'subtitle', 'authors', 'sortAuthor', 'series', 'seriesIndex', 'language', 'publisher',
  'publishedDate', 'tags', 'isbn', 'description', 'identifiers', 'cover'];
const DEFAULT_FIELDS = LOOKUP_FIELDS.filter((field) => field !== 'cover');

const filled = (value) => typeof value === 'string' && value.trim() !== '';

/** MetadataField.available: whether a result has something for this field. */
export function lookupFieldAvailable(field, metadata) {
  switch (field) {
    case 'title': return filled(metadata.title);
    case 'subtitle': return filled(metadata.subtitle);
    case 'authors': return (metadata.authors || []).length > 0;
    case 'sortAuthor': return filled(metadata.sortAuthor);
    case 'series': return filled(metadata.seriesName);
    case 'seriesIndex': return metadata.seriesIndex !== null && metadata.seriesIndex !== undefined;
    case 'language': return filled(metadata.language);
    case 'publisher': return filled(metadata.publisher);
    case 'publishedDate': return filled(metadata.publishedDate);
    case 'tags': return (metadata.tags || []).length > 0;
    case 'isbn': return filled(metadata.isbn);
    case 'description': return filled(metadata.description);
    case 'identifiers': return Object.keys(metadata.identifiers || {}).length > 0;
    default: return false;
  }
}

function fieldLabel(field) {
  if (field === 'identifiers') return t('lookup.identifiers');
  if (field === 'cover') return t('lookup.cover');
  return t(`edit.field.${field}`);
}

function fieldValue(field, metadata) {
  switch (field) {
    case 'authors': return metadata.authors.join(', ');
    case 'series': return metadata.seriesName;
    case 'seriesIndex': return formatSeriesIndex(metadata.seriesIndex);
    case 'language': return languageName(metadata.language);
    case 'tags': return metadata.tags.join(', ');
    case 'identifiers': return Object.entries(metadata.identifiers).map(([key, value]) => `${key}: ${value}`).join('\n');
    case 'description': return displayDescription(metadata.description);
    default: return metadata[field] || '';
  }
}

const coverSrc = (cover) => apiUrl('metadata/cover', { url: cover.url });
const year = (date) => (typeof date === 'string' && /^\d{4}/.test(date) ? date.slice(0, 4) : null);

function ResultCard({ candidate }) {
  const m = candidate.metadata;
  const details = [m.language ? languageName(m.language) : null, m.publisher, m.isbn].filter(Boolean).join(' · ');
  return html`
    <div class="lookup-card">
      ${candidate.cover && html`<img class="lookup-thumb" src=${coverSrc(candidate.cover)} alt="" width="48" />`}
      <div class="lookup-card-text">
        <p class="lookup-title">${m.title}</p>
        <p class="muted">${m.authors.length ? authorsLabel(m.authors) : t('book.unknownAuthor')}</p>
        ${details && html`<p class="small muted">${details}</p>`}
        <p class="lookup-source small"><span>${candidate.sourceName}</span>${year(m.publishedDate) && html`<span class="muted">${year(m.publishedDate)}</span>`}
          ${candidate.sourceUrl && html`<a href=${candidate.sourceUrl} target="_blank" rel="noopener noreferrer">${t('lookup.openSource')}</a>`}</p>
      </div>
    </div>`;
}

/**
 * The app's "Search metadata" dialog: this server searches Open Library,
 * Internet Archive and BnF for the book as it is in the editor, and the ticked
 * fields of the chosen result go into the editor. The cover, when ticked, is
 * replaced right away, like in the app. With an OpenAI API key, the AI comes
 * first, as its own tab, and the open sources are searched only when their
 * tab is shown.
 */
export function MetadataLookupDialog({ bookId, draft, aiReady = false, conversationId = null, onApply, onApplyPreview, onCoverChanged, onClose }) {
  const [source, setSource] = useState(aiReady ? 'ai' : 'open');
  const [searching, setSearching] = useState(!aiReady);
  const [result, setResult] = useState(null);
  const [selectedId, setSelectedId] = useState(null);
  const [fields, setFields] = useState(() => new Set(DEFAULT_FIELDS));
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState(null);
  const resolving = useRef(new Set());
  const [, setResolvingCount] = useState(0);
  const ids = useId();
  const search = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => {
    alive.current = false;
    search.current += 1;
  }, []);

  async function runSearch() {
    const run = ++search.current;
    setSearching(true);
    setError(null);
    try {
      const answer = await api('metadata/search', { id: bookId, metadata: draft });
      if (!alive.current || run !== search.current) return;
      setResult(answer);
      setSelectedId(answer.candidates[0]?.id ?? null);
    } catch (failure) {
      if (!alive.current || run !== search.current) return;
      setResult(null);
      setError(failure);
    } finally {
      if (alive.current && run === search.current) setSearching(false);
    }
  }

  useEffect(() => {
    if (source === 'open' && search.current === 0) runSearch();
  }, [source]);

  const candidates = result?.candidates || [];
  const selected = candidates.find((candidate) => candidate.id === selectedId) || candidates[0] || null;

  // Each chosen result is completed once: edition, work, series and a cover that fits.
  useEffect(() => {
    if (!selected || selected.detailsResolved || resolving.current.has(selected.id)) return;
    const { id } = selected;
    resolving.current.add(id);
    setResolvingCount((count) => count + 1);
    api('metadata/resolve', { candidate: selected })
      .catch(() => ({ candidate: { ...selected, detailsResolved: true } }))
      .then(({ candidate }) => {
        resolving.current.delete(id);
        if (!alive.current) return;
        setResolvingCount((count) => count + 1);
        setResult((current) => current && {
          ...current,
          candidates: current.candidates.map((item) => (item.id === id ? { ...candidate, id } : item)),
        });
      });
  }, [selected && selected.id, selected && selected.detailsResolved]);

  const isResolving = selected !== null && resolving.current.has(selected.id);
  const shown = selected ? LOOKUP_FIELDS.filter((field) => field === 'cover' || lookupFieldAvailable(field, selected.metadata)) : [];
  const usable = (field) => (field === 'cover' ? Boolean(selected?.cover) : lookupFieldAvailable(field, selected.metadata));
  const canApply = selected && !searching && !isResolving && !applying && [...fields].some((field) => usable(field));

  function toggle(field) {
    setFields((current) => {
      const next = new Set(current);
      if (next.has(field)) next.delete(field);
      else next.add(field);
      return next;
    });
  }

  function choose(id) {
    setSelectedId(id);
    setFields((current) => {
      const next = new Set(current);
      next.delete('cover');
      return next;
    });
  }

  async function apply() {
    const chosen = new Set([...fields].filter((field) => usable(field)));
    setApplying(true);
    setError(null);
    try {
      if (chosen.has('cover')) {
        const answer = await api('books/cover-from-url', { id: bookId, url: selected.cover.url });
        onCoverChanged(answer.book);
      }
      onApply(selected.metadata, chosen);
      onClose();
    } catch (failure) {
      setError(failure);
      setApplying(false);
    }
  }

  const status = result?.status;
  const sources = aiReady && html`
    <${SourceSwitch} value=${source} onChange=${setSource} options=${[
      { value: 'ai', label: t('ai.sourceAi') },
      { value: 'open', label: t('ai.sourceOpen') },
    ]} />`;
  if (source === 'ai') {
    return html`
      <${AiMetadataDialog} title=${t('ai.metadataTitle')} header=${sources} bookId=${bookId} draft=${draft} conversationId=${conversationId} onClose=${onClose}
        onApply=${(preview, saved) => { onApplyPreview(preview, saved); onClose(); }} />`;
  }
  return html`
    <${Dialog} title=${aiReady ? t('ai.metadataTitle') : t('lookup.button')} onClose=${onClose} className="lookup-dialog">
      ${sources}
      <p class="hint">${t('lookup.sourcesHint')}</p>
      ${searching && html`
        <div class="lookup-progress">
          <${Progress} label=${t('lookup.progress')} />
          <p class="small muted">${t('lookup.progress')}</p>
        </div>`}
      ${!searching && status === 'failed' && html`<${Notice} tone="danger">${t('lookup.failed')}<//>`}
      ${!searching && status === 'empty' && html`<${Notice} tone="info">${t('lookup.noResults')}<//>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}

      ${candidates.length > 0 && html`
        <div class="field lookup-choice">
          <label for=${`${ids}-result`}>${t('lookup.chooseResult', { count: candidates.length })}</label>
          <select id=${`${ids}-result`} value=${selected.id} disabled=${applying}
            onChange=${(event) => choose(event.currentTarget.value)}>
            ${candidates.map((candidate) => html`
              <option value=${candidate.id}>
                ${[candidate.metadata.title, candidate.sourceName, candidate.metadata.publisher, candidate.metadata.publishedDate].filter(Boolean).join(' · ')}
              </option>`)}
          </select>
        </div>
        <${ResultCard} candidate=${selected} />

        <h3 class="lookup-label">${t('lookup.preview')}</h3>
        ${isResolving && html`<${Progress} label=${t('lookup.resolving')} />`}
        <ul class="lookup-fields">
          ${shown.map((field) => {
            const enabled = usable(field);
            return html`
              <li>
                <label class=${`check-row lookup-field ${enabled ? '' : 'disabled'}`}>
                  <input type="checkbox" checked=${enabled && fields.has(field)} disabled=${!enabled || applying}
                    onChange=${() => toggle(field)} />
                  <span class="lookup-field-text">
                    <span class="lookup-field-name">${fieldLabel(field)}</span>
                    ${field === 'cover'
                      ? (selected.cover
                        ? html`<img class="lookup-cover" src=${coverSrc(selected.cover)} alt=${t('book.coverOf', { title: selected.metadata.title })} />
                            <span class="small muted">${t('lookup.coverResolution', { width: selected.cover.width, height: selected.cover.height })}</span>`
                        : html`<span class="muted">${isResolving ? t('lookup.resolving') : t('lookup.noCover')}</span>`)
                      : html`<span class=${`lookup-field-value ${field === 'description' ? 'clamp' : ''}`}>${fieldValue(field, selected.metadata)}</span>`}
                  </span>
                </label>
              </li>`;
          })}
        </ul>`}

      <div class="actions">
        ${!searching && html`<button type="button" class="button" disabled=${applying} onClick=${runSearch}>${t('lookup.again')}</button>`}
        <button type="button" class="button primary" disabled=${!canApply} onClick=${apply}>
          ${applying ? t('status.saving') : t('lookup.apply')}
        </button>
      </div>
    <//>`;
}

/**
 * applySelectedMetadata for the editor's draft (its fields as typed text):
 * missing values and unticked fields never erase what is there.
 */
export function applyLookup(draft, metadata, chosen) {
  const use = (field) => chosen.has(field) && lookupFieldAvailable(field, metadata);
  const next = { ...draft };
  if (use('title')) next.title = metadata.title;
  if (use('subtitle')) next.subtitle = metadata.subtitle;
  if (use('authors')) next.authors = metadata.authors.join(', ');
  if (use('sortAuthor')) next.sortAuthor = metadata.sortAuthor;
  if (use('series')) next.seriesName = metadata.seriesName;
  if (use('seriesIndex') && (use('series') || draft.seriesName.trim() !== '')) next.seriesIndex = String(metadata.seriesIndex);
  if (use('language')) next.language = languageName(metadata.language);
  if (use('publisher')) next.publisher = metadata.publisher;
  if (use('publishedDate')) next.publishedDate = metadata.publishedDate;
  if (use('tags')) next.tags = metadata.tags.join(', ');
  if (use('isbn')) next.isbn = metadata.isbn;
  if (use('description')) next.description = metadata.description;
  if (use('identifiers')) {
    const added = Object.fromEntries(Object.entries(metadata.identifiers)
      .filter(([key]) => chosen.has('isbn') || !/isbn/i.test(key)));
    next.identifiers = { ...draft.identifiers, ...added };
  }
  return next;
}

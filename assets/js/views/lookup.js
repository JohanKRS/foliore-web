import { html, useEffect, useId, useMemo, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { languageName } from '../languages.js';
import { authorsLabel, displayDescription, formatSeriesIndex } from '../format.js';
import { Dialog, Notice, Progress } from './common.js';
import { PREVIEW_ROWS, SourceSwitch } from './ai.js';
import { AiMetadataDialog } from './ai-metadata.js';
import { BookThumb, changedFields } from './ai-batch.js';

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

// Two books are searched at a time: the catalogues answer each in a few seconds.
const AT_ONCE = 2;

/** One book of the batch: the result found for it, ticked to be used, and on request each field it changes. */
function LookupBookRow({ book, row, preview, picked, open, disabled, onPick, onOpen, onChoose }) {
  const selected = row.candidates?.find((candidate) => candidate.id === row.selectedId) || null;
  const changed = preview ? changedFields(preview.current, preview.next) : [];
  const coverToo = preview?.cover && selected?.cover;
  const offered = changed.length > 0 || Boolean(coverToo);
  const m = selected?.metadata;
  const shown = m || book;
  const line = [authorsLabel(shown.authors || []), year(m?.publishedDate)].filter(Boolean).join(' · ');
  const busy = row.status === 'waiting' || row.status === 'searching' || row.resolving;
  return html`
    <li class=${`batch-book lookup-book ${selected && (!picked || !offered) ? 'left-out' : ''} ${open ? 'open' : ''}`}>
      <label class="batch-book-pick" title=${t('aiBatch.include', { title: book.title })}>
        <input type="checkbox" checked=${Boolean(selected) && offered && picked} disabled=${!selected || !offered || busy || disabled}
          aria-label=${t('aiBatch.include', { title: book.title })} onChange=${onPick} />
      </label>
      <${BookThumb} book=${book} />
      <div class="batch-book-text">
        <p class="batch-book-title">${shown.title}</p>
        <p class="small muted">${line}</p>
        ${selected && html`
          <p class="small lookup-book-source">
            ${selected.sourceUrl
              ? html`<a href=${selected.sourceUrl} target="_blank" rel="noopener noreferrer" title=${t('lookup.openSource')}>${selected.sourceName}</a>`
              : selected.sourceName}</p>`}
        ${busy && html`<p class="small muted lookup-book-busy"><i class="conv-spin" aria-hidden="true"></i>${row.status === 'waiting' ? t('lookup.waiting') : row.resolving ? t('lookup.resolving') : t('lookup.progress')}</p>`}
        ${row.status === 'empty' && html`<p class="small muted">${t('lookup.noResultsShort')}</p>`}
        ${row.status === 'failed' && html`<p class="small error-text">${t('lookup.failedShort')}</p>`}
        ${selected && !row.resolving && html`
          <span class="batch-book-state">
            <button type="button" class="link-button batch-book-toggle" aria-expanded=${open} onClick=${onOpen}>
              ${offered ? t('aiBatch.changes', { count: changed.length + (coverToo ? 1 : 0) }) : t('aiBatch.noChanges')}
              <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
            </button>
          </span>`}
      </div>
      ${selected && open && html`
        <div class="lookup-diff">
          ${row.candidates.length > 1 && html`
            <div class="field lookup-choice">
              <label for=${`lookup-${book.id}-result`}>${t('lookup.chooseResult', { count: row.candidates.length })}</label>
              <select id=${`lookup-${book.id}-result`} value=${selected.id} disabled=${disabled}
                onChange=${(event) => onChoose(event.currentTarget.value)}>
                ${row.candidates.map((candidate) => html`
                  <option value=${candidate.id}>
                    ${[candidate.metadata.title, candidate.sourceName, candidate.metadata.publisher, candidate.metadata.publishedDate].filter(Boolean).join(' · ')}
                  </option>`)}
              </select>
            </div>`}
          ${preview && html`
            <dl class="ai-preview batch-diff">
              ${coverToo && html`
                <div class="changed">
                  <dt>${t('lookup.cover')}</dt>
                  <dd><img class="lookup-cover" src=${coverSrc(selected.cover)} alt=${t('book.coverOf', { title: shown.title })} /></dd>
                </div>`}
              ${PREVIEW_ROWS.map(([field, value]) => {
                const next = value(preview.next);
                const before = value(preview.current);
                const differs = changed.includes(field);
                return html`
                  <div class=${`${field === 'description' ? 'wide' : ''} ${differs ? 'changed' : ''}`}>
                    <dt>${t(`edit.field.${field}`)}</dt>
                    <dd>
                      <span class=${`${next ? '' : 'muted'} ${field === 'description' ? 'clamp' : ''}`}>${next || '-'}</span>
                      ${differs && (before
                        ? html`<span class="batch-before">${t('aiBatch.before', { value: before })}</span>`
                        : html`<span class="batch-before was-empty">${t('aiBatch.wasEmpty')}</span>`)}
                    </dd>
                  </div>`;
              })}
            </dl>`}
        </div>`}
    </li>`;
}

/**
 * Search metadata on several books: each is searched in the open catalogues
 * as it is in Edit, two at a time, and its first result completed; the
 * fields ticked here, the same for every book, go into the fields of the
 * books ticked, which are saved with Edit. A ticked cover replaces the
 * book's cover right away, as with one book.
 *
 * books: Edit's books, in its order, with their covers.
 * metadataOf(id): a book's metadata as it is in Edit (what is searched).
 * previewOf(id, metadata, chosen): what Edit would have after the result, as metadata.
 */
export function BatchLookupDialog({ books, metadataOf, previewOf, onApply, onCoverChanged, onClose }) {
  const [rows, setRows] = useState(() => new Map(books.map((book) => [book.id, { status: 'waiting', candidates: null, selectedId: null, resolving: false }])));
  const [picked, setPicked] = useState(() => new Set(books.map((book) => book.id)));
  const [openId, setOpenId] = useState(null);
  const [fields, setFields] = useState(() => new Set(DEFAULT_FIELDS));
  const [applying, setApplying] = useState(null);
  const [error, setError] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  const ids = useId();

  const update = (id, change) => setRows((current) => {
    const next = new Map(current);
    next.set(id, { ...next.get(id), ...(typeof change === 'function' ? change(next.get(id)) : change) });
    return next;
  });

  // A result completed once: its edition, work, series and a cover that fits.
  async function resolve(id, candidate) {
    if (candidate.detailsResolved) return;
    update(id, { resolving: true });
    const answer = await api('metadata/resolve', { candidate }).catch(() => ({ candidate: { ...candidate, detailsResolved: true } }));
    if (!alive.current) return;
    update(id, (row) => ({
      resolving: false,
      candidates: row.candidates.map((item) => (item.id === candidate.id ? { ...answer.candidate, id: candidate.id } : item)),
    }));
  }

  useEffect(() => {
    const queue = books.map((book) => book.id);
    async function worker() {
      while (alive.current && queue.length) {
        const id = queue.shift();
        update(id, { status: 'searching' });
        try {
          const answer = await api('metadata/search', { id, metadata: metadataOf(id) });
          if (!alive.current) return;
          const first = answer.candidates[0] || null;
          update(id, { status: first ? 'ready' : answer.status === 'failed' ? 'failed' : 'empty', candidates: answer.candidates, selectedId: first?.id ?? null });
          if (first) await resolve(id, first);
        } catch {
          if (alive.current) update(id, { status: 'failed' });
        }
      }
    }
    for (let index = 0; index < AT_ONCE; index += 1) worker();
  }, []);

  const chosen = (row) => row.candidates?.find((candidate) => candidate.id === row.selectedId) || null;
  const previews = useMemo(() => new Map(books.map((book) => {
    const row = rows.get(book.id);
    const selected = chosen(row);
    if (!selected || row.resolving) return [book.id, null];
    return [book.id, {
      current: metadataOf(book.id),
      next: previewOf(book.id, selected.metadata, fields),
      cover: fields.has('cover') && Boolean(selected.cover),
    }];
  })), [rows, fields]);
  const usable = books.filter((book) => {
    const preview = previews.get(book.id);
    return picked.has(book.id) && preview && (preview.cover || changedFields(preview.current, preview.next).length > 0);
  });

  function toggle(set, value) {
    const next = new Set(set);
    if (next.has(value)) next.delete(value);
    else next.add(value);
    return next;
  }

  function choose(id, candidateId) {
    update(id, { selectedId: candidateId });
    const candidate = rows.get(id).candidates.find((item) => item.id === candidateId);
    if (candidate) resolve(id, candidate);
  }

  async function apply() {
    setError(null);
    const using = usable.map((book) => ({ book, selected: chosen(rows.get(book.id)), cover: previews.get(book.id).cover }));
    const covers = using.filter((item) => item.cover);
    let done = 0;
    setApplying({ done, total: covers.length });
    try {
      for (const item of covers) {
        const answer = await api('books/cover-from-url', { id: item.book.id, url: item.selected.cover.url });
        onCoverChanged(answer.book);
        done += 1;
        if (alive.current) setApplying({ done, total: covers.length });
      }
    } catch (failure) {
      if (alive.current) {
        setError(failure);
        setApplying(null);
      }
      return;
    }
    for (const item of using) onApply(item.book.id, item.selected.metadata, fields);
    onClose();
  }

  return html`
    <${Dialog} title=${t('lookup.button')} onClose=${onClose} className="lookup-dialog batch-lookup">
      <h3 class="lookup-label first" id=${`${ids}-fields`}>${t('lookup.fields')}</h3>
      <ul class="lookup-fields batch-lookup-fields" aria-labelledby=${`${ids}-fields`}>
        ${LOOKUP_FIELDS.map((field) => html`
          <li key=${field}>
            <label class="check-row">
              <input type="checkbox" checked=${fields.has(field)} disabled=${Boolean(applying)} onChange=${() => setFields((current) => toggle(current, field))} />
              <span>${fieldLabel(field)}</span>
            </label>
          </li>`)}
      </ul>
      <h3 class="lookup-label">${t('aiBatch.books')}</h3>
      <ul class="batch-books lookup-books">
        ${books.map((book) => html`
          <${LookupBookRow} key=${book.id} book=${book} row=${rows.get(book.id)} preview=${previews.get(book.id)} picked=${picked.has(book.id)}
            open=${openId === book.id} disabled=${Boolean(applying)}
            onPick=${() => setPicked((current) => toggle(current, book.id))}
            onOpen=${() => setOpenId((current) => (current === book.id ? null : book.id))}
            onChoose=${(candidateId) => choose(book.id, candidateId)} />`)}
      </ul>
      ${applying && applying.total > 0 && html`<${Progress} label=${t('lookup.applyingCovers', { done: applying.done, total: applying.total })} />`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions end">
        <button type="button" class="button" disabled=${Boolean(applying)} onClick=${onClose}>${t('action.cancel')}</button>
        <button type="button" class="button primary" disabled=${Boolean(applying) || usable.length === 0} onClick=${apply}>
          ${applying ? t('status.saving') : usable.length ? t('lookup.applyBooks', { count: usable.length }) : t('lookup.use')}
        </button>
      </div>
    <//>`;
}

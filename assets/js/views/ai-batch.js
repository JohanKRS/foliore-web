// "Editar em lote" with the person's OpenAI API key: fill in every field of
// the chosen books together, so the books of a series come out the same way,
// and draw covers for a whole series in one look. As with one book, nothing
// changes until the person applies the previews or uses the covers.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { language, t } from '../i18n.js';
import { authorsLabel, coverUrl, seriesLabel } from '../format.js';
import { loadDetails, rememberDetails } from '../books.js';
import { Dialog } from './common.js';
import { Cover } from './library.js';
import { AiDataNotice, AiError, AiWorking, PREVIEW_ROWS, PromptEditor, useMetadataPrompt } from './ai.js';

/** Books in one request (AiController::BATCH_BOOKS): each one makes it longer, and it must end before the time limit. */
export const BATCH_BOOKS = 4;
/** Books already filled in that each request gets as examples of the batch's style. */
const EXAMPLES = 6;
/** Covers drawn at the same time: each one holds one of the host's PHP processes for up to a minute or two. */
const COVERS_AT_ONCE = 2;
/** Failures that the next request would meet as well. */
const FINAL = new Set(['ai_not_configured', 'ai_key_rejected', 'ai_quota', 'ai_needs_curl', 'not_signed_in']);

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').replace(/\s+/g, ' ').trim().toLowerCase();

/** Which set a book belongs to for the AI: its series, or else its first author. */
function setKey(book) {
  if (fold(book.seriesName)) return `series:${fold(book.seriesName)}`;
  if (fold((book.authors || [])[0])) return `author:${fold(book.authors[0])}`;
  return `book:${book.id}`;
}

const byIndex = (a, b) => {
  const left = a.seriesIndex ?? null;
  const right = b.seriesIndex ?? null;
  if (left === null || right === null) return left === right ? 0 : left === null ? 1 : -1;
  return Number(left) - Number(right);
};

/**
 * The books in the order the AI gets them: each series (or author) together,
 * in its order, where its first book was chosen.
 */
export function inSets(books) {
  const sets = new Map();
  for (const book of books) {
    const key = setKey(book);
    if (!sets.has(key)) sets.set(key, []);
    sets.get(key).push(book);
  }
  return [...sets.values()].flatMap((set) => [...set].sort(byIndex));
}

/**
 * The requests for a batch: up to BATCH_BOOKS books each, and a set is not
 * split between two requests when it fits in one.
 */
export function batchParts(books, size = BATCH_BOOKS) {
  const parts = [];
  let current = [];
  let currentKey = null;
  const ordered = inSets(books);
  ordered.forEach((book, index) => {
    const key = setKey(book);
    if (key !== currentKey) {
      currentKey = key;
      const setSize = ordered.slice(index).findIndex((next) => setKey(next) !== key);
      const remaining = setSize === -1 ? ordered.length - index : setSize;
      if (current.length && current.length + remaining > size && remaining <= size) {
        parts.push(current);
        current = [];
      }
    }
    if (current.length === size) {
      parts.push(current);
      current = [];
    }
    current.push(book);
  });
  if (current.length) parts.push(current);
  return parts;
}

/** The preview as the metadata books/update takes. */
function metadataOf(preview) {
  return {
    title: preview.title,
    subtitle: preview.subtitle,
    authors: preview.authors,
    sortAuthor: preview.sortAuthor,
    language: preview.language,
    publisher: preview.publisher,
    publishedDate: preview.publishedDate,
    description: preview.description,
    tags: preview.tags,
    isbn: preview.isbn,
    identifiers: preview.identifiers,
    seriesName: preview.seriesName,
    seriesIndex: preview.seriesIndex,
  };
}

/** The fields whose shown value the preview changes. */
function changedFields(current, preview) {
  return PREVIEW_ROWS.filter(([, value]) => (value(current) || '') !== (value(preview) || '')).map(([field]) => field);
}

function BookThumb({ book }) {
  return html`
    <span class="batch-book-cover">
      <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
    </span>`;
}

/** One book of the batch: what the AI would set, and on request each field next to what it has now. */
function BatchBookPreview({ book, result, started, waiting, included, open, disabled, onInclude, onOpen }) {
  const preview = result?.preview;
  const changed = preview ? changedFields(result.current, preview) : [];
  const shown = preview || book;
  const line = [authorsLabel(shown.authors), seriesLabel(shown)].filter(Boolean).join(' · ');
  return html`
    <li class=${`batch-book ${started ? '' : 'listed'} ${preview && (!included || !changed.length) ? 'left-out' : ''} ${open ? 'open' : ''}`}>
      ${started && html`
        <label class="batch-book-pick" title=${t('aiBatch.include', { title: shown.title })}>
          <input type="checkbox" checked=${Boolean(preview) && included && changed.length > 0} disabled=${!preview || !changed.length || disabled}
            aria-label=${t('aiBatch.include', { title: shown.title })} onChange=${() => onInclude(book.id)} />
        </label>`}
      <${BookThumb} book=${book} />
      <div class="batch-book-text">
        <p class="batch-book-title">${shown.title}</p>
        <p class="small muted">${line}</p>
        ${waiting && html`<p class="small muted">${t('aiBatch.waiting')}</p>`}
        ${result && !preview && html`<p class="small error-text">${t('aiBatch.noPreview')}</p>`}
        ${preview && preview.tags.length > 0 && html`<p class="small batch-book-tags">${preview.tags.join(', ')}</p>`}
        ${preview && html`
          <button type="button" class="link-button batch-book-toggle" aria-expanded=${open} onClick=${() => onOpen(book.id)}>
            ${changed.length ? t('aiBatch.changes', { count: changed.length }) : t('aiBatch.noChanges')}
            <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
          </button>`}
      </div>
      ${preview && open && html`
        <dl class="ai-preview batch-diff">
          ${PREVIEW_ROWS.map(([field, value]) => {
            const next = value(preview);
            const before = value(result.current);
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
    </li>`;
}

/**
 * Fills in the chosen books with the AI, a few per request, each request
 * carrying the style of the books before it; then shows each book's preview
 * and saves the ones kept.
 */
export function AiBatchFillDialog({ books, batchSize = BATCH_BOOKS, onDone, onClose }) {
  const ordered = useRef(inSets(books)).current;
  const [prompt, setPrompt] = useMetadataPrompt();
  const [editing, setEditing] = useState(false);
  const [results, setResults] = useState(() => new Map());
  const [included, setIncluded] = useState(() => new Set());
  const [open, setOpen] = useState(() => new Set());
  const [running, setRunning] = useState(null);
  const [applying, setApplying] = useState(null);
  const [error, setError] = useState(null);
  const saved = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  async function generate(ids) {
    const chosen = ordered.filter((book) => ids.includes(book.id));
    const parts = batchParts(chosen, batchSize);
    const done = [...results.values()].filter((result) => result.preview && !ids.includes(result.id));
    setError(null);
    setResults((current) => new Map([...current].filter(([id]) => !ids.includes(id))));
    setRunning({ done: 0, total: chosen.length });
    let count = 0;
    for (const part of parts) {
      const keys = new Set(part.map(setKey));
      const examples = [...done.filter((result) => keys.has(setKey(result.book))), ...done.filter((result) => !keys.has(setKey(result.book)))]
        .slice(0, EXAMPLES).map((result) => metadataOf(result.preview));
      let answered = null;
      let failure = null;
      try {
        answered = (await api('ai/metadata-batch', { ids: part.map((book) => book.id), prompt, uiLanguage: language(), examples })).books;
      } catch (caught) {
        failure = caught;
      }
      if (!alive.current) return;
      const entries = part.map((book) => {
        const entry = answered?.find((item) => item.id === book.id);
        return [book.id, { id: book.id, book, current: entry?.current ?? book, preview: entry?.preview ?? null }];
      });
      for (const [, result] of entries) if (result.preview) done.push(result);
      setResults((current) => new Map([...current, ...entries]));
      setIncluded((current) => new Set([...current, ...entries.filter(([, result]) => result.preview).map(([id]) => id)]));
      count += part.length;
      setRunning({ done: count, total: chosen.length });
      if (failure) {
        setError(failure);
        if (FINAL.has(failure.code)) break;
      }
    }
    if (alive.current) setRunning(null);
  }

  /** The books the person kept whose preview changes something. */
  const toApply = () => ordered.filter((book) => {
    const result = results.get(book.id);
    return included.has(book.id) && result?.preview && changedFields(result.current, result.preview).length > 0;
  });

  async function apply() {
    const chosen = toApply();
    setError(null);
    for (let index = 0; index < chosen.length; index += 1) {
      setApplying({ done: index, total: chosen.length });
      try {
        const result = await api('books/update', { id: chosen[index].id, metadata: metadataOf(results.get(chosen[index].id).preview) });
        rememberDetails(result.book);
        saved.current += 1;
        setIncluded((current) => new Set([...current].filter((id) => id !== chosen[index].id)));
      } catch (failure) {
        if (!alive.current) return;
        setError(failure);
        setApplying(null);
        return;
      }
    }
    onDone(saved.current);
  }

  const close = () => (saved.current ? onDone(saved.current) : onClose());
  const toggle = (setter) => (id) => setter((current) => {
    const next = new Set(current);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    return next;
  });
  const working = Boolean(running || applying);
  const started = results.size > 0 || running;
  const missing = ordered.filter((book) => results.has(book.id) && !results.get(book.id).preview).map((book) => book.id);
  const kept = toApply().length;
  // Once filled in, the books show in the order of their new series and numbers.
  const shown = running ? ordered : inSets(ordered.map((book) => {
    const preview = results.get(book.id)?.preview;
    return preview ? { ...preview, id: book.id, book } : { ...book, book };
  })).map((item) => item.book);

  return html`
    <${Dialog} title=${t('aiBatch.fillTitle', { count: books.length })} onClose=${working ? () => {} : close} dismissable=${false}
      className="wide ai-batch-dialog">
      <p class="muted">${t('aiBatch.fillIntro')}</p>
      ${running && html`
        <${AiWorking} label=${t('aiBatch.progress', { done: running.done, total: running.total })} hint=${t('aiBatch.progressHint')} />`}
      ${applying && html`<${AiWorking} label=${t('aiBatch.applying', { done: applying.done, total: applying.total })} />`}
      ${error && html`<${AiError} error=${error} />`}

      <h3 class="lookup-label">${started ? t('ai.previewLabel') : t('aiBatch.books')}</h3>
      <ul class="batch-books">
        ${shown.map((book) => html`
          <${BatchBookPreview} key=${book.id} book=${book} result=${results.get(book.id)} started=${Boolean(started)}
            waiting=${Boolean(running) && !results.has(book.id)}
            included=${included.has(book.id)} open=${open.has(book.id)} disabled=${working}
            onInclude=${toggle(setIncluded)} onOpen=${toggle(setOpen)} />`)}
      </ul>

      <${PromptEditor} id="batch-ai-prompt" label=${t('ai.metadataPromptLabel')} value=${prompt} onChange=${setPrompt}
        open=${editing} onToggle=${() => setEditing(!editing)} disabled=${working} />
      <${AiDataNotice} />
      <div class="actions">
        ${!working && missing.length > 0 && results.size === ordered.length && html`
          <button type="button" class="button" onClick=${() => generate(missing)}>${t('aiBatch.retryMissing')}</button>`}
        ${started && !working && html`
          <button type="button" class="button" disabled=${prompt.trim() === ''} onClick=${() => generate(ordered.map((book) => book.id))}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.regeneratePreview')}
          </button>`}
        ${started && !running
          ? html`
            <button type="button" class="button primary" disabled=${working || kept === 0} onClick=${apply}>
              <span class="icon icon-check" aria-hidden="true"></span>${kept ? t('aiBatch.apply', { count: kept }) : t('action.apply')}
            </button>`
          : html`
            <button type="button" class="button primary" disabled=${working || prompt.trim() === ''} onClick=${() => generate(ordered.map((book) => book.id))}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>${running ? t('ai.generating') : t('ai.generatePreview')}
            </button>`}
      </div>
    <//>`;
}

// The series prompt stays as edited while the page is open, like the others.
let seriesPrompt = null;
// Option A and B take turns between two pairs of styles, as for one book.
const STYLES = [['ai.styleA', 'ai.styleB'], ['ai.styleAAlt', 'ai.styleBAlt']];
let round = 0;

/** What the cover request sends about a book: its details, with the About text when they have arrived. */
async function coverDraft(book) {
  let details = book;
  try {
    details = await loadDetails(book.id);
  } catch {
    // The list's line is enough to draw a cover.
  }
  return {
    title: details.title,
    subtitle: details.subtitle ?? null,
    authors: details.authors || [],
    seriesName: details.seriesName ?? null,
    seriesIndex: details.seriesIndex ?? null,
    language: details.language ?? null,
    tags: details.tags || [],
    description: details.description ?? null,
  };
}

function CoverTile({ book, tile, label, note, status, selected, disabled, onSelect, onRedo }) {
  const candidate = tile?.candidate;
  return html`
    <div class="series-cover">
      <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${selected}
        disabled=${!candidate || disabled} onClick=${onSelect}>
        <span class="cover-option-frame">
          ${candidate
            ? html`<img src=${apiUrl('ai/candidate', { book: book.id, id: candidate.id })} alt=${label} />`
            : tile?.cover
              ? html`<${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />`
              : html`<span class="cover-option-empty"><strong>${label}</strong><span>${status ?? note}</span></span>`}
          ${selected && html`<span class="cover-option-badge">${t('ai.optionSelected')}</span>`}
        </span>
        <span class="cover-option-label">${label}</span>
        ${note && html`<span class="cover-option-note">${note}</span>`}
      </button>
      ${onRedo && html`
        <button type="button" class="link-button series-cover-redo" disabled=${disabled} onClick=${onRedo}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.redo')}
        </button>`}
    </div>`;
}

/**
 * Covers for a series: two looks for its first book, or a book's cover as it
 * is, become the model, and every other book's cover is drawn from that
 * image (same lettering, layout, palette and technique), a couple at a time.
 */
export function AiSeriesCoversDialog({ books, onDone, onClose }) {
  const ordered = useRef(inSets(books)).current;
  const first = ordered[0];
  const [prompt, setPrompt] = useState(() => seriesPrompt ?? t('ai.seriesCoverDefaultPrompt'));
  const [editing, setEditing] = useState(false);
  const [source, setSource] = useState('generate');
  const [options, setOptions] = useState([]);
  const [model, setModel] = useState(null);
  const [tiles, setTiles] = useState(() => new Map());
  const [picked, setPicked] = useState(() => new Set());
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState(null);
  const saved = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  const set = ordered.map((book) => [book.title, seriesLabel(book) ? `(${seriesLabel(book)})` : null].filter(Boolean).join(' '));
  const changePrompt = (value) => {
    seriesPrompt = value;
    setPrompt(value);
  };

  async function generateOptions() {
    const styles = STYLES[round % 2].map((key) => t(key));
    round += 1;
    const pending = [{ key: 'a', label: t('ai.optionA'), style: styles[0] }, { key: 'b', label: t('ai.optionB'), style: styles[1] }];
    setOptions(pending.map((option) => ({ ...option, state: 'running', candidate: null })));
    setModel(null);
    setTiles(new Map());
    setPicked(new Set());
    setError(null);
    setBusy('options');
    const metadata = await coverDraft(first);
    const update = (key, change) => setOptions((current) => current.map((option) => (option.key === key ? { ...option, ...change } : option)));
    await Promise.all(pending.map(async (option) => {
      try {
        const { candidate } = await api('ai/generate-cover', { id: first.id, metadata, prompt, style: option.style, set });
        if (!alive.current) return;
        update(option.key, { state: 'done', candidate });
        setModel((current) => current || { book: first.id, candidate: candidate.id, style: option.style });
      } catch (failure) {
        if (!alive.current) return;
        update(option.key, { state: 'failed' });
        setError(failure);
      }
    }));
    if (alive.current) setBusy(null);
  }

  /** The books drawn from the model: all of them but the one whose cover the model is. */
  const others = ordered.filter((book) => !model || book.id !== model.book);

  async function drawOne(book, metadata) {
    setTiles((current) => new Map(current).set(book.id, { state: 'running' }));
    try {
      const { candidate } = await api('ai/generate-cover', {
        id: book.id, metadata, prompt, style: model.style, set,
        model: model.candidate ? { book: model.book, candidate: model.candidate } : { book: model.book, cover: true },
      });
      if (!alive.current) return true;
      setTiles((current) => new Map(current).set(book.id, { state: 'done', candidate }));
      setPicked((current) => new Set(current).add(book.id));
      return true;
    } catch (failure) {
      if (!alive.current) return true;
      setTiles((current) => new Map(current).set(book.id, { state: 'failed' }));
      setError(failure);
      return !FINAL.has(failure.code) && failure.code !== 'ai_cover_expired';
    }
  }

  async function drawAll(list = others) {
    setError(null);
    setBusy('series');
    setTiles((current) => {
      const next = new Map(current);
      for (const book of list) next.set(book.id, { state: 'pending' });
      return next;
    });
    const queue = [...list];
    let going = true;
    const worker = async () => {
      while (going && queue.length && alive.current) {
        const book = queue.shift();
        const metadata = await coverDraft(book);
        if (!(await drawOne(book, metadata))) going = false;
      }
    };
    await Promise.all(Array.from({ length: Math.min(COVERS_AT_ONCE, list.length) }, worker));
    if (!alive.current) return;
    if (!going) {
      setTiles((current) => {
        const next = new Map(current);
        for (const book of queue) next.delete(book.id);
        return next;
      });
    }
    setBusy(null);
  }

  async function use() {
    const uses = [];
    if (model?.candidate) uses.push({ book: ordered.find((book) => book.id === model.book), candidate: model.candidate });
    for (const book of others) {
      const tile = tiles.get(book.id);
      if (tile?.candidate && picked.has(book.id)) uses.push({ book, candidate: tile.candidate.id });
    }
    setError(null);
    for (let index = 0; index < uses.length; index += 1) {
      setBusy({ done: index, total: uses.length });
      try {
        const result = await api('ai/use-cover', { id: uses[index].book.id, candidate: uses[index].candidate });
        rememberDetails(result.book);
        saved.current += 1;
      } catch (failure) {
        if (!alive.current) return;
        setError(failure);
        setBusy(null);
        return;
      }
    }
    onDone(saved.current);
  }

  function chooseSource(next) {
    setSource(next);
    setModel(null);
    setTiles(new Map());
    setPicked(new Set());
  }

  const working = busy !== null;
  const drawn = tiles.size > 0;
  const toUse = (model?.candidate ? 1 : 0) + others.filter((book) => tiles.get(book.id)?.candidate && picked.has(book.id)).length;
  const optionNote = (option) => (option.state === 'running' ? t('ai.optionGenerating') : option.state === 'failed' ? t('aiBatch.failed') : option.style);
  const tileStatus = (tile) => (!tile || tile.state === 'pending' ? t('ai.optionPending')
    : tile.state === 'running' ? t('ai.optionGenerating') : tile.state === 'failed' ? t('aiBatch.failed') : null);
  const close = () => (saved.current ? onDone(saved.current) : onClose());
  const failedOnes = others.filter((book) => tiles.get(book.id)?.state === 'failed');

  return html`
    <${Dialog} title=${t('aiBatch.coversTitle', { count: books.length })} onClose=${working ? () => {} : close} dismissable=${false}
      className="wide ai-cover-dialog ai-batch-dialog">
      <p class="muted">${t('aiBatch.coversIntro')}</p>
      ${busy === 'options' && html`<${AiWorking} label=${t('ai.progressCovers')} />`}
      ${busy === 'series' && html`
        <${AiWorking} label=${t('aiBatch.progressSeries', { done: others.filter((book) => ['done', 'failed'].includes(tiles.get(book.id)?.state)).length, total: others.length })}
          hint=${t('aiBatch.progressSeriesHint')} />`}
      ${busy && typeof busy === 'object' && html`<${AiWorking} label=${t('aiBatch.applying', { done: busy.done, total: busy.total })} />`}
      ${error && html`<${AiError} error=${error} />`}

      <div class="series-step-head">
        <h3 class="lookup-label">${t('aiBatch.modelStep')}</h3>
        <span class="ai-ratio">${t('ai.aspectRatio')}</span>
      </div>
      ${source === 'generate'
        ? html`
          <p class="small muted">${t('aiBatch.modelHint', { title: first.title })}</p>
          <div class="cover-options two">
            ${(options.length ? options : [{ key: 'a', label: t('ai.optionA'), state: 'pending' }, { key: 'b', label: t('ai.optionB'), state: 'pending' }]).map((option) => html`
              <${CoverTile} key=${option.key} book=${first} tile=${option} label=${option.label}
                note=${option.state === 'pending' ? t('ai.optionPending') : optionNote(option)} disabled=${working}
                selected=${Boolean(option.candidate) && model?.candidate === option.candidate.id}
                onSelect=${() => { setModel({ book: first.id, candidate: option.candidate.id, style: option.style }); setTiles(new Map()); setPicked(new Set()); }} />`)}
          </div>
          ${ordered.some((book) => book.cover) && html`
            <p class="series-source">
              <button type="button" class="link-button" disabled=${working} onClick=${() => chooseSource('current')}>${t('aiBatch.useCurrent')}</button>
            </p>`}`
        : html`
          <p class="small muted">${t('aiBatch.currentHint')}</p>
          <div class="cover-options">
            ${ordered.filter((book) => book.cover).map((book) => html`
              <${CoverTile} key=${book.id} book=${book} tile=${{ cover: true }} label=${book.title} note=${seriesLabel(book) || authorsLabel(book.authors)}
                disabled=${working} selected=${model?.book === book.id}
                onSelect=${() => { setModel({ book: book.id, cover: true, style: t('aiBatch.modelStyle') }); setTiles(new Map()); setPicked(new Set()); }} />`)}
          </div>
          <p class="series-source">
            <button type="button" class="link-button" disabled=${working} onClick=${() => chooseSource('generate')}>${t('aiBatch.useOptions')}</button>
          </p>`}

      ${model && others.length > 0 && html`
        <h3 class="lookup-label">${t('aiBatch.seriesStep')}</h3>
        ${drawn
          ? html`
            <div class="cover-options">
              ${others.map((book) => {
                const tile = tiles.get(book.id);
                return html`
                  <${CoverTile} key=${book.id} book=${book} tile=${tile} label=${book.title} disabled=${working}
                    note=${seriesLabel(book) || authorsLabel(book.authors)} status=${tileStatus(tile)}
                    selected=${Boolean(tile?.candidate) && picked.has(book.id)}
                    onSelect=${() => setPicked((current) => { const next = new Set(current); if (next.has(book.id)) next.delete(book.id); else next.add(book.id); return next; })}
                    onRedo=${tile && ['done', 'failed'].includes(tile.state) ? () => drawAll([book]) : null} />`;
              })}
            </div>`
          : html`<p class="small muted">${t('aiBatch.seriesHint', { count: others.length })}</p>`}`}

      <${PromptEditor} id="series-cover-prompt" label=${t('ai.coverPromptLabel')} value=${prompt} onChange=${changePrompt}
        open=${editing} onToggle=${() => setEditing(!editing)} disabled=${working} />
      <${AiDataNotice} kind="image" />
      <div class="actions">
        ${source === 'generate' && html`
          <button type="button" class="button" disabled=${working || prompt.trim() === ''} onClick=${generateOptions}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'options' ? t('ai.generating') : options.length ? t('ai.regenerate') : t('aiBatch.generateOptions')}
          </button>`}
        ${model && others.length > 0 && !drawn && html`
          <button type="button" class="button primary" disabled=${working || prompt.trim() === ''} onClick=${() => drawAll()}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.generateRest', { count: others.length })}
          </button>`}
        ${drawn && !working && failedOnes.length > 0 && html`
          <button type="button" class="button" onClick=${() => drawAll(failedOnes)}>${t('aiBatch.retryFailed')}</button>`}
        ${(drawn || (model?.candidate && others.length === 0)) && html`
          <button type="button" class="button primary" disabled=${working || toUse === 0} onClick=${use}>
            ${t('aiBatch.useCovers', { count: toUse })}
          </button>`}
      </div>
    <//>`;
}

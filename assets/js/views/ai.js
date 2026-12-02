// The AI features with the person's own OpenAI API key (the app's
// OpenAiApiService): the key in Settings, the AI tab of the metadata dialog,
// and the pieces the cover dialog shares with it. Nothing changes in a book
// until the person applies a preview (and saves) or uses a cover.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { languageName } from '../languages.js';
import { coverUrl, displayDescription, formatSeriesIndex, placeholderTone } from '../format.js';
import { ChoiceGroup, Notice, PasswordField, Progress } from './common.js';

let known = null;
let asking = null;
let generation = 0;

/** Forgets the answer, for the next account to sign in on this page. */
export function resetAiStatus() {
  known = null;
  asking = null;
  generation += 1;
}

/**
 * Whether this account has an API key ({ hasApiKey }), or null until the
 * server answered. Asked once per visit: Settings › AI updates it when the
 * key changes here.
 */
export function useAiStatus() {
  const [status, setStatus] = useState(known);
  useEffect(() => {
    if (known) return undefined;
    let alive = true;
    const mine = generation;
    asking ??= api('ai').then((result) => {
      if (mine === generation) known = result.ai;
      return result.ai;
    }).finally(() => { if (mine === generation) asking = null; });
    asking.then((ai) => { if (alive) setStatus(ai); }, () => {});
    return () => { alive = false; };
  }, []);
  return status;
}

/** The AI part of Settings: the OpenAI API key, kept sealed on this server. */
export function AiSection() {
  const [status, setStatus] = useState(null);
  const [key, setKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);

  function remember(next) {
    known = next;
    setStatus(next);
  }

  useEffect(() => {
    api('ai').then((result) => remember(result.ai), setError);
  }, []);

  async function run(route, body, message) {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      remember((await api(route, body)).ai);
      setKey('');
      setNotice(message);
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  const save = (event) => {
    event.preventDefault();
    run('ai/key', { apiKey: key }, t('ai.keySaved'));
  };

  async function chooseTextLanguage(value) {
    setError(null);
    setNotice(null);
    remember({ ...status, textLanguage: value });
    try {
      remember((await api('ai/text-language', { value })).ai);
    } catch (failure) {
      setError(failure);
    }
  }

  return html`
    <section class="settings-section ai-settings" id="ai-settings">
      <h2 class="section-title">${t('ai.title')}</h2>
      <p>${t('ai.intro')}</p>
      ${status
        ? html`
          <form class="kindle-group" onSubmit=${save}>
            <h3 class="group-title">${t('ai.keyHeading')}</h3>
            <p class=${`kindle-state ${status.hasApiKey ? 'ready' : ''}`}>${status.hasApiKey ? t('ai.keyConfigured') : t('ai.keyMissing')}</p>
            <${PasswordField} id="openai-key" label=${status.hasApiKey ? t('ai.keyReplaceLabel') : t('ai.keyLabel')} value=${key} onInput=${setKey}
              autocomplete="off" required=${false} maxLength=${1024} hint=${t('ai.keyHint')} />
            <p class="hint ai-key-link">
              <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">${t('ai.keyLink')}</a>
            </p>
            <div class="actions">
              <button type="submit" class="button primary" disabled=${busy || key.trim() === ''}>${t('ai.keySave')}</button>
              <button type="button" class="button quiet" disabled=${busy || !status.hasApiKey}
                onClick=${() => run('ai/key-clear', {}, t('ai.keyCleared'))}>${t('ai.keyClear')}</button>
            </div>
          </form>
          <div class="kindle-group ai-text-language">
            <${ChoiceGroup} name="ai-text-language" label=${t('ai.textLanguage')} value=${status.textLanguage || 'book'}
              onChange=${chooseTextLanguage} disabled=${busy} options=${[
                { value: 'book', label: t('ai.textLanguageBook') },
                { value: 'app', label: t('ai.textLanguageApp') },
              ]} />
            <p class="hint">${t('ai.textLanguageHint')}</p>
          </div>
          ${status.hasApiKey && html`<${AiModelSettings} status=${status} onStatus=${remember} />`}`
        : !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${notice && html`<${Notice} tone="success">${notice}<//>`}
    </section>`;
}

const EFFORTS = [['low', 'ai.effortLow'], ['medium', 'ai.effortMedium'], ['high', 'ai.effortHigh']];
const QUALITIES = [['auto', 'ai.qualityAuto'], ['low', 'ai.qualityLow'], ['medium', 'ai.qualityMedium'], ['high', 'ai.qualityHigh']];
const effortLabel = (value) => t((EFFORTS.find(([key]) => key === value) || EFFORTS[1])[1]);

/** A model to choose: "The newest" (the default), then each model the key lists. */
function ModelSelect({ id, label, value, models, newest, onChange, disabled }) {
  const ids = models.map((model) => model.id);
  if (value && !ids.includes(value)) ids.unshift(value);
  return html`
    <div class="field">
      <label for=${id}>${label}</label>
      <select id=${id} value=${value || ''} disabled=${disabled} onChange=${(event) => onChange(event.currentTarget.value)}>
        <option value="">${newest ? t('ai.newestModel', { model: newest }) : t('ai.newestModelUnknown')}</option>
        ${ids.map((model) => html`<option value=${model}>${model}</option>`)}
      </select>
    </div>`;
}

/**
 * The models that write the text and draw the covers, from the list the
 * API key gives: the newest unless one is chosen, with the text's effort
 * and the covers' quality.
 */
function AiModelSettings({ status, onStatus }) {
  const [list, setList] = useState(null);
  const [error, setError] = useState(null);
  const [saving, setSaving] = useState(false);
  useEffect(() => {
    let alive = true;
    setError(null);
    api('ai/models').then((result) => {
      if (!alive) return;
      setList(result.models);
      onStatus(result.ai);
    }, (failure) => { if (alive) setError(failure); });
    return () => { alive = false; };
  }, []);

  async function choose(change) {
    setSaving(true);
    setError(null);
    onStatus({ ...status, ...change });
    try {
      onStatus((await api('ai/models', change)).ai);
    } catch (failure) {
      setError(failure);
    } finally {
      setSaving(false);
    }
  }

  const textModel = status.textModel || list?.newest?.text || status.inUse?.text;
  const listed = list?.text.find((model) => model.id === textModel);
  const reasoning = listed ? listed.reasoning : status.inUse?.reasoning !== false;
  return html`
    <div class="kindle-group ai-models">
      <h3 class="group-title">${t('ai.modelsHeading')}</h3>
      ${!list && !error && html`<p class="hint">${t('ai.modelsLoading')}</p>`}
      <${ModelSelect} id="ai-text-model" label=${t('ai.textModel')} value=${status.textModel} models=${list?.text || []}
        newest=${list?.newest?.text || status.inUse?.text} disabled=${saving || !list} onChange=${(value) => choose({ textModel: value })} />
      <${ChoiceGroup} name="ai-text-effort" label=${t('ai.textEffort')} value=${status.textEffort || 'medium'} disabled=${saving || !reasoning}
        onChange=${(value) => choose({ textEffort: value })} options=${EFFORTS.map(([value, key]) => ({ value, label: t(key) }))} />
      <p class="hint">${reasoning ? t('ai.effortHint') : t('ai.effortNone')}</p>
      <${ModelSelect} id="ai-image-model" label=${t('ai.imageModel')} value=${status.imageModel} models=${list?.image || []}
        newest=${list?.newest?.image || status.inUse?.image} disabled=${saving || !list} onChange=${(value) => choose({ imageModel: value })} />
      <${ChoiceGroup} name="ai-image-quality" label=${t('ai.imageQuality')} value=${status.imageQuality || 'auto'} disabled=${saving}
        onChange=${(value) => choose({ imageQuality: value })} options=${QUALITIES.map(([value, key]) => ({ value, label: t(key) }))} />
      <p class="hint">${t('ai.modelsHint')}</p>
      ${error && html`<${Notice} tone="danger">${t('ai.modelsFailed')} ${errorText(error)}<//>`}
    </div>`;
}

/** The time a request has been running, as m:ss, since an answer checked on the web can take a minute. */
function useElapsed() {
  const [seconds, setSeconds] = useState(0);
  useEffect(() => {
    const started = Date.now();
    const timer = setInterval(() => setSeconds(Math.floor((Date.now() - started) / 1000)), 1000);
    return () => clearInterval(timer);
  }, []);
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/** AiGeneratingStatus: what is running, for how long, and an optional hint under the bar. */
export function AiWorking({ label, hint }) {
  const elapsed = useElapsed();
  return html`
    <div class="ai-working">
      <p class="ai-working-line"><span>${label}</span><span class="ai-elapsed">${elapsed}</span></p>
      <${Progress} label=${label} />
      ${hint && html`<p class="small muted">${hint}</p>`}
    </div>`;
}

/** AiErrorMessage: why a request failed, with OpenAI's own words when the reason is not a known one. */
export function AiError({ error }) {
  const detail = error.code === 'ai_request_failed' && typeof error.details?.detail === 'string' ? error.details.detail.trim() : '';
  return html`
    <${Notice} tone="danger">
      <p>${errorText(error.code === 'ai_request_failed' ? { code: error.code } : error)}</p>
      ${detail && html`<p class="small server-reply">${detail}</p>`}
    <//>`;
}

/** AiDataNoticeToggle: which account pays, and what is sent, one tap away. */
/** What a request sends, and the model it goes to ('text' or 'image') as Settings left it. */
export function AiDataNotice({ kind = 'text' }) {
  const [open, setOpen] = useState(false);
  const status = useAiStatus();
  const textModel = status?.textModel || status?.inUse?.text;
  const imageModel = status?.imageModel || status?.inUse?.image;
  const model = kind === 'image' ? imageModel : textModel;
  const effort = kind !== 'image' && status?.inUse?.reasoning !== false && status?.textEffort;
  // Covers: the text model researches the book and plans the covers, the image model draws them.
  const lines = kind === 'cover'
    ? [textModel && (effort ? t('ai.planModelInUseEffort', { model: textModel, effort: effortLabel(effort) }) : t('ai.planModelInUse', { model: textModel })),
      imageModel && t('ai.coverModelInUse', { model: imageModel })]
    : [model && (effort ? t('ai.modelInUseEffort', { model, effort: effortLabel(effort) }) : t('ai.modelInUse', { model }))];
  return html`
    <div class="ai-data">
      <button type="button" class="ai-data-toggle" aria-expanded=${open} onClick=${() => setOpen(!open)}>
        <span class="icon icon-info" aria-hidden="true"></span>
        <span>${t('ai.usingApiKey')}</span>
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        ${lines.filter(Boolean).map((line) => html`<p class="small">${line}</p>`)}
        <p class="small muted">${t('ai.disclosure')}</p>`}
    </div>`;
}

/** Failures that the next request would meet as well, so a run of requests stops at them. */
export const FINAL_FAILURES = new Set(['ai_not_configured', 'ai_key_rejected', 'ai_quota', 'ai_needs_curl', 'not_signed_in']);

/** The equal buttons the app uses to switch a dialog between sources or modes. */
export function SourceSwitch({ options, value, onChange, disabled = false }) {
  return html`
    <div class="source-switch" role="group">
      ${options.map((option) => html`
        <button type="button" class="button" aria-pressed=${option.value === value}
          disabled=${disabled && option.value !== value} onClick=${() => onChange(option.value)}>${option.label}</button>`)}
    </div>`;
}

// The notes stay as written while the page is open.
let metadataNotes = '';

/** The person's notes for the metadata, shared by one book's preview and the batch's. */
export function useMetadataNotes() {
  const [notes, setNotes] = useState(metadataNotes);
  return [notes, (value) => {
    metadataNotes = value;
    setNotes(value);
  }];
}

/** The person's notes, which add to the built-in instructions and come before them. */
export function MetadataNotes({ id, value, onChange, disabled }) {
  return html`
    <div class="field ai-notes">
      <label for=${id}>${t('ai.notesLabel')}</label>
      <textarea id=${id} rows="2" maxlength="1000" placeholder=${t('ai.metadataNotesPlaceholder')} value=${value} disabled=${disabled}
        onInput=${(event) => onChange(event.currentTarget.value)}></textarea>
    </div>`;
}

// Books of the library chosen as the style the AI keeps: the covers of a series' other books for its new covers, and
// the details of the series' other books (or the author's) for the text. They stay chosen for the series while the
// page is open, so the next book of it starts with them.
const keptPicks = new Map();
const pickName = (name) => String(name || '').trim().replace(/\s+/g, ' ').toLowerCase();
const PICK_ROUTES = { covers: ['ai/series-covers', 'covers'], books: ['ai/series-books', 'books'] };

/**
 * The library's books related to these ones (the other books of their
 * series, and for 'books' then the others by their authors) and those the
 * person chose, in the list's order.
 */
export function useLibraryPicks(kind, ids, seriesName, authors = []) {
  const key = `${kind}:${pickName(seriesName) || pickName(authors[0])}`;
  const [books, setBooks] = useState(null);
  const [chosen, setChosen] = useState(() => keptPicks.get(key) || []);
  useEffect(() => {
    let alive = true;
    const [route, field] = PICK_ROUTES[kind];
    api(route, { ids, seriesName: seriesName || undefined, authors: authors.length ? authors : undefined }).then((result) => {
      if (alive) setBooks(result[field]);
    }, () => {
      if (alive) setBooks([]);
    });
    return () => { alive = false; };
  }, []);
  const choose = (next) => {
    keptPicks.set(key, next);
    setChosen(next);
  };
  const listed = books || [];
  const ordered = listed.filter((book) => chosen.includes(book.id)).map((book) => book.id);
  return { books, chosen: ordered, choose, picked: listed.filter((book) => chosen.includes(book.id)) };
}

/** The books to tick as the style to keep, in one row of covers that scrolls sideways. */
export function LibraryPicks({ picks, max, title, hint, chosenText, disabled }) {
  const { books, chosen, choose } = picks;
  if (!books || !books.length) return null;
  const toggle = (id) => choose(chosen.includes(id) ? chosen.filter((other) => other !== id) : [...chosen, id]);
  const full = chosen.length >= max;
  return html`
    <section class="series-references">
      <h3 class="series-references-title">${title}</h3>
      <p class="hint">${chosen.length ? chosenText : hint}</p>
      <div class="series-references-row" role="group" aria-label=${title}>
        ${books.map((book) => {
          const on = chosen.includes(book.id);
          const number = book.sameSeries !== false ? formatSeriesIndex(book.seriesIndex) : '';
          return html`
            <button type="button" key=${book.id} class=${`series-reference ${on ? 'selected' : ''}`} aria-pressed=${on}
              disabled=${disabled || (!on && full)} title=${book.title} onClick=${() => toggle(book.id)}>
              <span class="series-reference-frame">
                ${book.cover
                  ? html`<img src=${coverUrl(book.id, book.cover)} alt=${book.title} loading="lazy" />`
                  : html`<span class=${`cover placeholder series-reference-blank tone-${placeholderTone(book.id)}`}>
                      <span class="placeholder-title">${book.title}</span>
                    </span>`}
                ${on && html`<span class="series-reference-check"><span class="icon icon-check" aria-hidden="true"></span></span>`}
              </span>
              <span class="series-reference-label">${number ? `#${number}` : book.title}</span>
            </button>`;
        })}
      </div>
    </section>`;
}

/** Books of the library whose details are the style to keep, for the text and details of one book or a batch. */
export const MAX_STYLE_REFERENCES = 6;

export function StylePicks({ picks, disabled }) {
  return html`
    <${LibraryPicks} picks=${picks} max=${MAX_STYLE_REFERENCES} disabled=${disabled} title=${t('ai.keepStyleHeading')}
      hint=${t('ai.keepStyleHint', { count: MAX_STYLE_REFERENCES })} chosenText=${t('ai.keepStyleChosen', { count: picks.chosen.length })} />`;
}

/** Each field of a preview as it is shown, for one book's preview and the batch's. */
export const PREVIEW_ROWS = [
  ['title', (p) => p.title],
  ['subtitle', (p) => p.subtitle],
  ['authors', (p) => p.authors.join(', ')],
  ['sortAuthor', (p) => p.sortAuthor],
  ['series', (p) => p.seriesName],
  ['seriesIndex', (p) => formatSeriesIndex(p.seriesIndex)],
  ['language', (p) => (p.language ? languageName(p.language) : null)],
  ['publisher', (p) => p.publisher],
  ['publishedDate', (p) => p.publishedDate],
  ['tags', (p) => p.tags.join(', ')],
  ['isbn', (p) => p.isbn],
  ['description', (p) => displayDescription(p.description)],
];

/** MetadataPreviewContent: every field as the preview would set it. */
function PreviewRows({ preview }) {
  if (!preview) return html`<p class="muted">${t('ai.previewEmpty')}</p>`;
  return html`
    <dl class="ai-preview">
      ${PREVIEW_ROWS.map(([field, value]) => {
        const text = value(preview);
        return html`
          <div class=${field === 'description' ? 'wide' : ''}>
            <dt>${t(`edit.field.${field}`)}</dt>
            <dd class=${`${text ? '' : 'muted'} ${field === 'description' ? 'clamp' : ''}`}>${text || '-'}</dd>
          </div>`;
      })}
    </dl>`;
}

/**
 * The AI tab of the metadata dialog: a preview of the book's details, filled
 * and checked on the web from what is in the editor. Applying it puts every
 * field into the editor; saving keeps them.
 */
export function AiMetadataPanel({ bookId, draft, onApply }) {
  const [notes, setNotes] = useMetadataNotes();
  const styles = useLibraryPicks('books', [bookId], draft.seriesName, draft.authors);
  const [preview, setPreview] = useState(null);
  const [running, setRunning] = useState(false);
  const [error, setError] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  async function generate() {
    setRunning(true);
    setError(null);
    try {
      const result = await api('ai/metadata', {
        id: bookId, metadata: draft, prompt: t('ai.metadataDefaultPrompt'), notes, uiLanguage: language(),
        references: styles.chosen.length ? styles.chosen : undefined,
      });
      if (alive.current) setPreview(result.preview);
    } catch (failure) {
      if (alive.current) setError(failure);
    } finally {
      if (alive.current) setRunning(false);
    }
  }

  const ready = preview && !running;

  return html`
    <h3 class="lookup-label">${t('ai.previewLabel')}</h3>
    ${running && html`<${AiWorking} label=${t('ai.progressMetadata')} hint=${t('ai.metadataHint')} />`}
    ${!running && error && html`<${AiError} error=${error} />`}
    ${!running && html`<${PreviewRows} preview=${preview} />`}
    <${StylePicks} picks=${styles} disabled=${running} />
    <${MetadataNotes} id=${`${bookId}-ai-notes`} value=${notes} onChange=${setNotes} disabled=${running} />
    <${AiDataNotice} />
    <div class="actions">
      ${ready && html`
        <button type="button" class="button" onClick=${generate}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.regeneratePreview')}
        </button>`}
      ${ready
        ? html`
          <button type="button" class="button primary" onClick=${() => onApply(preview)}>
            <span class="icon icon-check" aria-hidden="true"></span>${t('ai.applyPreview')}
          </button>`
        : html`
          <button type="button" class="button primary" disabled=${running} onClick=${generate}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${running ? t('ai.generating') : t('ai.generatePreview')}
          </button>`}
    </div>`;
}

/** applyMetadataPreview in the app: the preview replaces the editor's fields; identifiers stay as they are. */
export function applyPreview(draft, preview) {
  const text = (value) => (value === null || value === undefined ? '' : String(value));
  return {
    ...draft,
    title: preview.title,
    subtitle: text(preview.subtitle),
    authors: preview.authors.join(', '),
    sortAuthor: text(preview.sortAuthor),
    seriesName: text(preview.seriesName),
    seriesIndex: text(preview.seriesIndex),
    language: preview.language ? languageName(preview.language) : '',
    publisher: text(preview.publisher),
    publishedDate: text(preview.publishedDate),
    tags: preview.tags.join(', '),
    isbn: text(preview.isbn),
    description: text(preview.description),
  };
}

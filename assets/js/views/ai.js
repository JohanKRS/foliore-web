// The AI features with the person's own OpenAI API key (the app's
// OpenAiApiService): the key in Settings, and the pieces the metadata dialog
// (ai-metadata.js) and the cover dialog share. Nothing changes in a book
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

/** Forgets the answer and cached AI form picks, for the next account to sign in on this page. */
export function resetAiStatus() {
  known = null;
  asking = null;
  generation += 1;
  metadataNotes = '';
  keptPicks.clear();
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
          ${status.hasApiKey && html`<${AiModelSettings} status=${status} onStatus=${remember} onTextLanguage=${chooseTextLanguage} />`}`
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

// The languages the voice conversation can be set to speak, besides the page's and the book's.
const VOICE_LANGUAGES = ['pt-BR', 'pt-PT', 'en-US', 'en-GB', 'es', 'fr', 'de', 'it', 'nl', 'pl', 'sv', 'da', 'nb', 'fi', 'cs', 'el', 'tr', 'ru', 'uk',
  'ar', 'he', 'hi', 'id', 'vi', 'th', 'ja', 'ko', 'zh-CN'];
const VOICES = ['marin', 'cedar', 'alloy', 'ash', 'ballad', 'coral', 'echo', 'sage', 'shimmer', 'verse'];
const voiceName = (voice) => voice.charAt(0).toUpperCase() + voice.slice(1);

/** A text model and its effort, for one use; no effort for a model without one. */
function TextModel({ id, label, model, effort, list, newest, inUse, disabled, onModel, onEffort }) {
  const shown = model || newest || inUse;
  const listed = list?.text.find((item) => item.id === shown);
  const reasoning = listed ? listed.reasoning : true;
  return html`
    <${ModelSelect} id=${`${id}-model`} label=${label} value=${model} models=${list?.text || []} newest=${newest || inUse}
      disabled=${disabled || !list} onChange=${onModel} />
    <${ChoiceGroup} name=${`${id}-effort`} label=${t('ai.effortLabel')} value=${effort} disabled=${disabled || !reasoning}
      onChange=${onEffort} options=${EFFORTS.map(([value, key]) => ({ value, label: t(key) }))} />
    ${!reasoning && html`<p class="hint">${t('ai.effortNone')}</p>`}`;
}

/**
 * The models of each use, from the list the API key gives: the newest
 * unless one is chosen. The covers' text model and effort, image model
 * and quality; the book's details', with the language of their tags and
 * About; the conversation in the reader's; and the voice conversation's
 * model, language and voice.
 */
function AiModelSettings({ status, onStatus, onTextLanguage }) {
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

  const newest = list?.newest?.text;
  const page = languageName(language()) || language();
  const languages = VOICE_LANGUAGES.map((code) => [code, languageName(code) || code]).sort((a, b) => a[1].localeCompare(b[1], language()));
  const voiceLanguage = status.voiceLanguage || '';
  if (voiceLanguage && voiceLanguage !== 'book' && !VOICE_LANGUAGES.includes(voiceLanguage)) languages.unshift([voiceLanguage, languageName(voiceLanguage) || voiceLanguage]);
  return html`
    <div class="ai-models">
      ${!list && !error && html`<p class="hint">${t('ai.modelsLoading')}</p>`}
      ${error && html`<${Notice} tone="danger">${t('ai.modelsFailed')} ${errorText(error)}<//>`}
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupCovers')}</h3>
        <${TextModel} id="ai-text" label=${t('ai.textModel')} model=${status.textModel} effort=${status.textEffort || 'medium'} list=${list}
          newest=${newest} inUse=${status.inUse?.text} disabled=${saving}
          onModel=${(value) => choose({ textModel: value })} onEffort=${(value) => choose({ textEffort: value })} />
        <${ModelSelect} id="ai-image-model" label=${t('ai.imageModel')} value=${status.imageModel} models=${list?.image || []}
          newest=${list?.newest?.image || status.inUse?.image} disabled=${saving || !list} onChange=${(value) => choose({ imageModel: value })} />
        <${ChoiceGroup} name="ai-image-quality" label=${t('ai.imageQuality')} value=${status.imageQuality || 'auto'} disabled=${saving}
          onChange=${(value) => choose({ imageQuality: value })} options=${QUALITIES.map(([value, key]) => ({ value, label: t(key) }))} />
      </div>
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupMetadata')}</h3>
        <${TextModel} id="ai-metadata" label=${t('ai.modelLabel')} model=${status.metadataModel} effort=${status.metadataEffort || 'medium'} list=${list}
          newest=${newest} inUse=${status.inUse?.metadata} disabled=${saving}
          onModel=${(value) => choose({ metadataModel: value })} onEffort=${(value) => choose({ metadataEffort: value })} />
        <${ChoiceGroup} name="ai-text-language" label=${t('ai.textLanguage')} value=${status.textLanguage || 'book'}
          onChange=${onTextLanguage} disabled=${saving} options=${[
            { value: 'book', label: t('ai.textLanguageBook') },
            { value: 'app', label: t('ai.textLanguageApp') },
          ]} />
      </div>
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupChat')}</h3>
        <${TextModel} id="ai-chat" label=${t('ai.modelLabel')} model=${status.chatModel} effort=${status.chatEffort || 'low'} list=${list}
          newest=${newest} inUse=${status.inUse?.chat} disabled=${saving}
          onModel=${(value) => choose({ chatModel: value })} onEffort=${(value) => choose({ chatEffort: value })} />
      </div>
      <div class="kindle-group">
        <h3 class="group-title">${t('ai.groupVoice')}</h3>
        <${ModelSelect} id="ai-voice-model" label=${t('ai.modelLabel')} value=${status.voiceModel} models=${list?.voice || []}
          newest=${list?.newest?.voice || status.inUse?.voice} disabled=${saving || !list} onChange=${(value) => choose({ voiceModel: value })} />
        ${list && !list.voice?.length && html`<p class="hint">${t('ai.voiceNone')}</p>`}
        <div class="field">
          <label for="ai-voice-language">${t('ai.voiceLanguage')}</label>
          <select id="ai-voice-language" value=${voiceLanguage} disabled=${saving} onChange=${(event) => choose({ voiceLanguage: event.currentTarget.value })}>
            <option value="">${t('ai.voiceLanguagePage', { language: page })}</option>
            <option value="book">${t('ai.voiceLanguageBook')}</option>
            ${languages.map(([code, name]) => html`<option value=${code}>${name}</option>`)}
          </select>
        </div>
        <${VoicePicker} value=${status.voice || 'marin'} language=${voiceLanguage} disabled=${saving} onChange=${(value) => choose({ voice: value })} />
      </div>
    </div>`;
}

/** The voices to choose from, each with a short sample in the language chosen, said by the voice conversation's model. */
function VoicePicker({ value, language: spoken, disabled, onChange }) {
  const [playing, setPlaying] = useState(null);
  const [failed, setFailed] = useState(null);
  const sample = useRef(null);
  const playToken = useRef(0);
  useEffect(() => () => {
    playToken.current += 1;
    sample.current?.stop();
  }, []);
  function play(voice) {
    playToken.current += 1;
    const token = playToken.current;
    sample.current?.stop();
    sample.current = null;
    if (playing === voice) {
      setPlaying(null);
      return;
    }
    setFailed(null);
    setPlaying(voice);
    import('../reader/voice-call.js').then(({ playSample }) => {
      if (playToken.current !== token) return;
      const now = playSample(voice, spoken === 'book' || !spoken ? language() : spoken);
      sample.current = now;
      now.done.then(() => {
        setPlaying((current) => (current === voice && sample.current === now ? null : current));
      }, () => {
        if (sample.current !== now) return;
        setFailed(voice);
        setPlaying((current) => (current === voice ? null : current));
      });
    }, () => {
      if (playToken.current !== token) return;
      setFailed(voice);
      setPlaying((current) => (current === voice ? null : current));
    });
  }
  return html`
    <div class="field">
      <span class="field-label" id="ai-voice-label">${t('ai.voiceLabel')}</span>
      <div class="voice-choices" role="radiogroup" aria-labelledby="ai-voice-label">
        ${VOICES.map((voice) => html`
          <div key=${voice} class=${`voice-choice ${value === voice ? 'selected' : ''}`}>
            <button type="button" role="radio" aria-checked=${value === voice} class="voice-name" disabled=${disabled} onClick=${() => onChange(voice)}>
              ${voiceName(voice)}
            </button>
            <button type="button" class="icon-button" aria-label=${t(playing === voice ? 'ai.voiceStop' : 'ai.voicePlay', { voice: voiceName(voice) })}
              title=${failed === voice ? t('ai.voiceSampleFailed') : null} onClick=${() => play(voice)}>
              <span class=${`icon ${playing === voice ? 'icon-stop' : failed === voice ? 'icon-info' : 'icon-play'}`} aria-hidden="true"></span>
            </button>
          </div>`)}
      </div>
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

/** AiGeneratingStatus: what is running, and for how long. */
export function AiWorking({ label }) {
  const elapsed = useElapsed();
  return html`
    <div class="ai-working">
      <p class="ai-working-line"><span>${label}</span><span class="ai-elapsed">${elapsed}</span></p>
      <${Progress} label=${label} />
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
  // The book's details ('text') have their own text model; finding covers ('find') and drawing them use the covers'.
  const details = kind === 'text';
  const textModel = details ? status?.metadataModel || status?.inUse?.metadata : status?.textModel || status?.inUse?.text;
  const imageModel = status?.imageModel || status?.inUse?.image;
  const model = kind === 'image' ? imageModel : textModel;
  const effort = kind !== 'image' && (details ? status?.inUse?.metadataReasoning !== false && status?.metadataEffort
    : status?.inUse?.reasoning !== false && status?.textEffort);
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
// the details of the series' other books (or the author's) for the text. The details stay chosen for the series while
// the page is open, so the next book of it starts with them; covers start with none chosen each time (kept false).
const keptPicks = new Map();
const pickName = (name) => String(name || '').trim().replace(/\s+/g, ' ').toLowerCase();
const PICK_ROUTES = { covers: ['ai/series-covers', 'covers'], books: ['ai/series-books', 'books'] };

/**
 * The library's books related to these ones (the other books of their
 * series, and for 'books' then the others by their authors) and those the
 * person chose, in the list's order.
 */
export function useLibraryPicks(kind, ids, seriesName, authors = [], { kept = true } = {}) {
  const key = `${kind}:${pickName(seriesName) || pickName(authors[0])}`;
  const [books, setBooks] = useState(null);
  const [chosen, setChosen] = useState(() => (kept && keptPicks.get(key)) || []);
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
    if (kept) keptPicks.set(key, next);
    setChosen(next);
  };
  const listed = books || [];
  const ordered = listed.filter((book) => chosen.includes(book.id)).map((book) => book.id);
  return { books, chosen: ordered, choose, picked: listed.filter((book) => chosen.includes(book.id)) };
}

/** The books to tick as the style to keep, in one row of covers that scrolls sideways. */
export function LibraryPicks({ picks, max, title, chosenText, disabled }) {
  const { books, chosen, choose } = picks;
  if (!books || !books.length) return null;
  const toggle = (id) => choose(chosen.includes(id) ? chosen.filter((other) => other !== id) : [...chosen, id]);
  const full = chosen.length >= max;
  return html`
    <section class="series-references">
      <h3 class="series-references-title">${title}</h3>
      ${chosen.length > 0 && html`<p class="hint">${chosenText}</p>`}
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
      chosenText=${t('ai.keepStyleChosen', { count: picks.chosen.length })} />`;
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

/** MetadataPreviewContent: every field as the preview would set it; the ones the conversation just changed are marked. */
export function PreviewRows({ preview, changed = null }) {
  if (!preview) return html`<p class="muted">${t('ai.previewEmpty')}</p>`;
  return html`
    <dl class="ai-preview">
      ${PREVIEW_ROWS.map(([field, value]) => {
        const text = value(preview);
        return html`
          <div class=${`${field === 'description' ? 'wide' : ''} ${changed && changed.has(field) ? 'changed' : ''}`}>
            <dt>${t(`edit.field.${field}`)}</dt>
            <dd class=${`${text ? '' : 'muted'} ${field === 'description' ? 'clamp' : ''}`}>${text || '-'}</dd>
          </div>`;
      })}
    </dl>`;
}

/** The fields whose shown value differs between two previews. */
export const changedFields = (before, after) => PREVIEW_ROWS
  .filter(([, value]) => (before ? value(before) || '' : '') !== (value(after) || '')).map(([field]) => field);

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

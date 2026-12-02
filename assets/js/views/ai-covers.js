// The app's cover dialog (CoverGenerationDialog) with an OpenAI API key:
// find covers already published for the book, draw from one to four new
// ones, or redraw the cover the book has at a better quality. A new cover
// starts from what the AI learns about the book on the web and from the
// style tags and notes the person chose; it never starts from the cover in
// the library. Using one replaces the book's cover right away, as in the app.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { t } from '../i18n.js';
import { coverUrl, formatSeriesIndex } from '../format.js';
import { ChoiceGroup, Dialog } from './common.js';
import { AiDataNotice, AiError, AiWorking, FINAL_FAILURES, SourceSwitch } from './ai.js';

/** Covers drawn at the same time: each one holds one of the host's PHP processes for up to a minute or two. */
export const COVERS_AT_ONCE = 2;
/** The style tags (CoverDesign::TAGS), which mix. */
const TAGS = ['classic', 'retro', 'typographic', 'minimal', 'illustrated', 'photographic', 'painterly', 'collage',
  'modernist', 'artdeco', 'pulp', 'gothic', 'printmaking', 'surreal', 'abstract', 'playful'];
/** The kinds of idea of the versions drawn together (CoverDesign::VERSIONS), taken in turns. */
const VERSIONS = ['symbol', 'lettering', 'place', 'pattern', 'metaphor', 'detail'];
const COUNTS = [1, 2, 3, 4];
let turn = 0;

/** The next kinds of idea, so "Generate new ones" brings other ones. */
export function nextVersions(count) {
  const keys = Array.from({ length: count }, (_, index) => VERSIONS[(turn + index) % VERSIONS.length]);
  turn += count;
  return keys;
}

// The tags, notes and counts stay as chosen while the page is open, for one book and for a series.
const kept = { tags: [], notes: '', versions: 2, sets: 2 };

export function useCoverChoices() {
  const [choices, setChoices] = useState(() => ({ ...kept }));
  return [choices, (change) => {
    Object.assign(kept, change);
    setChoices((current) => ({ ...current, ...change }));
  }];
}

/** What a cover request sends of the person's choices. */
export const styleOf = (choices) => ({ tags: choices.tags, notes: choices.notes.trim() || undefined });

// What the AI learned about each book on the web, asked once per book while the page is open.
const briefs = new Map();

/**
 * The research the covers of a book start from. Without it a cover is still
 * drawn from the book's details; only a failure every request would meet
 * stops the covers.
 */
export async function coverBrief(bookId, metadata) {
  const key = JSON.stringify([bookId, metadata.title, metadata.authors, metadata.seriesName]);
  if (!briefs.has(key)) {
    briefs.set(key, api('ai/cover-brief', { id: bookId, metadata }).then((result) => result.brief, (failure) => {
      briefs.delete(key);
      throw failure;
    }));
  }
  try {
    return await briefs.get(key);
  } catch (failure) {
    if (FINAL_FAILURES.has(failure.code)) throw failure;
    return null;
  }
}

/**
 * Runs work for each item, a few at a time; when work answers false, the
 * items not started yet are left. Answers the items left.
 */
export async function inTurns(items, limit, work) {
  const queue = [...items];
  let going = true;
  const worker = async () => {
    while (going && queue.length) {
      if ((await work(queue.shift())) === false) going = false;
    }
  };
  await Promise.all(Array.from({ length: Math.min(limit, queue.length) }, worker));
  return queue;
}

/** The style tags to mix and the person's notes, open until they close it. */
export function CoverStyle({ id, choices, onChange, disabled }) {
  const [open, setOpen] = useState(true);
  const toggle = (key) => onChange({ tags: choices.tags.includes(key) ? choices.tags.filter((tag) => tag !== key) : [...choices.tags, key] });
  const summary = [...choices.tags.map((key) => t(`ai.tag.${key}`)), choices.notes.trim() ? t('ai.withNotes') : null].filter(Boolean).join(', ');
  return html`
    <section class="cover-style">
      <button type="button" class="cover-style-toggle" aria-expanded=${open} aria-controls=${`${id}-style`} onClick=${() => setOpen(!open)}>
        <span class="icon icon-palette" aria-hidden="true"></span>
        <span class="cover-style-title">${t('ai.styleHeading')}</span>
        ${!open && html`<span class="cover-style-summary">${summary || t('ai.styleFree')}</span>`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        <div id=${`${id}-style`} class="cover-style-body">
          <p class="hint">${t('ai.styleHint')}</p>
          <div class="style-tags" role="group" aria-label=${t('ai.styleHeading')}>
            ${TAGS.map((key) => {
              const on = choices.tags.includes(key);
              return html`
                <button type="button" key=${key} class="style-tag" aria-pressed=${on} disabled=${disabled} onClick=${() => toggle(key)}>
                  ${on && html`<span class="icon icon-check" aria-hidden="true"></span>`}${t(`ai.tag.${key}`)}
                </button>`;
            })}
          </div>
          <div class="field">
            <label for=${`${id}-notes`}>${t('ai.notesLabel')}</label>
            <textarea id=${`${id}-notes`} rows="3" maxlength="1000" placeholder=${t('ai.notesPlaceholder')} value=${choices.notes}
              disabled=${disabled} onInput=${(event) => onChange({ notes: event.currentTarget.value })}></textarea>
          </div>
        </div>`}
    </section>`;
}

/** How many versions, or series sets, to draw at once. */
export function CountPicker({ name, label, value, onChange, disabled, hint }) {
  return html`
    <div class="cover-count">
      <${ChoiceGroup} name=${name} label=${label} value=${value} disabled=${disabled} onChange=${onChange}
        options=${COUNTS.map((count) => ({ value: count, label: String(count) }))} />
      <span class="ai-ratio">${t('ai.aspectRatio')}</span>
      ${hint && html`<p class="hint">${hint}</p>`}
    </div>`;
}

// Covers of a series' other books chosen as its look: the only covers from the library the AI is shown. They stay
// chosen for the series while the page is open, so the next book of it starts with them.
const MAX_REFERENCES = 4;
const chosenReferences = new Map();
const seriesKey = (name) => (name || '').trim().replace(/\s+/g, ' ').toLowerCase();

/**
 * The library's covers of the other books of the series these books are
 * in, and those the person chose, in the series' order.
 */
export function useSeriesReferences(ids, seriesName) {
  const key = seriesKey(seriesName);
  const [covers, setCovers] = useState(null);
  const [chosen, setChosen] = useState(() => chosenReferences.get(key) || []);
  useEffect(() => {
    let alive = true;
    api('ai/series-covers', { ids, seriesName: seriesName || undefined }).then((result) => {
      if (alive) setCovers(result.covers);
    }, () => {
      if (alive) setCovers([]);
    });
    return () => { alive = false; };
  }, []);
  const choose = (next) => {
    chosenReferences.set(key, next);
    setChosen(next);
  };
  const ordered = (covers || []).filter((cover) => chosen.includes(cover.id)).map((cover) => cover.id);
  return { covers, chosen: ordered, choose };
}

/** The covers of the series' other books, to tick the ones whose look the new covers keep. */
export function SeriesReferences({ references, disabled }) {
  const { covers, chosen, choose } = references;
  if (!covers || !covers.length) return null;
  const toggle = (id) => choose(chosen.includes(id) ? chosen.filter((other) => other !== id) : [...chosen, id]);
  const full = chosen.length >= MAX_REFERENCES;
  return html`
    <section class="series-references">
      <h3 class="series-references-title">${t('ai.referencesHeading')}</h3>
      <p class="hint">${chosen.length ? t('ai.referencesChosen', { count: chosen.length }) : t('ai.referencesHint', { count: MAX_REFERENCES })}</p>
      <div class="series-references-row" role="group" aria-label=${t('ai.referencesHeading')}>
        ${covers.map((cover) => {
          const on = chosen.includes(cover.id);
          const number = formatSeriesIndex(cover.seriesIndex);
          return html`
            <button type="button" key=${cover.id} class=${`series-reference ${on ? 'selected' : ''}`} aria-pressed=${on}
              disabled=${disabled || (!on && full)} title=${cover.title} onClick=${() => toggle(cover.id)}>
              <span class="series-reference-frame">
                <img src=${coverUrl(cover.id, cover.cover)} alt=${cover.title} loading="lazy" />
                ${on && html`<span class="series-reference-check"><span class="icon icon-check" aria-hidden="true"></span></span>`}
              </span>
              <span class="series-reference-label">${number ? `#${number}` : cover.title}</span>
            </button>`;
        })}
      </div>
    </section>`;
}

// The resolution an improved cover is drawn at stays as chosen while the page is open.
let keptScale = '1';
const SCALE_LABELS = { '1.5': 'ai.scale15', '2': 'ai.scale2' };
const FIRST_LABELS = { same: 'ai.scaleSame', standard: 'ai.scaleStandard', largest: 'ai.scaleLargest' };

/**
 * The resolutions the cover can be improved to (ImageSizes::enhance): its
 * own, half as large again and twice as large, each with the size it makes,
 * and the ones the image model or the API can't draw turned off.
 */
function EnhanceSize({ name, cover, sizes, value, onChange, disabled }) {
  const options = (sizes || [{ scale: '1' }, { scale: '1.5' }, { scale: '2' }]).map((size) => ({
    value: size.scale,
    label: t(size.scale === '1' ? FIRST_LABELS[size.kind] || 'ai.scaleSame' : SCALE_LABELS[size.scale]),
    detail: !sizes ? null : size.width ? t('ai.sizeValue', { width: size.width, height: size.height })
      : t(size.unavailable === 'model' ? 'ai.scaleOtherModel' : 'ai.scaleOverLimit'),
    disabled: Boolean(size.unavailable),
  }));
  const first = sizes && sizes[0];
  const hint = !sizes ? null
    : sizes.some((size) => size.unavailable === 'model') ? t('ai.scaleModelHint', { width: first.width, height: first.height })
      : [first.kind === 'standard' ? t('ai.scaleRaisedHint', { width: first.width, height: first.height }) : null,
        sizes.some((size) => size.unavailable === 'limit') ? t('ai.scaleLimitHint') : null].filter(Boolean).join(' ');
  return html`
    <div class="cover-count cover-scale">
      <${ChoiceGroup} name=${name} label=${t('ai.scaleLabel')} value=${value} disabled=${disabled} onChange=${onChange} options=${options} />
      ${cover && html`<span class="ai-ratio">${t('ai.scaleCurrent', cover)}</span>`}
      ${hint && html`<p class="hint">${hint}</p>`}
    </div>`;
}

function CoverOption({ bookId, label, note, candidate, src, selected, onSelect }) {
  const image = candidate ? apiUrl('ai/candidate', { book: bookId, id: candidate.id }) : src;
  return html`
    <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${onSelect ? selected : undefined}
      disabled=${!candidate || !onSelect} onClick=${onSelect}>
      <span class="cover-option-frame">
        ${image
          ? html`<img src=${image} alt=${label} />`
          : html`<span class="cover-option-empty"><strong>${label}</strong><span>${note}</span></span>`}
        ${selected && html`<span class="cover-option-badge">${t('ai.optionSelected')}</span>`}
      </span>
      <span class="cover-option-label">${label}</span>
      ${note && html`<span class="cover-option-note">${note}</span>`}
    </button>`;
}

const optionNote = (option) => (option.state === 'pending' ? t('ai.optionPending')
  : option.state === 'running' ? t('ai.optionGenerating')
    : option.state === 'failed' ? t('aiBatch.failed')
      : option.references && option.candidate?.fromModel === false ? t('ai.offReferences') : t(`ai.version.${option.version}`));

export function AiCoverDialog({ bookId, draft, coverSrc = null, onUsed, onClose }) {
  const [mode, setMode] = useState('generate');
  const [choices, change] = useCoverChoices();
  const [reference, setReference] = useState(null);
  const references = useSeriesReferences([bookId], draft.seriesName);
  const [follow, setFollow] = useState(false);
  const [options, setOptions] = useState([]);
  const [found, setFound] = useState(null);
  const [enhanced, setEnhanced] = useState(null);
  const [changes, setChanges] = useState('');
  const [scale, setScale] = useState(keptScale);
  const [sizes, setSizes] = useState(null);
  const [selected, setSelected] = useState({ generate: null, find: null, enhance: null });
  const [busy, setBusy] = useState(null);
  const [checking, setChecking] = useState(null);
  const [error, setError] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  useEffect(() => {
    api('ai/reference', { id: bookId, seriesName: draft.seriesName })
      .then((result) => { if (alive.current) setReference(result.reference); }, () => {});
  }, []);

  // The cover's resolution and what each scale makes of it with the image model in use, asked once Improve is open.
  useEffect(() => {
    if (mode !== 'enhance' || sizes) return;
    api('ai/enhance-sizes', { id: bookId }).then((result) => { if (alive.current) setSizes(result); }, () => {});
  }, [mode]);

  const choose = (which, id) => setSelected((current) => ({ ...current, [which]: id }));
  const pickScale = (value) => {
    keptScale = value;
    setScale(value);
  };
  // A scale the model or the API can't draw falls back to the cover's own.
  const chosenScale = sizes && sizes.sizes.some((size) => size.scale === scale && size.unavailable) ? '1' : scale;

  async function generate() {
    const picked = references.chosen;
    const pending = nextVersions(choices.versions).map((version, index) => ({
      key: `${turn}-${index}`, number: index + 1, version, state: 'pending', candidate: null, references: picked.length > 0,
    }));
    const update = (key, change) => setOptions((current) => current.map((option) => (option.key === key ? { ...option, ...change } : option)));
    setOptions(pending);
    choose('generate', null);
    setError(null);
    setBusy('brief');
    let brief = null;
    try {
      brief = await coverBrief(bookId, draft);
    } catch (failure) {
      if (!alive.current) return;
      setError(failure);
      setOptions((current) => current.map((option) => ({ ...option, state: 'failed' })));
      setBusy(null);
      return;
    }
    if (!alive.current) return;
    setBusy('generate');
    await inTurns(pending, COVERS_AT_ONCE, async (option) => {
      if (!alive.current) return false;
      update(option.key, { state: 'running' });
      try {
        const { candidate } = await api('ai/generate-cover', {
          id: bookId, metadata: draft, version: option.version, brief, ...styleOf(choices),
          references: picked.length ? picked : undefined,
          followReference: (follow && !picked.length) || undefined,
        });
        if (!alive.current) return false;
        update(option.key, { state: 'done', candidate });
        setSelected((current) => (current.generate ? current : { ...current, generate: candidate.id }));
        return true;
      } catch (failure) {
        if (!alive.current) return false;
        update(option.key, { state: 'failed' });
        setError(failure);
        return !FINAL_FAILURES.has(failure.code);
      }
    });
    if (!alive.current) return;
    setOptions((current) => current.map((option) => (option.state === 'pending' ? { ...option, state: 'failed' } : option)));
    setBusy(null);
  }

  async function find() {
    setBusy('find');
    setError(null);
    setFound(null);
    choose('find', null);
    const kept = [];
    try {
      const addresses = (await api('ai/find-covers', { id: bookId, metadata: draft })).found;
      const seen = new Set();
      for (let index = 0; index < addresses.length && alive.current; index += 1) {
        setChecking({ done: index + 1, total: addresses.length });
        let candidate = null;
        try {
          ({ candidate } = await api('ai/fetch-cover', { id: bookId, imageUrl: addresses[index].imageUrl }));
        } catch (failure) {
          // One address that cannot be read is skipped; being signed out ends the search.
          if (failure.code === 'not_signed_in') throw failure;
        }
        if (candidate && !seen.has(candidate.digest)) {
          seen.add(candidate.digest);
          kept.push({ ...candidate, label: addresses[index].label });
          if (alive.current) {
            setFound([...kept]);
            setSelected((current) => (current.find ? current : { ...current, find: candidate.id }));
          }
        }
      }
    } catch (failure) {
      if (alive.current) setError(failure);
    }
    if (!alive.current) return;
    setFound([...kept]);
    setChecking(null);
    setBusy(null);
  }

  async function enhance() {
    setBusy('enhance');
    setError(null);
    setEnhanced(null);
    choose('enhance', null);
    try {
      const { candidate } = await api('ai/enhance-cover', { id: bookId, notes: changes.trim() || undefined, scale: chosenScale });
      if (!alive.current) return;
      setEnhanced(candidate);
      choose('enhance', candidate.id);
    } catch (failure) {
      if (alive.current) setError(failure);
    }
    if (alive.current) setBusy(null);
  }

  async function use() {
    const candidate = selected[mode];
    setBusy('use');
    setError(null);
    try {
      const { book } = await api('ai/use-cover', { id: bookId, candidate });
      onUsed(book);
      onClose();
    } catch (failure) {
      if (!alive.current) return;
      setError(failure);
      setBusy(null);
    }
  }

  const working = busy !== null;
  const ready = options.filter((option) => ['done', 'failed'].includes(option.state)).length;
  const shownOptions = options.length ? options : Array.from({ length: choices.versions }, (_, index) => ({ key: `empty-${index}`, number: index + 1, state: 'pending' }));
  const modes = [{ value: 'find', label: t('ai.modeFind') }, { value: 'generate', label: t('ai.modeGenerate') }];
  if (coverSrc) modes.push({ value: 'enhance', label: t('ai.modeEnhance') });
  const title = mode === 'find' ? t('ai.findTitle') : mode === 'enhance' ? t('ai.enhanceTitle') : t('ai.coverTitle');

  return html`
    <${Dialog} title=${title} onClose=${onClose} className="wide ai-cover-dialog">
      <${SourceSwitch} value=${mode} disabled=${working} onChange=${setMode} options=${modes} />

      ${busy === 'brief' && html`<${AiWorking} label=${t('ai.researching')} hint=${t('ai.researchingHint')} />`}
      ${busy === 'generate' && html`
        <${AiWorking} label=${t('aiBatch.progressSeries', { done: ready, total: options.length })} hint=${t('aiBatch.progressSeriesHint')} />`}
      ${busy === 'enhance' && html`<${AiWorking} label=${t('ai.enhancing')} hint=${t('aiBatch.progressSeriesHint')} />`}
      ${busy === 'find' && html`
        <${AiWorking} label=${checking ? t('ai.checkingCovers', { done: checking.done, total: checking.total }) : t('ai.progressFinding')} />`}

      ${mode === 'find' && html`<p class="muted">${t('ai.findDescription')}</p>`}
      ${mode === 'generate' && html`
        <p class="muted">${t('ai.generateDescription')}</p>
        <${SeriesReferences} references=${references} disabled=${working} />
        <${CoverStyle} id=${`${bookId}-cover`} choices=${choices} onChange=${change} disabled=${working} />
        <${CountPicker} name="cover-versions" label=${t('ai.versionsLabel')} value=${choices.versions} disabled=${working}
          onChange=${(versions) => change({ versions })} />
        ${reference && !references.chosen.length && html`
          <label class="check-row cover-follow">
            <input type="checkbox" checked=${follow} disabled=${working} onChange=${(event) => setFollow(event.currentTarget.checked)} />
            <span>${t('ai.followReference', { title: reference.title })}</span>
          </label>`}`}
      ${mode === 'enhance' && html`
        <p class="muted">${t('ai.enhanceDescription')}</p>
        <div class="field cover-changes">
          <label for=${`${bookId}-cover-changes`}>${t('ai.enhanceChangesLabel')}</label>
          <textarea id=${`${bookId}-cover-changes`} rows="2" maxlength="1000" placeholder=${t('ai.enhanceChangesPlaceholder')}
            value=${changes} disabled=${working} onInput=${(event) => setChanges(event.currentTarget.value)}></textarea>
          <p class="hint">${t('ai.enhanceChangesHint')}</p>
        </div>
        <${EnhanceSize} name=${`${bookId}-cover-scale`} cover=${sizes && sizes.cover} sizes=${sizes && sizes.sizes} value=${chosenScale}
          disabled=${working} onChange=${pickScale} />`}

      ${error && html`<${AiError} error=${error} />`}

      ${mode === 'generate' && html`
        <div class=${`cover-options count-${shownOptions.length}`}>
          ${shownOptions.map((option) => html`
            <${CoverOption} key=${option.key} bookId=${bookId} label=${t('ai.versionNumber', { number: option.number })} note=${optionNote(option)}
              candidate=${option.candidate} selected=${Boolean(option.candidate) && selected.generate === option.candidate.id}
              onSelect=${() => choose('generate', option.candidate.id)} />`)}
        </div>`}
      ${mode === 'enhance' && html`
        <div class="cover-options count-2">
          <${CoverOption} bookId=${bookId} label=${t('ai.currentCover')} src=${coverSrc}
            note=${sizes ? t('lookup.coverResolution', sizes.cover) : null} />
          <${CoverOption} bookId=${bookId} label=${t('ai.enhancedCover')} candidate=${enhanced}
            note=${busy === 'enhance' ? t('ai.optionGenerating') : enhanced ? t('lookup.coverResolution', { width: enhanced.width, height: enhanced.height }) : t('ai.optionPending')}
            selected=${Boolean(enhanced) && selected.enhance === enhanced.id} onSelect=${() => choose('enhance', enhanced.id)} />
        </div>`}
      ${mode === 'find' && found !== null && found.length === 0 && busy !== 'find' && html`<p class="muted">${t('ai.findEmpty')}</p>`}
      ${mode === 'find' && found && found.length > 0 && html`
        <div class="cover-options">
          ${found.map((candidate) => html`
            <${CoverOption} key=${candidate.id} bookId=${bookId} label=${candidate.label}
              note=${t('lookup.coverResolution', { width: candidate.width, height: candidate.height })} candidate=${candidate}
              selected=${selected.find === candidate.id} onSelect=${() => choose('find', candidate.id)} />`)}
        </div>`}

      <${AiDataNotice} kind=${mode === 'find' ? 'text' : mode === 'enhance' ? 'image' : 'cover'} />
      <div class="actions">
        ${mode === 'find' && html`
          <button type="button" class="button" disabled=${working} onClick=${find}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'find' ? t('ai.finding') : found && found.length ? t('ai.findAgain') : t('ai.find')}
          </button>`}
        ${mode === 'generate' && html`
          <button type="button" class="button" disabled=${working} onClick=${generate}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${working && busy !== 'use' ? t('ai.generating') : options.length ? t('ai.regenerate') : t('ai.generateVersions', { count: choices.versions })}
          </button>`}
        ${mode === 'enhance' && html`
          <button type="button" class="button" disabled=${working} onClick=${enhance}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'enhance' ? t('ai.enhancing') : enhanced ? t('ai.enhanceAgain') : t('ai.enhance')}
          </button>`}
        <button type="button" class="button primary" disabled=${working || !selected[mode]} onClick=${use}>
          ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
        </button>
      </div>
    <//>`;
}

// The app's cover dialog (CoverGenerationDialog) with an OpenAI API key:
// find covers already published for the book (FindCoversDialog, in the open
// catalogs and, asked for, with the AI on the web; Edit offers it without a
// key too), draw from one to four new
// ones, or redraw the cover the book has at a better quality. A new cover
// starts from what the AI learns about the book on the web and from the
// style tags and notes the person chose, not from the cover in the library;
// "Redo the current one" draws the book's own cover again instead, with
// nothing researched: changed only as asked, or in another style when one is
// chosen or asked for. Using one replaces the book's cover
// right away, as in the app.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { errorText, language, searchDictionaries, t } from '../i18n.js';
import { LETTERING, STYLE_COMBOS, TAG_GROUPS, searchStyles, styleIndex } from '../cover-styles.js';
import { Dialog, sheetWidth } from './common.js';
import { usePopover } from './popover.js';
import { AiDataNotice, AiError, AiWorking, FINAL_FAILURES, GoogleSuggestions, LibraryPicks, useAiStatus, useLibraryPicks } from './ai.js';
import { AiChat, ChatTabs, NewChatButton, useChatBeside } from './ai-chat.js';
import { asError, useConversation } from '../conversations.js';
import { Lightbox, ZoomButton } from './lightbox.js';
import { AddImageButton, MAX_PASTED, PastedImages, pasteHandlers, usePasted } from './pasted.js';

/** Covers drawn at the same time: each one holds one of the host's PHP processes for up to a minute or two. */
export const COVERS_AT_ONCE = 2;
const COUNTS = [1, 2, 3, 4];

// The counts, proportions, cohesion, numbering and review-before-drawing toggle stay as chosen while the page is open,
// for one book and for a series. The tags and the notes start empty each time covers are opened, and again when a conversation is started over.
const DEFAULT_CHOICES = { versions: 1, sets: 1, cohesion: 'collection', volumeNumbers: false, volumeStyle: 'auto', ratio: '2:3', planOnly: false };
const kept = { ...DEFAULT_CHOICES };
export const NO_STYLE = { tags: [], notes: '' };

// Saved style combinations for this account, loaded once and broadcast across open cover dialogs.
let presetState = { items: [], hidden: [] };
let presetLoaded = false;
let presetAsking = null;
const presetWatchers = new Set();

function publishPresets(next) {
  presetState = {
    items: Array.isArray(next?.items) ? next.items : [],
    hidden: Array.isArray(next?.hidden) ? next.hidden : [],
  };
  presetLoaded = true;
  presetWatchers.forEach((watch) => watch(presetState));
}

/** Reloads saved cover style combinations from the server (e.g. after the chat agent saves one). */
export function refreshCoverPresets() {
  return api('ai/cover-presets').then((result) => {
    publishPresets(result.presets);
    return result.presets;
  }, () => null);
}

/** Reactive access to custom saved style combinations + visible starter mixes, synced across dialogs. */
export function useCoverPresets() {
  const [state, setState] = useState(presetState);
  useEffect(() => {
    presetWatchers.add(setState);
    if (presetLoaded) {
      setState(presetState);
    } else {
      presetAsking ??= api('ai/cover-presets')
        .then((result) => { publishPresets(result.presets); return result.presets; }, () => null)
        .finally(() => { presetAsking = null; });
    }
    return () => presetWatchers.delete(setState);
  }, []);
  const all = [
    ...state.items.map((item) => ({ ...item, builtin: false })),
    ...STYLE_COMBOS.filter((combo) => !state.hidden.includes(combo.key)).map((combo) => ({
      id: `builtin:${combo.key}`, builtinKey: combo.key, name: t(`ai.combo.${combo.key}`), tags: combo.tags, notes: '', builtin: true,
    })),
  ];
  const save = async (payload) => {
    const result = await api('ai/cover-presets', { action: 'save', ...payload });
    publishPresets(result.presets);
    return result.preset;
  };
  const remove = async (id) => {
    const result = await api('ai/cover-presets', { action: 'delete', id });
    publishPresets(result.presets);
  };
  const restore = async () => {
    const result = await api('ai/cover-presets', { action: 'restore' });
    publishPresets(result.presets);
  };
  return { items: state.items, hidden: state.hidden, all, save, remove, restore };
}

export function resetCoverChoices() {
  Object.assign(kept, DEFAULT_CHOICES);
  briefs.clear();
  keptScale = '1';
  presetState = { items: [], hidden: [] };
  presetLoaded = false;
  presetAsking = null;
}

/** The person's choices for new covers, and change(what) to change some; change(NO_STYLE) empties the tags and notes. */
export function useCoverChoices() {
  const [choices, setChoices] = useState(() => ({ ...kept, ...NO_STYLE }));
  const ratios = useImageRatios();
  // A different model may no longer support the last proportion. Send the same fallback we show.
  const shown = Array.isArray(ratios) && !ratios.includes(choices.ratio) ? { ...choices, ratio: '2:3' } : choices;
  return [shown, (change) => {
    const rest = { ...change };
    delete rest.tags;
    delete rest.notes;
    Object.assign(kept, rest);
    setChoices((current) => ({ ...current, ...change }));
  }, ratios];
}

/** What a cover request sends of the person's choices, and of the images pasted as references (usePasted). */
export const styleOf = (choices, pasted = null) => ({
  tags: choices.tags, notes: choices.notes.trim() || undefined, images: pasted && pasted.ids.length ? pasted.ids : undefined, ratio: choices.ratio,
});

// What the AI learned about each book on the web, asked once per book while the page is open.
const briefs = new Map();

/**
 * The research the covers of a book start from, and what the AI tells the
 * person of it (the conversation starts with it). Without it a cover is
 * still drawn from the book's details; only a failure every request would
 * meet stops the covers.
 */
export async function coverResearch(bookId, metadata) {
  const key = JSON.stringify([bookId, metadata.title, metadata.authors, metadata.seriesName, metadata.seriesIndex, language()]);
  if (!briefs.has(key)) {
    briefs.set(key, api('ai/cover-brief', { id: bookId, metadata, uiLanguage: language() })
      .then((result) => ({ brief: result.brief, summary: result.summary || null }), (failure) => {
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
 * The themes of the covers about to be drawn, which the AI chooses from the
 * books and the person's choices (CoverDesign::THEMES_INSTRUCTIONS), unlike
 * the ones drawn before: one per version of a book's cover, or one per set
 * of a series' covers. Null when it could not: the covers are then drawn
 * without one; only a failure every request would meet stops them.
 */
export async function coverThemes({ books, count, sets = false, style, picked, drawn }) {
  try {
    const { themes } = await api('ai/cover-themes', {
      books, count, sets: sets || undefined, ...style, references: picked.length ? picked : undefined,
      drawn: drawn.length ? drawn : undefined, uiLanguage: language(),
    });
    return themes;
  } catch (failure) {
    if (FINAL_FAILURES.has(failure.code)) throw failure;
    return null;
  }
}

/** The research alone, which each cover is drawn from. */
export async function coverBrief(bookId, metadata) {
  return (await coverResearch(bookId, metadata))?.brief ?? null;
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

/** Compact inline editor for naming, tweaking tags/notes, saving or deleting a style combination. */
export function PresetEditor({ draft, busy = false, error = null, onChange, onSave, onDelete = null, onApply = null, onCancel }) {
  const canSave = Boolean(draft.name.trim()) && (draft.tags.length > 0 || Boolean(draft.notes.trim()));
  return html`
    <div class="preset-editor">
      <input type="text" class="preset-editor-name" maxlength="60" placeholder=${t('ai.presetNamePlaceholder')}
        aria-label=${t('ai.presetNamePlaceholder')} value=${draft.name} disabled=${busy}
        onInput=${(event) => onChange({ ...draft, name: event.currentTarget.value })} />
      ${draft.tags.length > 0 && html`
        <div class="cover-active-tags preset-editor-tags">
          ${draft.tags.map((key) => html`
            <button type="button" key=${key} class="cover-active-tag" disabled=${busy}
              aria-label=${t('ai.removeTag', { tag: t(`ai.tag.${key}`) })}
              onClick=${() => onChange({ ...draft, tags: draft.tags.filter((tag) => tag !== key) })}>
              <span>${t(`ai.tag.${key}`)}</span><span class="icon icon-close" aria-hidden="true"></span>
            </button>`)}
        </div>`}
      <textarea rows="2" class="preset-editor-notes" maxlength="500" placeholder=${t('ai.presetNotesPlaceholder')}
        aria-label=${t('ai.presetNotesPlaceholder')} value=${draft.notes} disabled=${busy}
        onInput=${(event) => onChange({ ...draft, notes: event.currentTarget.value })}></textarea>
      ${error && html`<p class="set-prompt-error">${errorText(error)}</p>`}
      <div class="preset-editor-actions">
        ${onDelete && html`
          <button type="button" class="link-button preset-editor-delete" disabled=${busy} onClick=${onDelete}>
            ${t('action.delete')}
          </button>`}
        <button type="button" class="button quiet cover-plan-btn" disabled=${busy} onClick=${onCancel}>${t('action.cancel')}</button>
        ${onApply && html`
          <button type="button" class="button quiet cover-plan-btn" disabled=${busy || !(draft.tags.length || draft.notes.trim())} onClick=${onApply}>
            ${t('ai.applyCombo')}
          </button>`}
        <button type="button" class="button cover-plan-btn cover-plan-draw" disabled=${busy || !canSave} onClick=${onSave}>
          ${busy ? t('status.saving') : t('action.save')}
        </button>
      </div>
    </div>`;
}

/**
 * Quiet action inside an expanded CoverPrompt / SetPrompt: asks the AI to
 * distil a reusable, book-agnostic style combination from that cover, then
 * opens PresetEditor inline so the reader can rename or tweak before saving.
 */
export function SavePresetFromCover({ request, disabled = false }) {
  const presets = useCoverPresets();
  const [busy, setBusy] = useState(false);
  const [saving, setSaving] = useState(false);
  const [draft, setDraft] = useState(null);
  const [savedName, setSavedName] = useState(null);
  const [error, setError] = useState(null);
  const requestKey = JSON.stringify(request);
  useEffect(() => {
    setDraft(null);
    setSavedName(null);
    setError(null);
  }, [requestKey]);

  async function distill() {
    setBusy(true);
    setError(null);
    setSavedName(null);
    try {
      const result = await api('ai/cover-preset-from-cover', { ...request, uiLanguage: language() });
      setDraft({ name: result.draft.name || '', tags: result.draft.tags || [], notes: result.draft.notes || '' });
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  async function save() {
    if (!draft) return;
    setSaving(true);
    setError(null);
    try {
      const created = await presets.save({ name: draft.name, tags: draft.tags, notes: draft.notes });
      setDraft(null);
      setSavedName(created.name);
    } catch (failure) {
      setError(failure);
    } finally {
      setSaving(false);
    }
  }

  return html`
    <div class=${`cover-preset-from ${draft ? 'editing' : ''}`}>
      ${!draft && html`
        <button type="button" class="link-button cover-prompt-full" disabled=${disabled || busy} onClick=${distill}>
          <span class=${`icon ${savedName ? 'icon-check' : 'icon-auto-awesome'}`} aria-hidden="true"></span>
          ${busy ? t('ai.creatingCombo') : savedName ? t('ai.presetSavedAs', { name: savedName }) : t('ai.saveAsCombo')}
        </button>`}
      ${error && !draft && html`<p class="set-prompt-error">${errorText(error)}</p>`}
      ${draft && html`
        <${PresetEditor} draft=${draft} busy=${saving} error=${error} onChange=${setDraft} onSave=${save} onCancel=${() => { setDraft(null); setError(null); }} />`}
    </div>`;
}

/** Compact card rendered inside a cover chat bubble when the agent creates & saves a style combination. */
export function ChatPresetCard({ preset, onApply }) {
  const [applied, setApplied] = useState(false);
  const timer = useRef(null);
  useEffect(() => () => clearTimeout(timer.current), []);
  const apply = () => {
    onApply(preset);
    setApplied(true);
    clearTimeout(timer.current);
    timer.current = setTimeout(() => setApplied(false), 1800);
  };
  return html`
    <div class="chat-preset-card">
      <div class="chat-preset-head">
        <span class="icon icon-palette" aria-hidden="true"></span>
        <strong>${preset.name}</strong>
        <span class="chat-preset-badge">${t('ai.presetSaved')}</span>
      </div>
      ${preset.tags?.length > 0 && html`
        <div class="chat-preset-tags">
          ${preset.tags.map((tag) => html`<span key=${tag} class="chat-preset-tag">${t(`ai.tag.${tag}`)}</span>`)}
        </div>`}
      ${preset.notes && html`<p class="chat-preset-notes">${preset.notes}</p>`}
      <button type="button" class="button quiet cover-plan-btn" onClick=${apply}>
        <span class=${`icon ${applied ? 'icon-check' : 'icon-palette'}`} aria-hidden="true"></span>
        ${applied ? t('ai.comboApplied') : t('ai.applyCombo')}
      </button>
    </div>`;
}

/**
 * Active styles stay removable both in the request and while browsing the catalogue.
 * The chips slide sideways in one line; Clear stays beside them, never cut off or alone on a line.
 */
function ActiveStyles({ tags, disabled, onChange }) {
  if (!tags.length) return null;
  return html`
    <div class="cover-active-tags" role="group" aria-label=${t('ai.styleHeading')}>
      <div class="cover-active-list">
        ${tags.map((key) => html`
          <button type="button" key=${key} class="cover-active-tag" disabled=${disabled}
            aria-label=${t('ai.removeTag', { tag: t(`ai.tag.${key}`) })} data-tip=${t(`ai.tagHint.${key}`)} data-tip-title=${t(`ai.tag.${key}`)}
            onClick=${() => onChange({ tags: tags.filter((tag) => tag !== key) })}>
            <span>${t(`ai.tag.${key}`)}</span><span class="icon icon-close" aria-hidden="true"></span>
          </button>`)}
      </div>
      ${tags.length > 1 && html`
        <button type="button" class="link-button cover-active-clear" disabled=${disabled} onClick=${() => onChange({ tags: [] })}>
          ${t('ai.clearTags')}
        </button>`}
    </div>`;
}

// The local index contains only shipped translations. Account-specific presets are passed at search time.
let catalogue;

function useStyleSearch(filter, presets) {
  const [index, setIndex] = useState(null);
  const searching = Boolean(filter);
  useEffect(() => {
    if (!searching || index) return;
    let active = true;
    catalogue ??= searchDictionaries().then(styleIndex);
    catalogue.then((ready) => { if (active) setIndex(ready); });
    return () => { active = false; };
  }, [searching, index]);
  return searching && index ? searchStyles(index, filter, presets) : null;
}

/**
 * One category at a time. A search spans categories, including saved combinations.
 * While editing a combination, tag changes belong to its draft alone.
 */
function StylePicker({ choices, onChange, disabled, references, onClose }) {
  const presets = useCoverPresets();
  const [section, setSection] = useState('combos');
  const [query, setQuery] = useState('');
  const [editor, setEditor] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [creating, setCreating] = useState(false);
  const pending = useRef(null);
  useEffect(() => () => pending.current?.abort(), []);
  const locked = disabled || busy || creating;
  const tags = editor ? editor.tags : choices.tags;
  const filter = query.trim();
  const matches = useStyleSearch(filter, editor ? [] : presets.all);
  const groups = [
    ...(!editor ? [{ key: 'combos', label: t('ai.combosLabel'), items: presets.all }] : []),
    ...TAG_GROUPS.map((group) => ({
      key: group.key, label: t(`ai.tagGroup.${group.key}`), items: group.tags,
      count: group.tags.filter((key) => tags.includes(key)).length,
    })),
    ...(!editor && references?.books?.length ? [{ key: 'references', label: t('ai.referencesHeading'), count: references.chosen.length }] : []),
  ];
  const visible = filter ? [] : groups.filter((group) => group.key === section);
  const selectSection = (key) => {
    setSection(key);
    setQuery('');
  };
  const changeTags = (next) => {
    if (editor) setEditor({ ...editor, tags: next });
    else onChange({ tags: next });
  };
  const isActive = (preset) => choices.tags.length === preset.tags.length && choices.tags.every((tag) => preset.tags.includes(tag))
    && (!preset.notes || choices.notes.trim() === preset.notes.trim());
  const canSave = (choices.tags.length > 0 || Boolean(choices.notes.trim()))
    && !presets.all.some((preset) => isActive(preset) && (preset.notes || '').trim() === choices.notes.trim());

  // A description becomes a draft only on request. No typing, search or preview draws a cover.
  async function createCombination() {
    if (!filter || locked || pending.current) return;
    const request = new AbortController();
    pending.current = request;
    setCreating(true);
    setError(null);
    try {
      const { draft } = await api('ai/cover-preset-from-description', { description: filter, uiLanguage: language() }, {}, { signal: request.signal });
      if (!request.signal.aborted) {
        setEditor({ ...draft, generated: true, description: query });
        selectSection('lettering');
      }
    } catch (failure) {
      if (!request.signal.aborted) setError(failure);
    } finally {
      pending.current = null;
      setCreating(false);
    }
  }

  const edit = (preset) => {
    setError(null);
    setEditor({
      id: preset && !preset.builtin ? preset.id : '',
      replacesBuiltin: preset?.builtinKey || '',
      deleteId: preset?.id || '',
      name: preset?.name || '',
      tags: [...(preset ? preset.tags : choices.tags)],
      notes: preset ? preset.notes || '' : choices.notes.trim(),
    });
    selectSection('editorial');
  };
  const finishEdit = (restoreQuery = false) => {
    setEditor(null);
    setError(null);
    selectSection('combos');
    if (restoreQuery && editor?.description) setQuery(editor.description);
  };
  async function updatePresets(task) {
    setBusy(true);
    setError(null);
    try {
      await task();
      finishEdit();
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  const combo = (preset) => {
    const active = isActive(preset);
    const summary = [preset.tags.map((key) => t(`ai.tag.${key}`)).join(' · '), preset.notes].filter(Boolean).join(' — ');
    return html`
      <div key=${preset.id} class="style-combo">
        <button type="button" class="style-option" aria-pressed=${active} disabled=${locked}
          onClick=${() => onChange({ tags: active ? [] : [...preset.tags], ...(preset.notes ? { notes: active ? '' : preset.notes } : {}) })}>
          <span><strong>${preset.name}</strong><small>${summary}</small></span>
          ${active && html`<span class="icon icon-check" aria-hidden="true"></span>`}
        </button>
        <button type="button" class="icon-button" disabled=${locked} aria-label=${`${t('ai.editCombos')} · ${preset.name}`}
          data-tip=${t('ai.editComboTip')} onClick=${() => edit(preset)}>
          <span class="icon icon-edit" aria-hidden="true"></span>
        </button>
      </div>`;
  };
  const tag = (key) => {
    const active = tags.includes(key);
    return html`
      <button type="button" key=${key} class="style-option" aria-pressed=${active} disabled=${locked}
        onClick=${() => changeTags(active ? tags.filter((other) => other !== key) : [...tags, key])}>
        <span><strong>${t(`ai.tag.${key}`)}</strong><small>${t(`ai.tagHint.${key}`)}</small></span>
        <span class="style-check" aria-hidden="true">${active && html`<span class="icon icon-check"></span>`}</span>
      </button>`;
  };
  return html`
    <${Dialog} title=${editor ? t('ai.saveCombo') : t('ai.chooseStyle')} className="wide style-picker" onClose=${() => !busy && (editor ? finishEdit(true) : onClose())}>
      ${editor && html`
        <${PresetEditor} draft=${editor} busy=${locked} error=${error} onChange=${setEditor} onCancel=${() => finishEdit(true)}
          onApply=${editor.generated ? () => { onChange({ tags: [...editor.tags], notes: editor.notes.trim() }); onClose(); } : null}
          onSave=${() => updatePresets(() => presets.save({
            id: editor.id || undefined, replacesBuiltin: editor.replacesBuiltin || undefined,
            name: editor.name, tags: editor.tags, notes: editor.notes, createOnly: editor.generated,
          }))}
          onDelete=${editor.deleteId ? () => updatePresets(() => presets.remove(editor.deleteId)) : null} />`}
      <div class="style-lookup">
        <div class="style-search">
          <span class="icon icon-search" aria-hidden="true"></span>
          <input type="search" maxlength="500" placeholder=${t('ai.searchStyle')} aria-label=${t('ai.searchStyle')}
            value=${query} disabled=${creating} onInput=${(event) => { setQuery(event.currentTarget.value); if (!editor) setError(null); }} />
        </div>
        ${!editor && html`
          <button type="button" class="button quiet" disabled=${locked || !filter} onClick=${createCombination}
            aria-describedby=${filter ? 'style-ai-hint' : undefined}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${creating ? t('ai.creatingCombo') : t('ai.styleAI')}
          </button>
          ${filter && html`<small id="style-ai-hint">${t('ai.styleAIHint')}</small>`}`}
        ${!editor && error && html`<p class="error-text" role="alert">${errorText(error)}</p>`}
      </div>
      <div class="style-browser">
        <div class="style-categories" role="group" aria-label=${t('ai.styleHeading')}>
          ${groups.map((group) => html`
            <button type="button" key=${group.key} aria-pressed=${!filter && section === group.key} disabled=${creating} onClick=${() => selectSection(group.key)}>
              ${group.label}${group.count > 0 && html`<strong>${group.count}</strong>`}
            </button>`)}
        </div>
        <div class="style-results" key=${`${section}:${filter}`}>
          ${filter && !matches && html`<p class="hint" role="status">${t('status.loading')}</p>`}
          ${matches?.length === 0 && html`<p class="hint" role="status">${t('reader.noResults')}</p>`}
          ${matches?.map((item) => typeof item === 'string' ? tag(item) : combo(item))}
          ${visible.map((group) => group.key === 'references'
            ? html`<${SeriesReferences} references=${references} disabled=${locked} />`
            : html`
              <div role="group" key=${group.key} aria-label=${group.label}>
                ${group.key === 'lettering'
                  ? Object.entries(LETTERING).map(([kind, keys]) => html`
                    <section key=${kind}><h3>${t(`ai.lettering.${kind}`)}</h3>${keys.map(tag)}</section>`)
                  : group.items.map(group.key === 'combos' ? combo : tag)}
                ${group.key === 'combos' && presets.hidden.length > 0 && html`
                  <button type="button" class="link-button" disabled=${locked} onClick=${() => updatePresets(presets.restore)}>
                    ${t('ai.restoreCombos')}
                  </button>`}
              </div>`)}
        </div>
      </div>
      ${!editor && html`
        <div class="style-picker-foot">
          <${ActiveStyles} tags=${tags} disabled=${locked} onChange=${onChange} />
          ${canSave && html`
            <button type="button" class="link-button" disabled=${locked} onClick=${() => edit(null)}>
              ${t('ai.saveCombo')}
            </button>`}
          <button type="button" class="button primary" disabled=${busy} onClick=${onClose}>${t('action.done')}</button>
        </div>`}
    <//>`;
}

/** The request, its references and the choices for new covers, shared by one book and a batch. */
export function CoverAsk({ id, choices, onChange, disabled, pasted, placeholder, references, items, hasResults, children }) {
  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState(false);
  const covers = references.chosen.length;
  const styleLabel = choices.tags.length || covers ? t('ai.styleHeading') : t('ai.chooseStyle');
  // Make room for the results, keeping a summary of what the next request would use.
  const expanded = !hasResults || editing || open;
  const summary = !expanded && [
    ...choices.tags.map((key) => t(`ai.tag.${key}`)),
    ...items.map((item) => item.count ? `${item.label} (${item.value})` : item.options.find((option) => option.value === item.value)?.label),
    choices.notes,
    covers && t('ai.referencesChosen', { count: covers }), pasted.images.length && t('ai.withImages', { count: pasted.images.length }),
  ].filter(Boolean).join(' · ');
  return html`
    <section class=${`cover-ask-box ${expanded ? '' : 'folded'}`}>
      <div class="cover-ask-head">
        <h3>${hasResults ? html`
          <button type="button" aria-expanded=${expanded} onClick=${() => setEditing(!expanded)}>
            ${t('ai.artDirection')}<span class=${`icon icon-expand-${expanded ? 'less' : 'more'}`} aria-hidden="true"></span>
          </button>` : html`<label for=${`${id}-notes`}>${t('ai.artDirection')}</label>`}</h3>
        ${!expanded && html`<span class="cover-style-summary" title=${summary}>${summary}</span>`}
      </div>
      ${expanded && html`
        <div class="cover-ask" ...${pasteHandlers(pasted, disabled)}>
          <textarea id=${`${id}-notes`} aria-label=${t('ai.artDirection')} rows="2" maxlength="1000" placeholder=${placeholder} value=${choices.notes}
            disabled=${disabled} onInput=${(event) => onChange({ notes: event.currentTarget.value })}></textarea>
          <${PastedImages} images=${pasted.images} onRemove=${pasted.remove} disabled=${disabled} />
          <div class="cover-ask-tools">
            <button type="button" class="button quiet cover-ask-style" disabled=${disabled} aria-haspopup="dialog" onClick=${() => setOpen(true)}>
              <span class="icon icon-palette" aria-hidden="true"></span>${styleLabel}
            </button>
            ${covers > 0 && html`
              <button type="button" class="cover-active-tag" disabled=${disabled} onClick=${() => references.choose([])}
                aria-label=${`${t('ai.clearTags')} · ${t('ai.referencesChosen', { count: covers })}`}>
                ${t('ai.referencesChosen', { count: covers })}<span class="icon icon-close" aria-hidden="true"></span>
              </button>`}
            <${ActiveStyles} tags=${choices.tags} disabled=${disabled} onChange=${onChange} />
            <${PlanBeforeButton} checked=${Boolean(choices.planOnly)} disabled=${disabled} onChange=${(planOnly) => onChange({ planOnly })} />
            <${AddImageButton} pasted=${pasted} disabled=${disabled} />
          </div>
        </div>
        ${children}
        <${CoverChoices} items=${items} disabled=${disabled} />`}
      ${open && html`<${StylePicker} choices=${choices} onChange=${onChange} disabled=${disabled} references=${references} onClose=${() => setOpen(false)} />`}
    </section>`;
}

/** Extracts up to 5 unique #RRGGBB hex colours from a palette description. */
export function hexColors(text) {
  const matches = String(text || '').match(/#[0-9a-fA-F]{6}\b/g) || [];
  const unique = [];
  for (const hex of matches) {
    const norm = hex.toLowerCase();
    if (!unique.includes(norm)) unique.push(norm);
    if (unique.length >= 5) break;
  }
  return unique;
}

/** Tiny circular colour swatches extracted from a palette description. */
export function PaletteSwatches({ text, compact = false }) {
  const colors = hexColors(text);
  if (!colors.length) return null;
  return html`
    <span class=${`palette-swatches ${compact ? 'compact' : ''}`} aria-hidden="true">
      ${colors.map((hex) => html`<span key=${hex} class="palette-swatch" style=${{ backgroundColor: hex }} data-tip=${hex.toUpperCase()}></span>`)}
    </span>`;
}

/** Each title opens just that book's upload and history actions, even on a touch screen. */
export function CoverActions({ title, children }) {
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const close = usePopover(open, setOpen, root, false);
  return html`
    <div class="current-cover-actions" ref=${root} onFocusOut=${(event) => {
      if (open && event.relatedTarget && !root.current?.contains(event.relatedTarget)) close();
    }}>
      <button type="button" class="current-cover-name" aria-expanded=${open} title=${title}
        aria-label=${`${title} · ${t('edit.coverUpload')} / ${t('book.coverHistory')}`} onClick=${() => setOpen(!open)}>
        <span>${title}</span><span class=${`icon icon-expand-${open ? 'less' : 'more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`<div class="cover-tile-actions" onClick=${close}>${children}</div>`}
    </div>`;
}

/** The eye in the request: review the art director's ideas before any image is drawn. On, only its colour changes. */
function PlanBeforeButton({ checked, disabled, onChange }) {
  return html`
    <button type="button" class=${`icon-button cover-ask-plan ${checked ? 'on' : ''}`} aria-pressed=${checked} aria-label=${t('ai.planOnly')}
      data-tip=${t('ai.planOnlyHint')} data-tip-title=${t('ai.planOnly')} disabled=${disabled} onClick=${() => onChange(!checked)}>
      <span class="icon icon-visibility" aria-hidden="true"></span>
    </button>`;
}

// What drew each cover, once asked for: kept while the page is open, by the cover drawn.
const promptsSent = new Map();

/** Copies a text, and says so for a moment. */
export function CopyButton({ text }) {
  const [copied, setCopied] = useState(false);
  const timer = useRef(null);
  useEffect(() => () => clearTimeout(timer.current), []);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      clearTimeout(timer.current);
      timer.current = setTimeout(() => setCopied(false), 1500);
    } catch {
      // Copying needs a secure page; the text can still be selected.
    }
  };
  const label = copied ? t('aiBatch.promptCopied') : t('action.copy');
  return html`
    <button type="button" class="set-prompt-copy" aria-label=${label} title=${label} onClick=${copy}>
      <span class=${`icon ${copied ? 'icon-check' : 'icon-copy'}`} aria-hidden="true"></span>
    </button>`;
}

/** The prompt the image model got for one cover, word for word, and the images that went with it. */
export function SentPrompt({ request, cacheKey }) {
  const [sent, setSent] = useState(() => promptsSent.get(cacheKey) || null);
  const [error, setError] = useState(null);
  useEffect(() => {
    const cached = promptsSent.get(cacheKey) || null;
    setSent(cached);
    setError(null);
    if (cached) return undefined;
    let alive = true;
    api('ai/conversations/prompt', request).then((result) => {
      promptsSent.set(cacheKey, result.sent);
      if (alive) setSent(result.sent);
    }, (failure) => {
      if (alive) setError(failure);
    });
    return () => { alive = false; };
  }, [cacheKey]);
  if (error) return html`<p class="set-prompt-error">${errorText(error)}</p>`;
  if (!sent) return html`<div class="set-prompt-text loading" aria-busy="true"></div>`;
  const images = [
    sent.current && t('aiBatch.sentCurrent'),
    sent.model && t('aiBatch.sentModel'),
    sent.references && t('aiBatch.sentReferences', { count: sent.references }),
    sent.pasted && t('aiBatch.sentPasted', { count: sent.pasted }),
  ].filter(Boolean);
  return html`
    <div class="set-prompt-text">
      <${CopyButton} text=${sent.text} />
      ${images.length > 0 && html`
        <div class="set-prompt-images">
          ${images.map((label) => html`<span key=${label}><span class="icon icon-image" aria-hidden="true"></span>${label}</span>`)}
        </div>`}
      <pre>${sent.text}</pre>
    </div>`;
}

/**
 * The button that draws new covers, at the foot beside Use cover: its
 * words, or its icon alone on a phone. While the AI works (queue), what it
 * asks for waits in line after what is under way.
 */
export function AskButton({ label, queue = false, primary, disabled, onClick }) {
  const words = queue ? t('ai.queueCovers') : label;
  return html`
    <button type="button" class=${`button cover-ask-go generate-covers ${primary ? 'primary' : ''}`} aria-label=${words} data-tip=${queue || !primary ? words : undefined} disabled=${disabled} onClick=${() => onClick()}>
      <span class=${`icon ${queue ? 'icon-playlist-add' : 'icon-auto-awesome'}`} aria-hidden="true"></span><span class="cover-ask-go-label" aria-hidden="true">${words}</span>
    </button>`;
}

/**
 * The button that draws the book's own cover again (current), beside the
 * one that draws new ones: made better as it is when nothing asks for
 * another look, or in the style asked for. Its words, or its icon alone on
 * a phone; what it does is in its tooltip. The arrow beside it chooses the
 * resolution (ImageSizes::SCALES), from a small menu above it, or a sheet
 * on a phone: with each one's size for one book (sizesFor, asked when the
 * menu opens), the cover's own for each book of a set (series).
 */
export function RedoButton({ label, tip, disabled, onClick, sizesFor = null, series = false }) {
  const [scale, setScale] = useState(keptScale);
  const [open, setOpen] = useState(false);
  const [sizes, setSizes] = useState(null);
  const root = useRef(null);
  const anySize = useAnySize();
  const [sheet] = useState(sheetWidth);
  const close = usePopover(open && !sheet, setOpen, root, false);
  const options = scaleOptions(sizes, series, anySize);
  // A scale the model or the API can't draw is drawn at the largest one below it.
  const chosen = options.some((option) => option.value === scale && option.disabled) ? '1' : scale;

  function toggle() {
    if (open) {
      close();
      return;
    }
    setOpen(true);
    if (sizesFor) sizesFor().then(setSizes, () => {});
  }

  function pick(value) {
    keptScale = value;
    setScale(value);
    if (sheet) setOpen(false);
    else close();
  }

  const items = html`
    ${options.map((option) => html`
      <button type="button" role="menuitemradio" key=${option.value} aria-checked=${option.value === chosen} disabled=${option.disabled}
        class=${`menu-item ${option.value === chosen ? 'chosen' : ''}`} onClick=${() => pick(option.value)}>
        <span class=${`icon icon-check ${option.value === chosen ? '' : 'off'}`} aria-hidden="true"></span>
        <span class="menu-label">${option.label}</span>
        ${option.detail && html`<span class="redo-size">${option.detail}</span>`}
      </button>`)}`;
  return html`
    <div class="redo-split" ref=${root}>
      <button type="button" class="button cover-ask-go" aria-label=${label} data-tip=${tip} data-tip-title=${label} disabled=${disabled} onClick=${() => onClick(chosen)}>
        <span class="icon icon-auto-fix" aria-hidden="true"></span><span class="cover-ask-go-label" aria-hidden="true">${label}</span>
      </button>
      <button type="button" class="button redo-scale" aria-haspopup="menu" aria-expanded=${open} disabled=${disabled}
        aria-label=${`${t('ai.scaleLabel')}: ${t(SCALE_SHORT[chosen])}`} data-tip=${t('ai.scaleLabel')} onClick=${toggle}>
        <span>${t(SCALE_SHORT[chosen])}</span><span class=${`icon icon-expand-${open && !sheet ? 'less' : 'more'}`} aria-hidden="true"></span>
      </button>
      ${open && !sheet && html`
        <div class="redo-menu" role="menu" aria-label=${t('ai.scaleLabel')}>
          <span class="redo-menu-head" aria-hidden="true">${t('ai.scaleLabel')}</span>
          ${items}
        </div>`}
      ${open && sheet && html`
        <${Dialog} title=${t('ai.scaleLabel')} onClose=${() => setOpen(false)} className="redo-sheet">
          <div role="menu" aria-label=${t('ai.scaleLabel')}>${items}</div>
        <//>`}
    </div>`;
}

// The resolution chosen last, for the next covers redrawn.
let keptScale = '1';
const SCALE_SHORT = { 1: 'ai.scale1', 1.5: 'ai.scale15', 2: 'ai.scale2' };
const SCALE_LABELS = { '1.5': 'ai.scale15', '2': 'ai.scale2' };
const FIRST_LABELS = { same: 'ai.scaleSame', standard: 'ai.scaleStandard', largest: 'ai.scaleLargest' };

/**
 * The resolutions to choose from (ImageSizes::enhance): the cover's own,
 * half as large again and twice as large, each with the size it makes once
 * known, and those the image model or the API can't draw turned off; for a
 * set, each cover's own, and the larger ones off when the model draws only
 * its fixed sizes.
 */
function scaleOptions(sizes, series, anySize) {
  if (series || !sizes) {
    return ['1', '1.5', '2'].map((scale) => ({
      value: scale,
      label: t(scale === '1' ? (series ? 'ai.scaleSameEach' : 'ai.scaleSame') : SCALE_LABELS[scale]),
      detail: scale !== '1' && anySize === false ? t('ai.scaleOtherModel') : null,
      disabled: scale !== '1' && anySize === false,
    }));
  }
  return sizes.sizes.map((size) => ({
    value: size.scale,
    label: t(size.scale === '1' ? FIRST_LABELS[size.kind] || 'ai.scaleSame' : SCALE_LABELS[size.scale]),
    detail: size.width ? t('ai.sizeValue', { width: size.width, height: size.height })
      : t(size.unavailable === 'model' ? 'ai.scaleOtherModel' : 'ai.scaleOverLimit'),
    disabled: Boolean(size.unavailable),
  }));
}

/**
 * Sends what the person asked for one at a time (send(task)): a second tap
 * while the first is on its way does nothing, so a conversation is not made
 * twice. Answers whether one is on its way.
 */
export function useOneAtATime() {
  const going = useRef(false);
  const [sending, setSending] = useState(false);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  const send = async (task) => {
    if (going.current) return;
    going.current = true;
    setSending(true);
    try {
      await task();
    } finally {
      going.current = false;
      if (alive.current) setSending(false);
    }
  };
  return [sending, send];
}

/** A fixed set of quantities, then the current value of each format setting. */
function CoverChoices({ items, disabled }) {
  return html`
    <div class="cover-choices">
      ${items.map((item) => {
        if (item.count) {
          return html`
            <fieldset class="cover-quantity" key=${item.name} disabled=${disabled}>
              <legend>${item.label}${item.total && html`<span class="quantity-total" aria-live="polite"> · ${item.total}</span>`}</legend>
              <div class="segmented">
                ${COUNTS.map((value) => html`
                  <label key=${value} class=${item.value === value ? 'selected' : ''}>
                    <input type="radio" name=${item.name} value=${value} checked=${item.value === value} onChange=${() => item.onChange(value)} />
                    ${value}
                  </label>`)}
              </div>
            </fieldset>`;
        }
        const selected = item.options.find((option) => option.value === item.value);
        return html`
          <label class="cover-choice" key=${item.name} data-tip=${item.hint || selected?.tip} data-tip-title=${selected?.label}>
            ${item.label}
            <span class="cover-select">
              ${selected?.icon}
              <select name=${item.name} value=${item.value} disabled=${disabled} aria-describedby=${item.hint && `${item.name}-hint`}
                onChange=${(event) => item.onChange(event.currentTarget.value)}>
                ${item.options.map((option) => html`
                  <option key=${option.value} value=${option.value} disabled=${option.disabled} title=${option.tip}>${option.label}</option>`)}
              </select>
              <span class="icon icon-expand-more" aria-hidden="true"></span>
            </span>
          </label>`;
      })}
      ${items.filter((item) => item.hint).map((item) => html`
        <p key=${item.name} class="cover-choice-hint" id=${`${item.name}-hint`}>${item.hint}</p>`)}
    </div>`;
}

export const countChoice = (name, label, value, onChange, total = null) => ({ name, label, value, onChange, total, count: true });

// The cover proportions (CoverDesign::RATIOS), width over height. The image models before GPT Image 2 draw only 2:3 and 1:1; Gemini's, all but 5:8.
const RATIOS = [['5:8', 5 / 8, 'ai.ratio58'], ['2:3', 2 / 3, 'ai.ratio23'], ['3:4', 3 / 4, 'ai.ratio34'], ['1:1', 1, 'ai.ratio11']];

/** Whether the image model in use draws any size, so covers can be redrawn larger (null while not known). */
export function useAnySize() {
  const status = useAiStatus();
  return status ? status.imageAnySize ?? null : null;
}

/** The proportions the image model in use draws new covers in (null while not known: all are offered). */
function useImageRatios() {
  const status = useAiStatus();
  return status ? status.imageRatios ?? null : null;
}

/** The proportions to draw in, each option with an icon in its shape; those the image model can't draw are turned off. */
export function ratioChoice(name, choices, onChange, ratios) {
  const drawable = (value) => !Array.isArray(ratios) || ratios.includes(value);
  return {
    name, label: t('ai.ratioLabel'), value: choices.ratio, onChange: (ratio) => onChange({ ratio }),
    options: RATIOS.map(([value, shape, tip]) => ({
      value, label: value, disabled: !drawable(value), tip: drawable(value) ? t(tip) : t('ai.ratioModel'),
      icon: html`<span class="ratio-icon" style=${{ '--ratio': shape }} aria-hidden="true"></span>`,
    })),
  };
}

// Covers of a series' other books chosen as its look: the only covers from the library the AI is shown.
const MAX_REFERENCES = 4;

/** The library's covers of the other books of the series these books are in, then of their authors' other books, and those the person chose. */
export function useSeriesReferences(ids, seriesName) {
  const picks = useLibraryPicks('covers', ids, seriesName, [], { kept: false });
  return { ...picks, covers: picks.books };
}

/** All available reference covers can be chosen, including those beyond the first row. */
function SeriesReferences({ references, disabled }) {
  return html`
    <${LibraryPicks} picks=${references} max=${MAX_REFERENCES} disabled=${disabled} title=${t('ai.referencesHeading')}
      hint=${t('ai.referencesHint')} chosenText=${t('ai.referencesChosen', { count: references.chosen.length })} />`;
}

// The resolution an improved cover is drawn at stays as chosen while the page is open.
/**
 * What the text model found when it looked at a cover before the person:
 * checked (and how many times corrected), a problem it could not correct,
 * or corrected without a last look; nothing for a cover not looked at.
 */
export function ReviewLine({ review }) {
  if (!review) return null;
  const { verdict, note } = review;
  const label = reviewLabel(review);
  return html`
    <span class=${`cover-review ${verdict === 'ok' ? 'ok' : 'issue'}`} data-tip=${note || label}>
      <span class=${`icon ${verdict === 'ok' ? 'icon-check' : 'icon-info'}`} aria-hidden="true"></span>
      <span><strong>${label}</strong>${note ? html`<span class="cover-review-note"> · ${note}</span>` : ''}</span>
    </span>`;
}

/** What the review's verdict says, in a few words. */
export function reviewLabel({ verdict, corrections }) {
  return verdict === 'unchecked' ? t('ai.reviewUnchecked', { count: corrections })
    : verdict === 'fix' ? t('ai.reviewIssue')
      : corrections ? t('ai.reviewCorrected', { count: corrections }) : t('ai.reviewOk');
}

/**
 * A cover to choose, in its own proportions (shape, width over height, until
 * it is drawn), which also opens large (onZoom). Until it is drawn, its frame
 * says what it waits with (waiting), when that is more than its note.
 */
function CoverOption({ bookId, label, note, waiting = null, candidate, src, shape = null, selected, applied = false, onSelect, onZoom }) {
  const image = candidate ? candidateUrl(bookId, candidate) : src;
  const proportions = candidate && candidate.width && candidate.height ? `${candidate.width} / ${candidate.height}` : shape ? String(shape) : null;
  return html`
    <div class="cover-option-item">
      <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${onSelect ? selected : undefined}
        disabled=${!candidate || !onSelect} onClick=${onSelect}>
        <span class="cover-option-frame" style=${proportions ? { aspectRatio: proportions } : undefined}>
          ${image
            ? html`<img src=${image} alt=${label} />`
            : html`<span class="cover-option-empty"><strong>${label}</strong><span>${waiting || note}</span></span>`}
          ${applied
            ? html`<${AppliedBadge} />`
            : selected && html`<span class="cover-option-badge">${t('ai.optionSelected')}</span>`}
        </span>
        <span class="cover-option-label">${label}</span>
        ${note && html`<span class="cover-option-note">${note}</span>`}
        <${ReviewLine} review=${candidate?.review} />
      </button>
      ${image && onZoom && html`<${ZoomButton} onClick=${onZoom} />`}
    </div>`;
}

/** A cover already used from the conversation: it is not offered again. */
export const AppliedBadge = () => html`
  <span class="cover-option-badge applied"><span class="icon icon-check" aria-hidden="true"></span>${t('ai.optionApplied')}</span>`;

// A cover the AI drew is shown from the book's history, where it stays after the temporary one is gone.
export const candidateUrl = (bookId, candidate) => (candidate.history ? apiUrl('covers/image', { id: candidate.history, size: 'full' })
  : apiUrl('ai/candidate', { book: bookId, id: candidate.id }));

/** The style tags a cover still to draw waits with, for its empty frame. */
export const waitingStyle = (style) => (style?.tags?.length ? style.tags.map((key) => t(`ai.tag.${key}`)).join(', ') : null);

/**
 * Whether a version is the book's own cover only made better, with nothing
 * asked of it: as the server says once it is drawn, and before that when
 * nothing asks for another look. One changed as asked is "from the current".
 */
const improved = (option) => Boolean(option.current) && !option.changes && !option.style?.notes && (option.candidate ? option.candidate.touchUp === true
  : !option.references && !(option.style?.tags || []).length && !(option.style?.images || []).length);

const optionNote = (option) => (option.state === 'pending' ? t('ai.optionPending')
  : option.state === 'running' ? t('ai.optionDrawing')
    : option.state === 'failed' ? t('aiBatch.failed')
      : option.from ? (option.label ? t('ai.fromVersion', { number: option.from, label: option.label }) : t('ai.fromVersionOnly', { number: option.from }))
        : improved(option) ? t('ai.improvedCurrent')
        : option.current ? (option.label ? t('ai.fromCurrentWith', { label: option.label }) : t('ai.fromCurrent'))
        : option.label ? option.label
          : option.references && option.candidate?.fromModel === false ? t('ai.offReferences') : option.theme?.name || null);

/** The covers of one round in the conversation, small, with what the review found; each opens large. */
function ChatCovers({ bookId, options, onZoom }) {
  return html`
    <div class="chat-covers">
      ${options.map((option) => {
        const review = option.state === 'done' ? option.candidate.review : null;
        const detail = option.label || option.theme?.name;
        return html`
          <button type="button" key=${option.key} class="chat-cover" disabled=${!option.candidate} onClick=${() => onZoom(option.candidate.id)}>
            <span class="chat-cover-image">
              ${option.candidate ? html`<img src=${candidateUrl(bookId, option.candidate)} alt="" />` : html`<span class=${`chat-cover-wait ${option.state}`}></span>`}
            </span>
            <span class="chat-cover-text">
              <strong>${t('ai.versionNumber', { number: option.number })}${detail ? ` · ${detail}` : ''}</strong>
              ${review
                ? html`<span><span class=${review.verdict === 'ok' ? 'chat-ok' : 'chat-issue'}>${reviewLabel(review)}</span>${review.note ? ` · ${review.note}` : ''}</span>`
                : html`<span>${option.state !== 'done' ? optionNote(option) : improved(option) ? t('ai.improved') : t('ai.chatUnchecked')}</span>`}
            </span>
          </button>`;
      })}
    </div>`;
}

/** The research the covers start from, in English as the designer reads it, one tap away. */
function ResearchToggle({ brief }) {
  const [open, setOpen] = useState(false);
  return html`
    <button type="button" class="chat-link" aria-expanded=${open} onClick=${() => setOpen(!open)}>
      ${open ? t('ai.chatResearchHide') : t('ai.chatResearch')}
      <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
    </button>
    ${open && html`<p class="chat-research" lang="en">${brief}</p>`}`;
}

/** The images of a cover drawn again: its own, then the ones of the message that asked for it, the newest MAX_PASTED. */
export const withImages = (style, images) => {
  const all = [...new Set([...(style.images || []), ...images])].slice(-MAX_PASTED);
  return { ...style, images: all.length ? all : undefined };
};

/** A message of the person's, with the images that went with it. */
export const myMessage = (entry) => (entry.images && entry.images.length
  ? [html`<span class="chat-images">${entry.images.map((image) => html`<img key=${image.id} src=${image.shown} alt="" />`)}</span>`, entry.text]
  : entry.text);

/** A ratio's shape, width over height ('5:8' is 0.625). */
export const shapeOf = (ratio) => {
  const [width, height] = String(ratio || '2:3').split(':').map(Number);
  return width > 0 && height > 0 ? width / height : 2 / 3;
};

/** Two lists of found covers as one: a cover found again (the same image) is kept once, where it was first. */
const joinFound = (list, more) => {
  const seen = new Set(list.map((candidate) => candidate.digest));
  return [...list, ...more.filter((candidate) => !seen.has(candidate.digest) && seen.add(candidate.digest))];
};

/**
 * Covers already published for one book. The open catalogs (Open Library,
 * Internet Archive, BnF) are searched as it opens, with no AI; with an AI
 * key, the AI can also search the web for more. Either search can be stopped,
 * by Stop or by closing it; a cover found can be seen large and used at once.
 */
export function FindCoversDialog({ bookId, draft, onUsed, onClose }) {
  const ai = useAiStatus();
  const withAi = Boolean(ai && ai.hasApiKey);
  const [found, setFound] = useState(null);
  const [selected, setSelected] = useState(null);
  // 'catalogs' or 'ai' while one searches, 'use' while a cover is saved.
  const [busy, setBusy] = useState(null);
  const [checking, setChecking] = useState(null);
  const [error, setError] = useState(null);
  const [zoom, setZoom] = useState(null);
  // Google Search's suggestions, when Gemini found the covers with a search: shown with what it found.
  const [suggestions, setSuggestions] = useState(null);
  const alive = useRef(true);
  // The search under way, to stop: its AbortController.
  const searching = useRef(null);

  useEffect(() => {
    searchCatalogs();
    return () => {
      alive.current = false;
      if (searching.current) searching.current.abort();
    };
  }, []);

  // Covers found are added to those in sight; the first one is chosen.
  function add(more) {
    setFound((list) => joinFound(list || [], more));
    if (more.length) setSelected((current) => current || more[0].id);
  }

  function begin(kind) {
    const search = new AbortController();
    searching.current = search;
    setBusy(kind);
    setError(null);
    return { going: () => alive.current && !search.signal.aborted, asked: { signal: search.signal } };
  }

  function end(going) {
    if (!going()) return;
    searching.current = null;
    setChecking(null);
    setBusy(null);
  }

  async function searchCatalogs() {
    const { going, asked } = begin('catalogs');
    try {
      const { found: more } = await api('metadata/covers', { id: bookId, metadata: draft }, {}, asked);
      if (going()) add(more);
    } catch (failure) {
      if (going()) setError(failure);
    }
    if (going()) setFound((list) => list || []);
    end(going);
  }

  // The AI searches the web for the addresses of more covers; each one is downloaded and checked here.
  async function searchWithAi() {
    const { going, asked } = begin('ai');
    try {
      const answer = await api('ai/find-covers', { id: bookId, metadata: draft }, {}, asked);
      const addresses = answer.found;
      if (going() && answer.search?.length) setSuggestions(answer.search);
      for (let index = 0; index < addresses.length && going(); index += 1) {
        setChecking({ done: index + 1, total: addresses.length });
        let candidate = null;
        try {
          ({ candidate } = await api('ai/fetch-cover', { id: bookId, imageUrl: addresses[index].imageUrl }, {}, asked));
        } catch (failure) {
          // One address that cannot be read is skipped; being signed out, or stopping, ends the search.
          if (failure.code === 'not_signed_in' || failure.name === 'AbortError') throw failure;
        }
        if (candidate && going()) add([{ ...candidate, label: addresses[index].label }]);
      }
    } catch (failure) {
      if (going()) setError(failure);
    }
    end(going);
  }

  // Ends the search where it is: what was found stays, and the server stops asking the AI.
  function stop() {
    if (!searching.current) return;
    searching.current.abort();
    searching.current = null;
    setChecking(null);
    setBusy(null);
    setFound((list) => list || []);
  }

  // Closing stops the search; a cover being saved ends first.
  function close() {
    if (busy === 'use') return;
    stop();
    onClose();
  }

  async function use() {
    stop();
    setBusy('use');
    setError(null);
    try {
      const { book } = await api('ai/use-cover', { id: bookId, candidate: selected });
      if (alive.current) onUsed(book);
    } catch (failure) {
      if (!alive.current) return;
      setError(failure);
      setBusy(null);
    }
  }

  const list = found || [];
  const zoomItems = list.map((candidate) => ({ id: candidate.id, src: candidateUrl(bookId, candidate), label: candidate.label,
    note: t('lookup.coverResolution', { width: candidate.width, height: candidate.height }) }));
  const searchingNow = busy === 'catalogs' || busy === 'ai';
  return html`
    <${Dialog} title=${t('ai.findTitle')} onClose=${close} className="wide ai-cover-panel">
      <p class="muted">${t('ai.findDescription')}</p>
      ${busy === 'catalogs' && html`<${AiWorking} label=${t('ai.progressFinding')} />`}
      ${busy === 'ai' && html`
        <${AiWorking} label=${checking ? t('ai.checkingCovers', { done: checking.done, total: checking.total }) : t('ai.findingWithAi')} />`}
      ${error && html`<${AiError} error=${error} />`}
      ${found !== null && list.length === 0 && !searchingNow && !error && html`<p class="muted">${t('ai.findEmpty')}</p>`}
      ${list.length > 0 && html`
        <div class="cover-options">
          ${list.map((candidate) => html`
            <${CoverOption} key=${candidate.id} bookId=${bookId} label=${candidate.label}
              note=${t('lookup.coverResolution', { width: candidate.width, height: candidate.height })} candidate=${candidate}
              selected=${selected === candidate.id} onSelect=${() => setSelected(candidate.id)}
              onZoom=${() => setZoom({ start: Math.max(0, list.findIndex((one) => one.id === candidate.id)) })} />`)}
        </div>`}
      ${suggestions && html`<${GoogleSuggestions} search=${suggestions} />`}
      <div class="actions">
        ${withAi && html`<${AiDataNotice} compact kind="find" />`}
        ${searchingNow ? html`
          <button type="button" class="button" onClick=${stop}>
            <span class="icon icon-stop" aria-hidden="true"></span>${t('ai.chatStop')}
          </button>` : withAi && html`
          <button type="button" class="button" disabled=${busy !== null} onClick=${searchWithAi}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.findWithAi')}
          </button>`}
        <button type="button" class="button primary" disabled=${busy === 'use' || !selected} onClick=${use}>
          ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
        </button>
      </div>
      ${zoom && zoomItems.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoom.start} selected=${selected} onClose=${() => setZoom(null)} onPick=${(id) => setSelected(id)} />`}
    <//>`;
}

/**
 * Planned cover concepts waiting for approval before any image is drawn.
 * Hidden when empty so the resting dialog stays calm and uncluttered.
 */
function PlannedCovers({ options, busy, onDraw, onDrawAll, onReplan, onDiscard }) {
  if (!options.length) return null;
  const ready = options.filter((option) => option.state === 'planned');
  return html`
    <section class="cover-plan-panel" aria-label=${t('ai.plannedHeading')}>
      <div class="cover-plan-head">
        <span class="cover-plan-title">${t('ai.plannedHeading')}</span>
        ${ready.length > 1 && html`
          <button type="button" class="button cover-plan-btn cover-plan-draw" disabled=${busy} onClick=${onDrawAll}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.drawAll', { count: ready.length })}
          </button>`}
      </div>
      <div class=${`cover-plan-grid ${options.length === 1 ? 'single' : ''}`}>
        ${options.map((option) => {
          const theme = option.theme;
          const canEdit = option.state === 'planned' || option.state === 'failed';
          return html`
            <article key=${option.key} class="cover-plan-card">
              <div class="cover-plan-card-head">
                <strong>${t('ai.versionNumber', { number: option.number })}${theme?.name ? ` · ${theme.name}` : ''}</strong>
                <${PaletteSwatches} text=${theme?.palette} compact />
              </div>
              ${option.state === 'pending' && html`<p class="cover-plan-idea muted">${t('ai.choosingThemes')}</p>`}
              ${option.state === 'failed' && html`<p class="cover-plan-idea muted">${t('aiBatch.failed')}</p>`}
              ${theme && html`
                ${theme.idea && html`<p class="cover-plan-idea">${theme.idea}</p>`}
                ${theme.typography && !option.picked?.length && html`<p class="cover-plan-meta"><strong>${t('ai.blueprint.typography')}</strong> · ${theme.typography}</p>`}
                ${theme.interaction && html`<p class="cover-plan-meta"><strong>${t('ai.blueprint.interaction')}</strong> · ${theme.interaction}</p>`}
                ${(theme.scene || theme.composition) && html`<p class="cover-plan-scene">${theme.scene || theme.composition}</p>`}`}
              <div class="cover-plan-actions">
                ${canEdit && html`
                  <button type="button" class="button quiet cover-plan-btn" disabled=${busy} onClick=${() => onReplan(option.key)}>
                    <span class="icon icon-restore" aria-hidden="true"></span>${t('ai.replan')}
                  </button>
                  <button type="button" class="button quiet cover-plan-btn" disabled=${busy} onClick=${() => onDiscard(option.key)}>
                    ${t('ai.discard')}
                  </button>`}
                ${option.state === 'planned' && html`
                  <button type="button" class="button cover-plan-btn cover-plan-draw" disabled=${busy} onClick=${() => onDraw(option.key)}>
                    <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.drawOne')}
                  </button>`}
              </div>
            </article>`;
        })}
      </div>
    </section>`;
}

/**
 * Art direction and prompt of the selected AI cover, closed until opened
 * (matching SetPrompt's quiet disclosure row). Shows style tags, notes,
 * structured blueprint fields, and lazily loads the verbatim image prompt.
 */
function CoverPrompt({ option, conversationId }) {
  const [open, setOpen] = useState(false);
  const [showSent, setShowSent] = useState(false);
  useEffect(() => { setShowSent(false); }, [option?.key]);
  if (!option || option.state !== 'done' || !option.candidate) return null;
  const style = option.style || {};
  const tags = (style.tags || []).map((key) => t(`ai.tag.${key}`));
  const asked = option.changes?.change || '';
  const images = style.images ? style.images.length : 0;
  const theme = option.theme || null;
  const blueprint = [
    ['idea', theme?.idea ? (theme.name ? `${theme.name} — ${theme.idea}` : theme.idea) : ''],
    ['palette', theme?.palette || ''],
    ['composition', theme?.composition || ''],
    ['typography', option.picked?.length ? '' : theme?.typography || ''],
    ['interaction', theme?.interaction || ''],
    ['technique', theme?.technique || ''],
    ['scene', theme?.scene || ''],
  ].filter(([, value]) => Boolean(value));
  // Two columns on a computer, the scene across both; one left alone in its row takes the row too, so none ends in a gap.
  const paired = blueprint.filter(([field]) => field !== 'scene');
  const wide = new Set(['scene', ...(paired.length % 2 ? [paired[paired.length - 1][0]] : [])]);
  const summary = [
    t('ai.versionNumber', { number: option.number }),
    optionNote(option),
    ...tags.slice(0, 2),
  ].filter(Boolean).join(' · ');
  const id = `cover-prompt-${option.key}`;
  const hasSent = Boolean(option.sent && conversationId);
  return html`
    <div class="set-prompt cover-prompt">
      <button type="button" class="set-prompt-toggle" aria-expanded=${open} aria-controls=${id} onClick=${() => setOpen(!open)}>
        <span class="icon icon-short-text" aria-hidden="true"></span>
        <span class="set-prompt-title">${t('aiBatch.setPrompt')}</span>
        ${!open && html`<span class="set-prompt-summary">${summary}</span>`}
        ${!open && html`<${PaletteSwatches} text=${theme?.palette} compact />`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        <div id=${id} class="set-prompt-body">
          ${(tags.length > 0 || images > 0 || style.ratio) && html`
            <div class="set-prompt-tags">
              ${tags.map((tag) => html`<span key=${tag} class="set-prompt-tag">${tag}</span>`)}
              ${style.ratio && html`<span class="set-prompt-tag">${style.ratio}</span>`}
              ${images > 0 && html`<span class="set-prompt-tag"><span class="icon icon-image" aria-hidden="true"></span>${t('ai.withImages', { count: images })}</span>`}
            </div>`}
          ${style.notes && html`<blockquote class="set-prompt-notes">${style.notes}</blockquote>`}
          ${asked && asked !== style.notes && html`<blockquote class="set-prompt-notes">${asked}</blockquote>`}
          ${blueprint.length > 0 && html`
            <dl class="cover-blueprint">
              ${blueprint.map(([field, value]) => html`
                <div key=${field} class=${wide.has(field) ? 'wide' : ''}>
                  <dt>${t(`ai.blueprint.${field}`)}</dt>
                  <dd>
                    ${field === 'palette' && html`<${PaletteSwatches} text=${value} />`}
                    <span>${value}</span>
                  </dd>
                </div>`)}
            </dl>`}
          <div class="cover-prompt-actions">
            ${hasSent && html`
              <button type="button" class="link-button cover-prompt-full" aria-expanded=${showSent} onClick=${() => setShowSent(!showSent)}>
                ${showSent ? t('ai.hideFullPrompt') : t('ai.showFullPrompt')}
                <span class=${`icon ${showSent ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
              </button>`}
            ${conversationId && html`
              <${SavePresetFromCover} request=${{ id: conversationId, option: option.key }} />`}
          </div>
          ${hasSent && showSent && html`
            <${SentPrompt} request=${{ id: conversationId, option: option.key }} cacheKey=${`${conversationId}:${option.key}:${option.candidate.id}`} />`}
        </div>`}
    </div>`;
}

/**
 * New covers for one book, drawn by the AI with the conversation beside
 * them; from the row of covers, the cover as it is can also be improved,
 * and covers already published can be found on the web (each in a dialog
 * of its own). With embed it is the Covers screen of the Edit dialog
 * (edit-books.js): it takes that dialog's conversation (embed.conversation)
 * and puts its messages and its box into the one conversation there
 * (embed.hub); the book's cover comes first in the row with what Edit does
 * with it (embed.current); a cover used keeps it open.
 */
export function AiCoverDialog({ bookId, draft, coverSrc = null, conversationId = null, embed = null, onUsed, onClose }) {
  // Find opens over the covers; drawing new ones, or the book's own again, is the screen itself.
  const [panel, setPanel] = useState(null);
  const [choices, change, ratios] = useCoverChoices();
  const pasted = usePasted();
  const chatPasted = usePasted();
  const [reference, setReference] = useState(null);
  const references = useSeriesReferences([bookId], draft.seriesName);
  const [follow, setFollow] = useState(false);
  const [selected, setSelected] = useState({ generate: null });
  const [busy, setBusy] = useState(null);
  const [sending, sendOnce] = useOneAtATime();
  const [error, setError] = useState(null);
  const [ownMessage, setOwnMessage] = useState('');
  const [message, setMessage] = embed ? [embed.draft, embed.setDraft] : [ownMessage, setOwnMessage];
  const [sendError, setSendError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const [zoom, setZoom] = useState(null);
  const beside = useChatBeside();
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  // The covers and the conversation are kept on the server, which draws and answers while the dialog is closed.
  const own = useConversation('covers', [bookId], { id: conversationId, off: Boolean(embed) });
  const { conversation: kept, view, act, restart, loading } = embed ? embed.conversation : own;
  const options = view ? view.options : [];
  const plannedOptions = options.filter((option) => option.planOnly);
  const stripOptions = options.filter((option) => !option.planOnly);
  const chat = view ? view.chat : null;
  const drawing = view ? view.drawing : [];
  // The version used as the book's cover from this conversation, kept with it.
  const appliedId = view ? view.applied : null;
  // What the AI is doing on the server, or what this dialog is doing itself (using a cover).
  const working = busy !== null || Boolean(view && view.busy);
  const aiBusy = view ? view.busy : null;
  // Only what this dialog does itself holds the choices: covers asked for while the AI works wait in line.
  const held = busy !== null;

  useEffect(() => {
    api('ai/reference', { id: bookId, seriesName: draft.seriesName })
      .then((result) => { if (alive.current) setReference(result.reference); }, () => {});
  }, []);

  const choose = (which, id) => setSelected((current) => ({ ...current, [which]: id }));
  // In Edit, the images sent for the book (pasted, dropped, picked) come after its cover, as covers of its history;
  // the one just sent is chosen.
  const added = embed && embed.added ? embed.added : [];
  const ownId = (id) => (typeof id === 'string' && id.startsWith('own:') ? id.slice(4) : null);
  useEffect(() => {
    if (embed && embed.fresh) choose('generate', `own:${embed.fresh.id}`);
  }, [embed && embed.fresh && embed.fresh.key]);
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };
  const openPanel = (which) => {
    setError(null);
    setPanel(which);
  };
  const closePanel = () => setPanel(null);

  // The first cover of the newest round that is ready is selected, as is the newest one ready when the dialog opens;
  // a conversation opened again whose cover was used shows that one, as applied.
  const round = drawing.join();
  const shownRound = useRef(null);
  useEffect(() => {
    if (!view) return;
    const ready = options.filter((option) => option.state === 'done' && option.candidate);
    if (shownRound.current !== round) {
      const opening = shownRound.current === null;
      shownRound.current = round;
      // More covers asked for while these were drawn: the one chosen stays chosen.
      if (!opening && selected.generate && ready.some((option) => option.candidate.id === selected.generate)) return;
      const used = opening && appliedId ? ready.find((option) => option.candidate.id === appliedId) : null;
      const first = used || ready.find((option) => drawing.includes(option.key)) || (drawing.length ? null : ready[0]);
      choose('generate', first ? first.candidate.id : null);
      return;
    }
    if (!selected.generate) {
      const first = ready.find((option) => drawing.includes(option.key));
      if (first) choose('generate', first.candidate.id);
    }
  }, [view]);

  // An answer that came while the covers were in sight is counted on the conversation's tab.
  const said = useRef(null);
  useEffect(() => {
    // A conversation opened again starts counting once it is here: what it already holds is not new.
    if (loading) return;
    const count = chat ? chat.log.filter((entry) => entry.kind !== 'user').length : 0;
    if (said.current !== null && count > said.current && !beside && tab !== 'chat') setUnread((now) => now + count - said.current);
    said.current = count;
  }, [chat]);

  // A message the AI could not answer goes back to the box, with its images.
  const returned = view ? view.returned : null;
  const putBack = useRef(null);
  useEffect(() => {
    if (!returned || putBack.current === returned.key) return;
    putBack.current = returned.key;
    setMessage((now) => now || returned.text);
    if (returned.images.length) chatPasted.putBack(returned.images);
  }, [returned && returned.key]);

  /**
   * A new conversation, from nothing: the options come back empty, and the
   * next covers start from a new research. The one before stays on the
   * Conversations page, with its covers.
   */
  function startOver() {
    restart();
    change(NO_STYLE);
    pasted.take();
    chatPasted.take();
    references.choose([]);
    setFollow(false);
    choose('generate', null);
    setError(null);
    setMessage('');
    setSendError(null);
    setUnread(0);
    setTab('main');
    setZoom(null);
    shownRound.current = null;
    said.current = null;
  }

  /**
   * New versions from the options, after the ones already drawn; the
   * conversation shows them too. On the server the AI researches the book,
   * chooses a theme for each version, then they are drawn; with current,
   * each is the book's own cover drawn again in the style asked for, with
   * nothing researched; with planOnly, pauses after choosing themes for review.
   */
  async function generate(asked = {}) {
    const planOnly = asked.current ? false : (asked.planOnly ?? choices.planOnly);
    await sendOnce(async () => {
      setError(null);
      // Asked for while the AI works, or planning only: the cover chosen stays chosen.
      if (!aiBusy && !planOnly) choose('generate', null);
      try {
        await act('generate', {
          metadata: draft, versions: choices.versions, ...styleOf(choices, pasted), picked: references.chosen,
          follow: follow && !references.chosen.length, ...asked, planOnly: planOnly || undefined,
        });
      } catch (failure) {
        if (alive.current) setError(failure);
      }
    });
  }

  /** Approves one or all planned concepts and draws them now. */
  async function drawPlanned(key = null) {
    await sendOnce(async () => {
      setError(null);
      try {
        await act('draw-planned', key ? { key } : {});
      } catch (failure) {
        if (alive.current) setError(failure);
      }
    });
  }

  /** Replaces a planned concept with a fresh direction before drawing. */
  async function replanPlanned(key) {
    await sendOnce(async () => {
      setError(null);
      try {
        await act('replan', { key });
      } catch (failure) {
        if (alive.current) setError(failure);
      }
    });
  }

  /** Discards a planned concept cleanly without cluttering the conversation. */
  async function discardPlanned(key) {
    await sendOnce(async () => {
      setError(null);
      try {
        await act('discard-planned', { key });
      } catch (failure) {
        if (alive.current) setError(failure);
      }
    });
  }

  /** Stops what the AI is doing: an answer on its way is left, covers not started yet are not drawn. */
  async function stop() {
    try {
      await act('stop');
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /** A message to the AI; what it asks to draw again is drawn as new versions. Sent while the AI works, it steers it. */
  async function ask(text) {
    // Before the first covers, in the Edit dialog's one conversation: what is written is what they are drawn with.
    if (!chat) {
      setMessage('');
      change({ notes: text });
      await generate({ notes: text, planOnly: false });
      return;
    }
    const images = chatPasted.take();
    setMessage('');
    setSendError(null);
    try {
      await act('ask', { text, images, metadata: draft, style: styleOf(choices, pasted), picked: references.chosen });
    } catch (failure) {
      if (!alive.current) return;
      setMessage(text);
      chatPasted.putBack(images);
      setSendError(failure);
    }
  }

  async function use() {
    const candidate = selected.generate;
    setBusy('use');
    setError(null);
    const own = ownId(candidate);
    try {
      const { book } = own ? await api('covers/use', { id: own })
        : await api('ai/use-cover', { id: bookId, candidate, history: historyOf.get(candidate) });
      // A version drawn in the conversation is kept as applied there, so it is not offered again.
      if (!own) await act('applied', { candidate }).catch(() => {});
      if (own) {
        embed.usedAdded(own);
        choose('generate', null);
      }
      onUsed(book);
      if (embed) {
        if (alive.current) {
          setBusy(null);
          setPanel(null);
        }
        return;
      }
      onClose();
    } catch (failure) {
      if (!alive.current) return;
      setError(failure);
      setBusy(null);
    }
  }

  // What the conversation's stop button stops: the research, the drawing and the answers of this dialog's covers.
  const stoppable = ['brief', 'themes', 'generate', 'chat'].includes(aiBusy);
  const historyOf = new Map(stripOptions.filter((option) => option.candidate).map((option) => [option.candidate.id, option.candidate.history]));
  const selectedOption = stripOptions.find((option) => option.state === 'done' && option.candidate && option.candidate.id === selected.generate) || null;
  // The screen shows its own error and the conversation's (Find shows its own in its dialog).
  const shownError = error || (view ? asError(view.error) : null);
  // The version chosen is the book's cover from this conversation already: nothing to use.
  const usedAlready = Boolean(appliedId) && selected.generate === appliedId && busy !== 'use';
  const ready = stripOptions.filter((option) => drawing.includes(option.key) && ['done', 'failed'].includes(option.state)).length;
  // Every cover of the list in sight, to see large and go through.
  const zoomItems = stripOptions.filter((option) => option.candidate).map((option) => ({
    id: option.candidate.id, src: candidateUrl(bookId, option.candidate), label: t('ai.versionNumber', { number: option.number }), note: optionNote(option),
  }));
  const openZoom = (id) => setZoom({ start: Math.max(0, zoomItems.findIndex((item) => item.id === id)) });

  // Refresh saved combinations whenever the cover chat agent saves a new preset.
  const presetKeys = (chat ? chat.log : []).filter((entry) => entry.kind === 'assistant' && entry.preset).map((entry) => entry.key).join(',');
  const seenPresets = useRef(null);
  useEffect(() => {
    if (seenPresets.current !== null && presetKeys && presetKeys !== seenPresets.current) {
      refreshCoverPresets();
    }
    seenPresets.current = presetKeys;
  }, [presetKeys]);

  const applyPreset = (preset) => change({ tags: [...(preset.tags || [])], ...(preset.notes ? { notes: preset.notes } : {}) });

  // The conversation is beside the covers on a computer, and a tab on a phone once there is one.
  const withChat = !embed && (beside || chat !== null);
  const messages = [];
  const byKey = new Map(options.map((option) => [option.key, option]));
  for (const entry of chat ? chat.log : []) {
    if (entry.kind === 'user') {
      messages.push({ who: 'me', key: entry.key, at: entry.at, content: myMessage(entry) });
    } else if (entry.kind === 'assistant') {
      messages.push({
        who: 'ai', key: entry.key, at: entry.at, search: entry.search,
        content: [
          entry.text && html`<p>${entry.text}</p>`,
          entry.preset && html`<${ChatPresetCard} preset=${entry.preset} onApply=${applyPreset} />`,
        ].filter(Boolean),
      });
    } else {
      const round = entry.keys.map((key) => byKey.get(key)).filter(Boolean);
      const done = round.filter((option) => option.state === 'done').length;
      // Versions of the book's own cover: nothing was researched; only made better, nothing was looked at either.
      const redrawn = round.length > 0 && round.every((option) => option.current);
      const better = redrawn && round.every(improved);
      const cards = html`<${ChatCovers} bookId=${bookId} options=${round} onZoom=${(id) => { setPanel(null); openZoomOf(id); }} />`;
      if (entry.after && messages.length) {
        const last = messages[messages.length - 1];
        last.content = [...last.content, cards,
          round.every((option) => ['done', 'failed'].includes(option.state)) && done > 0 && html`<p class="chat-cost">${t('ai.chatRedrawn', { count: done })}</p>`];
      } else {
        messages.push({
          who: 'ai', key: entry.key, at: entry.at, search: entry.first && !redrawn ? chat.research.search : null,
          content: entry.first
            ? [!redrawn && chat.research.summary && html`<p>${chat.research.summary}</p>`, !redrawn && chat.research.brief && html`<${ResearchToggle} brief=${chat.research.brief} />`,
              html`<p>${t(better ? 'ai.chatImproved' : redrawn ? 'ai.chatRedrew' : 'ai.chatDrew', { count: round.length })}</p>`, cards]
            : [html`<p>${t(better ? 'ai.chatImproved' : redrawn ? 'ai.chatRedrewMore' : 'ai.chatDrewMore', { count: round.length })}</p>`, cards],
        });
      }
    }
  }
  // A cover of the conversation opens large among the new ones.
  function openZoomOf(id) {
    const items = stripOptions.filter((option) => option.candidate);
    setZoom({ start: Math.max(0, items.findIndex((option) => option.candidate.id === id)) });
  }
  // A conversation with something in it can be started over, once the AI and this dialog are done.
  const fresh = (options.length > 0 || chat !== null) && html`
    <${NewChatButton} disabled=${working} onClick=${startOver} />`;
  const conversation = withChat && html`
    <${AiChat} beside=${beside} head=${fresh} empty=${t('ai.chatEmpty')} messages=${messages} sending=${aiBusy === 'chat'}
      canSend=${chat !== null && (!working || stoppable)} placeholder=${t('ai.chatPlaceholder')} error=${sendError || asError(view && view.chatError)}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${onClose} pasted=${chatPasted} open=${chat !== null}
      busy=${stoppable} onStop=${stop} />`;
  const onChatTab = withChat && !beside && tab === 'chat';

  // In the Edit dialog, the one conversation there shows this one's messages, and its box writes here.
  useEffect(() => {
    if (!embed) return;
    embed.hub.parts.covers = {
      messages, sending: aiBusy === 'chat', canSend: chat !== null ? !working || stoppable : !working && !loading && !pasted.working,
      placeholder: t('ai.chatPlaceholder'), error: sendError || asError(view && view.chatError), onSend: ask, pasted: chatPasted,
      busy: stoppable, started: options.length > 0 || chat !== null, working, reset: startOver,
    };
    embed.hub.notify();
  });

  const askLabel = choices.planOnly
    ? t('ai.planVersions', { count: choices.versions })
    : t('ai.generateVersions', { count: choices.versions });
  const useButton = usedAlready
    ? html`
      <button type="button" class="button primary" disabled>
        <span class="icon icon-check" aria-hidden="true"></span>${t('ai.coverApplied')}
      </button>`
    : html`
      <button type="button" class="button primary use-covers" disabled=${held || !selected.generate} onClick=${use}>
        ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
      </button>`;

  const alternatives = added.length > 0 || stripOptions.length > 0;
  const current = (embed?.current || coverSrc) && html`
    <div class="cover-strip-current">
      <span class="cover-strip-frame">${embed?.current ? embed.current.cover : html`<img src=${coverSrc} alt=${t('ai.currentCover')} />`}</span>
      ${alternatives && (embed?.current
        ? html`<${CoverActions} title=${t('ai.currentCover')}>${embed.current.actions}<//>`
        : html`<strong class="cover-option-label">${t('ai.currentCover')}</strong>`)}
      ${!alternatives && embed?.current && html`<span class="cover-tile-actions">${embed.current.actions}</span>`}
    </div>`;
  const body = html`
      <div class="single-cover-box">
        <div class="single-cover">
          ${!alternatives && current}
          <${CoverAsk} id=${`${bookId}-cover`} choices=${choices} onChange=${change} disabled=${held} pasted=${pasted}
            placeholder=${t('ai.requestPlaceholder')} references=${references} hasResults=${alternatives} items=${[
              countChoice(`${bookId}-versions`, t('ai.versionsLabel'), choices.versions, (versions) => change({ versions })),
              ratioChoice(`${bookId}-ratio`, choices, change, ratios),
            ]}>
            ${reference && !references.chosen.length && html`
              <div class="cover-toggles">
                <label class="check-row cover-follow">
                  <input type="checkbox" checked=${follow} disabled=${held} onChange=${(event) => setFollow(event.currentTarget.checked)} />
                  <span>${t('ai.followReference', { title: reference.title })}</span>
                </label>
              </div>`}
          <//>
        </div>
      </div>

      ${aiBusy === 'brief' && html`<${AiWorking} label=${t('ai.researching')} />`}
      ${aiBusy === 'themes' && html`<${AiWorking} label=${t('ai.choosingThemes')} />`}
      ${aiBusy === 'generate' && html`<${AiWorking} label=${t('aiBatch.progressSeries', { done: ready, total: drawing.length })} />`}
      ${shownError && html`<${AiError} error=${shownError} />`}

      <${PlannedCovers} options=${plannedOptions} busy=${held || sending}
        onDraw=${drawPlanned} onDrawAll=${() => drawPlanned()} onReplan=${replanPlanned} onDiscard=${discardPlanned} />

      ${alternatives && html`
        <div class="cover-strip-box"><div class="cover-strip">
          ${current}
          ${added.map((cover) => html`
            <${CoverOption} key=${cover.id} bookId=${bookId} label=${t('covers.short.uploaded')}
              candidate=${{ id: `own:${cover.id}`, history: cover.id, width: cover.width, height: cover.height }}
              selected=${selected.generate === `own:${cover.id}`} onSelect=${() => choose('generate', `own:${cover.id}`)} />`)}
          ${stripOptions.map((option) => html`
            <${CoverOption} key=${option.key} bookId=${bookId} label=${t('ai.versionNumber', { number: option.number })} note=${optionNote(option)}
              waiting=${['pending', 'running'].includes(option.state) ? waitingStyle(option.style) : null} candidate=${option.candidate} shape=${shapeOf(option.style?.ratio)} selected=${Boolean(option.candidate) && selected.generate === option.candidate.id}
              applied=${Boolean(option.candidate) && option.candidate.id === appliedId}
              onSelect=${() => choose('generate', option.candidate.id)} onZoom=${option.candidate && (() => openZoom(option.candidate.id))} />`)}
        </div></div>`}

      <${CoverPrompt} option=${selectedOption} conversationId=${kept?.id} />

      <div class="actions covers-foot">
        <button type="button" class="button quiet lookup-start" aria-label=${t('ai.findTitle')} disabled=${held} onClick=${() => openPanel('find')}>
          <span class="icon icon-image-search" aria-hidden="true"></span><span class="covers-foot-label" aria-hidden="true">${t('ai.findTitle')}</span>
        </button>
        <${AiDataNotice} compact kind="cover" />
        ${coverSrc && html`
          <${RedoButton} label=${t('ai.redoCurrent')} tip=${t('ai.redoCurrentHint')} disabled=${held || sending || pasted.working || loading}
            sizesFor=${() => api('ai/enhance-sizes', { id: bookId, ratio: choices.ratio })} onClick=${(scale) => generate({ current: true, scale })} />`}
        <${AskButton} label=${askLabel} primary=${!selected.generate || usedAlready} queue=${Boolean(aiBusy)} disabled=${held || sending || pasted.working || loading} onClick=${generate} />
        ${selected.generate && useButton}
      </div>`;

  // Covers already published, over the covers: a cover used from there is the book's, and Find closes.
  const findPanel = panel === 'find' && html`
    <${FindCoversDialog} bookId=${bookId} draft=${draft} onClose=${closePanel}
      onUsed=${(book) => {
        setPanel(null);
        onUsed(book);
        if (!embed) onClose();
      }} />`;

  const zoomed = html`
      ${zoom && zoomItems.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoom.start} selected=${selected.generate} onClose=${() => setZoom(null)}
          onPick=${(id) => {
            choose('generate', id);
            // Chosen from the conversation on a phone: the covers, with Use cover, come back in sight.
            if (onChatTab) showTab('main');
          }} />`}
`;
  if (embed) {
    return embed.hidden ? null : html`${body}${findPanel}${zoomed}`;
  }

  return html`
    <${Dialog} title=${t('ai.coverTitle')} onClose=${onClose} actions=${beside ? null : fresh}
      className=${`wide ai-cover-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabCovers')} unread=${unread} />`}
      ${onChatTab ? conversation : body}
      ${findPanel}
      ${zoomed}
    <//>`;
}

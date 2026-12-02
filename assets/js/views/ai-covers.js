// The app's cover dialog (CoverGenerationDialog) with an OpenAI API key:
// find covers already published for the book, draw from one to four new
// ones, or redraw the cover the book has at a better quality. A new cover
// starts from what the AI learns about the book on the web and from the
// style tags and notes the person chose; it never starts from the cover in
// the library. Using one replaces the book's cover right away, as in the app.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { language, t } from '../i18n.js';
import { ChoiceGroup, Dialog } from './common.js';
import { AiDataNotice, AiError, AiWorking, FINAL_FAILURES, LibraryPicks, SourceSwitch, useLibraryPicks } from './ai.js';
import { AiChat, ChatTabs, useChatBeside } from './ai-chat.js';
import { Lightbox, ZoomButton } from './lightbox.js';
import { AddImageButton, MAX_PASTED, PastedImages, pasteHandlers, usePasted } from './pasted.js';

/** Covers drawn at the same time: each one holds one of the host's PHP processes for up to a minute or two. */
export const COVERS_AT_ONCE = 2;
/** The style tags (CoverDesign::TAGS), which mix. */
const TAGS = [
  'classic', 'retro', 'victorian', 'artnouveau', 'artdeco', 'bauhaus', 'constructivist', 'modernist',
  'retrofuturist', 'popart', 'psychedelic', 'brutalist', 'pulp', 'gothic', 'noir', 'typographic',
  'illustrated', 'painterly', 'watercolour', 'lineart', 'printmaking', 'woodblock', 'risograph', 'collage',
  'papercut', 'photographic', 'cinematic', 'botanical', 'cartographic', 'minimal', 'abstract', 'surreal',
  'playful', 'pastel', 'monochrome', 'neon',
];
const COUNTS = [1, 2, 3, 4];

// The tags, notes and counts stay as chosen while the page is open, for one book and for a series.
const kept = { tags: [], notes: '', versions: 2, sets: 2 };

export function useCoverChoices() {
  const [choices, setChoices] = useState(() => ({ ...kept }));
  return [choices, (change) => {
    Object.assign(kept, change);
    setChoices((current) => ({ ...current, ...change }));
  }];
}

/** What a cover request sends of the person's choices, and of the images pasted as references (usePasted). */
export const styleOf = (choices, pasted = null) => ({
  tags: choices.tags, notes: choices.notes.trim() || undefined, images: pasted && pasted.ids.length ? pasted.ids : undefined,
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

/** The style tags to mix and the person's notes, with images pasted as references (usePasted), open until they close it. */
/**
 * Where the rows of chips break, so that every row is about as full as the
 * others: the chips then grow a little to fill their rows, and no row is
 * left with two chips stretched across it. Fewest rows that fit, then the
 * least uneven (the sum of the squares of what each row leaves empty).
 */
function balancedBreaks(widths, room, gap) {
  const count = widths.length;
  const width = (from, to) => widths.slice(from, to).reduce((sum, value) => sum + value, 0) + gap * (to - from - 1);
  // best[i]: [rows, cost, start of the last row] of the best layout of the first i chips.
  const best = [[0, 0, 0]];
  for (let end = 1; end <= count; end += 1) {
    let pick = null;
    for (let start = end - 1; start >= 0; start -= 1) {
      const used = width(start, end);
      if (used > room && start < end - 1) break;
      const [rows, cost] = best[start];
      const candidate = [rows + 1, cost + (room - Math.min(used, room)) ** 2, start];
      if (!pick || candidate[0] < pick[0] || (candidate[0] === pick[0] && candidate[1] < pick[1])) pick = candidate;
    }
    best.push(pick);
  }
  const breaks = new Set();
  for (let end = count; end > 0; end = best[end][2]) {
    if (best[end][2] > 0) breaks.add(best[end][2]);
  }
  return breaks;
}

/** The breaks of a row of chips (style-tag) that fills its rows evenly, again when its width or its chips change. */
function useBalancedRows(row, key) {
  const [breaks, setBreaks] = useState(() => new Set());
  useLayoutEffect(() => {
    const element = row.current;
    if (!element || typeof ResizeObserver === 'undefined') return undefined;
    let width = -1;
    const measure = () => {
      // A phone slides the chips sideways in a band: no rows to balance there.
      if (getComputedStyle(element).display !== 'flex') {
        setBreaks((current) => (current.size ? new Set() : current));
        return;
      }
      element.classList.add('measuring');
      const chips = [...element.querySelectorAll('.style-tag')];
      const widths = chips.map((chip) => chip.getBoundingClientRect().width);
      element.classList.remove('measuring');
      const gap = parseFloat(getComputedStyle(element).columnGap) || 0;
      const next = balancedBreaks(widths, element.clientWidth, gap);
      setBreaks((current) => (current.size === next.size && [...next].every((index) => current.has(index)) ? current : next));
    };
    const watch = new ResizeObserver(() => {
      if (element.clientWidth === width) return;
      width = element.clientWidth;
      measure();
    });
    watch.observe(element);
    document.fonts?.ready.then(measure, () => {});
    measure();
    return () => watch.disconnect();
  }, [key]);
  return breaks;
}

export function CoverStyle({ id, choices, onChange, disabled, pasted = null }) {
  const [open, setOpen] = useState(true);
  const tagRow = useRef(null);
  const breaks = useBalancedRows(tagRow, `${open}/${choices.tags.join()}`);
  const toggle = (key) => onChange({ tags: choices.tags.includes(key) ? choices.tags.filter((tag) => tag !== key) : [...choices.tags, key] });
  const summary = [...choices.tags.map((key) => t(`ai.tag.${key}`)), choices.notes.trim() ? t('ai.withNotes') : null,
    pasted && pasted.images.length ? t('ai.withImages', { count: pasted.images.length }) : null].filter(Boolean).join(', ');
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
          <div class="style-tags" role="group" aria-label=${t('ai.styleHeading')} ref=${tagRow}>
            ${TAGS.map((key, index) => {
              const on = choices.tags.includes(key);
              return html`
                ${breaks.has(index) && html`<span key=${`break-${key}`} class="style-break" aria-hidden="true"></span>`}
                <button type="button" key=${key} class="style-tag" aria-pressed=${on} disabled=${disabled} onClick=${() => toggle(key)}>
                  ${on && html`<span class="icon icon-check" aria-hidden="true"></span>`}${t(`ai.tag.${key}`)}
                </button>`;
            })}
          </div>
          <div class="field">
            <label for=${`${id}-notes`}>${t('ai.notesLabel')}</label>
            <div class=${pasted ? 'notes-box' : ''} ...${pasted ? pasteHandlers(pasted, disabled) : {}}>
              <textarea id=${`${id}-notes`} rows="3" maxlength="1000" placeholder=${t(pasted ? 'ai.notesImagesPlaceholder' : 'ai.notesPlaceholder')} value=${choices.notes}
                disabled=${disabled} onInput=${(event) => onChange({ notes: event.currentTarget.value })}></textarea>
              ${pasted && html`<${AddImageButton} pasted=${pasted} disabled=${disabled} />`}
            </div>
            ${pasted && html`<${PastedImages} images=${pasted.images} onRemove=${pasted.remove} disabled=${disabled} />`}
          </div>
        </div>`}
    </section>`;
}

/** How many versions, or series sets, to draw at once. */
export function CountPicker({ name, label, value, onChange, disabled }) {
  return html`
    <div class="cover-count">
      <${ChoiceGroup} name=${name} label=${label} value=${value} disabled=${disabled} onChange=${onChange}
        options=${COUNTS.map((count) => ({ value: count, label: String(count) }))} />
      <span class="ai-ratio">${t('ai.aspectRatio')}</span>
    </div>`;
}

// Covers of a series' other books chosen as its look: the only covers from the library the AI is shown.
const MAX_REFERENCES = 4;

/** The library's covers of the other books of the series these books are in, and those the person chose. */
export function useSeriesReferences(ids, seriesName) {
  const picks = useLibraryPicks('covers', ids, seriesName);
  return { ...picks, covers: picks.books };
}

/** The covers of the series' other books, to tick the ones whose look the new covers keep. */
export function SeriesReferences({ references, disabled }) {
  return html`
    <${LibraryPicks} picks=${references} max=${MAX_REFERENCES} disabled=${disabled} title=${t('ai.referencesHeading')}
      chosenText=${t('ai.referencesChosen', { count: references.chosen.length })} />`;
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
    <span class=${`cover-review ${verdict === 'ok' ? 'ok' : 'issue'}`} title=${note || label}>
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

/** A cover to choose, which also opens large (onZoom). */
function CoverOption({ bookId, label, note, candidate, src, selected, onSelect, onZoom }) {
  const image = candidate ? candidateUrl(bookId, candidate) : src;
  return html`
    <div class="cover-option-item">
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
        <${ReviewLine} review=${candidate?.review} />
      </button>
      ${image && onZoom && html`<${ZoomButton} onClick=${onZoom} />`}
    </div>`;
}

export const candidateUrl = (bookId, candidate) => apiUrl('ai/candidate', { book: bookId, id: candidate.id });

const optionNote = (option) => (option.state === 'pending' ? t('ai.optionPending')
  : option.state === 'running' ? t('ai.optionDrawing')
    : option.state === 'failed' ? t('aiBatch.failed')
      : option.from ? (option.label ? t('ai.fromVersion', { number: option.from, label: option.label }) : t('ai.fromVersionOnly', { number: option.from }))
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
                : html`<span>${option.state === 'done' ? t('ai.chatUnchecked') : optionNote(option)}</span>`}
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

/** The style choices of a round, as each of its covers is drawn with them. */
const sameStyle = (a, b) => JSON.stringify([a.tags, a.notes || '', a.images || []]) === JSON.stringify([b.tags, b.notes || '', b.images || []]);

/** The images of a cover drawn again: its own, then the ones of the message that asked for it, the newest MAX_PASTED. */
export const withImages = (style, images) => {
  const all = [...new Set([...(style.images || []), ...images])].slice(-MAX_PASTED);
  return { ...style, images: all.length ? all : undefined };
};

/** A message of the person's, with the images that went with it. */
export const myMessage = (entry) => (entry.images && entry.images.length
  ? [html`<span class="chat-images">${entry.images.map((image) => html`<img key=${image.id} src=${image.shown} alt="" />`)}</span>`, entry.text]
  : entry.text);

export function AiCoverDialog({ bookId, draft, coverSrc = null, onUsed, onClose }) {
  const [mode, setMode] = useState('generate');
  const [choices, change] = useCoverChoices();
  const pasted = usePasted();
  const chatPasted = usePasted();
  const [reference, setReference] = useState(null);
  const references = useSeriesReferences([bookId], draft.seriesName);
  const [follow, setFollow] = useState(false);
  const [options, setOptions] = useState([]);
  const [drawing, setDrawing] = useState([]);
  const [found, setFound] = useState(null);
  const [enhanced, setEnhanced] = useState(null);
  const [changes, setChanges] = useState('');
  const [scale, setScale] = useState(keptScale);
  const [sizes, setSizes] = useState(null);
  const [selected, setSelected] = useState({ generate: null, find: null, enhance: null });
  const [busy, setBusy] = useState(null);
  const [checking, setChecking] = useState(null);
  const [error, setError] = useState(null);
  // The conversation: what the AI found and was asked for, and the rounds of covers, in order.
  const [chat, setChat] = useState(null);
  const [message, setMessage] = useState('');
  const [chatError, setChatError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const [zoom, setZoom] = useState(null);
  const beside = useChatBeside();
  const alive = useRef(true);
  const counters = useRef({ number: 0, round: 0, message: 0 });
  // What async work reads when it ends: the covers and the conversation as they are by then.
  const latest = useRef({});
  latest.current = { options, chat, tab, beside, busy };
  // A stop, or a message sent while the AI works, ends the work going on: what it started goes on to its end, nothing more starts.
  const run = useRef(0);
  const live = (mine) => alive.current && run.current === mine;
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
  // An answer that came while the covers were in sight is counted on the conversation's tab.
  const tell = () => {
    if (!latest.current.beside && latest.current.tab !== 'chat') setUnread((count) => count + 1);
  };
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  /** Draws the covers of one round, a few at a time; the first one ready is selected. */
  async function draw(list, brief) {
    const mine = run.current;
    const update = (key, change) => setOptions((current) => current.map((option) => (option.key === key ? { ...option, ...change } : option)));
    const keys = new Set(list.map((option) => option.key));
    setDrawing([...keys]);
    choose('generate', null);
    setBusy('generate');
    await inTurns(list, COVERS_AT_ONCE, async (option) => {
      if (!live(mine)) return false;
      update(option.key, { state: 'running' });
      try {
        const { candidate } = await api('ai/generate-cover', {
          id: bookId, metadata: draft, theme: option.theme || undefined, brief, ...option.style, review: true, uiLanguage: language(),
          references: option.picked.length ? option.picked : undefined,
          followReference: option.follow || undefined,
          changes: option.changes,
        });
        if (!alive.current) return false;
        // Drawn, and paid for: shown even when the work was stopped meanwhile.
        update(option.key, { state: 'done', candidate });
        setSelected((current) => (current.generate ? current : { ...current, generate: candidate.id }));
        return live(mine);
      } catch (failure) {
        if (!alive.current) return false;
        update(option.key, { state: 'failed' });
        if (!live(mine)) return false;
        setError(failure);
        return !FINAL_FAILURES.has(failure.code);
      }
    });
    if (!alive.current) return;
    setOptions((current) => current.map((option) => (keys.has(option.key) && option.state === 'pending' ? { ...option, state: 'failed' } : option)));
    if (live(mine)) setBusy(null);
  }

  /** Stops what the AI is doing: an answer on its way is left, covers not started yet are not drawn. */
  function stop() {
    run.current += 1;
    setBusy(null);
    setOptions((current) => current.map((option) => (option.state === 'pending' ? { ...option, state: 'failed' } : option)));
  }

  /**
   * New versions from the options, after the ones already drawn; the
   * conversation shows them too. The AI researches the book, then chooses
   * a theme for each version, then they are drawn.
   */
  async function generate() {
    const picked = references.chosen;
    const style = styleOf(choices, pasted);
    const round = `r${++counters.current.round}`;
    const drawn = latest.current.options.map((option) => option.theme?.name).filter(Boolean);
    const pending = Array.from({ length: choices.versions }, (_, index) => ({
      key: `${round}-${index}`, number: ++counters.current.number, theme: null, round, state: 'pending', candidate: null,
      references: picked.length > 0, picked, follow: follow && !picked.length, style,
    }));
    setOptions((current) => [...pending, ...current]);
    choose('generate', null);
    setError(null);
    setBusy('brief');
    const mine = run.current;
    const failed = (failure) => {
      setError(failure);
      setOptions((current) => current.map((option) => (option.round === round ? { ...option, state: 'failed' } : option)));
      setBusy(null);
    };
    let research = null;
    let themes = null;
    try {
      research = await coverResearch(bookId, draft);
      if (!live(mine)) return;
      setBusy('themes');
      themes = await coverThemes({
        books: [{ id: bookId, metadata: draft, brief: research?.brief ?? undefined }], count: pending.length, style, picked, drawn,
      });
    } catch (failure) {
      if (live(mine)) failed(failure);
      return;
    }
    if (!live(mine)) return;
    const themed = pending.map((option, index) => ({ ...option, theme: themes?.[index] ?? null }));
    const byKey = new Map(themed.map((option) => [option.key, option]));
    setOptions((current) => current.map((option) => (byKey.has(option.key) ? { ...option, theme: byKey.get(option.key).theme } : option)));
    const covers = { kind: 'covers', key: round, keys: pending.map((option) => option.key) };
    setChat((current) => (current
      ? { ...current, log: [...current.log, { ...covers, fresh: true, style: sameStyle(current.context, style) ? undefined : style }] }
      : { research: research || { brief: null, summary: null }, context: { tags: style.tags, notes: style.notes, references: picked, images: style.images },
        log: [{ ...covers, first: true }] }));
    await draw(themed, research?.brief ?? null);
    if (alive.current) tell();
  }

  /** The conversation as the server reads it: the same each time for what was said before, so it comes from OpenAI's cache. */
  function sent(log) {
    const byKey = new Map(latest.current.options.map((option) => [option.key, option]));
    return log.flatMap((entry) => {
      if (entry.kind === 'user') return [{ kind: 'user', text: entry.text, images: entry.images.length ? entry.images.map((image) => image.id) : undefined }];
      if (entry.kind === 'assistant') return [{ kind: 'assistant', text: entry.text, redraw: entry.redraw }];
      const covers = entry.keys.map((key) => byKey.get(key)).filter((option) => option && option.state === 'done').map((option) => ({
        number: option.number, from: option.from || undefined, label: option.label || option.theme?.name || undefined, history: option.candidate.history || undefined,
        review: option.candidate.review ? { verdict: option.candidate.review.verdict, note: option.candidate.review.note } : undefined,
      }));
      return covers.length ? [{ kind: 'covers', covers, ...(entry.style || {}) }] : [];
    });
  }

  /** A message to the AI; what it asks to draw again is drawn as new versions, from the start. */
  async function ask(text) {
    const current = latest.current.chat;
    if (!current) return;
    // A message sent while the AI works steers it: what is going on stops, and the AI answers the message.
    if (latest.current.busy) stop();
    const asked = run.current;
    const mine = { kind: 'user', key: `m${++counters.current.message}`, text, images: chatPasted.take() };
    const log = [...current.log, mine];
    setChat({ ...current, log });
    setMessage('');
    setChatError(null);
    setBusy('chat');
    let answer;
    try {
      ({ answer } = await api('ai/cover-chat', {
        id: bookId, metadata: draft, brief: current.research.brief ?? undefined, tags: current.context.tags, notes: current.context.notes,
        references: current.context.references.length ? current.context.references : undefined, images: current.context.images,
        uiLanguage: language(), log: sent(log),
      }));
    } catch (failure) {
      if (!live(asked)) return;
      // The message goes back to the box, to send again, with its images.
      setChat((now) => ({ ...now, log: now.log.filter((entry) => entry !== mine) }));
      setMessage(text);
      chatPasted.putBack(mine.images);
      setChatError(failure);
      setBusy(null);
      return;
    }
    // Stopped, or another message came meanwhile: this answer is left, and the message stays.
    if (!live(asked)) return;
    const byNumber = new Map(latest.current.options.map((option) => [option.number, option]));
    const round = `r${++counters.current.round}`;
    const given = mine.images.map((image) => image.id);
    const redrawn = answer.redraw.map((entry, index) => {
      const base = entry.from ? byNumber.get(entry.from) : null;
      return {
        key: `${round}-${index}`, number: ++counters.current.number, round, state: 'pending', candidate: null,
        // Drawn again from the start: what to keep and what to change are its direction, not a theme.
        theme: null,
        references: base ? base.references : references.chosen.length > 0,
        picked: base ? base.picked : references.chosen,
        follow: base ? base.follow : false,
        style: withImages(base ? base.style : styleOf(choices, pasted), given),
        from: base ? base.number : 0, label: entry.label, changes: { ...entry, from: base ? base.number : 0 },
      };
    });
    const reply = { kind: 'assistant', key: `m${++counters.current.message}`, text: answer.reply, redraw: answer.redraw };
    setChat((now) => ({
      ...now,
      log: [...now.log, reply, ...(redrawn.length ? [{ kind: 'covers', key: round, keys: redrawn.map((option) => option.key), after: true }] : [])],
    }));
    tell();
    if (!redrawn.length) {
      setBusy(null);
      return;
    }
    setError(null);
    setOptions((now) => [...redrawn, ...now]);
    await draw(redrawn, current.research.brief);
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
  // What the conversation's stop button stops: the research, the drawing and the answers of this dialog's covers.
  const stoppable = ['brief', 'themes', 'generate', 'chat'].includes(busy);
  const ready = options.filter((option) => drawing.includes(option.key) && ['done', 'failed'].includes(option.state)).length;
  const shownOptions = options.length ? options : Array.from({ length: choices.versions }, (_, index) => ({ key: `empty-${index}`, number: index + 1, state: 'pending' }));
  const modes = [{ value: 'find', label: t('ai.modeFind') }, { value: 'generate', label: t('ai.modeGenerate') }];
  if (coverSrc) modes.push({ value: 'enhance', label: t('ai.modeEnhance') });
  const title = mode === 'find' ? t('ai.findTitle') : mode === 'enhance' ? t('ai.enhanceTitle') : t('ai.coverTitle');

  // Every cover of the list in sight, to see large and go through.
  const zoomItems = mode === 'generate'
    ? options.filter((option) => option.candidate).map((option) => ({
      id: option.candidate.id, src: candidateUrl(bookId, option.candidate), label: t('ai.versionNumber', { number: option.number }), note: optionNote(option),
    }))
    : mode === 'find' ? (found || []).map((candidate) => ({ id: candidate.id, src: candidateUrl(bookId, candidate), label: candidate.label,
      note: t('lookup.coverResolution', { width: candidate.width, height: candidate.height }) }))
      : [{ id: null, src: coverSrc, label: t('ai.currentCover') },
        ...(enhanced ? [{ id: enhanced.id, src: candidateUrl(bookId, enhanced), label: t('ai.enhancedCover'),
          note: t('lookup.coverResolution', { width: enhanced.width, height: enhanced.height }) }] : [])];
  const openZoom = (id) => setZoom({ start: Math.max(0, zoomItems.findIndex((item) => item.id === id)) });

  // The conversation is beside the covers on a computer, and a tab on a phone once there is one.
  const withChat = mode === 'generate' && (beside || chat !== null);
  const messages = [];
  const byKey = new Map(options.map((option) => [option.key, option]));
  for (const entry of chat ? chat.log : []) {
    if (entry.kind === 'user') {
      messages.push({ who: 'me', key: entry.key, content: myMessage(entry) });
    } else if (entry.kind === 'assistant') {
      messages.push({ who: 'ai', key: entry.key, content: [html`<p>${entry.text}</p>`] });
    } else {
      const round = entry.keys.map((key) => byKey.get(key)).filter(Boolean);
      const done = round.filter((option) => option.state === 'done').length;
      const cards = html`<${ChatCovers} bookId=${bookId} options=${round} onZoom=${openZoom} />`;
      if (entry.after && messages.length) {
        const last = messages[messages.length - 1];
        last.content = [...last.content, cards,
          round.every((option) => ['done', 'failed'].includes(option.state)) && done > 0 && html`<p class="chat-cost">${t('ai.chatRedrawn', { count: done })}</p>`];
      } else {
        messages.push({
          who: 'ai', key: entry.key,
          content: entry.first
            ? [chat.research.summary && html`<p>${chat.research.summary}</p>`, chat.research.brief && html`<${ResearchToggle} brief=${chat.research.brief} />`,
              html`<p>${t('ai.chatDrew', { count: round.length })}</p>`, cards]
            : [html`<p>${t('ai.chatDrewMore', { count: round.length })}</p>`, cards],
        });
      }
    }
  }
  const conversation = withChat && html`
    <${AiChat} beside=${beside} empty=${t('ai.chatEmpty')} messages=${messages} sending=${busy === 'chat'}
      canSend=${chat !== null && (!working || stoppable)} placeholder=${t('ai.chatPlaceholder')} error=${chatError}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${onClose} pasted=${chatPasted} open=${chat !== null}
      busy=${stoppable} onStop=${stop} />`;
  const onChatTab = withChat && !beside && tab === 'chat';

  return html`
    <${Dialog} title=${title} onClose=${onClose}
      className=${`wide ai-cover-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabCovers')} unread=${unread} />`}
      ${onChatTab ? conversation : html`
      <${SourceSwitch} value=${mode} disabled=${working} onChange=${setMode} options=${modes} />

      ${busy === 'brief' && html`<${AiWorking} label=${t('ai.researching')} />`}
      ${busy === 'themes' && html`<${AiWorking} label=${t('ai.choosingThemes')} />`}
      ${busy === 'generate' && html`
        <${AiWorking} label=${t('aiBatch.progressSeries', { done: ready, total: drawing.length })} />`}
      ${busy === 'enhance' && html`<${AiWorking} label=${t('ai.enhancing')} />`}
      ${busy === 'find' && html`
        <${AiWorking} label=${checking ? t('ai.checkingCovers', { done: checking.done, total: checking.total }) : t('ai.progressFinding')} />`}

      ${mode === 'find' && html`<p class="muted">${t('ai.findDescription')}</p>`}
      ${mode === 'generate' && html`
        <${SeriesReferences} references=${references} disabled=${working} />
        <${CoverStyle} id=${`${bookId}-cover`} choices=${choices} onChange=${change} disabled=${working} pasted=${pasted} />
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
              onSelect=${() => choose('generate', option.candidate.id)} onZoom=${option.candidate && (() => openZoom(option.candidate.id))} />`)}
        </div>`}
      ${mode === 'enhance' && html`
        <div class="cover-options count-2">
          <${CoverOption} bookId=${bookId} label=${t('ai.currentCover')} src=${coverSrc}
            note=${sizes ? t('lookup.coverResolution', sizes.cover) : null} onZoom=${() => setZoom({ start: 0 })} />
          <${CoverOption} bookId=${bookId} label=${t('ai.enhancedCover')} candidate=${enhanced}
            note=${busy === 'enhance' ? t('ai.optionGenerating') : enhanced ? t('lookup.coverResolution', { width: enhanced.width, height: enhanced.height }) : t('ai.optionPending')}
            selected=${Boolean(enhanced) && selected.enhance === enhanced.id} onSelect=${() => choose('enhance', enhanced.id)}
            onZoom=${enhanced && (() => setZoom({ start: 1 }))} />
        </div>`}
      ${mode === 'find' && found !== null && found.length === 0 && busy !== 'find' && html`<p class="muted">${t('ai.findEmpty')}</p>`}
      ${mode === 'find' && found && found.length > 0 && html`
        <div class="cover-options">
          ${found.map((candidate) => html`
            <${CoverOption} key=${candidate.id} bookId=${bookId} label=${candidate.label}
              note=${t('lookup.coverResolution', { width: candidate.width, height: candidate.height })} candidate=${candidate}
              selected=${selected.find === candidate.id} onSelect=${() => choose('find', candidate.id)} onZoom=${() => openZoom(candidate.id)} />`)}
        </div>`}

      <${AiDataNotice} kind=${mode === 'find' ? 'find' : mode === 'enhance' ? 'image' : 'cover'} />
      <div class="actions">
        ${mode === 'find' && html`
          <button type="button" class="button" disabled=${working} onClick=${find}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'find' ? t('ai.finding') : found && found.length ? t('ai.findAgain') : t('ai.find')}
          </button>`}
        ${mode === 'generate' && html`
          <button type="button" class="button" disabled=${working || pasted.working} onClick=${generate}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${['brief', 'themes', 'generate'].includes(busy) ? t('ai.generating') : options.length ? t('ai.regenerate') : t('ai.generateVersions', { count: choices.versions })}
          </button>`}
        ${mode === 'enhance' && html`
          <button type="button" class="button" disabled=${working} onClick=${enhance}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'enhance' ? t('ai.enhancing') : enhanced ? t('ai.enhanceAgain') : t('ai.enhance')}
          </button>`}
        <button type="button" class="button primary" disabled=${working || !selected[mode]} onClick=${use}>
          ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
        </button>
      </div>`}
      ${zoom && zoomItems.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoom.start} selected=${selected[mode]} onClose=${() => setZoom(null)}
          onPick=${(id) => {
            choose(mode, id);
            // Chosen from the conversation on a phone: the covers, with Use cover, come back in sight.
            if (onChatTab) showTab('main');
          }} />`}
    <//>`;
}

// The app's cover dialog (CoverGenerationDialog) with an OpenAI API key:
// find covers already published for the book (FindCoversDialog, in the open
// catalogs and, asked for, with the AI on the web; Edit offers it without a
// key too), draw from one to four new
// ones, or redraw the cover the book has at a better quality. A new cover
// starts from what the AI learns about the book on the web and from the
// style tags and notes the person chose, not from the cover in the library;
// "Redo the current one" draws the book's own cover again in the style asked
// for instead, with nothing researched. Using one replaces the book's cover
// right away, as in the app.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { language, t } from '../i18n.js';
import { Dialog, sheetWidth } from './common.js';
import { usePopover } from './popover.js';
import { AiDataNotice, AiError, AiWorking, FINAL_FAILURES, LibraryPicks, useAiStatus, useLibraryPicks } from './ai.js';
import { AiChat, ChatTabs, NewChatButton, useChatBeside } from './ai-chat.js';
import { asError, useConversation } from '../conversations.js';
import { Lightbox, ZoomButton } from './lightbox.js';
import { AddImageButton, MAX_PASTED, PastedImages, pasteHandlers, usePasted } from './pasted.js';

/** Covers drawn at the same time: each one holds one of the host's PHP processes for up to a minute or two. */
export const COVERS_AT_ONCE = 2;
/** The style tags (CoverDesign::TAGS), which mix. */
const TAGS = [
  'classic', 'editorial', 'clothbound', 'letterpress', 'retro', 'victorian', 'baroque', 'illuminated',
  'artnouveau', 'artdeco', 'bauhaus', 'constructivist', 'modernist', 'retrofuturist', 'popart', 'psychedelic',
  'brutalist', 'pulp', 'gothic', 'noir', 'typographic', 'illustrated', 'painterly', 'impressionist',
  'expressionist', 'gouache', 'watercolour', 'charcoal', 'lineart', 'printmaking', 'screenprint', 'woodblock',
  'risograph', 'folkart', 'stainedglass', 'collage', 'papercut', 'photographic', 'cinematic', 'botanical',
  'cartographic', 'minimal', 'abstract', 'surreal', 'playful', 'pastel', 'monochrome', 'neon',
];
const COUNTS = [1, 2, 3, 4];

// The counts, proportions, cohesion and numbering stay as chosen while the page is open, for one book and for a series. The tags
// and the notes start empty each time covers are opened, and again when a conversation is started over.
const DEFAULT_CHOICES = { versions: 1, sets: 1, cohesion: 'collection', volumeNumbers: false, ratio: '2:3' };
const kept = { ...DEFAULT_CHOICES };
export const NO_STYLE = { tags: [], notes: '' };

export function resetCoverChoices() {
  Object.assign(kept, DEFAULT_CHOICES);
  briefs.clear();
  keptScale = '1';
}

/** The person's choices for new covers, and change(what) to change some; change(NO_STYLE) empties the tags and notes. */
export function useCoverChoices() {
  const [choices, setChoices] = useState(() => ({ ...kept, ...NO_STYLE }));
  return [choices, (change) => {
    const rest = { ...change };
    delete rest.tags;
    delete rest.notes;
    Object.assign(kept, rest);
    setChoices((current) => ({ ...current, ...change }));
  }];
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
    let alive = true;
    const watch = new ResizeObserver(() => {
      if (element.clientWidth === width) return;
      width = element.clientWidth;
      measure();
    });
    watch.observe(element);
    document.fonts?.ready.then(() => { if (alive) measure(); }, () => {});
    measure();
    return () => {
      alive = false;
      watch.disconnect();
    };
  }, [key]);
  return breaks;
}

/**
 * The style tags to mix, in rows that fill evenly (a band that slides on a
 * phone). Each says what it is in its tooltip, and on a phone under the
 * band; one chosen only changes colour, so nothing moves. Under them, the
 * covers of the library to keep the look of (children).
 */
function StyleTags({ id, choices, onChange, disabled, children }) {
  const [lastTag, setLastTag] = useState(null);
  const tagRow = useRef(null);
  const breaks = useBalancedRows(tagRow, 'tags');
  const toggle = (key) => {
    setLastTag(key);
    onChange({ tags: choices.tags.includes(key) ? choices.tags.filter((tag) => tag !== key) : [...choices.tags, key] });
  };
  const captionKey = lastTag && choices.tags.includes(lastTag) ? lastTag : choices.tags[choices.tags.length - 1] || null;
  return html`
    <div id=${id} class="cover-style-tags">
      <div class="style-tags" role="group" aria-label=${t('ai.styleHeading')} ref=${tagRow}>
        ${TAGS.map((key, index) => html`
          ${breaks.has(index) && html`<span key=${`break-${key}`} class="style-break" aria-hidden="true"></span>`}
          <button type="button" key=${key} class="style-tag" aria-pressed=${choices.tags.includes(key)} disabled=${disabled}
            data-tip=${t(`ai.tagHint.${key}`)} data-tip-title=${t(`ai.tag.${key}`)} onClick=${() => toggle(key)}>
            ${t(`ai.tag.${key}`)}
          </button>`)}
      </div>
      ${captionKey && html`
        <p class="style-tag-caption"><strong>${t(`ai.tag.${captionKey}`)}:</strong> ${t(`ai.tagHint.${captionKey}`)}</p>`}
      ${children}
    </div>`;
}

/**
 * What new covers are asked with, on one line as high as a button: the
 * style (its tags and the library's covers to keep the look of open under
 * the line, and the button says how many are chosen), and the person's own
 * words with images to go with them, pasted, dropped or added. The buttons
 * that draw are at the foot, beside Use cover.
 */
export function CoverAsk({ id, choices, onChange, disabled, pasted, placeholder, references = null }) {
  const [open, setOpen] = useState(false);
  const covers = references ? references.chosen.length : 0;
  const count = choices.tags.length + covers;
  const styleLabel = count
    ? `${t('ai.styleHeading')}: ${[...choices.tags.map((key) => t(`ai.tag.${key}`)), covers ? t('ai.referencesChosen', { count: covers }) : null].filter(Boolean).join(', ')}`
    : t('ai.styleHeading');
  return html`
    <div class="cover-ask-box">
    <div class="cover-ask">
      <button type="button" class=${`button quiet cover-ask-style ${open ? 'open' : ''} ${count ? 'chosen' : ''}`} aria-expanded=${open}
        aria-controls=${`${id}-tags`} aria-label=${styleLabel} data-tip=${t('ai.styleHeading')} onClick=${() => setOpen(!open)}>
        <span class="icon icon-palette" aria-hidden="true"></span>
        ${count > 0 && html`<span class="cover-ask-count" aria-hidden="true">${count}</span>`}
      </button>
      <div class="cover-ask-field notes-box" ...${pasteHandlers(pasted, disabled)}>
        <input type="text" id=${`${id}-notes`} maxlength="1000" aria-label=${t('ai.notesLabel')} placeholder=${placeholder} autocomplete="off"
          value=${choices.notes} disabled=${disabled} onInput=${(event) => onChange({ notes: event.currentTarget.value })} />
        <${AddImageButton} pasted=${pasted} disabled=${disabled} />
      </div>
    </div>
    <${PastedImages} images=${pasted.images} onRemove=${pasted.remove} disabled=${disabled} />
    ${open && html`
      <${StyleTags} id=${`${id}-tags`} choices=${choices} onChange=${onChange} disabled=${disabled}>
        ${references && html`<${SeriesReferences} references=${references} disabled=${disabled} />`}
      <//>`}
    </div>`;
}

/**
 * The button that draws new covers, at the foot beside Use cover: its
 * words, or its icon alone on a phone. While the AI works (queue), what it
 * asks for waits in line after what is under way.
 */
export function AskButton({ label, queue = false, disabled, onClick }) {
  const words = queue ? t('ai.queueCovers') : label;
  return html`
    <button type="button" class="button cover-ask-go" aria-label=${words} data-tip=${queue ? words : undefined} disabled=${disabled} onClick=${() => onClick()}>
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

/**
 * The choices of new covers, each its name and its options in a row: two to
 * a line on a computer, one on a phone. An option says more in its tooltip
 * (tip); a choice whose options need words (hint) has them under it on a
 * phone, where there is no pointer to rest on them.
 */
export function CoverChoices({ items, disabled }) {
  return html`
    <div class="cover-choices-box"><div class="cover-choices">
      ${items.map((item, index) => html`
        <span key=${`${item.name}-label`} id=${`${item.name}-label`} class=${`cover-choice-label ${index % 2 ? 'second' : ''}`}>${item.label}</span>
        <div key=${item.name} class="segmented" role="radiogroup" aria-labelledby=${`${item.name}-label`}>
          ${item.options.map((option) => html`
            <label key=${option.value} class=${[option.value === item.value ? 'selected' : '', option.disabled ? 'unavailable' : ''].filter(Boolean).join(' ')}
              data-tip=${option.tip || undefined} data-tip-title=${option.tipTitle || undefined}>
              <input type="radio" name=${item.name} value=${option.value} checked=${option.value === item.value}
                disabled=${disabled || Boolean(option.disabled)} onChange=${() => item.onChange(option.value)} />
              ${option.icon}<span>${option.label}</span>
            </label>`)}
        </div>
        ${item.hint && html`<p key=${`${item.name}-hint`} class="cover-choice-hint">${item.hint}</p>`}`)}
    </div></div>`;
}

/** How many versions, or series sets, to draw at once. */
export const countChoice = (name, label, value, onChange) => ({
  name, label, value, onChange, options: COUNTS.map((count) => ({ value: count, label: String(count) })),
});

// The cover proportions (CoverDesign::RATIOS), width over height. The image models before GPT Image 2 draw only 2:3 and 1:1.
const RATIOS = [['5:8', 5 / 8, 'ai.ratio58'], ['2:3', 2 / 3, 'ai.ratio23'], ['3:4', 3 / 4, 'ai.ratio34'], ['1:1', 1, 'ai.ratio11']];
const FIXED_RATIOS = new Set(['2:3', '1:1']);

/** Whether the image model in use draws any size (null while not known). */
export function useAnySize() {
  const status = useAiStatus();
  return status ? status.imageAnySize ?? null : null;
}

/** The proportions to draw in, each option with an icon in its shape; those the image model can't draw are turned off. */
export function ratioChoice(name, choices, onChange, anySize) {
  const drawable = (value) => anySize !== false || FIXED_RATIOS.has(value);
  return {
    name, label: t('ai.ratioLabel'), value: drawable(choices.ratio) ? choices.ratio : '2:3', onChange: (ratio) => onChange({ ratio }),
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

/** The covers of the series' other books and the author's, to tick the ones whose look the new covers keep: one small line under the style tags. */
function SeriesReferences({ references, disabled }) {
  return html`
    <${LibraryPicks} picks=${references} max=${MAX_REFERENCES} disabled=${disabled} title=${t('ai.referencesHeading')} compact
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
 * Whether a version is the book's own cover only made better: as the server
 * says once it is drawn, and before that when nothing asks for another look.
 */
const improved = (option) => Boolean(option.current) && (option.candidate ? option.candidate.touchUp === true
  : !option.changes && !option.references && !(option.style?.tags || []).length && !option.style?.notes && !(option.style?.images || []).length);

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
      const addresses = (await api('ai/find-covers', { id: bookId, metadata: draft }, {}, asked)).found;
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
  const [choices, change] = useCoverChoices();
  const anySize = useAnySize();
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
  const { view, act, restart, loading } = embed ? embed.conversation : own;
  const options = view ? view.options : [];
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
   * nothing researched.
   */
  async function generate(asked = {}) {
    await sendOnce(async () => {
      setError(null);
      // Asked for while the AI works, they wait in line, and the cover chosen stays chosen.
      if (!aiBusy) choose('generate', null);
      try {
        await act('generate', {
          metadata: draft, versions: choices.versions, ...styleOf(choices, pasted), picked: references.chosen,
          follow: follow && !references.chosen.length, ...asked,
        });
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
      await generate({ notes: text });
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
  const historyOf = new Map(options.filter((option) => option.candidate).map((option) => [option.candidate.id, option.candidate.history]));
  // The screen shows its own error and the conversation's (Find shows its own in its dialog).
  const shownError = error || (view ? asError(view.error) : null);
  // The version chosen is the book's cover from this conversation already: nothing to use.
  const usedAlready = Boolean(appliedId) && selected.generate === appliedId && busy !== 'use';
  const ready = options.filter((option) => drawing.includes(option.key) && ['done', 'failed'].includes(option.state)).length;
  // Every cover of the list in sight, to see large and go through.
  const zoomItems = options.filter((option) => option.candidate).map((option) => ({
    id: option.candidate.id, src: candidateUrl(bookId, option.candidate), label: t('ai.versionNumber', { number: option.number }), note: optionNote(option),
  }));
  const openZoom = (id) => setZoom({ start: Math.max(0, zoomItems.findIndex((item) => item.id === id)) });

  // The conversation is beside the covers on a computer, and a tab on a phone once there is one.
  const withChat = !embed && (beside || chat !== null);
  const messages = [];
  const byKey = new Map(options.map((option) => [option.key, option]));
  for (const entry of chat ? chat.log : []) {
    if (entry.kind === 'user') {
      messages.push({ who: 'me', key: entry.key, at: entry.at, content: myMessage(entry) });
    } else if (entry.kind === 'assistant') {
      messages.push({ who: 'ai', key: entry.key, at: entry.at, content: [html`<p>${entry.text}</p>`] });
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
          who: 'ai', key: entry.key, at: entry.at,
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
    const items = options.filter((option) => option.candidate);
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

  const askLabel = options.length ? t('ai.regenerate') : t('ai.generateVersions', { count: choices.versions });
  const useButton = usedAlready
    ? html`
      <button type="button" class="button primary" disabled>
        <span class="icon icon-check" aria-hidden="true"></span>${t('ai.coverApplied')}
      </button>`
    : html`
      <button type="button" class="button primary" disabled=${held || !selected.generate} onClick=${use}>
        ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
      </button>`;

  // The book's cover as it is, first in the row, with what can be done with it under it.
  const current = html`
    <div class="cover-strip-current">
      <span class="cover-strip-frame">${embed && embed.current ? embed.current.cover : coverSrc && html`<img src=${coverSrc} alt=${t('ai.currentCover')} />`}</span>
      <span class="cover-tile-actions">${embed && embed.current && embed.current.actions}</span>
    </div>`;

  const body = html`
      <${CoverChoices} disabled=${held} items=${[
        countChoice(`${bookId}-versions`, t('ai.versionsLabel'), choices.versions, (versions) => change({ versions })),
        ratioChoice(`${bookId}-ratio`, choices, change, anySize),
      ]} />
      <${CoverAsk} id=${`${bookId}-cover`} choices=${choices} onChange=${change} disabled=${held} pasted=${pasted}
        placeholder=${t('ai.requestPlaceholder')} references=${references} />
      ${reference && !references.chosen.length && html`
        <label class="check-row cover-follow">
          <input type="checkbox" checked=${follow} disabled=${held} onChange=${(event) => setFollow(event.currentTarget.checked)} />
          <span>${t('ai.followReference', { title: reference.title })}</span>
        </label>`}

      ${aiBusy === 'brief' && html`<${AiWorking} label=${t('ai.researching')} />`}
      ${aiBusy === 'themes' && html`<${AiWorking} label=${t('ai.choosingThemes')} />`}
      ${aiBusy === 'generate' && html`<${AiWorking} label=${t('aiBatch.progressSeries', { done: ready, total: drawing.length })} />`}
      ${shownError && html`<${AiError} error=${shownError} />`}

      <div class="cover-strip-box"><div class="cover-strip">
        ${current}
        ${added.map((cover) => html`
          <${CoverOption} key=${cover.id} bookId=${bookId} label=${t('covers.short.uploaded')}
            candidate=${{ id: `own:${cover.id}`, history: cover.id, width: cover.width, height: cover.height }}
            selected=${selected.generate === `own:${cover.id}`} onSelect=${() => choose('generate', `own:${cover.id}`)} />`)}
        ${options.map((option) => html`
          <${CoverOption} key=${option.key} bookId=${bookId} label=${t('ai.versionNumber', { number: option.number })} note=${optionNote(option)}
            waiting=${['pending', 'running'].includes(option.state) ? waitingStyle(option.style) : null} candidate=${option.candidate} shape=${shapeOf(option.style?.ratio)} selected=${Boolean(option.candidate) && selected.generate === option.candidate.id}
            applied=${Boolean(option.candidate) && option.candidate.id === appliedId}
            onSelect=${() => choose('generate', option.candidate.id)} onZoom=${option.candidate && (() => openZoom(option.candidate.id))} />`)}
      </div></div>

      <div class="actions covers-foot">
        <button type="button" class="button quiet lookup-start" aria-label=${t('ai.findTitle')} disabled=${held} onClick=${() => openPanel('find')}>
          <span class="icon icon-image-search" aria-hidden="true"></span><span class="covers-foot-label" aria-hidden="true">${t('ai.findTitle')}</span>
        </button>
        <${AiDataNotice} compact kind="cover" />
        ${coverSrc && html`
          <${RedoButton} label=${t('ai.redoCurrent')} tip=${t('ai.redoCurrentHint')} disabled=${held || sending || pasted.working || loading}
            sizesFor=${() => api('ai/enhance-sizes', { id: bookId, ratio: choices.ratio })} onClick=${(scale) => generate({ current: true, scale })} />`}
        <${AskButton} label=${askLabel} queue=${Boolean(aiBusy)} disabled=${held || sending || pasted.working || loading} onClick=${generate} />
        ${useButton}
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

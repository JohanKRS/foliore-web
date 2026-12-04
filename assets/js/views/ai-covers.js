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

// The counts, cohesion and numbering stay as chosen while the page is open, for one book and for a series. The tags
// and the notes start empty each time covers are opened, and again when a conversation is started over.
const DEFAULT_CHOICES = { versions: 1, sets: 1, cohesion: 'collection', volumeNumbers: false };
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

export function CoverStyle({ id, choices, onChange, disabled, pasted = null }) {
  // Folded at first: the AI chooses the look until tags or notes are given.
  const [open, setOpen] = useState(false);
  const [tip, setTip] = useState(null);
  const [lastTag, setLastTag] = useState(null);
  const bodyRef = useRef(null);
  const tagRow = useRef(null);
  const breaks = useBalancedRows(tagRow, `${open}/${choices.tags.join()}`);
  const toggle = (key) => {
    setLastTag(key);
    onChange({ tags: choices.tags.includes(key) ? choices.tags.filter((tag) => tag !== key) : [...choices.tags, key] });
  };
  const showTip = (key, element) => {
    const body = bodyRef.current;
    if (!body || !element) return;
    const bodyRect = body.getBoundingClientRect();
    const rect = element.getBoundingClientRect();
    const center = rect.left - bodyRect.left + rect.width / 2;
    const half = Math.min(136, Math.max(80, bodyRect.width / 2 - 8));
    const left = Math.max(half, Math.min(bodyRect.width - half, center));
    const top = rect.top - bodyRect.top;
    const below = top < 72;
    setTip({ key, left, y: below ? rect.bottom - bodyRect.top + 8 : top - 8, below });
  };
  const hideTip = (key) => setTip((current) => (current && current.key === key ? null : current));
  const summary = [...choices.tags.map((key) => t(`ai.tag.${key}`)), choices.notes.trim() ? t('ai.withNotes') : null,
    pasted && pasted.images.length ? t('ai.withImages', { count: pasted.images.length }) : null].filter(Boolean).join(', ');
  const captionKey = lastTag && choices.tags.includes(lastTag) ? lastTag : choices.tags[choices.tags.length - 1] || null;
  return html`
    <section class="cover-style">
      <button type="button" class="cover-style-toggle" aria-expanded=${open} aria-controls=${`${id}-style`} onClick=${() => setOpen(!open)}>
        <span class="icon icon-palette" aria-hidden="true"></span>
        <span class="cover-style-title">${t('ai.styleHeading')}</span>
        ${!open && html`<span class="cover-style-summary">${summary || t('ai.styleFree')}</span>`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        <div id=${`${id}-style`} class="cover-style-body" ref=${bodyRef} onMouseLeave=${() => setTip(null)}>
          <div class="style-tags" role="group" aria-label=${t('ai.styleHeading')} ref=${tagRow}>
            ${TAGS.map((key, index) => {
              const on = choices.tags.includes(key);
              const activeTip = tip && tip.key === key;
              return html`
                ${breaks.has(index) && html`<span key=${`break-${key}`} class="style-break" aria-hidden="true"></span>`}
                <button type="button" key=${key} class="style-tag" aria-pressed=${on} disabled=${disabled}
                  aria-describedby=${activeTip ? `${id}-tag-tip` : undefined}
                  onMouseEnter=${(event) => showTip(key, event.currentTarget)}
                  onMouseLeave=${() => hideTip(key)}
                  onFocus=${(event) => showTip(key, event.currentTarget)}
                  onBlur=${() => hideTip(key)}
                  onClick=${() => toggle(key)}>
                  ${on && html`<span class="icon icon-check" aria-hidden="true"></span>`}${t(`ai.tag.${key}`)}
                </button>`;
            })}
          </div>
          ${tip && html`
            <div id=${`${id}-tag-tip`} role="tooltip" class=${`style-tooltip ${tip.below ? 'below' : ''}`}
              style=${{ left: `${tip.left}px`, top: `${tip.y}px` }}>
              <strong>${t(`ai.tag.${tip.key}`)}</strong>
              <span>${t(`ai.tagHint.${tip.key}`)}</span>
            </div>`}
          ${captionKey && html`
            <p class="style-tag-caption"><strong>${t(`ai.tag.${captionKey}`)}:</strong> ${t(`ai.tagHint.${captionKey}`)}</p>`}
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

/** How many versions, or series sets, to draw at once; after, a choice on their line. */
export function CountPicker({ name, label, value, onChange, disabled, after = null }) {
  return html`
    <div class="cover-count">
      <${ChoiceGroup} name=${name} label=${label} value=${value} disabled=${disabled} onChange=${onChange} after=${after}
        options=${COUNTS.map((count) => ({ value: count, label: String(count) }))} />
      <span class="ai-ratio">${t('ai.aspectRatio')}</span>
    </div>`;
}

// Covers of a series' other books chosen as its look: the only covers from the library the AI is shown.
const MAX_REFERENCES = 4;

/** The library's covers of the other books of the series these books are in, and those the person chose. */
export function useSeriesReferences(ids, seriesName) {
  const picks = useLibraryPicks('covers', ids, seriesName, [], { kept: false });
  return { ...picks, covers: picks.books };
}

/** The covers of the series' other books, to tick the ones whose look the new covers keep. */
export function SeriesReferences({ references, disabled }) {
  return html`
    <${LibraryPicks} picks=${references} max=${MAX_REFERENCES} disabled=${disabled} title=${t('ai.referencesHeading')}
      hint=${t('ai.referencesHint')} chosenText=${t('ai.referencesChosen', { count: references.chosen.length })} />`;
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
function CoverOption({ bookId, label, note, candidate, src, selected, applied = false, onSelect, onZoom }) {
  const image = candidate ? candidateUrl(bookId, candidate) : src;
  return html`
    <div class="cover-option-item">
      <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${onSelect ? selected : undefined}
        disabled=${!candidate || !onSelect} onClick=${onSelect}>
        <span class="cover-option-frame">
          ${image
            ? html`<img src=${image} alt=${label} />`
            : html`<span class="cover-option-empty"><strong>${label}</strong><span>${note}</span></span>`}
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

/** The images of a cover drawn again: its own, then the ones of the message that asked for it, the newest MAX_PASTED. */
export const withImages = (style, images) => {
  const all = [...new Set([...(style.images || []), ...images])].slice(-MAX_PASTED);
  return { ...style, images: all.length ? all : undefined };
};

/** A message of the person's, with the images that went with it. */
export const myMessage = (entry) => (entry.images && entry.images.length
  ? [html`<span class="chat-images">${entry.images.map((image) => html`<img key=${image.id} src=${image.shown} alt="" />`)}</span>`, entry.text]
  : entry.text);

/**
 * New covers for one book: found on the web, drawn by the AI (with the
 * conversation beside them) or the cover improved. With embed it is the
 * Covers screen of the Edit dialog (edit-books.js): it takes that dialog's
 * conversation (embed.conversation) and puts its messages and its box into
 * the one conversation there (embed.hub); a cover used keeps it open.
 */
export function AiCoverDialog({ bookId, draft, coverSrc = null, conversationId = null, embed = null, onUsed, onClose }) {
  const [mode, setMode] = useState('generate');
  const [choices, change] = useCoverChoices();
  const pasted = usePasted();
  const chatPasted = usePasted();
  const [reference, setReference] = useState(null);
  const references = useSeriesReferences([bookId], draft.seriesName);
  const [follow, setFollow] = useState(false);
  const [found, setFound] = useState(null);
  const [enhanced, setEnhanced] = useState(null);
  const [changes, setChanges] = useState('');
  const [scale, setScale] = useState(keptScale);
  const [sizes, setSizes] = useState(null);
  const [selected, setSelected] = useState({ generate: null, find: null, enhance: null });
  const [busy, setBusy] = useState(null);
  const [checking, setChecking] = useState(null);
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
  // What the AI is doing on the server, or what this dialog is doing itself (finding, improving, using a cover).
  const working = busy !== null || Boolean(view && view.busy);
  const aiBusy = view ? view.busy : null;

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
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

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
   * chooses a theme for each version, then they are drawn.
   */
  async function generate(asked = {}) {
    setError(null);
    choose('generate', null);
    try {
      await act('generate', {
        metadata: draft, versions: choices.versions, ...styleOf(choices, pasted), picked: references.chosen,
        follow: follow && !references.chosen.length, ...asked,
      });
    } catch (failure) {
      if (alive.current) setError(failure);
    }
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
      setMode('generate');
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
      const { book } = await api('ai/use-cover', { id: bookId, candidate, history: historyOf.get(candidate) });
      // A version drawn in the conversation is kept as applied there, so it is not offered again.
      if (mode === 'generate') await act('applied', { candidate }).catch(() => {});
      onUsed(book);
      if (embed) {
        if (alive.current) setBusy(null);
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
  const shownError = error || (mode === 'generate' && view ? asError(view.error) : null);
  // The version chosen is the book's cover from this conversation already: nothing to use.
  const usedAlready = mode === 'generate' && Boolean(appliedId) && selected.generate === appliedId && busy !== 'use';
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
  const withChat = !embed && mode === 'generate' && (beside || chat !== null);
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
      const cards = html`<${ChatCovers} bookId=${bookId} options=${round} onZoom=${openZoom} />`;
      if (entry.after && messages.length) {
        const last = messages[messages.length - 1];
        last.content = [...last.content, cards,
          round.every((option) => ['done', 'failed'].includes(option.state)) && done > 0 && html`<p class="chat-cost">${t('ai.chatRedrawn', { count: done })}</p>`];
      } else {
        messages.push({
          who: 'ai', key: entry.key, at: entry.at,
          content: entry.first
            ? [chat.research.summary && html`<p>${chat.research.summary}</p>`, chat.research.brief && html`<${ResearchToggle} brief=${chat.research.brief} />`,
              html`<p>${t('ai.chatDrew', { count: round.length })}</p>`, cards]
            : [html`<p>${t('ai.chatDrewMore', { count: round.length })}</p>`, cards],
        });
      }
    }
  }
  // A conversation with something in it can be started over, once the AI and this dialog are done.
  const fresh = mode === 'generate' && (options.length > 0 || chat !== null) && html`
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

  const body = html`
      <${SourceSwitch} value=${mode} disabled=${working} onChange=${setMode} options=${modes} />

      ${mode === 'generate' && aiBusy === 'brief' && html`<${AiWorking} label=${t('ai.researching')} />`}
      ${mode === 'generate' && aiBusy === 'themes' && html`<${AiWorking} label=${t('ai.choosingThemes')} />`}
      ${mode === 'generate' && aiBusy === 'generate' && html`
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

      ${shownError && html`<${AiError} error=${shownError} />`}

      ${mode === 'generate' && html`
        <div class=${`cover-options count-${shownOptions.length}`}>
          ${shownOptions.map((option) => html`
            <${CoverOption} key=${option.key} bookId=${bookId} label=${t('ai.versionNumber', { number: option.number })} note=${optionNote(option)}
              candidate=${option.candidate} selected=${Boolean(option.candidate) && selected.generate === option.candidate.id}
              applied=${Boolean(option.candidate) && option.candidate.id === appliedId}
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

      <div class="actions">
        <${AiDataNotice} compact kind=${mode === 'find' ? 'find' : mode === 'enhance' ? 'image' : 'cover'} />
        ${mode === 'find' && html`
          <button type="button" class="button" disabled=${working} onClick=${find}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'find' ? t('ai.finding') : found && found.length ? t('ai.findAgain') : t('ai.find')}
          </button>`}
        ${mode === 'generate' && html`
          <button type="button" class="button" disabled=${working || pasted.working || loading} onClick=${generate}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${['brief', 'themes', 'generate'].includes(aiBusy) ? t('ai.generating') : options.length ? t('ai.regenerate') : t('ai.generateVersions', { count: choices.versions })}
          </button>`}
        ${mode === 'enhance' && html`
          <button type="button" class="button" disabled=${working} onClick=${enhance}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
            ${busy === 'enhance' ? t('ai.enhancing') : enhanced ? t('ai.enhanceAgain') : t('ai.enhance')}
          </button>`}
        ${usedAlready
          ? html`
            <button type="button" class="button primary" disabled>
              <span class="icon icon-check" aria-hidden="true"></span>${t('ai.coverApplied')}
            </button>`
          : html`
            <button type="button" class="button primary" disabled=${working || !selected[mode]} onClick=${use}>
              ${busy === 'use' ? t('status.saving') : t('ai.useCover')}
            </button>`}
      </div>`;
  const zoomed = html`
      ${zoom && zoomItems.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoom.start} selected=${selected[mode]} onClose=${() => setZoom(null)}
          onPick=${(id) => {
            choose(mode, id);
            // Chosen from the conversation on a phone: the covers, with Use cover, come back in sight.
            if (onChatTab) showTab('main');
          }} />`}
`;
  if (embed) {
    return embed.hidden ? null : html`${body}${zoomed}`;
  }

  return html`
    <${Dialog} title=${title} onClose=${onClose} actions=${beside ? null : fresh}
      className=${`wide ai-cover-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabCovers')} unread=${unread} />`}
      ${onChatTab ? conversation : body}
      ${zoomed}
    <//>`;
}

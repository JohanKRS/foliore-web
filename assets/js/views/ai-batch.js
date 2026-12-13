// "Editar em lote" with the person's OpenAI API key: fill in every field of
// the chosen books together, so the books of a series come out the same way,
// and draw covers for a whole series in one look. As with one book, nothing
// changes until the person applies the previews or uses the covers.

import { html, useEffect, useLayoutEffect, useMemo, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { t } from '../i18n.js';
import { authorsLabel, coverUrl, seriesLabel } from '../format.js';
import { loadDetails, rememberDetails } from '../books.js';
import { Dialog } from './common.js';
import { Cover } from './library.js';
import { AiChat, ChatTabs, NewChatButton, useChatBeside } from './ai-chat.js';
import {
  AiDataNotice, AiError, AiWorking, MetadataNotes, PREVIEW_ROWS, StylePicks, useLibraryPicks, useMetadataNotes,
} from './ai.js';
import {
  AppliedBadge, AskButton, ChatPresetCard, CoverAsk, NO_STYLE, PaletteSwatches, RedoButton, ReviewLine,
  SavePresetFromCover, SentPrompt, candidateUrl, countChoice, myMessage, ratioChoice, refreshCoverPresets, reviewLabel, shapeOf, styleOf,
  useCoverChoices, useOneAtATime, useSeriesReferences,
} from './ai-covers.js';
import { Lightbox, ZoomButton } from './lightbox.js';
import { asError, useConversation } from '../conversations.js';
import { usePasted } from './pasted.js';


// The visual unities of a set (CoverDesign::COHESIONS) and the ways numbered volumes show their number (CoverDesign::volumeStyles).
const COHESIONS = ['collection', 'uniform', 'lettering', 'title', 'author', 'technique', 'palette', 'frame', 'free'];
const VOLUME_STYLES = ['auto', 'arabic', 'roman', 'words', 'label', 'series', 'badge', 'large'];
const cohesionKey = (value, suffix = '') => `aiBatch.cohesion${(COHESIONS.includes(value) ? value : 'collection').replace(/^./, (first) => first.toUpperCase())}${suffix}`;
const cohesionLabel = (value) => t(cohesionKey(value));

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').replace(/\s+/g, ' ').trim().toLowerCase();

/** An author's name as compared: its words without case or order ("Lovelace, Ada" is "Ada Lovelace"). */
const authorKey = (name) => fold(name).split(/[^\p{L}\p{N}]+/u).filter((word) => word.length > 1).sort().join(' ');

/** Whether a book of the library chosen as the style is of this book's series, or by one of its authors. */
export function sharesSet(reference, book) {
  if (fold(reference.seriesName) && fold(reference.seriesName) === fold(book.seriesName)) return true;
  const authors = new Set((book.authors || []).map(authorKey).filter(Boolean));
  return (reference.authors || []).some((author) => authors.has(authorKey(author)));
}

/** Which set a book belongs to for the AI: its series, or else its first author. */
export function setKey(book) {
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
 * The order the books are filled in, one per request: the first book of each
 * set (its series, or else its author) before the others, which then follow
 * its series name, title pattern, tags and tone.
 */
export function fillOrder(books) {
  const ordered = inSets(books);
  const firsts = ordered.filter((book, index) => ordered.findIndex((other) => setKey(other) === setKey(book)) === index);
  return [...firsts, ...ordered.filter((book) => !firsts.includes(book))];
}

/** The preview as the metadata books/update takes. */
export function metadataOf(preview) {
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
export function changedFields(current, preview) {
  return PREVIEW_ROWS.filter(([, value]) => (value(current) || '') !== (value(preview) || '')).map(([field]) => field);
}

/** A book's cover, small, in a list of the batch's books. */
export function BookThumb({ book }) {
  return html`
    <span class="batch-book-cover">
      <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
    </span>`;
}

/** One book of the batch: what the AI would set, and on request each field next to what it has now. */
function BatchBookPreview({ book, result, started, waiting, included, applied, open, touched, disabled, onInclude, onOpen }) {
  const preview = result?.preview;
  const changed = preview ? changedFields(result.current, preview) : [];
  const shown = preview || book;
  const line = [authorsLabel(shown.authors), seriesLabel(shown)].filter(Boolean).join(' · ');
  // A preview saved already is not offered again: the AI has to bring the book again first.
  const offered = Boolean(preview) && changed.length > 0 && !applied;
  return html`
    <li id=${`batch-book-${book.id}`} class=${`batch-book ${started ? '' : 'listed'} ${preview && (!included || !offered) ? 'left-out' : ''} ${open ? 'open' : ''} ${touched ? 'chat-touched' : ''}`}>
      ${started && html`
        <label class="batch-book-pick" title=${t('aiBatch.include', { title: shown.title })}>
          <input type="checkbox" checked=${offered && included} disabled=${!offered || disabled}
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
          <span class="batch-book-state">
            <button type="button" class="link-button batch-book-toggle" aria-expanded=${open} onClick=${() => onOpen(book.id)}>
              ${changed.length ? t('aiBatch.changes', { count: changed.length }) : t('aiBatch.noChanges')}
              <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
            </button>
            ${applied && html`<span class="batch-book-applied"><span class="icon icon-check" aria-hidden="true"></span>${t('aiBatch.applied')}</span>`}
          </span>`}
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
export function AiBatchFillDialog({ books, conversationId = null, title = null, switcher = null, hidden = false, onDone, onClose }) {
  const sorted = useMemo(() => inSets(books), []);
  const sortedById = useMemo(() => new Map(sorted.map((book) => [book.id, book])), [sorted]);
  // The previews and the conversation are kept on the server, which fills and answers while the dialog is closed.
  const { view, act, loading } = useConversation('batch', sorted.map((book) => book.id), { id: conversationId });
  const ordered = useMemo(() => (view ? view.bookIds.map((id) => sortedById.get(id)).filter(Boolean) : sorted), [view?.bookIds, sorted, sortedById]);
  const orderedById = useMemo(() => new Map(ordered.map((book) => [book.id, book])), [ordered]);
  const [notes, setNotes] = useMetadataNotes();
  const named = ordered.find((book) => book.seriesName) || ordered[0];
  const styles = useLibraryPicks('books', ordered.map((book) => book.id), named?.seriesName, named?.authors || []);
  // The books the person left out of what is saved, and the ones open to compare.
  const [excluded, setExcluded] = useState(() => new Set());
  const [open, setOpen] = useState(() => new Set());
  const [applying, setApplying] = useState(null);
  const [error, setError] = useState(null);
  const [message, setMessage] = useState('');
  const [sendError, setSendError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const beside = useChatBeside();
  const latest = useRef({});
  latest.current = { tab, beside };
  const saved = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  const chat = view ? view.chat : null;
  const results = useMemo(() => new Map(view ? Object.entries(view.results).map(([id, result]) => {
    const book = orderedById.get(id) || { id };
    return [id, { id, book, current: result.current || book, preview: result.preview }];
  }) : []), [view?.results, orderedById]);
  const running = view && view.busy && typeof view.busy === 'object' ? view.busy : null;
  const asking = Boolean(view && view.busy === 'chat');
  const included = { has: (id) => !excluded.has(id) };
  // The books whose previews were saved from this conversation, as they are now.
  const appliedIds = useMemo(() => new Set(view ? view.applied || [] : []), [view?.applied]);
  const lastEntry = chat && chat.log.length ? chat.log[chat.log.length - 1] : null;
  // The changes of an answer: each book it brought whole, with the fields it changed.
  const changesOf = (entry) => entry.books.map((item) => ({ id: item.id, fields: changedFields(entry.before[item.id] || item.preview, item.preview) }))
    .filter((change) => change.fields.length > 0);
  // The books the conversation's last answer changed.
  const touched = new Set(lastEntry && lastEntry.kind === 'assistant' ? changesOf(lastEntry).map((change) => change.id) : []);

  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  // An answer that came while the books were in sight is counted on the conversation's tab; the books it changed open, and are kept.
  const said = useRef(null);
  useEffect(() => {
    // A conversation opened again starts counting once it is here: what it already holds is not new.
    if (loading) return;
    const log = chat ? chat.log : [];
    const count = log.filter((entry) => entry.kind !== 'user').length;
    if (said.current !== null && count > said.current) {
      if (!latest.current.beside && latest.current.tab !== 'chat') setUnread((now) => now + count - said.current);
      const answer = log[log.length - 1];
      if (answer && answer.kind === 'assistant') {
        const ids = answer.books.map((item) => item.id);
        setExcluded((now) => new Set([...now].filter((id) => !ids.includes(id))));
        setOpen((now) => new Set([...now, ...changesOf(answer).map((change) => change.id)]));
      }
    }
    said.current = count;
  }, [chat]);

  // A message the AI could not answer goes back to the box.
  const returned = view ? view.returned : null;
  const putBack = useRef(null);
  useEffect(() => {
    if (!returned || putBack.current === returned.key) return;
    putBack.current = returned.key;
    setMessage((now) => now || returned.text);
  }, [returned && returned.key]);

  /**
   * One request per book, on the server: the very first alone, then two at
   * a time, the first book of each set before the others. Each request gets
   * the books already filled in as examples, those of its own set first, so
   * a set comes out alike even when its books did not look like one.
   */
  async function generate(ids) {
    const chosen = ordered.filter((book) => ids.includes(book.id));
    // The books chosen as the style go to the books of their series or author; to all of them when the batch is one set.
    const oneSet = new Set(ordered.map(setKey)).size === 1;
    const styleFor = (book) => styles.picked.filter((reference) => oneSet || sharesSet(reference, book)).map((reference) => reference.id);
    setError(null);
    setExcluded((now) => new Set([...now].filter((id) => !ids.includes(id))));
    try {
      await act('generate', {
        prompt: t('ai.metadataDefaultPrompt'), notes, order: fillOrder(chosen).map((book) => book.id),
        sets: Object.fromEntries(chosen.map((book) => [book.id, setKey(book)])),
        references: Object.fromEntries(chosen.map((book) => [book.id, styleFor(book)])), picked: styles.picked.map((reference) => reference.id),
      });
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /** Stops what the AI is doing: books not started yet are left unfilled, and an answer on its way is left. */
  async function stop() {
    try {
      await act('stop');
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /** A message to the AI; an answer that changes books brings each of them whole, and opens them in the list. Sent while the AI works, it steers it. */
  async function ask(text) {
    setMessage('');
    setSendError(null);
    try {
      await act('ask', { text, prompt: t('ai.metadataDefaultPrompt') });
    } catch (failure) {
      if (!alive.current) return;
      setMessage(text);
      setSendError(failure);
    }
  }

  /** A book the conversation names, open in the list and in sight. */
  function showBook(id) {
    setOpen((now) => new Set([...now, id]));
    if (!latest.current.beside) setTab('main');
    setTimeout(() => document.getElementById(`batch-book-${id}`)?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 60);
  }

  /** The books the person kept whose preview changes something, and was not saved already. */
  const applicable = useMemo(() => ordered.filter((book) => {
    const result = results.get(book.id);
    return !excluded.has(book.id) && !appliedIds.has(book.id) && result?.preview && changedFields(result.current, result.preview).length > 0;
  }), [ordered, results, excluded, appliedIds]);

  async function apply() {
    const chosen = applicable;
    const done = [];
    setError(null);
    // The books saved are kept as applied in the conversation, so they are not offered again.
    const keep = () => (done.length ? act('applied', { books: done }).catch(() => {}) : null);
    for (let index = 0; index < chosen.length; index += 1) {
      setApplying({ done: index, total: chosen.length });
      try {
        const result = await api('books/update', { id: chosen[index].id, metadata: metadataOf(results.get(chosen[index].id).preview) });
        rememberDetails(result.book);
        saved.current += 1;
        done.push(chosen[index].id);
        setExcluded((current) => new Set([...current, chosen[index].id]));
      } catch (failure) {
        await keep();
        if (!alive.current) return;
        setError(failure);
        setApplying(null);
        return;
      }
    }
    await keep();
    onDone(saved.current);
  }

  const close = () => (saved.current ? onDone(saved.current) : onClose());
  const toggle = (setter) => (id) => setter((current) => {
    const next = new Set(current);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    return next;
  });
  const working = Boolean(running || applying || asking);
  const started = results.size > 0 || running;
  const missing = ordered.filter((book) => results.has(book.id) && !results.get(book.id).preview).map((book) => book.id);
  const kept = applicable.length;
  // Nothing left to save, and what was saved came from here: the button says so.
  const allApplied = kept === 0 && ordered.some((book) => appliedIds.has(book.id));
  // Once filled in, the books show in the order of their new series and numbers.
  const shown = useMemo(() => (running ? ordered : inSets(ordered.map((book) => {
    const preview = results.get(book.id)?.preview;
    return preview ? { ...preview, id: book.id, book } : { ...book, book };
  })).map((item) => item.book)), [running, ordered, results]);

  const withChat = beside || chat !== null;
  const onChatTab = withChat && !beside && tab === 'chat';
  const titleOf = (id) => results.get(id)?.preview?.title || orderedById.get(id)?.title || '';
  let rounds = 0;
  const messages = (chat ? chat.log : []).map((entry) => {
    if (entry.kind === 'user') return { who: 'me', key: entry.key, content: entry.text };
    if (entry.kind === 'previews') {
      rounds += 1;
      return { who: 'ai', key: entry.key, search: entry.search,
        content: html`<p>${t(rounds > 1 ? 'aiBatch.chatAgain' : 'aiBatch.chatFilled', { count: entry.books.length })}</p>` };
    }
    const changes = changesOf(entry);
    return { who: 'ai', key: entry.key, search: entry.search, content: [
      entry.text && html`<p>${entry.text}</p>`,
      changes.length > 0 && html`<p>${t('aiBatch.chatChangedBooks', { count: changes.length })}</p>`,
      changes.length > 0 && html`
        <ul class="chat-books">
          ${changes.map((change) => html`
            <li key=${change.id}>
              <button type="button" class="chat-book" onClick=${() => showBook(change.id)}>
                <strong>${titleOf(change.id)}</strong>
                <span>${change.fields.map((field) => t(`edit.field.${field}`)).join(', ')}</span>
              </button>
            </li>`)}
        </ul>`] };
  });
  const conversation = withChat && html`
    <${AiChat} beside=${beside} empty=${t('aiBatch.chatEmpty')} messages=${messages} sending=${asking}
      canSend=${chat !== null && !applying} placeholder=${t('ai.chatMetaPlaceholder')} error=${sendError || asError(view && view.chatError)}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${applying ? null : close} open=${chat !== null}
      busy=${Boolean(running || asking)} onStop=${stop} />`;

  if (hidden) return null;
  return html`
    <${Dialog} title=${title || t('aiBatch.fillTitle', { count: books.length })} onClose=${applying ? () => {} : close} dismissable=${false}
      className=${`wide ai-batch-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${switcher && switcher(Boolean(applying))}
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('aiBatch.chatTabBooks')} unread=${unread} />`}
      ${onChatTab ? conversation : html`
      <p class="muted">${t('aiBatch.fillIntro')}</p>
      ${running && html`
        <${AiWorking} label=${t('aiBatch.progress', { done: running.done, total: running.total })} />`}
      ${applying && html`<${AiWorking} label=${t('aiBatch.applying', { done: applying.done, total: applying.total })} />`}
      ${(error || (view && view.error)) && html`<${AiError} error=${error || asError(view.error)} />`}

      <h3 class="lookup-label">${started ? t('ai.previewLabel') : t('aiBatch.books')}</h3>
      <ul class="batch-books">
        ${shown.map((book) => html`
          <${BatchBookPreview} key=${book.id} book=${book} result=${results.get(book.id)} started=${Boolean(started)}
            waiting=${Boolean(running) && !results.has(book.id)}
            included=${included.has(book.id)} applied=${appliedIds.has(book.id)} open=${open.has(book.id)} touched=${touched.has(book.id)} disabled=${working}
            onInclude=${toggle(setExcluded)} onOpen=${toggle(setOpen)} />`)}
      </ul>

      <${StylePicks} picks=${styles} disabled=${working} />
      <${MetadataNotes} id="batch-ai-notes" value=${notes} onChange=${setNotes} disabled=${working} />
      <${AiDataNotice} />
      <div class="actions">
        ${!working && missing.length > 0 && results.size === ordered.length && html`
          <button type="button" class="button" onClick=${() => generate(missing)}>${t('aiBatch.retryMissing')}</button>`}
        ${started && !working && html`
          <button type="button" class="button" onClick=${() => generate(ordered.map((book) => book.id))}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.regeneratePreview')}
          </button>`}
        ${started && !running
          ? html`
            <button type="button" class="button primary" disabled=${working || kept === 0} onClick=${apply}>
              <span class="icon icon-check" aria-hidden="true"></span>${kept ? t('aiBatch.apply', { count: kept }) : allApplied ? t('aiBatch.applied') : t('action.apply')}
            </button>`
          : html`
            <button type="button" class="button primary" disabled=${working || loading} onClick=${() => generate(ordered.map((book) => book.id))}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>${running ? t('ai.generating') : t('ai.generatePreview')}
            </button>`}
      </div>`}
    <//>`;
}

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

/** Keep long batches on one shelf. Give a mouse the same reach as a swipe or keyboard focus. */
function CoverRow({ heading, current = false, initiallyOpen = true, children }) {
  const [open, setOpen] = useState(initiallyOpen);
  const [edges, setEdges] = useState({ before: false, after: false });
  const row = useRef(null);
  useLayoutEffect(() => {
    const line = row.current;
    if (!line) return undefined;
    function measure() {
      const before = line.scrollLeft > 1;
      const after = line.scrollWidth - line.clientWidth - line.scrollLeft > 1;
      setEdges((old) => old.before === before && old.after === after ? old : { before, after });
    }
    measure();
    const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(measure) : null;
    observer?.observe(line);
    line.addEventListener('scroll', measure);
    return () => {
      observer?.disconnect();
      line.removeEventListener('scroll', measure);
    };
  }, [open]);
  const move = (direction) => {
    const line = row.current;
    if (line.children.length < 2) return;
    const step = line.children[1].offsetLeft - line.children[0].offsetLeft;
    line.scrollBy({ left: direction * step * Math.max(1, Math.floor(line.clientWidth / step)) });
  };
  return html`
    <div class=${current ? 'current-shelf' : 'set-shelf'}>
      <div class="cover-row-head">
        ${current ? html`
          <h3><button type="button" aria-expanded=${open} onClick=${() => setOpen(!open)}>
            ${heading}<span class=${`icon icon-expand-${open ? 'less' : 'more'}`} aria-hidden="true"></span>
          </button></h3>` : heading}
        ${open && (edges.before || edges.after) && html`
          <div class="cover-row-steps">
            <button type="button" class="icon-button" disabled=${!edges.before} aria-label=${t('ai.zoomPrevious')} onClick=${() => move(-1)}>
              <span class="icon icon-chevron-left" aria-hidden="true"></span>
            </button>
            <button type="button" class="icon-button" disabled=${!edges.after} aria-label=${t('ai.zoomNext')} onClick=${() => move(1)}>
              <span class="icon icon-chevron-right" aria-hidden="true"></span>
            </button>
          </div>`}
      </div>
      ${open && html`<div class="cover-set-row" ref=${row}>${children}</div>`}
    </div>`;
}

/** A cover of a set: chosen unless disabled; drawn again (onRedo) unless locked, while the AI works. */
function CoverTile({ book, tile, label, note, status, shape = null, selected, applied = false, disabled, locked = disabled, onSelect, onRedo, onZoom }) {
  const candidate = tile?.candidate;
  // In its own proportions, or its set's until it is drawn.
  const proportions = candidate && candidate.width && candidate.height ? `${candidate.width} / ${candidate.height}` : shape ? String(shape) : null;
  return html`
    <div class="series-cover">
      <div class="cover-option-item">
        <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${selected}
          disabled=${!candidate || disabled} onClick=${onSelect}>
          <span class="cover-option-frame" style=${proportions ? { aspectRatio: proportions } : undefined}>
            ${candidate
              ? html`<img src=${candidateUrl(book.id, candidate)} alt=${label} />`
              : html`<span class="cover-option-empty"><strong>${label}</strong><span>${status ?? note}</span></span>`}
            ${applied
              ? html`<${AppliedBadge} />`
              : selected && html`<span class="cover-option-badge selected" aria-hidden="true"><span class="icon icon-check"></span></span>`}
          </span>
          <span class="cover-option-label" title=${label}>${label}</span>
          ${note && html`<span class="cover-option-note">${note}</span>`}
          <${ReviewLine} review=${candidate?.review} />
        </button>
        ${candidate && onZoom && html`<${ZoomButton} onClick=${onZoom} />`}
      </div>
      ${onRedo && html`
        <button type="button" class="link-button series-cover-redo" disabled=${locked} onClick=${onRedo}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.redo')}
        </button>`}
    </div>`;
}

const finished = (tile) => tile && ['done', 'failed'].includes(tile.state);
const tileStatus = (tile) => (!tile || tile.state === 'pending' ? t('ai.optionPending')
  : tile.state === 'running' ? t('ai.optionDrawing') : tile.state === 'failed' ? t('aiBatch.failed') : null);
/** A cover the image model drew from words, because it could not start from the set's first cover or the covers chosen. */
const offModel = (tile) => tile?.candidate?.fromModel === false;
const coverNote = (tile, isModel, book) => (offModel(tile) && tile.references ? t('ai.offReferences')
  : tile?.stale ? t('aiBatch.staleModel')
    : offModel(tile) && !isModel ? t('aiBatch.offModel') : tile?.label || seriesLabel(book) || authorsLabel(book.authors));
/** A set of the books' own covers only made better, with nothing asked of them; one changed as asked is "from the current". */
const improvedSet = (entry) => Boolean(entry.current && entry.touchUp) && !entry.changes && !entry.style?.notes;
/** What a set is: its idea, or the change asked for in the conversation it was drawn with. */
const setIdea = (entry) => (entry.from ? t('aiBatch.fromSet', { number: entry.from, label: entry.label })
  : improvedSet(entry) ? t('aiBatch.improvedCurrent')
  : entry.current ? (entry.label ? t('aiBatch.fromCurrentWith', { label: entry.label }) : t('aiBatch.fromCurrent'))
    : entry.label || entry.theme?.name || '');
/** A set's number, with its idea when it has one. */
const setName = (entry) => [t('aiBatch.setNumber', { number: entry.number }), setIdea(entry)].filter(Boolean).join(' · ');

/** The sets of one round in the conversation, each a row of small covers that open large; a dot marks a problem the check left. */
function ChatSets({ sets, books, onZoom }) {
  return html`
    <div class="chat-sets">
      ${sets.map((entry) => html`
        <div key=${entry.key} class="chat-set">
          <strong>${setName(entry)}</strong>
          <span class="chat-set-covers">
            ${books.map((book) => {
              const tile = entry.tiles[book.id];
              const review = tile?.candidate?.review;
              return html`
                <button type="button" key=${book.id} class="chat-set-cover" disabled=${!tile?.candidate}
                  aria-label=${book.title} title=${review ? `${book.title} · ${reviewLabel(review)}${review.note ? ` · ${review.note}` : ''}` : book.title}
                  onClick=${() => onZoom(tile.candidate.id)}>
                  ${tile?.candidate
                    ? html`<img src=${candidateUrl(book.id, tile.candidate)} alt="" />`
                    : html`<span class=${`chat-cover-wait ${tile?.state || ''}`}></span>`}
                  ${review?.verdict === 'fix' && html`<span class="chat-set-issue" aria-hidden="true"></span>`}
                </button>`;
            })}
          </span>
        </div>`)}
    </div>`;
}

/**
 * A set's prompt, closed until opened: the style tags, the visual unity and
 * the person's own words it was drawn with, then each cover, which opens
 * the prompt the image model got for it.
 */
function SetPrompt({ entry, books, conversationId }) {
  const [open, setOpen] = useState(false);
  const [shown, setShown] = useState(null);
  const style = entry.style || {};
  const tags = (style.tags || []).map((key) => t(`ai.tag.${key}`));
  const unity = cohesionLabel(entry.cohesion);
  const asked = entry.changes?.change || '';
  const images = style.images ? style.images.length : 0;
  const planByBook = new Map((entry.plan?.covers || []).map((cover) => [cover.bookId, cover]));
  const summary = [...tags, unity, style.notes || asked ? t('ai.withNotes') : null,
    images ? t('ai.withImages', { count: images }) : null].filter(Boolean).join(', ');
  const id = `set-prompt-${entry.key}`;
  return html`
    <div class="set-prompt">
      <button type="button" class="set-prompt-toggle" aria-expanded=${open} aria-controls=${id} onClick=${() => setOpen(!open)}>
        <span class="icon icon-short-text" aria-hidden="true"></span>
        <span class="set-prompt-title">${t('aiBatch.setPrompt')}</span>
        ${!open && html`<span class="set-prompt-summary">${summary}</span>`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`
        <div id=${id} class="set-prompt-body">
          <div class="set-prompt-tags">
            ${tags.map((tag) => html`<span key=${tag} class="set-prompt-tag">${tag}</span>`)}
            <span class="set-prompt-tag">${unity}</span>
            ${images > 0 && html`<span class="set-prompt-tag"><span class="icon icon-image" aria-hidden="true"></span>${t('ai.withImages', { count: images })}</span>`}
          </div>
          ${style.notes && html`<blockquote class="set-prompt-notes">${style.notes}</blockquote>`}
          ${asked && asked !== style.notes && html`<blockquote class="set-prompt-notes">${asked}</blockquote>`}
          <ul class="set-prompt-covers">
            ${books.map((book) => {
              const tile = entry.tiles[book.id];
              const candidate = tile?.state === 'done' ? tile.candidate : null;
              const ready = Boolean(candidate && tile.sent && conversationId);
              const isShown = ready && shown === book.id;
              const planCover = planByBook.get(book.id);
              return html`
                <li key=${book.id}>
                  <button type="button" class="set-prompt-cover" disabled=${!ready} aria-expanded=${ready ? isShown : undefined}
                    onClick=${() => setShown(isShown ? null : book.id)}>
                    ${candidate
                      ? html`<img src=${candidateUrl(book.id, candidate)} alt="" />`
                      : html`<span class="set-prompt-wait"></span>`}
                    <span class="set-prompt-cover-title">${book.title}</span>
                    <${PaletteSwatches} text=${planCover?.palette || entry.plan?.palette} compact />
                    ${ready
                      ? html`<span class=${`icon ${isShown ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>`
                      : !candidate && html`<span class="set-prompt-state">${tileStatus(tile)}</span>`}
                  </button>
                  ${isShown && html`
                    <${SentPrompt} request=${{ id: conversationId, set: entry.key, book: book.id }}
                      cacheKey=${`${conversationId}:${entry.key}:${book.id}:${candidate.id}`} />`}
                </li>`;
            })}
          </ul>
          ${conversationId && Object.values(entry.tiles || {}).some((tile) => tile.state === 'done') && html`
            <${SavePresetFromCover} request=${{ id: conversationId, set: entry.key }} />`}
        </div>`}
    </div>`;
}

/**
 * A planned series set waiting for approval before any image is drawn:
 * shows the shared collection direction and each book's palette, hook and scene,
 * then transitions cleanly into drawing the approved plan.
 */
function PlannedSet({ entry, books, working, onDraw, onReplan, onDiscard }) {
  const plan = entry.plan;
  const planByBook = new Map((plan?.covers || []).map((cover) => [cover.bookId, cover]));
  const failed = Object.values(entry.tiles || {}).some((tile) => tile.state === 'failed');
  const style = entry.style || {};
  const tags = (style.tags || []).map((key) => t(`ai.tag.${key}`));
  const unity = cohesionLabel(entry.cohesion);
  const status = plan ? t('aiBatch.plannedStatus') : failed ? t('aiBatch.failed') : t('aiBatch.planning', { count: 1 });
  return html`
    <section class="cover-set planned">
      <div class="cover-set-head planned">
        <span class="cover-set-title">${t('aiBatch.setNumber', { number: entry.number })}</span>
        ${entry.theme?.name && html`<span class="cover-set-idea">${entry.theme.name}</span>`}
        <span class="cover-plan-status">${status}</span>
      </div>
      ${plan && html`
        <div class="cover-plan-summary">
          <div class="set-prompt-tags">
            ${tags.map((tag) => html`<span key=${tag} class="set-prompt-tag">${tag}</span>`)}
            <span class="set-prompt-tag">${unity}</span>
          </div>
          ${plan.concept && html`<p class="cover-plan-idea">${plan.concept}</p>`}
          ${plan.typography && html`<p class="cover-plan-meta"><strong>${t('ai.blueprint.typography')}</strong> · ${plan.typography}</p>`}
          ${plan.technique && html`<p class="cover-plan-meta"><strong>${t('ai.blueprint.technique')}:</strong> ${plan.technique}</p>`}
          <div class="cover-plan-books">
            ${books.map((book) => {
              const cover = planByBook.get(book.id);
              return html`
                <div key=${book.id} class="cover-plan-book">
                  <div class="cover-plan-card-head">
                    <strong>${book.title}</strong>
                    <${PaletteSwatches} text=${cover?.palette || plan.palette} compact />
                  </div>
                  ${cover?.motif && html`<p class="cover-plan-motif">${cover.motif}</p>`}
                  ${cover?.interaction && html`<p class="cover-plan-meta"><strong>${t('ai.blueprint.interaction')}</strong> · ${cover.interaction}</p>`}
                  ${(cover?.scene || cover?.composition) && html`<p class="cover-plan-scene">${cover.scene || cover.composition}</p>`}
                </div>`;
            })}
          </div>
        </div>`}
      <div class="cover-plan-actions">
        <button type="button" class="button quiet cover-plan-btn" disabled=${working} onClick=${onReplan}>
          <span class="icon icon-restore" aria-hidden="true"></span>${t('aiBatch.replanSet')}
        </button>
        <button type="button" class="button quiet cover-plan-btn" disabled=${working} onClick=${onDiscard}>
          ${t('ai.discard')}
        </button>
        <button type="button" class="button cover-plan-btn cover-plan-draw" disabled=${working || !plan} onClick=${onDraw}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.drawSet')}
        </button>
      </div>
    </section>`;
}

/**
 * Covers for a series, in one to four sets: each set has its own theme.
 * First the AI researches every book, then the text model plans each set
 * as a whole (the type every cover shares, its grid, palette, technique and
 * recurring element, and each cover's words and motif); then each set's
 * first cover is drawn, and every other cover of the set is drawn from that
 * first one, never from another sibling. More sets join the ones drawn,
 * newest first. Beside them, a conversation: a change to a set's look is
 * drawn as a new set, a change to some of its covers draws those again in
 * their set. The person keeps one set, with the covers they leave ticked.
 */
export function AiSeriesCoversDialog({ books, conversationId = null, title = null, switcher = null, hidden = false, embed = null, onDone, onClose }) {
  const [choices, change, ratios] = useCoverChoices();
  const pasted = usePasted();
  const chatPasted = usePasted();
  const sorted = useMemo(() => inSets(books), []);
  const sortedById = useMemo(() => new Map(sorted.map((book) => [book.id, book])), [sorted]);
  // The sets and the conversation are kept on the server, which plans, draws and answers while the dialog is closed.
  const own = useConversation('series-covers', sorted.map((book) => book.id), { id: conversationId, off: Boolean(embed) });
  const { conversation: kept, view, act, restart, loading } = embed ? embed.conversation : own;
  // The books in the order the conversation began with: its first book is every set's model.
  const ordered = useMemo(() => (view ? view.bookIds.map((id) => sortedById.get(id)).filter(Boolean) : sorted), [view?.bookIds, sorted, sortedById]);
  const first = ordered[0];
  const others = ordered.slice(1);
  const references = useSeriesReferences(sorted.map((book) => book.id), sorted.find((book) => book.seriesName)?.seriesName);
  const sets = view ? view.sets : [];
  const drawnSets = sets.filter((entry) => !entry.planOnly);
  const chat = view ? view.chat : null;
  // The cover used for each book from this conversation, kept with it: those are not offered again.
  const appliedCovers = view && view.applied ? view.applied : {};
  const isApplied = (entry, book) => Boolean(entry.tiles[book.id]?.candidate) && appliedCovers[book.id] === entry.tiles[book.id].candidate.id;
  const [chosen, setChosen] = useState(null);
  const [left, setLeft] = useState(() => new Set());
  const [saving, setSaving] = useState(null);
  const [sending, sendOnce] = useOneAtATime();
  const [error, setError] = useState(null);
  const [ownMessage, setOwnMessage] = useState('');
  const [message, setMessage] = embed ? [embed.draft, embed.setDraft] : [ownMessage, setOwnMessage];
  const [sendError, setSendError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const [zoom, setZoom] = useState(null);
  const beside = useChatBeside();
  const saved = useRef(0);
  const alive = useRef(true);
  const drafts = useRef(new Map());
  useEffect(() => () => { alive.current = false; }, []);
  // What the AI is doing on the server, or the covers being saved here.
  const busy = saving || (view ? view.busy : null);

  const titles = ordered.map((listed) => {
    const book = embed ? { ...listed, ...embed.metadataOf(listed.id) } : listed;
    return [book.title, choices.volumeNumbers && seriesLabel(book) ? `(${seriesLabel(book)})` : null].filter(Boolean).join(' ');
  });
  const draftOf = (book) => {
    if (!drafts.current.has(book.id)) drafts.current.set(book.id, coverDraft(book));
    return drafts.current.get(book.id);
  };
  // In the Edit dialog, the details as they are in its fields, saved or not.
  const details = async () => Promise.all(ordered.map(async (book) => ({ id: book.id, metadata: embed ? embed.metadataOf(book.id) : await draftOf(book) })));
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  // The first set whose first cover is drawn is chosen, until the person chooses one. A conversation opened again
  // whose covers were used shows the set they came from, with nothing else ticked: nothing is used without a choice.
  const opened = useRef(false);
  useEffect(() => {
    if (!first || !view) return;
    if (!opened.current && drawnSets.length) {
      opened.current = true;
      const used = drawnSets.map((entry) => [entry, ordered.filter((book) => isApplied(entry, book)).length])
        .filter(([, count]) => count > 0).sort((a, b) => b[1] - a[1])[0];
      if (used) {
        setChosen(used[0].key);
        setLeft(new Set(ordered.filter((book) => !isApplied(used[0], book)).map((book) => book.id)));
        return;
      }
    }
    if (chosen && drawnSets.some((entry) => entry.key === chosen)) return;
    const ready = drawnSets.find((entry) => entry.tiles[first.id]?.state === 'done');
    if (ready) setChosen(ready.key);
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
   * A new conversation, from nothing: no sets, the options empty, and the
   * next sets start from a new research of every book. The one before stays
   * on the Conversations page, with its sets.
   */
  function startOver() {
    restart();
    change(NO_STYLE);
    pasted.take();
    chatPasted.take();
    references.choose([]);
    setChosen(null);
    setLeft(new Set());
    setError(null);
    setMessage('');
    setSendError(null);
    setUnread(0);
    setTab('main');
    setZoom(null);
    opened.current = false;
    said.current = null;
  }

  /** What the person asked of the AI, sent to the server; a failure to send it shows. */
  async function send(action, data = {}) {
    setError(null);
    try {
      await act(action, data);
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /**
   * New sets from the options, before the ones drawn; the conversation shows
   * them too. Asked for while the AI works, they wait in line. With current,
   * each book's own cover is drawn again in the style asked for, with
   * nothing researched or planned; with planOnly, stops after planning for review.
   */
  async function generate(asked = {}) {
    const planOnly = asked.current ? false : (asked.planOnly ?? choices.planOnly);
    await sendOnce(async () => send('generate', {
      books: await details(), titles, sets: choices.sets, cohesion: choices.cohesion, volumeNumbers: choices.volumeNumbers, volumeStyle: choices.volumeStyle,
      ...styleOf(choices, pasted), picked: references.chosen, ...asked, planOnly: planOnly || undefined,
    }));
  }

  const stop = () => send('stop');
  /** A cover drawn again: a first cover alone (its whole set when it failed), any other from its set's first. */
  const redo = (entry, book) => send('redo', { set: entry.key, book: book.id });
  /** The covers drawn from an earlier first cover, drawn again from the new one. */
  const redoStale = (entry) => send('redo-stale', { set: entry.key });
  /** Every cover that failed: a set whose model failed is drawn again whole. */
  const retryFailed = () => send('retry');
  /** Approves a planned set and draws it using the approved plan. */
  const drawPlanned = (entry) => sendOnce(() => send('draw-planned', { set: entry.key }));
  /** Replaces a planned set with a fresh direction before drawing. */
  const replanSet = (entry) => sendOnce(() => send('replan', { set: entry.key }));
  /** Discards an un-drawn planned set cleanly without cluttering the conversation. */
  const discardPlanned = (entry) => sendOnce(() => send('discard-planned', { set: entry.key }));

  /** A message to the AI: what it asks to draw is drawn as new sets, or as some covers again in their set. */
  async function ask(text) {
    // Before the first sets, in the Edit dialog's one conversation: what is written is what they are drawn with.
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
      await act('ask', {
        text, images, titles, cohesion: choices.cohesion, volumeNumbers: choices.volumeNumbers, volumeStyle: choices.volumeStyle, books: embed ? await details() : undefined,
        style: styleOf(choices, pasted), picked: references.chosen,
      });
    } catch (failure) {
      if (!alive.current) return;
      setMessage(text);
      chatPasted.putBack(images);
      setSendError(failure);
    }
  }

  function pick(entry, book) {
    if (entry.key !== chosen) {
      setChosen(entry.key);
      setLeft(new Set());
      return;
    }
    // A cover used already stays as it is: it is not used again.
    if (isApplied(entry, book)) return;
    setLeft((current) => {
      const next = new Set(current);
      if (next.has(book.id)) next.delete(book.id);
      else next.add(book.id);
      return next;
    });
  }

  const chosenSet = drawnSets.find((entry) => entry.key === chosen);
  const toUse = chosenSet ? ordered.filter((book) => chosenSet.tiles[book.id]?.candidate && !left.has(book.id) && !isApplied(chosenSet, book)) : [];
  // Every cover of the set that was used came from here, and nothing else is ticked.
  const setApplied = Boolean(chosenSet) && toUse.length === 0 && ordered.some((book) => isApplied(chosenSet, book));

  async function use() {
    const used = {};
    setError(null);
    // The covers used are kept as applied in the conversation, so they are not offered again.
    const keep = () => (Object.keys(used).length ? act('applied', { covers: used }).catch(() => {}) : null);
    for (let index = 0; index < toUse.length; index += 1) {
      setSaving({ done: index, total: toUse.length });
      const { candidate } = chosenSet.tiles[toUse[index].id];
      try {
        const result = await api('ai/use-cover', { id: toUse[index].id, candidate: candidate.id, history: candidate.history || undefined });
        rememberDetails(result.book);
        saved.current += 1;
        used[toUse[index].id] = candidate.id;
        if (embed) embed.onUsed(result.book);
      } catch (failure) {
        await keep();
        if (!alive.current) return;
        setError(failure);
        setSaving(null);
        return;
      }
    }
    await keep();
    // In the Edit dialog the covers stay in sight, as used.
    if (embed) {
      if (alive.current) setSaving(null);
      return;
    }
    onDone(saved.current);
  }

  const working = busy !== null || loading;
  // Only the covers being saved hold the choices: sets asked for while the AI works wait in line.
  const held = saving !== null || loading;
  // What the conversation's stop button stops: the research, the plans, the drawing and the answers; not the covers being saved.
  const stoppable = Boolean(view && view.busy) && !saving;
  const shownError = error || (view ? asError(view.error) : null);
  const tiles = drawnSets.flatMap((entry) => Object.values(entry.tiles));
  const failed = tiles.some((tile) => tile.state === 'failed');
  const close = () => (saved.current ? onDone(saved.current) : onClose());

  // Every cover drawn, set by set, to see large and go through; choosing one chooses its set.
  const zoomItems = drawnSets.flatMap((entry) => ordered.filter((book) => entry.tiles[book.id]?.candidate).map((book) => ({
    id: entry.tiles[book.id].candidate.id, set: entry.key, src: candidateUrl(book.id, entry.tiles[book.id].candidate),
    label: `${t('aiBatch.setNumber', { number: entry.number })} · ${book.title}`, note: setIdea(entry) || undefined,
  })));
  const openZoom = (id) => setZoom({ start: Math.max(0, zoomItems.findIndex((item) => item.id === id)) });

  // Refresh saved combinations whenever the series cover chat agent saves a new preset.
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
  const onChatTab = withChat && !beside && tab === 'chat';
  const byKey = new Map(sets.map((entry) => [entry.key, entry]));
  const messages = [];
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
      const cards = html`<${ChatSets} sets=${round} books=${ordered} onZoom=${openZoom} />`;
      // Sets of the books' own covers: nothing was researched or planned.
      const redrawn = round.length > 0 && round.every((set) => set.current);
      // Only made better: nothing was looked at either.
      const better = redrawn && round.every(improvedSet);
      if (entry.after && messages.length) {
        const last = messages[messages.length - 1];
        last.content = [...last.content, cards];
      } else {
        messages.push({ who: 'ai', key: entry.key, at: entry.at, search: entry.first && !redrawn ? view?.search : null,
          content: [html`<p>${t(better ? 'aiBatch.chatImprovedSets' : entry.first ? (redrawn ? 'aiBatch.chatRedrewSets' : 'aiBatch.chatDrewSets')
            : redrawn ? 'aiBatch.chatRedrewMoreSets' : 'aiBatch.chatDrewMoreSets', { count: round.length })}</p>`, cards] });
      }
    }
  }
  // A conversation with something in it can be started over, once the AI is done and no cover is being saved.
  const fresh = (sets.length > 0 || chat !== null) && html`<${NewChatButton} disabled=${working} onClick=${startOver} />`;
  const conversation = withChat && html`
    <${AiChat} beside=${beside} head=${fresh} empty=${t('ai.chatEmpty')} messages=${messages} sending=${busy === 'chat'}
      canSend=${chat !== null && (!working || stoppable)} placeholder=${t('ai.chatPlaceholder')} error=${sendError || asError(view && view.chatError)}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${saving ? null : close} pasted=${chatPasted} open=${chat !== null}
      busy=${stoppable} onStop=${stop} />`;

  // In the Edit dialog, the one conversation there shows this one's messages, and its box writes here.
  useEffect(() => {
    if (!embed) return;
    embed.hub.parts.covers = {
      messages, sending: busy === 'chat', canSend: chat !== null ? !working || stoppable : !working && !pasted.working,
      placeholder: t('ai.chatPlaceholder'), error: sendError || asError(view && view.chatError), onSend: ask, pasted: chatPasted,
      busy: stoppable, started: sets.length > 0 || chat !== null, working, reset: startOver,
    };
    embed.hub.notify();
  });

  const askLabel = choices.planOnly
    ? t('aiBatch.planSets', { count: choices.sets })
    : t('aiBatch.generateSets', { count: choices.sets });
  // In the Edit dialog, the covers as they are there, changed or not.
  const anyCover = embed && embed.anyCover !== undefined ? embed.anyCover : books.some((book) => book.cover);
  const total = t('covers.count', { count: ordered.length * choices.sets });
  const body = html`
      ${embed && embed.current && html`
        <${CoverRow} key=${sets.length ? 'compare' : 'current'} current heading=${t('aiBatch.currentCovers')} initiallyOpen=${!sets.length}>
          ${embed.current}
        <//>`}
      <${CoverAsk} id="series-cover" choices=${choices} onChange=${change} disabled=${held} pasted=${pasted}
        placeholder=${t('aiBatch.requestPlaceholder')} references=${references} hasResults=${sets.length > 0} items=${[
          countChoice('cover-sets', t('aiBatch.setsLabel'), choices.sets, (count) => change({ sets: count }), total),
          ratioChoice('cover-ratio', choices, change, ratios),
          {
            name: 'cover-cohesion', label: t('aiBatch.cohesionLabel'), value: choices.cohesion, onChange: (cohesion) => change({ cohesion }),
            hint: t(cohesionKey(choices.cohesion, 'Hint')),
            options: COHESIONS.map((value) => ({ value, label: cohesionLabel(value), tip: t(cohesionKey(value, 'Hint')) })),
          },
          {
            name: 'cover-volumes', label: t('aiBatch.volumesLabel'), value: choices.volumeNumbers ? choices.volumeStyle || 'auto' : 'plain',
            onChange: (value) => change(value === 'plain' ? { volumeNumbers: false } : { volumeNumbers: true, volumeStyle: value }),
            options: [
              { value: 'plain', label: t('aiBatch.volumesPlain') },
              ...VOLUME_STYLES.map((value) => ({
                value, label: t(value === 'auto' ? 'aiBatch.volumesNumbered' : `aiBatch.volumeStyle.${value}`), tip: t('aiBatch.volumeNumbers'),
                icon: html`<span class="icon icon-numbers" aria-hidden="true"></span>`,
              })),
            ],
          },
        ]} />
      ${busy?.research !== undefined && html`
        <${AiWorking} label=${t('aiBatch.researching', { done: busy.research, total: busy.total })} />`}
      ${busy?.themes && html`<${AiWorking} label=${t('ai.choosingThemes')} />`}
      ${busy?.planning && html`<${AiWorking} label=${t('aiBatch.planning', { count: busy.planning })} />`}
      ${busy === 'drawing' && html`
        <${AiWorking} label=${t('aiBatch.progressSeries', { done: tiles.filter(finished).length, total: tiles.length })} />`}
      ${busy?.done !== undefined && html`<${AiWorking} label=${t('aiBatch.applying', { done: busy.done, total: busy.total })} />`}
      ${shownError && html`<${AiError} error=${shownError} />`}

      ${sets.length > 0 && html`
        <div class="cover-sets" role="radiogroup" aria-label=${t('aiBatch.setsLabel')}>
          ${sets.map((entry) => {
            if (entry.planOnly) {
              return html`
                <${PlannedSet} key=${entry.key} entry=${entry} books=${ordered} working=${working || sending}
                  onDraw=${() => drawPlanned(entry)} onReplan=${() => replanSet(entry)} onDiscard=${() => discardPlanned(entry)} />`;
            }
            const isChosen = entry.key === chosen;
            const ready = entry.tiles[first.id]?.state === 'done';
            return html`
              <section key=${entry.key} class=${`cover-set ${isChosen ? 'chosen' : ''}`}>
                <${CoverRow} heading=${html`<label class="cover-set-head">
                  <input type="radio" name="cover-set" checked=${isChosen} disabled=${!ready || held}
                    onChange=${() => { setChosen(entry.key); setLeft(new Set()); }} />
                  <span class="cover-set-title">${t('aiBatch.setNumber', { number: entry.number })}</span>
                  <span class="cover-set-idea">${setIdea(entry)}</span>
                  ${isChosen && toUse.length > 0 && html`<span class="cover-set-count">${t('aiBatch.setChosen', { count: toUse.length })}</span>`}
                </label>`}>
                  ${ordered.map((book) => {
                    const tile = entry.tiles[book.id];
                    const isModel = book.id === first.id;
                    return html`
                      <${CoverTile} key=${book.id} book=${book} tile=${tile} label=${book.title} disabled=${held} locked=${working} shape=${shapeOf(entry.style?.ratio)}
                        note=${coverNote(tile, isModel, book)} status=${tileStatus(tile)} applied=${isApplied(entry, book)}
                        selected=${isChosen && Boolean(tile?.candidate) && !left.has(book.id) && !isApplied(entry, book)} onSelect=${() => pick(entry, book)}
                        onRedo=${finished(tile) ? () => redo(entry, book) : null} onZoom=${tile?.candidate && (() => openZoom(tile.candidate.id))} />`;
                  })}
                <//>
                ${others.some((book) => entry.tiles[book.id]?.stale) && html`
                  <div class="cover-set-stale">
                    <button type="button" class="button" disabled=${working} onClick=${() => redoStale(entry)}>
                      <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.redoFromModel')}
                    </button>
                  </div>`}
                <${SetPrompt} entry=${entry} books=${ordered} conversationId=${kept?.id} />
              </section>`;
          })}
        </div>`}

      <div class="actions covers-foot">
        <${AiDataNotice} compact kind="cover" />
        ${drawnSets.length > 0 && !working && failed && html`
          <button type="button" class="button" onClick=${retryFailed}>${t('aiBatch.retryFailed')}</button>`}
        ${anyCover && html`
          <${RedoButton} label=${t('aiBatch.redoCurrent')} tip=${t('aiBatch.redoCurrentHint')} disabled=${held || sending || pasted.working}
            series onClick=${(scale) => generate({ current: true, scale })} />`}
        <${AskButton} label=${askLabel} primary=${!toUse.length} queue=${Boolean(view && view.busy)} disabled=${held || sending || pasted.working} onClick=${generate} />
        ${(toUse.length > 0 || setApplied) && html`
          <button type="button" class="button primary use-covers" disabled=${held || setApplied} onClick=${use}>
            ${setApplied ? html`<span class="icon icon-check" aria-hidden="true"></span>${t('aiBatch.coversApplied')}`
              : t('aiBatch.useCovers', { count: toUse.length })}
          </button>`}
      </div>`;
  const zoomed = html`
      ${zoom && zoomItems.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoom.start} selected=${null} onClose=${() => setZoom(null)}
          onPick=${held ? undefined : (id) => {
            const item = zoomItems.find((one) => one.id === id);
            if (item && item.set !== chosen) {
              setChosen(item.set);
              setLeft(new Set());
            }
            // Chosen from the conversation on a phone: the covers, with Use covers, come back in sight.
            if (onChatTab) showTab('main');
          }} />`}
`;
  if (embed) return embed.hidden ? null : html`${body}${zoomed}`;
  if (hidden) return null;
  return html`
    <${Dialog} title=${title || t('aiBatch.coversTitle', { count: books.length })} onClose=${saving ? () => {} : close} dismissable=${false}
      actions=${beside ? null : fresh}
      className=${`wide ai-cover-dialog ai-batch-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${switcher && switcher(Boolean(saving))}
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabCovers')} unread=${unread} />`}
      ${onChatTab ? conversation : body}
      ${zoomed}
    <//>`;
}

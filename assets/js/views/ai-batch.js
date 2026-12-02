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
import { AiChat, ChatTabs, useChatBeside } from './ai-chat.js';
import {
  AiDataNotice, AiError, AiWorking, FINAL_FAILURES, MetadataNotes, PREVIEW_ROWS, StylePicks, useLibraryPicks, useMetadataNotes,
} from './ai.js';
import {
  COVERS_AT_ONCE, CountPicker, CoverStyle, ReviewLine, SeriesReferences, coverBrief, inTurns, nextVersions, styleOf, useCoverChoices,
  useSeriesReferences,
} from './ai-covers.js';
import { usePasted } from './pasted.js';

/** Books already filled in that each request gets as examples of the batch's style. */
const EXAMPLES = 6;
/** Books filled in at the same time, one per request. */
const BOOKS_AT_ONCE = 2;

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}+/gu, '').replace(/\s+/g, ' ').trim().toLowerCase();

/** An author's name as compared: its words without case or order ("Lovelace, Ada" is "Ada Lovelace"). */
const authorKey = (name) => fold(name).split(/[^\p{L}\p{N}]+/u).filter((word) => word.length > 1).sort().join(' ');

/** Whether a book of the library chosen as the style is of this book's series, or by one of its authors. */
function sharesSet(reference, book) {
  if (fold(reference.seriesName) && fold(reference.seriesName) === fold(book.seriesName)) return true;
  const authors = new Set((book.authors || []).map(authorKey).filter(Boolean));
  return (reference.authors || []).some((author) => authors.has(authorKey(author)));
}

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

/** What the conversation beside the batch sends of each entry: the same each time, so OpenAI reads what was said before from its cache. */
const sentEntry = (entry) => (entry.kind === 'user' ? { kind: 'user', text: entry.text }
  : entry.kind === 'assistant' ? { kind: 'assistant', text: entry.text, books: entry.books }
    : { kind: 'previews', books: entry.books });

function BookThumb({ book }) {
  return html`
    <span class="batch-book-cover">
      <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
    </span>`;
}

/** One book of the batch: what the AI would set, and on request each field next to what it has now. */
function BatchBookPreview({ book, result, started, waiting, included, open, touched, disabled, onInclude, onOpen }) {
  const preview = result?.preview;
  const changed = preview ? changedFields(result.current, preview) : [];
  const shown = preview || book;
  const line = [authorsLabel(shown.authors), seriesLabel(shown)].filter(Boolean).join(' · ');
  return html`
    <li id=${`batch-book-${book.id}`} class=${`batch-book ${started ? '' : 'listed'} ${preview && (!included || !changed.length) ? 'left-out' : ''} ${open ? 'open' : ''} ${touched ? 'chat-touched' : ''}`}>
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
export function AiBatchFillDialog({ books, onDone, onClose }) {
  const ordered = useRef(inSets(books)).current;
  const [notes, setNotes] = useMetadataNotes();
  const named = ordered.find((book) => book.seriesName) || ordered[0];
  const styles = useLibraryPicks('books', ordered.map((book) => book.id), named?.seriesName, named?.authors || []);
  const [results, setResults] = useState(() => new Map());
  const [included, setIncluded] = useState(() => new Set());
  const [open, setOpen] = useState(() => new Set());
  const [running, setRunning] = useState(null);
  const [applying, setApplying] = useState(null);
  const [error, setError] = useState(null);
  // The conversation: each round of previews, the person's messages and the AI's answers, in order.
  const [chat, setChat] = useState(null);
  const [message, setMessage] = useState('');
  const [asking, setAsking] = useState(false);
  const [chatError, setChatError] = useState(null);
  // The books the conversation's last answer changed.
  const [touched, setTouched] = useState(() => new Set());
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const beside = useChatBeside();
  const counter = useRef(0);
  const latest = useRef({});
  latest.current = { chat, results, tab, beside };
  const saved = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  const tell = () => {
    if (!latest.current.beside && latest.current.tab !== 'chat') setUnread((count) => count + 1);
  };
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  /**
   * One request per book: the very first alone, then two at a time, the
   * first book of each set before the others. Each request gets the books
   * already filled in as examples, those of its own set first, so a set
   * comes out alike even when its books did not look like one.
   */
  async function generate(ids) {
    const chosen = ordered.filter((book) => ids.includes(book.id));
    const done = [...results.values()].filter((result) => result.preview && !ids.includes(result.id));
    // The books chosen as the style go to the books of their series or author; to all of them when the batch is one set.
    const oneSet = new Set(ordered.map(setKey)).size === 1;
    const styleFor = (book) => styles.picked.filter((reference) => oneSet || sharesSet(reference, book)).map((reference) => reference.id);
    let count = 0;
    let stop = false;
    const made = [];
    setError(null);
    setTouched(new Set());
    setResults((current) => new Map([...current].filter(([id]) => !ids.includes(id))));
    setRunning({ done: 0, total: chosen.length });
    const fill = async (book) => {
      if (stop) return false;
      const key = setKey(book);
      const examples = [...done.filter((result) => setKey(result.book) === key), ...done.filter((result) => setKey(result.book) !== key)]
        .slice(0, EXAMPLES).map((result) => metadataOf(result.preview));
      let entry = null;
      let failure = null;
      try {
        const references = styleFor(book);
        entry = (await api('ai/metadata-batch', {
          ids: [book.id], prompt: t('ai.metadataDefaultPrompt'), notes, uiLanguage: language(), examples,
          references: references.length ? references : undefined,
        })).books.find((item) => item.id === book.id);
      } catch (caught) {
        failure = caught;
      }
      if (!alive.current) return false;
      const result = { id: book.id, book, current: entry?.current ?? book, preview: entry?.preview ?? null };
      if (result.preview) {
        done.push(result);
        made.push(result);
      }
      setResults((current) => new Map([...current, [book.id, result]]));
      if (result.preview) setIncluded((current) => new Set([...current, book.id]));
      count += 1;
      setRunning({ done: count, total: chosen.length });
      if (failure) {
        setError(failure);
        if (FINAL_FAILURES.has(failure.code)) stop = true;
      }
      return !stop;
    };
    const [lead, ...others] = fillOrder(chosen);
    if (lead && await fill(lead)) await inTurns(others, BOOKS_AT_ONCE, fill);
    if (!alive.current) return;
    // Books a final failure left unasked show as missing, to try again.
    setResults((current) => new Map([...current, ...chosen.filter((book) => !current.has(book.id))
      .map((book) => [book.id, { id: book.id, book, current: book, preview: null }])]));
    setRunning(null);
    // The round goes into the conversation, in the batch's order.
    const round = ordered.map((book) => made.find((result) => result.id === book.id)).filter(Boolean);
    if (round.length) {
      const entry = { kind: 'previews', key: `m${++counter.current}`, books: round.map((result) => ({ id: result.id, preview: result.preview })) };
      setChat((current) => (current ? { ...current, log: [...current.log, entry] }
        : { context: { notes, references: styles.picked.map((reference) => reference.id) }, log: [entry] }));
      tell();
    }
  }

  /** A message to the AI; an answer that changes books brings each of them whole, and opens them in the list. */
  async function ask(text) {
    const current = latest.current.chat;
    if (!current) return;
    const mine = { kind: 'user', key: `m${++counter.current}`, text };
    const log = [...current.log, mine];
    setChat({ ...current, log });
    setMessage('');
    setChatError(null);
    setAsking(true);
    try {
      const { answer } = await api('ai/metadata-batch-chat', {
        ids: ordered.map((book) => book.id), prompt: t('ai.metadataDefaultPrompt'), notes: current.context.notes, uiLanguage: language(),
        references: current.context.references.length ? current.context.references : undefined, log: log.map(sentEntry),
      });
      if (!alive.current) return;
      const before = latest.current.results;
      const books = answer.books.filter((item) => before.has(item.id));
      const changes = books.map((item) => ({ id: item.id, fields: changedFields(before.get(item.id).preview || before.get(item.id).current, item.preview) }))
        .filter((change) => change.fields.length > 0);
      setResults((now) => new Map([...now].map(([id, result]) => {
        const item = books.find((other) => other.id === id);
        return [id, item ? { ...result, preview: item.preview } : result];
      })));
      setIncluded((now) => new Set([...now, ...books.map((item) => item.id)]));
      setTouched(new Set(changes.map((change) => change.id)));
      setOpen((now) => new Set([...now, ...changes.map((change) => change.id)]));
      setChat((now) => ({ ...now, log: [...now.log, { kind: 'assistant', key: `m${++counter.current}`, text: answer.reply, books, changes }] }));
      tell();
    } catch (failure) {
      if (!alive.current) return;
      // The message goes back to the box, to send again.
      setChat((now) => ({ ...now, log: now.log.filter((entry) => entry !== mine) }));
      setMessage(text);
      setChatError(failure);
    } finally {
      if (alive.current) setAsking(false);
    }
  }

  /** A book the conversation names, open in the list and in sight. */
  function showBook(id) {
    setOpen((now) => new Set([...now, id]));
    if (!latest.current.beside) setTab('main');
    setTimeout(() => document.getElementById(`batch-book-${id}`)?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 60);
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
  const working = Boolean(running || applying || asking);
  const started = results.size > 0 || running;
  const missing = ordered.filter((book) => results.has(book.id) && !results.get(book.id).preview).map((book) => book.id);
  const kept = toApply().length;
  // Once filled in, the books show in the order of their new series and numbers.
  const shown = running ? ordered : inSets(ordered.map((book) => {
    const preview = results.get(book.id)?.preview;
    return preview ? { ...preview, id: book.id, book } : { ...book, book };
  })).map((item) => item.book);

  const withChat = beside || chat !== null;
  const onChatTab = withChat && !beside && tab === 'chat';
  const titleOf = (id) => results.get(id)?.preview?.title || ordered.find((book) => book.id === id)?.title || '';
  let rounds = 0;
  const messages = (chat ? chat.log : []).map((entry) => {
    if (entry.kind === 'user') return { who: 'me', key: entry.key, content: entry.text };
    if (entry.kind === 'previews') {
      rounds += 1;
      return { who: 'ai', key: entry.key, content: html`<p>${t(rounds > 1 ? 'aiBatch.chatAgain' : 'aiBatch.chatFilled', { count: entry.books.length })}</p>` };
    }
    return { who: 'ai', key: entry.key, content: [
      entry.text && html`<p>${entry.text}</p>`,
      entry.changes.length > 0 && html`<p>${t('aiBatch.chatChangedBooks', { count: entry.changes.length })}</p>`,
      entry.changes.length > 0 && html`
        <ul class="chat-books">
          ${entry.changes.map((change) => html`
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
      canSend=${chat !== null && !working} placeholder=${t('ai.chatMetaPlaceholder')} error=${chatError}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${working ? null : close} />`;

  return html`
    <${Dialog} title=${t('aiBatch.fillTitle', { count: books.length })} onClose=${working ? () => {} : close} dismissable=${false}
      className=${`wide ai-batch-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('aiBatch.chatTabBooks')} unread=${unread} />`}
      ${onChatTab ? conversation : html`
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
            included=${included.has(book.id)} open=${open.has(book.id)} touched=${touched.has(book.id)} disabled=${working}
            onInclude=${toggle(setIncluded)} onOpen=${toggle(setOpen)} />`)}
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
              <span class="icon icon-check" aria-hidden="true"></span>${kept ? t('aiBatch.apply', { count: kept }) : t('action.apply')}
            </button>`
          : html`
            <button type="button" class="button primary" disabled=${working} onClick=${() => generate(ordered.map((book) => book.id))}>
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

function CoverTile({ book, tile, label, note, status, selected, disabled, onSelect, onRedo }) {
  const candidate = tile?.candidate;
  return html`
    <div class="series-cover">
      <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${selected}
        disabled=${!candidate || disabled} onClick=${onSelect}>
        <span class="cover-option-frame">
          ${candidate
            ? html`<img src=${apiUrl('ai/candidate', { book: book.id, id: candidate.id })} alt=${label} />`
            : html`<span class="cover-option-empty"><strong>${label}</strong><span>${status ?? note}</span></span>`}
          ${selected && html`<span class="cover-option-badge">${t('ai.optionSelected')}</span>`}
        </span>
        <span class="cover-option-label">${label}</span>
        ${note && html`<span class="cover-option-note">${note}</span>`}
        <${ReviewLine} review=${candidate?.review} />
      </button>
      ${onRedo && html`
        <button type="button" class="link-button series-cover-redo" disabled=${disabled} onClick=${onRedo}>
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
    : offModel(tile) && !isModel ? t('aiBatch.offModel') : seriesLabel(book) || authorsLabel(book.authors));

/**
 * Covers for a series, in one to four sets: each set has its own theme.
 * First the AI researches every book, then the text model plans each set
 * as a whole (the type every cover shares, its grid, palette, technique and
 * recurring element, and each cover's words and motif); then each set's
 * first cover is drawn, and every other cover of the set is drawn from that
 * first one, never from another sibling. The person keeps one set, with
 * the covers they leave ticked.
 */
export function AiSeriesCoversDialog({ books, onDone, onClose }) {
  const ordered = useRef(inSets(books)).current;
  const first = ordered[0];
  const others = ordered.slice(1);
  const [choices, change] = useCoverChoices();
  const pasted = usePasted();
  const references = useSeriesReferences(ordered.map((book) => book.id), ordered.find((book) => book.seriesName)?.seriesName);
  // The covers chosen from the library when the sets were asked for: every cover of them starts from those.
  const usedReferences = useRef([]);
  const [sets, setSets] = useState([]);
  const [chosen, setChosen] = useState(null);
  const [left, setLeft] = useState(() => new Set());
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState(null);
  const saved = useRef(0);
  const alive = useRef(true);
  const drafts = useRef(new Map());
  // The model of each set, as soon as it is drawn: the covers of its other books start from it.
  const models = useRef(new Map());
  // The plan of each set, made before its first cover is drawn and sent with every cover of it.
  const plans = useRef(new Map());
  useEffect(() => () => { alive.current = false; }, []);

  const titles = ordered.map((book) => [book.title, seriesLabel(book) ? `(${seriesLabel(book)})` : null].filter(Boolean).join(' '));
  const draftOf = (book) => {
    if (!drafts.current.has(book.id)) drafts.current.set(book.id, coverDraft(book));
    return drafts.current.get(book.id);
  };
  const setTiles = (keys, tileFor) => setSets((current) => current.map((entry) => (keys.has(entry.key)
    ? { ...entry, tiles: Object.fromEntries(Object.entries(entry.tiles).map(([id, tile]) => [id, tileFor(id, tile)])) }
    : entry)));
  const setTile = (key, bookId, tile) => setTiles(new Set([key]), (id, current) => (id === bookId ? tile : current));

  /**
   * Draws one cover of a set: its model when there is none yet, else a
   * sibling of the model; or, with covers chosen from the library, every
   * cover from those.
   */
  async function draw(entry, book) {
    const picked = usedReferences.current;
    const model = book.id === first.id || picked.length ? null : models.current.get(entry.key);
    setTile(entry.key, book.id, { state: 'running' });
    try {
      const metadata = await draftOf(book);
      const brief = await coverBrief(book.id, metadata);
      const { candidate } = await api('ai/generate-cover', {
        id: book.id, metadata, version: entry.version, brief, ...styleOf(choices, pasted), set: titles, review: true, uiLanguage: language(),
        plan: plans.current.get(entry.key), model: model ? { book: first.id, candidate: model } : undefined,
        references: picked.length ? picked : undefined,
      });
      if (!alive.current) return false;
      setTile(entry.key, book.id, { state: 'done', candidate, references: picked.length > 0 });
      if (book.id === first.id) {
        models.current.set(entry.key, candidate.id);
        setChosen((current) => current ?? entry.key);
      }
      return true;
    } catch (failure) {
      if (!alive.current) return false;
      setTile(entry.key, book.id, { state: 'failed' });
      setError(failure);
      return !FINAL_FAILURES.has(failure.code) && failure.code !== 'ai_cover_expired';
    }
  }

  /** The research about every book of the series, asked once per book; false when a failure stops the covers. */
  async function research() {
    setBusy({ research: 0, total: ordered.length });
    let done = 0;
    const stopped = await inTurns(ordered, COVERS_AT_ONCE, async (book) => {
      try {
        await coverBrief(book.id, await draftOf(book));
      } catch (failure) {
        if (alive.current) setError(failure);
        return false;
      }
      done += 1;
      if (alive.current) setBusy({ research: done, total: ordered.length });
      return alive.current;
    });
    return !stopped.length && alive.current;
  }

  /**
   * The plan of each set that has none yet, made by the text model with
   * every book of the set before any cover is drawn. A set whose plan
   * fails is drawn without one; a failure every request would meet stops.
   */
  async function plan(entries) {
    const missing = entries.filter((entry) => !plans.current.has(entry.key));
    if (!missing.length) return true;
    setBusy('planning');
    const books = await Promise.all(ordered.map(async (book) => {
      const metadata = await draftOf(book);
      return { id: book.id, metadata, brief: (await coverBrief(book.id, metadata)) ?? undefined };
    }));
    const stopped = await inTurns(missing, COVERS_AT_ONCE, async (entry) => {
      try {
        const picked = usedReferences.current;
        const result = await api('ai/cover-plan', { books, version: entry.version, ...styleOf(choices, pasted), references: picked.length ? picked : undefined });
        plans.current.set(entry.key, result.plan);
        return alive.current;
      } catch (failure) {
        if (alive.current) setError(failure);
        return alive.current && !FINAL_FAILURES.has(failure.code);
      }
    });
    return !stopped.length && alive.current;
  }

  /**
   * Researches the books and plans the sets drawn whole, then draws their
   * first covers, so each theme shows early, then the other covers of those
   * sets and the single covers asked again.
   */
  async function run(whole, covers = []) {
    setError(null);
    const keys = new Set([...whole.map((entry) => entry.key), ...covers.map(({ entry }) => entry.key)]);
    const asked = new Set(covers.map(({ entry, book }) => `${entry.key}/${book.id}`));
    for (const entry of whole) models.current.delete(entry.key);
    setSets((current) => current.map((entry) => ({
      ...entry,
      tiles: Object.fromEntries(Object.entries(entry.tiles).map(([id, tile]) => [id,
        whole.some((set) => set.key === entry.key) || asked.has(`${entry.key}/${id}`) ? { state: 'pending' } : tile])),
    })));
    const ready = whole.length === 0 || ((await research()) && (await plan(whole)));
    setBusy('drawing');
    const stopped = ready ? await inTurns(whole, COVERS_AT_ONCE, (entry) => draw(entry, first)) : whole;
    if (ready && !stopped.length && alive.current) {
      const rest = whole.filter((entry) => models.current.has(entry.key)).flatMap((entry) => others.map((book) => ({ entry, book })));
      await inTurns([...rest, ...covers], COVERS_AT_ONCE, ({ entry, book }) => draw(entry, book));
    }
    if (!alive.current) return;
    // What was not drawn, because its model failed or a failure stopped the rest, can be asked again.
    setTiles(keys, (id, tile) => (tile && ['pending', 'running'].includes(tile.state) ? { state: 'failed' } : tile));
    setBusy(null);
  }

  function generate() {
    const stamp = Date.now();
    const fresh = nextVersions(choices.sets).map((version, index) => ({
      key: `${stamp}-${index}`, number: index + 1, version, tiles: Object.fromEntries(ordered.map((book) => [book.id, { state: 'pending' }])),
    }));
    models.current = new Map();
    plans.current = new Map();
    usedReferences.current = references.chosen;
    setSets(fresh);
    setChosen(null);
    setLeft(new Set());
    run(fresh);
  }

  /**
   * The set's first cover drawn again with the same plan. The covers drawn
   * from the earlier one stay, marked, until the person has them drawn
   * again from the new one (each cover costs on their key); covers drawn
   * from the library's covers don't depend on it.
   */
  async function redoModel(entry) {
    setError(null);
    setBusy('drawing');
    const drawn = await draw(entry, first);
    if (!alive.current) return;
    if (drawn && !usedReferences.current.length) {
      setTiles(new Set([entry.key]), (id, tile) => (id !== first.id && tile?.state === 'done' ? { ...tile, stale: true } : tile));
    }
    setBusy(null);
  }

  /** The covers drawn from an earlier first cover, drawn again from the new one. */
  const redoStale = (entry) => run([], others.filter((book) => entry.tiles[book.id]?.stale).map((book) => ({ entry, book })));

  /** Every cover that failed: a set whose model failed is drawn again whole. */
  function retryFailed() {
    const whole = sets.filter((entry) => entry.tiles[first.id]?.state === 'failed');
    const covers = sets.filter((entry) => entry.tiles[first.id]?.state === 'done')
      .flatMap((entry) => others.filter((book) => entry.tiles[book.id]?.state === 'failed').map((book) => ({ entry, book })));
    run(whole, covers);
  }

  function pick(entry, book) {
    if (entry.key !== chosen) {
      setChosen(entry.key);
      setLeft(new Set());
      return;
    }
    setLeft((current) => {
      const next = new Set(current);
      if (next.has(book.id)) next.delete(book.id);
      else next.add(book.id);
      return next;
    });
  }

  const chosenSet = sets.find((entry) => entry.key === chosen);
  const toUse = chosenSet ? ordered.filter((book) => chosenSet.tiles[book.id]?.candidate && !left.has(book.id)) : [];

  async function use() {
    setError(null);
    for (let index = 0; index < toUse.length; index += 1) {
      setBusy({ done: index, total: toUse.length });
      try {
        const result = await api('ai/use-cover', { id: toUse[index].id, candidate: chosenSet.tiles[toUse[index].id].candidate.id });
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

  const working = busy !== null;
  const tiles = sets.flatMap((entry) => Object.values(entry.tiles));
  const failed = tiles.some((tile) => tile.state === 'failed');
  const close = () => (saved.current ? onDone(saved.current) : onClose());

  return html`
    <${Dialog} title=${t('aiBatch.coversTitle', { count: books.length })} onClose=${working ? () => {} : close} dismissable=${false}
      className="wide ai-cover-dialog ai-batch-dialog">
      ${busy?.research !== undefined && html`
        <${AiWorking} label=${t('aiBatch.researching', { done: busy.research, total: busy.total })} hint=${t('ai.researchingHint')} />`}
      ${busy === 'planning' && html`<${AiWorking} label=${t('aiBatch.planning', { count: sets.length })} hint=${t('aiBatch.planningHint')} />`}
      ${busy === 'drawing' && html`
        <${AiWorking} label=${t('aiBatch.progressSeries', { done: tiles.filter(finished).length, total: tiles.length })}
          hint=${t('aiBatch.progressSetsHint')} />`}
      ${busy?.done !== undefined && html`<${AiWorking} label=${t('aiBatch.applying', { done: busy.done, total: busy.total })} />`}
      ${error && html`<${AiError} error=${error} />`}
      <${SeriesReferences} references=${references} disabled=${working} />
      <${CoverStyle} id="series-cover" choices=${choices} onChange=${change} disabled=${working} pasted=${pasted} />
      <${CountPicker} name="cover-sets" label=${t('aiBatch.setsLabel')} value=${choices.sets} disabled=${working}
        onChange=${(count) => change({ sets: count })} hint=${t('aiBatch.setsHint', { count: choices.sets * ordered.length })} />


      ${sets.length > 0 && html`
        <div class="cover-sets" role="radiogroup" aria-label=${t('aiBatch.setsLabel')}>
          ${sets.map((entry) => {
            const isChosen = entry.key === chosen;
            const ready = entry.tiles[first.id]?.state === 'done';
            return html`
              <section key=${entry.key} class=${`cover-set ${isChosen ? 'chosen' : ''}`}>
                <label class="cover-set-head">
                  <input type="radio" name="cover-set" checked=${isChosen} disabled=${!ready || working}
                    onChange=${() => { setChosen(entry.key); setLeft(new Set()); }} />
                  <span class="cover-set-title">${t('aiBatch.setNumber', { number: entry.number })}</span>
                  <span class="cover-set-idea">${t(`ai.version.${entry.version}`)}</span>
                  ${isChosen && toUse.length > 0 && html`<span class="cover-set-count">${t('aiBatch.setChosen', { count: toUse.length })}</span>`}
                </label>
                <div class="cover-set-row">
                  ${ordered.map((book) => {
                    const tile = entry.tiles[book.id];
                    const isModel = book.id === first.id;
                    const redo = !isModel ? () => run([], [{ entry, book }]) : tile?.state === 'failed' ? () => run([entry]) : () => redoModel(entry);
                    return html`
                      <${CoverTile} key=${book.id} book=${book} tile=${tile} label=${book.title} disabled=${working}
                        note=${coverNote(tile, isModel, book)} status=${tileStatus(tile)}
                        selected=${isChosen && Boolean(tile?.candidate) && !left.has(book.id)} onSelect=${() => pick(entry, book)}
                        onRedo=${finished(tile) ? redo : null} />`;
                  })}
                </div>
                ${others.some((book) => entry.tiles[book.id]?.stale) && html`
                  <div class="cover-set-stale">
                    <button type="button" class="button" disabled=${working} onClick=${() => redoStale(entry)}>
                      <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('aiBatch.redoFromModel')}
                    </button>
                  </div>`}
              </section>`;
          })}
        </div>`}

      <${AiDataNotice} kind="cover" />
      <div class="actions">
        ${sets.length > 0 && !working && failed && html`
          <button type="button" class="button" onClick=${retryFailed}>${t('aiBatch.retryFailed')}</button>`}
        <button type="button" class="button" disabled=${working || pasted.working} onClick=${generate}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>
          ${working && busy?.done === undefined ? t('ai.generating') : sets.length ? t('aiBatch.generateNewSets') : t('aiBatch.generateSets', { count: choices.sets })}
        </button>
        <button type="button" class="button primary" disabled=${working || toUse.length === 0} onClick=${use}>
          ${toUse.length ? t('aiBatch.useCovers', { count: toUse.length }) : t('ai.useCover')}
        </button>
      </div>
    <//>`;
}

// Edit, on the books chosen: everything about them in one dialog. Data: each
// book's fields, typed by hand or filled in by the AI in the same fields
// (what the AI set is marked until it is changed by hand), and with several
// books the fields to set on all of them at once. Covers: each book's cover
// changed by hand, its history, and the covers the AI finds, draws or
// improves. With an OpenAI key, one conversation beside both screens (a tab
// on a phone): what is written in it goes to the screen in sight, and each
// book is researched on the web once for its details and its covers alike.

import { html, useEffect, useLayoutEffect, useMemo, useRef, useState } from '../lib.js';
import { api, apiBinary, apiUrl } from '../api.js';
import { errorText, t } from '../i18n.js';
import { authorsLabel, coverUrl, displayDescription, seriesLabel, splitList } from '../format.js';
import { loadDetails, rememberDetails } from '../books.js';
import { Dialog, Notice } from './common.js';
import { Cover } from './library.js';
import { LanguageList, MetaRow, coverForUpload, draftFrom, fieldOf, metadataFrom } from './edit.js';
import { AiChat, NewChatButton, useChatBeside } from './ai-chat.js';
import { AiDataNotice, AiError, AiWorking, SourceSwitch, StylePicks, applyPreview, useLibraryPicks } from './ai.js';
import { AiCoverDialog, CoverActions, FindCoversDialog } from './ai-covers.js';
import { CoverDropOverlay, CoverDropPanel, useDroppedCover, usePastedCover } from './cover-drop.js';
import { shortDate } from './covers.js';
import { Lightbox } from './lightbox.js';
import { BatchLookupDialog, MetadataLookupDialog, applyLookup } from './lookup.js';
import { AiSeriesCoversDialog, BookThumb, changedFields, fillOrder, inSets, setKey, sharesSet } from './ai-batch.js';
import { asError, conversationPart, useConversation } from '../conversations.js';
import { editPart, progressPart } from '../edit-activity.js';

/** The fields of a book, in the order shown, with their icon and how they are typed. */
const FIELDS = [
  { name: 'title', icon: 'read', label: 'edit.field.title', input: { required: true, maxlength: 1000 } },
  { name: 'subtitle', icon: 'short-text', label: 'edit.field.subtitle', input: { maxlength: 1000 } },
  { name: 'authors', icon: 'person', label: 'edit.field.authors', input: {} },
  { name: 'sortAuthor', icon: 'sort', label: 'edit.field.sortAuthor', input: { maxlength: 1000 } },
  { name: 'seriesName', icon: 'bookmark', label: 'edit.field.series', input: { maxlength: 1000 } },
  { name: 'seriesIndex', icon: 'numbers', label: 'edit.field.seriesIndex', input: { inputmode: 'decimal', maxlength: 16 } },
  { name: 'language', icon: 'language', label: 'edit.field.language', input: { autocomplete: 'off' } },
  { name: 'publisher', icon: 'business', label: 'edit.field.publisher', input: { maxlength: 1000 } },
  { name: 'publishedDate', icon: 'calendar', label: 'edit.field.publishedDate', input: { maxlength: 64 } },
  { name: 'isbn', icon: 'numbers', label: 'edit.field.isbn', input: { inputmode: 'numeric', maxlength: 64 } },
  { name: 'tags', icon: 'tag', label: 'edit.field.tags', input: {}, wide: true },
  { name: 'description', icon: 'description', label: 'edit.aboutLabel', wide: true, area: true },
];
const NAMES = FIELDS.map((field) => field.name);

/** The fields set on every book at once, and the book field each one sets. */
const ALL = [
  { name: 'authors', label: 'edit.field.authors' },
  { name: 'seriesName', label: 'edit.field.series' },
  { name: 'seriesIndexStart', field: 'seriesIndex', label: 'batch.seriesStart', input: { inputmode: 'decimal', maxlength: 16 } },
  { name: 'language', label: 'edit.field.language', input: { autocomplete: 'off' } },
  { name: 'publisher', label: 'edit.field.publisher', input: { maxlength: 1000 } },
  { name: 'tags', label: 'edit.field.tags', wide: true },
];

/** The About as its field shows it: the text typed, or the description's text (its HTML stays while it is not changed). */
const aboutText = (draft) => (draft.aboutText !== undefined ? draft.aboutText : displayDescription(draft.description));

/** What is saved of a book's fields. */
function metadataOfDraft(draft, book) {
  const typed = draft.aboutText !== undefined && draft.aboutText !== displayDescription(draft.description);
  const { aboutText: _, ...rest } = draft;
  return metadataFrom({ ...rest, description: typed ? draft.aboutText : draft.description }, book);
}

const sameMetadata = (a, b) => JSON.stringify(a) === JSON.stringify(b);

/** A field's value as compared: the About as its text. */
const shownValue = (draft, name) => (name === 'description' ? aboutText(draft) : draft[name]);

/** One book's fields, each marked when the AI set it, until it is changed by hand. */
function BookFields({ prefix, draft, marks, error, disabled, onChange }) {
  const errorField = fieldOf(error);
  return html`
    <div class="edit-book-grid">
      ${FIELDS.map((field) => {
        const id = `${prefix}-${field.name}`;
        const marked = marks.has(field.name);
        const value = shownValue(draft, field.name);
        const input = (event) => onChange(field.name, event.currentTarget.value);
        return html`
          <div key=${field.name} class=${`edit-field ${field.wide ? 'full' : ''} ${marked ? 'ai-filled' : ''}`}>
            <${MetaRow} id=${id} icon=${field.icon} label=${t(field.label)} editing=${true}
              error=${errorField === field.name || (field.name === 'title' && errorField === 'title') ? errorText(error) : null}>
              ${field.area
                ? html`<textarea id=${id} rows="5" value=${value} disabled=${disabled} onInput=${input}></textarea>`
                : html`<input id=${id} ...${field.input} value=${value} disabled=${disabled} onInput=${input}
                    list=${field.name === 'language' ? `${prefix}-languages` : undefined} />`}
              ${marked && html`<span class="ai-mark" title=${t('edit.aiFilled')}><span class="icon icon-auto-awesome" aria-hidden="true"></span></span>`}
            <//>
          </div>`;
      })}
      <${LanguageList} id=${`${prefix}-languages`} />
    </div>`;
}

/** A book among several: its cover, title and line, how many fields the AI set; open, its fields. */
function BookCard({ book, draft, marks, error, open, disabled, onOpen, onChange }) {
  const authors = splitList(draft.authors);
  const series = seriesLabel({ seriesName: draft.seriesName, seriesIndex: draft.seriesIndex === '' ? null : draft.seriesIndex });
  return html`
    <li id=${`edit-book-${book.id}`} class=${`edit-book ${open ? 'open' : ''} ${error ? 'invalid' : ''}`}>
      <button type="button" class="edit-book-head" aria-expanded=${open} onClick=${onOpen}>
        <${BookThumb} book=${book} />
        <span class="edit-book-text">
          <span class="edit-book-title">${draft.title.trim() || book.title}</span>
          <span class="edit-book-line">${[authorsLabel(authors), series].filter(Boolean).join(' · ')}</span>
        </span>
        ${marks.size > 0 && html`
          <span class="edit-book-ai"><span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('edit.aiFields', { count: marks.size })}</span>`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${error && !open && html`<p class="hint error-text edit-book-error">${errorText(error)}</p>`}
      ${open && html`
        <div class="edit-book-body">
          <${BookFields} prefix=${`edit-${book.id}`} draft=${draft} marks=${marks} error=${error} disabled=${disabled} onChange=${onChange} />
        </div>`}
    </li>`;
}

/** A card that folds: its title and, folded, a line of what it holds. */
function Card({ icon, title, summary, open, onToggle, className = '', children }) {
  return html`
    <section class=${`cover-style edit-card ${className}`}>
      <button type="button" class="cover-style-toggle" aria-expanded=${open} onClick=${onToggle}>
        <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
        <span class="cover-style-title">${title}</span>
        ${!open && summary && html`<span class="cover-style-summary">${summary}</span>`}
        <span class=${`icon ${open ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
      </button>
      ${open && html`<div class="edit-card-body">${children}</div>`}
    </section>`;
}

// Measures the example in the notes' font, to know if it fits on the field's one line.
let ruler = null;
const textWidth = (text, style) => {
  ruler = ruler || document.createElement('canvas').getContext('2d');
  ruler.font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
  return ruler.measureText(text).width;
};

/**
 * The person's notes for the AI on one line with its buttons (children),
 * the field as high as them: it grows with what is written, up to a few
 * lines. On a phone the field and each button take a line of their own
 * (CSS). The example shows where it fits on the field's line; where not,
 * only the field's name.
 */
function FillLine({ id, value, onChange, disabled, children }) {
  const box = useRef(null);
  const example = t('ai.metadataNotesPlaceholder');
  const [short, setShort] = useState(false);
  const fit = () => {
    const area = box.current;
    if (!area) return;
    const style = getComputedStyle(area);
    setShort(textWidth(example, style) > area.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight));
    area.style.height = 'auto';
    // The borders on top of what is written, as the box's height counts them.
    area.style.height = `${Math.min(area.scrollHeight + area.offsetHeight - area.clientHeight, 160)}px`;
  };
  useLayoutEffect(fit, [value, short]);
  useEffect(() => {
    if (!box.current || typeof ResizeObserver === 'undefined') return undefined;
    let width = box.current.clientWidth;
    const watch = new ResizeObserver(() => {
      if (!box.current || box.current.clientWidth === width) return;
      width = box.current.clientWidth;
      fit();
    });
    watch.observe(box.current);
    return () => watch.disconnect();
  }, []);
  return html`
    <div class="fill-line">
      <textarea id=${id} ref=${box} class="fill-notes" rows="1" maxlength="1000" aria-label=${t('ai.notesLabel')}
        placeholder=${short ? t('ai.notesLabel') : example} value=${value} disabled=${disabled}
        onInput=${(event) => onChange(event.currentTarget.value)}></textarea>
      ${children}
    </div>`;
}

// What the empty fields set on every book say: the longer one where it fits the narrowest field (a phone's may not),
// the same in all.
const ALL_HINTS = ['edit.forAllHint', 'edit.forAllHintShort'];

/** The fields set on every book at once (Edit with several books). */
function AllFields({ all, disabled, onChange }) {
  const box = useRef(null);
  const [hint, setHint] = useState(0);
  const fit = () => {
    const fields = box.current ? [...box.current.querySelectorAll('input')] : [];
    if (fields.length === 0) return;
    const style = getComputedStyle(fields[0]);
    // offsetWidth, as an input's clientWidth leaves out its padding in some browsers and not in others.
    const edges = ['borderLeftWidth', 'borderRightWidth', 'paddingLeft', 'paddingRight'].reduce((sum, side) => sum + parseFloat(style[side]), 0);
    const room = Math.min(...fields.map((field) => field.offsetWidth)) - edges;
    const index = ALL_HINTS.findIndex((key) => textWidth(t(key), style) <= room - 2);
    setHint(index < 0 ? ALL_HINTS.length - 1 : index);
  };
  useLayoutEffect(fit, []);
  useEffect(() => {
    if (!box.current || typeof ResizeObserver === 'undefined') return undefined;
    let width = box.current.clientWidth;
    const watch = new ResizeObserver(() => {
      if (!box.current || box.current.clientWidth === width) return;
      width = box.current.clientWidth;
      fit();
    });
    watch.observe(box.current);
    return () => watch.disconnect();
  }, []);
  return html`
    <div class="edit-all" ref=${box}>
      ${ALL.map((spec) => html`
        <div key=${spec.name} class=${`field ${spec.wide ? 'wide' : ''}`}>
          <label for=${`edit-all-${spec.name}`}>${t(spec.label, { count: 1 })}</label>
          <input id=${`edit-all-${spec.name}`} ...${spec.input || {}} value=${all[spec.name]} placeholder=${t(ALL_HINTS[hint])}
            list=${spec.name === 'language' ? 'edit-all-languages' : undefined} disabled=${disabled}
            onInput=${(event) => onChange(spec, event.currentTarget.value)} />
        </div>`)}
      <${LanguageList} id="edit-all-languages" />
    </div>`;
}

/**
 * The Data screen's AI: the books filled in on the server, one request per
 * book (the first of each series before the others, which follow it), from
 * the fields as they are now; what comes back goes into the fields (Edit
 * dialog's effect), and the conversation changes it further.
 */
function useDataAi({ shared, ordered, draftsNow, notes, setNotes, styles, setDraft }) {
  const { view, act, restart, loading } = shared;
  const [error, setError] = useState(null);
  const [sendError, setSendError] = useState(null);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  const chat = view ? view.chat : null;
  const running = view && view.busy && typeof view.busy === 'object' ? view.busy : null;
  const asking = Boolean(view && view.busy === 'chat');
  const working = Boolean(running || asking || loading);

  async function generate(ids, asked = {}) {
    const chosen = ordered.filter((book) => ids.includes(book.id));
    const oneSet = new Set(ordered.map(setKey)).size === 1;
    const styleFor = (book) => styles.picked.filter((reference) => oneSet || sharesSet(reference, book)).map((reference) => reference.id);
    setError(null);
    try {
      await act('generate', {
        prompt: t('ai.metadataDefaultPrompt'), notes, ...asked, order: fillOrder(chosen).map((book) => book.id),
        sets: Object.fromEntries(chosen.map((book) => [book.id, setKey(book)])),
        references: Object.fromEntries(chosen.map((book) => [book.id, styleFor(book)])), picked: styles.picked.map((reference) => reference.id),
        drafts: draftsNow(),
      });
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  async function ask(text) {
    // Before the books are filled in: what is written is what they are filled in with.
    if (!chat) {
      setDraft('');
      setNotes(text);
      await generate(ordered.map((book) => book.id), { notes: text });
      return;
    }
    setDraft('');
    setSendError(null);
    try {
      await act('ask', { text, prompt: t('ai.metadataDefaultPrompt'), drafts: draftsNow() });
    } catch (failure) {
      if (!alive.current) return;
      setDraft(text);
      setSendError(failure);
    }
  }

  // A message the AI could not answer goes back to the box.
  const returned = view ? view.returned : null;
  const putBack = useRef(null);
  useEffect(() => {
    if (!returned || putBack.current === returned.key) return;
    putBack.current = returned.key;
    setDraft((now) => now || returned.text);
  }, [returned && returned.key]);

  const reset = () => {
    restart();
    setError(null);
    setSendError(null);
  };
  return { view, chat, running, asking, working, error: error || (view ? asError(view.error) : null), sendError, generate, ask, reset, act };
}

// The covers of a book's history shown beside the one it has, newest first; the rest are on its history's page.
const OWN_COVERS = 9;

/**
 * Without the AI, a book's own covers to choose from: the one it has, then
 * the newest of its history (each with where it came from and its day),
 * and what is done by hand: an image sent (pasted, dropped or picked, it
 * joins them chosen), the whole history, the cover chosen used.
 */
function OwnCovers({ book, draft, cover, current, busy, fresh, onUpload, onHistory, onUsed }) {
  const [list, setList] = useState(null);
  const [finding, setFinding] = useState(false);
  const [picked, setPicked] = useState(null);
  const [using, setUsing] = useState(false);
  const [error, setError] = useState(null);
  useEffect(() => {
    let alive = true;
    api('covers', undefined, { book: book.id })
      .then((result) => { if (alive) setList(result.covers.filter((one) => one.bookId === book.id)); }, (failure) => { if (alive) setError(failure); });
    return () => { alive = false; };
  }, [book.id, cover, fresh && fresh.key]);
  // An image just pasted, dropped or picked comes first after the cover, chosen.
  useEffect(() => {
    if (fresh) setPicked(fresh.id);
  }, [fresh && fresh.key]);
  const others = (list || []).filter((one) => !one.current).slice(0, OWN_COVERS);
  async function use() {
    setUsing(true);
    setError(null);
    try {
      const result = await api('covers/use', { id: picked });
      setPicked(null);
      onUsed(result.book);
    } catch (failure) {
      setError(failure);
    }
    setUsing(false);
  }
  const tile = (key, image, label, selected, onSelect) => html`
    <div key=${key} class="cover-option-item">
      <button type="button" class=${`cover-option ${selected ? 'selected' : ''}`} aria-pressed=${onSelect ? selected : undefined}
        disabled=${!onSelect || using} onClick=${onSelect}>
        <span class="cover-option-frame own">${image}</span>
        <span class="cover-option-label">${label}</span>
      </button>
    </div>`;
  return html`
    <div class="cover-strip-box"><div class="cover-strip own-covers">
      ${tile('current', current, html`<strong>${t('ai.currentCover')}</strong>`, picked === null, null)}
      ${others.map((one) => tile(one.id, html`<img src=${apiUrl('covers/image', { id: one.id })} alt="" loading="lazy" decoding="async" />`,
        `${t(`covers.short.${one.source}`)} · ${shortDate(one.createdAt)}`, picked === one.id, () => setPicked(picked === one.id ? null : one.id)))}
    </div></div>
    ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
    <div class="actions end own-covers-actions">
      <button type="button" class="button quiet lookup-start" aria-label=${t('ai.findTitle')} disabled=${busy || using} onClick=${() => setFinding(true)}>
        <span class="icon icon-image-search" aria-hidden="true"></span><span class="label-long" aria-hidden="true">${t('ai.findTitle')}</span>
      </button>
      <button type="button" class="button" disabled=${busy || using} onClick=${onUpload}>
        <span class="icon icon-upload" aria-hidden="true"></span>
        <span class="label-long">${t('edit.coverUpload')}</span><span class="label-short">${t('edit.coverUploadShort')}</span>
      </button>
      <button type="button" class="button" onClick=${onHistory}>
        <span class="icon icon-restore" aria-hidden="true"></span>
        <span class="label-long">${t('book.coverHistory')}</span><span class="label-short">${t('edit.coverHistoryShort')}</span>
      </button>
      <button type="button" class="button primary" disabled=${!picked || using || busy} onClick=${use}>
        ${using ? t('status.saving') : t('ai.useCover')}
      </button>
    </div>
    ${finding && html`
      <${FindCoversDialog} bookId=${book.id} draft=${draft} onClose=${() => setFinding(false)}
        onUsed=${(used) => { setFinding(false); onUsed(used); }} />`}`;
}

/** The phone's three tabs: the data, the covers and the conversation, with how many answers came since it was seen. */
function EditTabs({ value, onChange, unread, chat }) {
  const tab = (key, label, count = 0) => html`
    <button type="button" role="tab" aria-selected=${value === key} autofocus=${value === key} class=${value === key ? 'on' : ''} onClick=${() => onChange(key)}>
      ${label}${count > 0 && html`<span class="chat-tabs-count">${count}</span>`}
    </button>`;
  return html`
    <div class=${`chat-tabs ${chat ? 'three' : ''}`} role="tablist">
      ${tab('data', t('edit.tabData'))}
      ${tab('covers', t('edit.tabCovers'))}
      ${chat && tab('chat', t('ai.chatTitle'), value === 'chat' ? 0 : unread)}
    </div>`;
}

/**
 * What the data and the covers screens tell the conversation (hub.parts),
 * and the parts of the dialog drawn again each time either changes
 * (hub.notify): the screens tell it after they are drawn, so what reads it
 * while Edit is drawn would see it as it was a moment before.
 */
const newHub = () => {
  const listeners = new Set();
  return { parts: {}, listeners, notify: () => listeners.forEach((listener) => listener()) };
};

/** Draws the component again whenever a part of the conversation changes. */
function useHub(hub) {
  const [, setTick] = useState(0);
  useLayoutEffect(() => {
    const listener = () => setTick((tick) => tick + 1);
    hub.listeners.add(listener);
    return () => hub.listeners.delete(listener);
  }, []);
}

/**
 * New conversation, once there is something in this one: it waits for the
 * AI to finish in both parts (and for the fields being saved, busy).
 */
function EditNewChat({ hub, kept, busy, onClick }) {
  useHub(hub);
  const { data, covers } = hub.parts;
  if (!(data?.started || covers?.started || kept)) return null;
  return html`<${NewChatButton} disabled=${busy || Boolean(data?.working || covers?.working)} onClick=${onClick} />`;
}

/**
 * The one conversation: the messages of the data and of the covers in the
 * order they came, and the box, which writes to the screen in sight. Drawn
 * when either part changes (hub.notify), apart from the screens.
 */
function SharedChat({ hub, part, beside, draft, setDraft, head, onClose, onStop }) {
  useHub(hub);
  const data = hub.parts.data;
  const covers = hub.parts.covers;
  // The cover controls register after the books load. Never offer the
  // metadata composer in their place, even for a single frame.
  const active = hub.parts[part];
  if (!active) return null;
  const messages = [data, covers].filter(Boolean).flatMap((one) => one.messages.map((message) => ({ ...message, key: `${one === data ? 'd' : 'c'}-${message.key}` })))
    .sort((a, b) => (a.at || 0) - (b.at || 0));
  return html`
    <${AiChat} beside=${beside} head=${head} empty=${t('edit.chatEmpty')} messages=${messages} sending=${active.sending}
      canSend=${active.canSend} placeholder=${active.placeholder} error=${active.error} draft=${draft} onDraft=${setDraft}
      onSend=${active.onSend} onClose=${onClose} pasted=${part === 'covers' ? active.pasted : null} open=${true}
      busy=${Boolean(data?.busy || covers?.busy)} onStop=${onStop} />`;
}

/**
 * Edit, on one book or several (the library's choice, or a book's page).
 * onSaved(count) once the fields are saved; onChanged(book) when a cover
 * changed; onClose(changed) whether anything was saved or not; onLeave(href)
 * goes to another screen (a cover's history). startAdding: on one book,
 * it opens with the panel for a new cover (a link from the MCP connector).
 */
export function EditDialog({ books, aiReady, coversReady = aiReady, reopened = null, startAdding = false, onSaved, onChanged = () => {}, onClose, onLeave }) {
  const ordered = useMemo(() => inSets(books), []);
  const ids = useMemo(() => ordered.map((book) => book.id), [ordered]);
  const one = ordered.length === 1;
  const aiCovers = aiReady && coversReady;
  const [chosenTab, setTab] = useState(null);
  const [chosenMain, setMain] = useState(null);
  const beside = useChatBeside();
  // Each book as saved, and as its fields are now.
  const [details, setDetails] = useState(() => new Map());
  const [bases, setBases] = useState(() => new Map());
  const [drafts, setDrafts] = useState(() => new Map());
  const [loadError, setLoadError] = useState(null);
  // The fields the AI set on each book, until changed by hand.
  const [marks, setMarks] = useState(() => new Map());
  // One book opens with its fields shown; several open with every book closed.
  const [open, setOpen] = useState(() => new Set(one ? ids : []));
  const [all, setAll] = useState(() => Object.fromEntries(ALL.map((field) => [field.name, ''])));
  const allBefore = useRef({});
  const [cards, setCards] = useState({ all: false });
  const [saving, setSaving] = useState(null);
  const [errors, setErrors] = useState(() => new Map());
  const [saveError, setSaveError] = useState(null);
  const [covers, setCovers] = useState(() => new Map(ordered.map((book) => [book.id, book.cover])));
  const [zoomedBook, setZoomedBook] = useState(null);
  const [coverBusy, setCoverBusy] = useState(null);
  const [coverError, setCoverError] = useState(null);
  // The book whose cover panel is open (paste, drop or pick an image), and the images sent for one book this time.
  const [adding, setAdding] = useState(null);
  const [added, setAdded] = useState([]);
  const [justAdded, setJustAdded] = useState(null);
  const anchor = useRef(null);
  const [leaving, setLeaving] = useState(null);
  // One book's details looked up in the open catalogues (Open Library, Google Books), as on its page before.
  const [lookup, setLookup] = useState(false);
  const [notes, setNotes] = useState('');
  const [message, setMessage] = useState('');
  const [unread, setUnread] = useState(0);
  const changed = useRef(0);
  const hub = useMemo(newHub, []);
  const named = ordered.find((book) => book.seriesName) || ordered[0];
  const styles = useLibraryPicks('books', ids, named?.seriesName, named?.authors || [], { kept: false });

  // The books' details, every field, for the fields.
  useEffect(() => {
    let alive = true;
    Promise.all(ordered.map((book) => loadDetails(book.id))).then((loaded) => {
      if (!alive) return;
      setDetails(new Map(loaded.map((book) => [book.id, book])));
      setBases(new Map(loaded.map((book) => [book.id, draftFrom(book)])));
      setDrafts((now) => new Map(loaded.map((book) => [book.id, now.get(book.id) || draftFrom(book)])));
    }, (failure) => {
      if (alive) setLoadError(failure);
    });
    return () => { alive = false; };
  }, []);
  const ready = details.size === ordered.length;

  // The conversation, kept on the server: its data part and its covers part.
  const shared = useConversation('edit', ids, { id: reopened?.id, off: !aiReady });
  // Live work can open immediately. A finished row may still have the
  // previous round's summary, so confirm it before showing either form.
  // Take the first answer only: polling must never change the chosen tab.
  const initial = useRef(startAdding ? 'covers' : reopened ? progressPart(reopened.progress) : 'data');
  if (!initial.current && !shared.loading) initial.current = editPart(shared.conversation) || editPart(reopened) || 'data';
  const main = chosenMain || initial.current;
  const tab = chosenTab || main;
  const dataPart = conversationPart(shared, 'data');
  const coversPart = conversationPart(shared, 'covers');
  const draftsNow = () => Object.fromEntries(ordered.filter((book) => drafts.has(book.id))
    .map((book) => [book.id, metadataOfDraft(drafts.get(book.id), details.get(book.id))]));
  const ai = useDataAi({ shared: dataPart, ordered, draftsNow, notes, setNotes, styles, setDraft: setMessage });

  // What the AI brings goes into the fields: the first time a book comes, every field it changes; then only what
  // it changes from what it brought before, so what was typed by hand since stays. Edit closed while the AI works,
  // or before its fields were saved, keeps them in the conversation: opened again, by name or on the same books,
  // they come back into the fields; only what was saved stays out.
  const seen = useRef(null);
  const results = ai.view ? ai.view.results : null;
  useEffect(() => {
    if (!ready || shared.loading) return;
    const now = results ? Object.entries(results).filter(([, result]) => result.preview) : [];
    if (seen.current === null) {
      seen.current = new Map();
      const applied = new Set(ai.view ? ai.view.applied || [] : []);
      for (const [id, result] of now) {
        if (applied.has(id)) seen.current.set(id, result.preview);
      }
    }
    const fresh = now.filter(([id, result]) => drafts.has(id)
      && JSON.stringify(seen.current.get(id)) !== JSON.stringify(result.preview));
    if (!fresh.length) return;
    const nextDrafts = new Map(drafts);
    const nextMarks = new Map(marks);
    for (const [id, result] of fresh) {
      const before = seen.current.get(id);
      seen.current.set(id, result.preview);
      const draft = drafts.get(id);
      const brought = applyPreview(draft, result.preview);
      const earlier = before ? applyPreview(draft, before) : null;
      const next = { ...draft };
      const set = new Set(nextMarks.get(id) || []);
      for (const name of NAMES) {
        const value = brought[name];
        const differs = earlier ? earlier[name] !== value : shownValue(draft, name) !== (name === 'description' ? displayDescription(value) : value);
        if (!differs) continue;
        next[name] = value;
        if (name === 'description') delete next.aboutText;
        const base = bases.get(id);
        if (base && shownValue(base, name) !== shownValue(next, name)) set.add(name);
        else set.delete(name);
      }
      nextDrafts.set(id, next);
      nextMarks.set(id, set);
    }
    setDrafts(nextDrafts);
    setMarks(nextMarks);
    // The books the AI changed open, so the fields it set are in sight.
    setOpen((current) => new Set([...current, ...fresh.map(([id]) => id)]));
  }, [results, ready, shared.loading]);

  /** A field typed by hand: it is the person's now, not the AI's. */
  function change(id, name, value) {
    setDrafts((current) => {
      const next = new Map(current);
      const draft = { ...current.get(id) };
      if (name === 'description') draft.aboutText = value;
      else draft[name] = value;
      next.set(id, draft);
      return next;
    });
    setMarks((current) => {
      if (!current.get(id)?.has(name)) return current;
      const next = new Map(current);
      const set = new Set(current.get(id));
      set.delete(name);
      next.set(id, set);
      return next;
    });
  }

  /** What the catalogues found, in the fields ticked: those fields are the person's choice now, not the AI's. */
  /** A book's fields with what the catalogues found in the fields chosen. */
  function lookedUp(id, metadata, chosen) {
    const draft = drafts.get(id);
    const next = applyLookup(draft, metadata, chosen);
    if (next.description !== draft.description) delete next.aboutText;
    return next;
  }

  function found(id, metadata, chosen) {
    const draft = drafts.get(id);
    const next = lookedUp(id, metadata, chosen);
    const touched = NAMES.filter((name) => shownValue(next, name) !== shownValue(draft, name));
    setDrafts((current) => new Map(current).set(id, next));
    setMarks((current) => new Map(current).set(id, new Set([...(current.get(id) || [])].filter((name) => !touched.includes(name)))));
  }

  /**
   * A field set on every book: each book takes what is typed (numbers count
   * up from the first, in the series' order); emptied, each book has its own
   * value again.
   */
  function changeAll(spec, value) {
    const field = spec.field || spec.name;
    setAll((current) => ({ ...current, [spec.name]: value }));
    if (value.trim() && !allBefore.current[spec.name]) {
      allBefore.current[spec.name] = new Map(ordered.map((book) => [book.id, drafts.get(book.id)?.[field] ?? '']));
    }
    const before = allBefore.current[spec.name];
    const start = Number(value.trim().replace(',', '.'));
    setDrafts((current) => {
      const next = new Map(current);
      ordered.forEach((book, index) => {
        if (!next.has(book.id)) return;
        const typed = !value.trim() ? (before ? before.get(book.id) : next.get(book.id)[field])
          : spec.name === 'seriesIndexStart' ? (Number.isFinite(start) ? String(start + index) : value.trim()) : value;
        next.set(book.id, { ...next.get(book.id), [field]: typed });
      });
      return next;
    });
    if (!value.trim()) delete allBefore.current[spec.name];
    setMarks((current) => new Map([...current].map(([id, set]) => [id, new Set([...set].filter((name) => name !== field))])));
  }

  // Changed by hand (typed, set on every book or found in the catalogues) and not saved. What the AI brought is not
  // asked about: it stays in the conversation, and comes back with it.
  const byHand = ready && ordered.some((book) => {
    const fromAi = marks.get(book.id) || new Set();
    return NAMES.some((name) => !fromAi.has(name) && shownValue(drafts.get(book.id), name) !== shownValue(bases.get(book.id), name));
  });
  const toSave = ready ? ordered.filter((book) => !sameMetadata(metadataOfDraft(drafts.get(book.id), details.get(book.id)),
    metadataOfDraft(bases.get(book.id), details.get(book.id)))) : [];

  /** Saves every book whose fields changed; what the AI set and was saved is kept as applied in the conversation. */
  async function save() {
    const done = [];
    const failed = new Map();
    setSaveError(null);
    for (let index = 0; index < toSave.length; index += 1) {
      const book = toSave[index];
      setSaving({ done: index, total: toSave.length });
      try {
        const result = await api('books/update', { id: book.id, metadata: metadataOfDraft(drafts.get(book.id), details.get(book.id)) });
        rememberDetails(result.book);
        done.push(book.id);
        setDetails((current) => new Map(current).set(book.id, result.book));
        setBases((current) => new Map(current).set(book.id, draftFrom(result.book)));
        setDrafts((current) => new Map(current).set(book.id, draftFrom(result.book)));
        setMarks((current) => new Map(current).set(book.id, new Set()));
      } catch (failure) {
        failed.set(book.id, failure);
      }
    }
    if (aiReady && ai.view && done.some((id) => ai.view.results[id]?.preview)) {
      await ai.act('applied', { books: done }).catch(() => {});
    }
    setSaving(null);
    changed.current += done.length;
    setErrors(failed);
    if (failed.size) {
      setOpen((current) => new Set([...current, ...failed.keys()]));
      setTab('data');
      setMain('data');
      return false;
    }
    return true;
  }

  /** A book's cover, changed by hand from a file. */
  async function replaceCover(id, file) {
    setCoverBusy(id);
    setCoverError(null);
    try {
      const result = await apiBinary('books/cover', { id }, await coverForUpload(file));
      coverChanged(result.book);
    } catch (failure) {
      setCoverError(failure);
    }
    setCoverBusy(null);
  }

  /**
   * An image pasted, dropped or picked for a book. With one book it joins
   * its covers (its history), chosen, to be used with Use cover; with
   * several, where each shows only the cover it has, it is the book's cover.
   */
  async function addCover(id, file) {
    if (!one) {
      await replaceCover(id, file);
      return;
    }
    showTab('covers');
    setCoverBusy(id);
    setCoverError(null);
    try {
      const { cover } = await apiBinary('covers/add', { book: id }, await coverForUpload(file));
      setAdded((now) => [cover, ...now]);
      setJustAdded({ id: cover.id, key: `${cover.id}-${Date.now()}` });
    } catch (failure) {
      setCoverError(failure);
    }
    setCoverBusy(null);
  }

  // Opened for a new cover: the panel opens once Edit is open, so that it is on top of it.
  useEffect(() => {
    if (startAdding && one) setAdding(ordered[0].id);
  }, []);

  // Ctrl+V of an image anywhere in Edit on one book (outside its fields) and an image dropped on it: one of its covers.
  // With several books, an image dropped on a book's cover is its cover; pasting is in each book's panel only.
  usePastedCover(anchor, one && !adding, (file) => addCover(ordered[0].id, file));
  const dropping = useDroppedCover(anchor, !adding, (file, event) => {
    if (one) addCover(ordered[0].id, file);
    else {
      const tile = event.target.closest && event.target.closest('[data-cover-book]');
      if (tile) addCover(tile.dataset.coverBook, file);
    }
  });
  const [dropOn, setDropOn] = useState(null);
  useEffect(() => {
    if (!dropping) setDropOn(null);
  }, [dropping]);

  function coverChanged(book) {
    rememberDetails(book);
    changed.current += 1;
    setCovers((current) => new Map(current).set(book.id, book.cover));
    onChanged(book);
  }

  // Closing, while the AI works too, only puts Edit away: the work goes on in Conversations.
  const close = () => {
    if (saving) return;
    if (byHand) {
      setLeaving({ close: true });
      return;
    }
    onClose(changed.current);
  };
  /** A cover's history, a screen of its own: changes typed and not saved are asked about first. */
  const history = (id) => {
    const href = `#/covers/${encodeURIComponent(id)}`;
    if (byHand) setLeaving({ href });
    else onLeave(href);
  };
  const leave = (target) => (target.href ? onLeave(target.href) : onClose(changed.current));

  const showTab = (key) => {
    setTab(key);
    if (key !== 'chat') setMain(key);
    else setUnread(0);
  };
  /** A book the conversation names, open among the fields and in sight. */
  const showBook = (id) => {
    setOpen((current) => new Set([...current, id]));
    showTab('data');
    setTimeout(() => document.getElementById(`edit-book-${id}`)?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 60);
  };

  // The conversation's data messages: each round filled in, each answer with the books it changed.
  const titleOf = (id) => drafts.get(id)?.title || ordered.find((book) => book.id === id)?.title || '';
  const changesOf = (entry) => entry.books.map((item) => ({ id: item.id, fields: changedFields(entry.before[item.id] || item.preview, item.preview) }))
    .filter((one) => one.fields.length > 0);
  let rounds = 0;
  const dataMessages = (ai.chat ? ai.chat.log : []).map((entry) => {
    if (entry.kind === 'user') return { who: 'me', key: entry.key, at: entry.at, content: entry.text };
    if (entry.kind === 'previews') {
      rounds += 1;
      return { who: 'ai', key: entry.key, at: entry.at, search: entry.search,
        content: html`<p>${t(rounds > 1 ? 'aiBatch.chatAgain' : 'edit.chatFilled', { count: entry.books.length })}</p>` };
    }
    const changes = changesOf(entry);
    return { who: 'ai', key: entry.key, at: entry.at, search: entry.search, content: [
      entry.text && html`<p>${entry.text}</p>`,
      changes.length > 0 && !one && html`
        <ul class="chat-books">
          ${changes.map((item) => html`
            <li key=${item.id}>
              <button type="button" class="chat-book" onClick=${() => showBook(item.id)}>
                <strong>${titleOf(item.id)}</strong>
                <span>${item.fields.map((field) => t(field === 'description' ? 'edit.aboutLabel' : `edit.field.${field}`)).join(', ')}</span>
              </button>
            </li>`)}
        </ul>`] };
  });
  useEffect(() => {
    if (!aiReady) return;
    hub.parts.data = {
      messages: dataMessages, sending: ai.asking, canSend: ready && !saving && (ai.chat !== null || !ai.working),
      placeholder: t('ai.chatMetaPlaceholder'), error: ai.sendError || asError(ai.view && ai.view.chatError), onSend: ai.ask,
      busy: Boolean(ai.running || ai.asking), started: ai.chat !== null || Boolean(results && Object.keys(results).length), working: ai.working,
      reset: () => { ai.reset(); seen.current = new Map(); },
    };
    hub.notify();
  });

  // Answers that came while the conversation was out of sight, on its tab.
  const said = useRef(null);
  const answers = [ai.chat, coversPart.view?.chat].reduce((count, chat) => count + (chat ? chat.log.filter((entry) => entry.kind !== 'user').length : 0), 0);
  useEffect(() => {
    if (shared.loading) return;
    if (said.current !== null && answers > said.current && !beside && tab !== 'chat') setUnread((now) => now + answers - said.current);
    said.current = answers;
  }, [answers, shared.loading]);

  const working = Boolean(saving);
  const metadataOf = (id) => (drafts.has(id) ? metadataOfDraft(drafts.get(id), details.get(id)) : ordered.find((book) => book.id === id));
  const coversEmbed = {
    conversation: coversPart, hub, draft: message, setDraft: setMessage, hidden: main !== 'covers' || tab === 'chat',
    metadataOf, onUsed: coverChanged, added, fresh: justAdded,
    usedAdded: (id) => setAdded((now) => now.filter((cover) => cover.id !== id)),
  };
  const startOver = () => {
    hub.parts.data?.reset();
    hub.parts.covers?.reset();
    setUnread(0);
    said.current = null;
  };
  const fresh = aiReady && html`<${EditNewChat} hub=${hub} kept=${Boolean(shared.conversation)} busy=${working} onClick=${startOver} />`;
  const conversation = aiReady && html`
    <${SharedChat} hub=${hub} part=${aiCovers ? main : 'data'} beside=${beside} draft=${message} setDraft=${setMessage} head=${fresh}
      onClose=${close} onStop=${() => shared.act('stop').catch(() => {})} />`;

  // The books whose fields have what the AI brought.
  const filled = results ? Object.entries(results).filter(([, result]) => result.preview).length : 0;
  const missing = results ? ordered.filter((book) => results[book.id] && !results[book.id].preview).map((book) => book.id) : [];
  // The library's books to keep the style of, small, then the notes and the button on one line, without a card
  // around them: the button says what it does.
  const fill = aiReady && html`
    <section class="fill-ai">
      <${StylePicks} picks=${styles} disabled=${ai.working || working} compact />
      <${FillLine} id="edit-ai-notes" value=${notes} onChange=${setNotes} disabled=${ai.working || working}>
        ${!ai.working && missing.length > 0 && html`
          <button type="button" class="button" disabled=${working} onClick=${() => ai.generate(missing)}>${t('aiBatch.retryMissing')}</button>`}
        <button type="button" class="button" disabled=${ai.working || working || !ready} onClick=${() => ai.generate(ids)}>
          <span class="icon icon-auto-awesome" aria-hidden="true"></span>${ai.running ? t('ai.generating') : filled ? t('edit.fillAgain') : t('edit.fillWithAi')}
        </button>
      <//>
      ${ai.running && html`<${AiWorking} label=${t('aiBatch.progress', { done: ai.running.done, total: ai.running.total })} />`}
      ${ai.error && html`<${AiError} error=${ai.error} />`}
    </section>`;
  const forAll = !one && html`
    <${Card} icon="select-all" className="all-card" title=${t('edit.forAll')} open=${cards.all}
      summary=${ALL.filter((spec) => all[spec.name].trim()).map((spec) => t(spec.label)).join(', ')}
      onToggle=${() => setCards((current) => ({ ...current, all: !current.all }))}>
      <${AllFields} all=${all} disabled=${!ready || working} onChange=${changeAll} />
    <//>`;
  // The books' details from the open catalogues (Open Library, Internet Archive, BnF): without an AI key, first in Data,
  // where Fill in with AI would be; with one, in the buttons' line.
  const canLookup = !working && ready && ordered.some((book) => drafts.get(book.id)?.title.trim());
  const lookupFirst = !aiReady && html`
    <section class="cover-style edit-card lookup-first">
      <button type="button" class="cover-style-toggle" disabled=${!canLookup} onClick=${() => setLookup(true)}>
        <span class="icon icon-search" aria-hidden="true"></span>
        <span class="cover-style-title">${t('lookup.button')}</span>
        <span class="icon icon-chevron-right" aria-hidden="true"></span>
      </button>
    </section>`;
  const dataScreen = html`
    ${loadError && html`<${Notice} tone="danger">${errorText(loadError)}<//>`}
    ${lookupFirst}
    ${fill}
    ${forAll}
    ${!ready && !loadError && html`<${AiWorking} label=${t('status.loading')} />`}
    ${ready && one && html`
      <div class="edit-one">
        <${BookFields} prefix=${`edit-${ordered[0].id}`} draft=${drafts.get(ordered[0].id)} marks=${marks.get(ordered[0].id) || new Set()}
          error=${errors.get(ordered[0].id)} disabled=${working} onChange=${(name, value) => change(ordered[0].id, name, value)} />
        ${errors.get(ordered[0].id) && !fieldOf(errors.get(ordered[0].id)) && html`<${Notice} tone="danger">${errorText(errors.get(ordered[0].id))}<//>`}
      </div>`}
    ${ready && !one && html`
      <h3 class="lookup-label">${t('edit.eachBook')}</h3>
      <ul class="edit-books">
        ${ordered.map((book) => html`
          <${BookCard} key=${book.id} book=${{ ...book, cover: covers.get(book.id) }} draft=${drafts.get(book.id)} marks=${marks.get(book.id) || new Set()}
            error=${errors.get(book.id)} open=${open.has(book.id)} disabled=${working}
            onOpen=${() => setOpen((current) => { const next = new Set(current); if (next.has(book.id)) next.delete(book.id); else next.add(book.id); return next; })}
            onChange=${(name, value) => change(book.id, name, value)} />`)}
      </ul>`}
    ${saving && html`<${AiWorking} label=${t('aiBatch.applying', { done: saving.done, total: saving.total })} />`}
    ${saveError && html`<${Notice} tone="danger">${errorText(saveError)}<//>`}
    <div class="actions end">
      ${aiReady && html`
        <button type="button" class="button quiet lookup-start" disabled=${!canLookup} onClick=${() => setLookup(true)}>
          <span class="icon icon-search" aria-hidden="true"></span>${t('lookup.button')}
        </button>`}
      ${aiReady && html`<${AiDataNotice} compact />`}
      <button type="button" class="button" disabled=${working} onClick=${close}>${t('action.cancel')}</button>
      <button type="button" class="button primary" disabled=${working || !ready || toSave.length === 0}
        onClick=${async () => { const count = toSave.length; if (await save()) onSaved(count); }}>
        <span class="icon icon-check" aria-hidden="true"></span>${saving ? t('status.saving') : one || toSave.length < 2 ? t('action.save') : t('edit.saveBooks', { count: toSave.length })}
      </button>
    </div>`;

  const upload = (id) => setAdding(id);
  const titleOfCover = (book) => drafts.get(book.id)?.title.trim() || book.title;
  const coverActions = (book) => html`
    <button type="button" class="button quiet" aria-label=${t('edit.coverUpload')} disabled=${coverBusy !== null} onClick=${() => upload(book.id)}>
      <span class="icon icon-upload" aria-hidden="true"></span>${coverBusy === book.id ? t('status.saving') : t('edit.coverUploadShort')}
    </button>
    <button type="button" class="button quiet" aria-label=${t('book.coverHistory')} onClick=${() => history(book.id)}>
      <span class="icon icon-restore" aria-hidden="true"></span>${t('edit.coverHistoryShort')}
    </button>`;
  const coverOf = (book) => html`
    <${Cover} title=${titleOfCover(book)} authors=${book.authors} src=${coverUrl(book.id, covers.get(book.id))} toneKey=${book.id} />`;
  const preview = (book) => covers.get(book.id) ? html`
    <button type="button" class="current-cover-zoom" aria-label=${`${t('ai.zoom')} · ${titleOfCover(book)}`} onClick=${() => setZoomedBook(book.id)}>
      ${coverOf(book)}
    </button>` : coverOf(book);
  const zoomItems = zoomedBook && ordered.filter((book) => covers.get(book.id)).map((book) => ({
    id: book.id, label: titleOfCover(book), src: coverUrl(book.id, covers.get(book.id), true),
  }));
  const currentCovers = !one && ordered.map((book) => html`
    <div key=${book.id} class=${`current-cover ${dropOn === book.id ? 'drop-here' : ''}`} data-cover-book=${book.id}
      onDragOver=${() => { if (dropOn !== book.id) setDropOn(book.id); }} onDragLeave=${(event) => {
        if (!event.currentTarget.contains(event.relatedTarget)) setDropOn((now) => (now === book.id ? null : now));
      }}>
      <div class="current-cover-frame">${preview(book)}</div>
      <${CoverActions} title=${titleOfCover(book)}>${coverActions(book)}<//>
    </div>`);
  coversEmbed.current = one ? { cover: preview(ordered[0]), actions: coverActions(ordered[0]) } : currentCovers;
  // The covers can be drawn again from the books' own once one has a cover.
  coversEmbed.anyCover = ordered.some((book) => covers.get(book.id));
  // The covers are drawn by OpenAI, whoever writes their prompts: without its key, the books' own covers only.
  const coversScreen = html`
    ${loadError && html`<${Notice} tone="danger">${errorText(loadError)}<//>`}
    ${aiCovers && !ready && !loadError && html`<${AiWorking} label=${t('status.loading')} />`}
    ${!aiCovers && (one
      ? html`
        <${OwnCovers} book=${ordered[0]} draft=${metadataOf(ordered[0].id)} cover=${covers.get(ordered[0].id)} current=${coverOf(ordered[0])} busy=${coverBusy !== null}
          fresh=${justAdded} onUpload=${() => upload(ordered[0].id)} onHistory=${() => history(ordered[0].id)} onUsed=${coverChanged} />`
      : html`<div class="current-covers">${currentCovers}</div>`)}
    ${coverError && html`<${Notice} tone="danger">${errorText(coverError)}<//>`}`;

  const withChat = aiReady && beside;
  const onChatTab = aiReady && !beside && tab === 'chat';
  const title = one ? t('edit.title') : t('batch.dialogTitle', { count: ordered.length });
  if (!main) return html`
    <${Dialog} title=${title} onClose=${close} dismissable=${false} className="wide edit-dialog">
      <${AiWorking} label=${t('status.loading')} />
    <//>`;
  const switcher = beside
    ? html`
      <div class="edit-tabs">
        <${SourceSwitch} value=${main} onChange=${showTab} autofocus options=${[
          { value: 'data', label: html`<span class="icon icon-short-text" aria-hidden="true"></span>${t('edit.tabData')}` },
          { value: 'covers', label: html`<span class="icon icon-image" aria-hidden="true"></span>${t('edit.tabCovers')}` },
        ]} />
      </div>`
    : html`<${EditTabs} value=${tab} onChange=${showTab} unread=${unread} chat=${aiReady} />`;
  // Without OpenAI's key, the conversation is the data's.
  const coversAi = aiCovers && ready && (one
    ? html`
      <${AiCoverDialog} bookId=${ordered[0].id} draft=${metadataOf(ordered[0].id)} coverSrc=${coverUrl(ordered[0].id, covers.get(ordered[0].id), true)}
        embed=${coversEmbed} onUsed=${coverChanged} onClose=${() => {}} />`
    : html`<${AiSeriesCoversDialog} books=${ordered} embed=${coversEmbed} onDone=${() => {}} onClose=${() => {}} />`);

  return html`
    <${Dialog} title=${title} onClose=${close} dismissable=${false} actions=${withChat ? switcher : beside ? null : fresh || null}
      className=${`wide edit-dialog ai-cover-dialog ai-batch-dialog ${withChat ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat ? conversation : null}>
      <span ref=${anchor} hidden></span>
      ${!withChat && switcher}
      ${onChatTab && conversation}
      ${!onChatTab && main === 'data' && dataScreen}
      ${!onChatTab && main === 'covers' && coversScreen}
      ${coversAi}
      ${zoomItems?.length > 0 && html`
        <${Lightbox} items=${zoomItems} start=${zoomItems.findIndex((item) => item.id === zoomedBook)} onClose=${() => setZoomedBook(null)} />`}
      ${dropping && one && html`<${CoverDropOverlay} />`}
      ${adding && html`
        <${CoverDropPanel} title=${drafts.get(adding)?.title || ordered.find((book) => book.id === adding)?.title}
          onImage=${(file) => addCover(adding, file)} onClose=${() => setAdding(null)} />`}
      ${lookup && one && html`
        <${MetadataLookupDialog} bookId=${ids[0]} draft=${metadataOf(ids[0])} onClose=${() => setLookup(false)}
          onCoverChanged=${coverChanged} onApply=${(metadata, chosen) => found(ids[0], metadata, chosen)} onApplyPreview=${() => {}} />`}
      ${lookup && !one && html`
        <${BatchLookupDialog} books=${ordered.map((book) => ({ ...book, cover: covers.get(book.id) }))} metadataOf=${metadataOf}
          previewOf=${(id, metadata, chosen) => metadataOfDraft(lookedUp(id, metadata, chosen), details.get(id))}
          onApply=${found} onCoverChanged=${coverChanged} onClose=${() => setLookup(false)} />`}
      ${leaving && html`
        <${Dialog} title=${t('book.unsavedTitle')} onClose=${() => setLeaving(null)} className="small">
          <p>${t('edit.unsavedBody')}</p>
          <div class="actions end">
            <button type="button" class="button" disabled=${working} onClick=${() => { const target = leaving; setLeaving(null); leave(target); }}>${t('book.discard')}</button>
            <button type="button" class="button primary" disabled=${working} autofocus
              onClick=${async () => { const target = leaving; if (await save()) { setLeaving(null); leave(target); } else setLeaving(null); }}>
              ${working ? t('status.saving') : t('action.save')}
            </button>
          </div>
        <//>`}
    <//>`;
}

// The cover history: every cover each book has had or could have (the one
// its EPUB came with, the ones sent or found, every one the AI drew or
// improved, used or not), by series and book. "All covers" in the account's
// menu opens it for the whole library (#/covers); "Cover history" on a book,
// for that book (#/covers/<id>). A cover can be looked at, used as the book's
// cover again, saved or deleted; the one a book uses stays.

import { html, useEffect, useMemo, useRef, useState } from '../lib.js';
import { api, apiUrl } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { authorsLabel, formatBytes, formatDateTime, formatSeriesIndex, seriesLabel } from '../format.js';
import { rememberDetails } from '../books.js';
import { ConfirmDialog, Dialog, Notice } from './common.js';
import { BottomBar, TopChrome, useWide } from './chrome.js';
import { ReviewLine } from './ai-covers.js';
import { Lightbox, ZoomButton } from './lightbox.js';

/** The filters over the covers' sources (CoverHistory::SOURCES); covers from before the history show under All only. */
const FILTERS = ['all', 'generated', 'enhanced', 'found', 'uploaded', 'original'];
const ICONS = { generated: 'auto-awesome', enhanced: 'auto-awesome', found: 'search', uploaded: 'upload', original: 'restore', library: 'image' };

const fold = (text) => String(text || '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const shortDateFormats = new Map();

/** A day under a cover: "2 Dec", with the year only when it is not this one. */
export function shortDate(value) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const thisYear = date.getFullYear() === new Date().getFullYear();
  const locale = language();
  const key = `${locale}:${thisYear ? 1 : 0}`;
  let fmt = shortDateFormats.get(key);
  if (!fmt) {
    fmt = new Intl.DateTimeFormat(locale, thisYear ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' });
    shortDateFormats.set(key, fmt);
  }
  return fmt.format(date);
}

const imageUrl = (cover, full = false) => apiUrl('covers/image', { id: cover.id, size: full ? 'full' : undefined });

/** Where the cover came from, in full: the theme of an AI version, the scale of an improvement, the site of a found one. */
function origin(cover) {
  const details = cover.details || {};
  // The theme the AI chose for it; a cover drawn before the themes has its kind of idea.
  const idea = details.theme || (details.version ? t(`ai.version.${details.version}`) : null);
  if (cover.source === 'generated' && idea) return t('covers.originWith', { origin: t('covers.origin.generated'), detail: idea });
  if (cover.source === 'enhanced' && details.scale) return t('covers.originWith', { origin: t('covers.origin.enhanced'), detail: `${formatSeriesIndex(details.scale)}×` });
  if (cover.source === 'found' && details.from) return t('covers.originWith', { origin: t('covers.origin.found'), detail: details.from });
  return t(`covers.origin.${cover.source}`);
}

/** The books by series, in the series' order, and the books of no series after them, by title. */
function groups(books) {
  const series = new Map();
  const alone = [];
  for (const book of books) {
    const name = (book.seriesName || '').trim();
    if (!name) {
      alone.push(book);
      continue;
    }
    const key = fold(name);
    if (!series.has(key)) series.set(key, { name, books: [] });
    series.get(key).books.push(book);
  }
  const byIndex = (a, b) => (a.seriesIndex ?? Infinity) - (b.seriesIndex ?? Infinity) || a.title.localeCompare(b.title);
  const list = [...series.values()].sort((a, b) => a.name.localeCompare(b.name));
  list.forEach((group) => group.books.sort(byIndex));
  if (alone.length) list.push({ name: null, books: alone.sort((a, b) => a.title.localeCompare(b.title)) });
  return list;
}

function Tile({ cover, picked, onPick }) {
  return html`
    <button type="button" class=${`hist ${cover.current ? 'current' : ''} ${picked ? 'picked' : ''}`} aria-pressed=${picked}
      title=${origin(cover)} onClick=${onPick}>
      <span class="hist-frame">
        <img src=${imageUrl(cover)} alt=${origin(cover)} loading="lazy" decoding="async" />
        ${cover.current && html`<span class="hist-badge">${t('covers.inUse')}</span>`}
      </span>
      <span class="hist-source"><span class=${`icon icon-${ICONS[cover.source] || 'image'}`} aria-hidden="true"></span>${t(`covers.short.${cover.source}`)}</span>
      <span class="hist-date">${shortDate(cover.createdAt)}</span>
    </button>`;
}

/** Where the chosen cover came from, when it was made, its size and the AI's review of it. */
function CoverFacts({ cover }) {
  const size = cover.width && cover.height ? `${cover.width} × ${cover.height}` : null;
  return html`
    <dl class="cover-facts">
      <dt>${t('covers.originLabel')}</dt><dd>${origin(cover)}</dd>
      <dt>${t('covers.madeLabel')}</dt><dd>${formatDateTime(cover.createdAt)}</dd>
      <dt>${t('covers.sizeLabel')}</dt><dd>${[size, formatBytes(cover.bytes)].filter(Boolean).join(' · ')}</dd>
      ${cover.details && cover.details.change && html`<dt>${t('covers.changeLabel')}</dt><dd>${cover.details.change}</dd>`}
    </dl>
    ${cover.details && cover.details.review && html`<${ReviewLine} review=${cover.details.review} />`}`;
}

/** Using the chosen cover as the book's cover, saving it and deleting it; the cover in use can't be deleted. */
function CoverActions({ cover, book, busy, onUse, onDelete }) {
  return html`
    <div class="cover-panel-actions">
      ${cover.current
        ? html`<p class="cover-in-use"><span class="icon icon-check" aria-hidden="true"></span>${t('covers.isCurrent', { title: book.title })}</p>`
        : html`
          <button type="button" class="button primary" disabled=${Boolean(busy)} onClick=${onUse}>
            <span class="icon icon-check" aria-hidden="true"></span>${busy === 'use' ? t('status.saving') : t('covers.use')}
          </button>`}
      <div class="cover-panel-row">
        <a class="button" href=${apiUrl('covers/image', { id: cover.id, download: 1 })} download>
          <span class="icon icon-download" aria-hidden="true"></span>${t('covers.download')}
        </a>
        <button type="button" class="button danger-text" disabled=${Boolean(busy) || cover.current}
          title=${cover.current ? t('covers.inUseHint') : undefined} onClick=${onDelete}>
          <span class="icon icon-delete" aria-hidden="true"></span>${t('covers.delete')}
        </button>
      </div>
    </div>`;
}

/** #/covers, or #/covers/<id> for one book. `books` is the library list; a new one reloads the covers. */
export function CoversView({ bookId = null, books, onChanged, banner }) {
  const wide = useWide();
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [actionError, setActionError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [filter, setFilter] = useState('all');
  const [query, setQuery] = useState('');
  const [picked, setPicked] = useState(null);
  const [confirm, setConfirm] = useState(null);
  const [busy, setBusy] = useState(null);
  const [zoom, setZoom] = useState(false);
  const loadSeq = useRef(0);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);

  async function load() {
    const seq = ++loadSeq.current;
    try {
      const result = await api('covers', undefined, bookId ? { book: bookId } : {});
      if (!alive.current || seq !== loadSeq.current) return;
      setData(result);
      setError(null);
    } catch (failure) {
      if (!alive.current || seq !== loadSeq.current) return;
      setError(failure);
    }
  }

  useEffect(() => {
    load();
  }, [bookId, books]);

  useEffect(() => {
    if (!notice) return undefined;
    const timer = setTimeout(() => setNotice(null), 6000);
    return () => clearTimeout(timer);
  }, [notice]);

  const coversByBook = useMemo(() => {
    const byBook = new Map();
    const originals = new Set();
    if (data) {
      for (const cover of data.covers) {
        let list = byBook.get(cover.bookId);
        if (!list) {
          list = [];
          byBook.set(cover.bookId, list);
        }
        list.push(cover);
        if (cover.source === 'original') originals.add(cover.bookId);
      }
    }
    return { byBook, originals };
  }, [data]);

  const shown = useMemo(() => {
    if (!data) return [];
    const words = fold(query).split(/\s+/).filter(Boolean);
    const matches = (book) => words.every((word) => fold([book.title, ...(book.authors || []), book.seriesName].join(' ')).includes(word));
    return groups(data.books.filter(matches)).map((group) => ({
      ...group,
      books: group.books.map((book) => {
        const all = coversByBook.byBook.get(book.id) || [];
        return {
          book,
          covers: filter === 'all' ? all : all.filter((cover) => cover.source === filter),
          hasOriginal: coversByBook.originals.has(book.id),
        };
      }).filter((entry) => entry.covers.length > 0 || bookId !== null),
    })).filter((group) => group.books.length > 0);
  }, [data, coversByBook, filter, query, bookId]);

  const visible = shown.flatMap((group) => group.books.flatMap((entry) => entry.covers));
  const chosen = data && picked ? data.covers.find((cover) => cover.id === picked) : null;
  const chosenBook = chosen ? data.books.find((book) => book.id === chosen.bookId) : null;
  // The covers of the chosen one's book, to go through when it is seen large.
  const bookCovers = chosen ? (coversByBook.byBook.get(chosen.bookId) || []) : [];
  const only = bookId && data ? data.books[0] : null;

  async function act(name, work, { reloadsBooks = false } = {}) {
    setBusy(name);
    setActionError(null);
    setNotice(null);
    try {
      setNotice(await work());
      if (!reloadsBooks) await load();
    } catch (failure) {
      if (alive.current) setActionError(failure);
    } finally {
      if (alive.current) setBusy(null);
    }
  }

  const use = (cover) => act('use', async () => {
    const result = await api('covers/use', { id: cover.id });
    rememberDetails(result.book);
    // onChanged reloads `books`, which triggers the [bookId, books] load effect once.
    await onChanged();
    return t('covers.used', { title: result.book.title });
  }, { reloadsBooks: true });

  const remove = (cover) => act('delete', async () => {
    await api('covers/delete', { ids: [cover.id] });
    setConfirm(null);
    setPicked(null);
    return t('covers.deleted');
  });

  const original = (book) => act('original', async () => {
    const result = await api('covers/original', { book: book.id });
    setPicked(result.cover.id);
    return t('covers.originalKept');
  });

  const actions = chosen && chosenBook && html`
    <${CoverActions} cover=${chosen} book=${chosenBook} busy=${busy}
      onUse=${() => use(chosen)} onDelete=${() => setConfirm(chosen)} />`;

  const total = data && t('covers.total', {
    covers: t('covers.count', { count: visible.length }),
    books: t('covers.books', { count: shown.reduce((sum, group) => sum + group.books.length, 0) }),
    size: formatBytes(visible.reduce((sum, cover) => sum + cover.bytes, 0)),
  });

  return html`
    <${TopChrome} title=${only ? t('covers.titleOf', { title: only.title }) : t('covers.title')} page="covers" />
    <section class=${`page-body covers-page ${bookId ? 'one-book' : ''}`}>
      ${banner}
      ${notice && html`<${Notice} tone="success">${notice}<//>`}
      ${(error || actionError) && html`<${Notice} tone="danger">${errorText(error || actionError)}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${only && html`
        <p class="covers-for">
          <a href=${`#/book/${encodeURIComponent(only.id)}`}>${t('covers.backToBook')}</a>
          <a href="#/covers">${t('covers.seeAll')}</a>
        </p>`}
      ${data && !only && data.covers.length === 0 && html`
        <div class="empty">
          <span class="icon icon-image empty-icon" aria-hidden="true"></span>
          <h2>${t('covers.emptyTitle')}</h2>
          <p>${t('covers.emptyBody')}</p>
        </div>`}
      ${data && (only || data.covers.length > 0) && html`
        <div class="covers-tools">
          ${!only && html`
            <label class="covers-search">
              <span class="icon icon-search" aria-hidden="true"></span>
              <input type="search" value=${query} placeholder=${t('covers.search')} aria-label=${t('covers.search')}
                onInput=${(event) => setQuery(event.currentTarget.value)} />
            </label>`}
          <div class="covers-filters" role="group" aria-label=${t('covers.filterLabel')}>
            ${FILTERS.map((key) => html`
              <button type="button" class="style-tag" aria-pressed=${filter === key} onClick=${() => setFilter(key)}>${t(`covers.filter.${key}`)}</button>`)}
          </div>
          <span class="covers-total">${total}</span>
        </div>
        <div class="covers-layout">
          <div class="covers-list">
            ${shown.length === 0 && html`<p class="muted covers-none">${t('covers.none')}</p>`}
            ${shown.map((group) => html`
              <section class="covers-series" key=${group.name || ''}>
                ${!only && html`
                  <header class="covers-series-head">
                    <h2>${group.name || t('covers.noSeries')}</h2>
                    <span>${[group.name && authorsLabel([...new Set(group.books.flatMap((entry) => entry.book.authors || []))]),
                      t('covers.books', { count: group.books.length })].filter(Boolean).join(' · ')}</span>
                  </header>`}
                ${group.books.map(({ book, covers, hasOriginal }) => html`
                  <div class="covers-book" key=${book.id}>
                    <div class="covers-book-name">
                      <a class="covers-book-title" href=${`#/book/${encodeURIComponent(book.id)}`}>${book.title}</a>
                      ${seriesLabel(book) && html`<small>${seriesLabel(book)}</small>`}
                      ${!only && html`<a class="covers-book-count" href=${`#/covers/${encodeURIComponent(book.id)}`}>${t('covers.count', { count: covers.length })}</a>`}
                      ${only && !hasOriginal && html`
                        <button type="button" class="button small quiet covers-original" disabled=${Boolean(busy)} onClick=${() => original(book)}
                          title=${t('covers.originalHint')}>
                          <span class="icon icon-restore" aria-hidden="true"></span>${busy === 'original' ? t('status.loading') : t('covers.original')}
                        </button>`}
                    </div>
                    <div class=${`covers-row ${only ? 'big' : ''}`}>
                      ${covers.map((cover) => html`
                        <${Tile} key=${cover.id} cover=${cover} picked=${picked === cover.id}
                          onPick=${() => setPicked(picked === cover.id && wide ? null : cover.id)} />`)}
                    </div>
                  </div>`)}
              </section>`)}
          </div>
          ${wide && html`
            <aside class="cover-panel" aria-live="polite">
              ${chosen && chosenBook
                ? html`
                  <div class="cover-panel-image">
                    <img src=${imageUrl(chosen, true)} alt=${origin(chosen)} />
                    <${ZoomButton} onClick=${() => setZoom(true)} />
                  </div>
                  <h3>${chosenBook.title}</h3>
                  <${CoverFacts} cover=${chosen} />
                  ${actions}`
                : html`<p class="muted cover-panel-hint">${t('covers.pickHint')}</p>`}
            </aside>`}
        </div>`}

      ${!wide && chosen && chosenBook && !confirm && html`
        <${Dialog} title=${chosenBook.title} onClose=${() => setPicked(null)} className="cover-sheet">
          <div class="cover-sheet-top">
            <div class="cover-panel-image">
              <img src=${imageUrl(chosen, true)} alt=${origin(chosen)} />
              <${ZoomButton} onClick=${() => setZoom(true)} />
            </div>
            <div><${CoverFacts} cover=${chosen} /></div>
          </div>
          ${actions}
        <//>`}
      ${zoom && chosen && html`
        <${Lightbox} items=${bookCovers.map((cover) => ({ id: cover.id, src: imageUrl(cover, true), label: origin(cover), note: formatDateTime(cover.createdAt) }))}
          start=${bookCovers.findIndex((cover) => cover.id === chosen.id)} onClose=${() => setZoom(false)} />`}
      ${confirm && html`
        <${ConfirmDialog} title=${t('covers.deleteTitle')} body=${t('covers.deleteBody')} confirmLabel=${t('covers.delete')}
          onClose=${() => setConfirm(null)} onConfirm=${() => remove(confirm)} />`}
    </section>
    <${BottomBar} active="covers" />`;
}

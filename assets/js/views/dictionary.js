// The dictionary in the reader (docs/dictionaries.md): a card under the word
// double-clicked on a computer, a sheet from the bottom for the word held on
// a touch screen. The definitions come from the server's dictionaries
// (Wiktionary, GET dictionary/lookup) or from those this browser keeps for
// offline use (offline-dictionaries.js), one tab per language of the
// definitions; a word linked in a definition opens in its place. When the
// book's language has no dictionary, an administrator can download it here.
// On a touch screen the word's edges can be pulled over a passage: the sheet
// then copies it or asks the AI about it.

import { h, html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { formatBytes } from '../format.js';
import { useSheetDrag } from './sheet.js';
import { lookupKept } from '../offline-dictionaries.js';

const CARD_WIDTH = 380;
const CARD_GAP = 12;
const MARGIN = 16;
const cache = new Map();

/**
 * A word's definitions: from the dictionaries this browser keeps when they
 * are of the book's language and have the word (or when there is no
 * connection), else from the server.
 */
async function ask(word, lang) {
  const kept = await lookupKept(word, lang).catch(() => null);
  const offline = typeof navigator !== 'undefined' && navigator.onLine === false;
  if (kept && (offline || (kept.covered && kept.results.length))) return { word: kept.word, results: kept.results, missing: null };
  try {
    return await api('dictionary/lookup', undefined, { word, lang: lang || '' });
  } catch (error) {
    if (error.code !== 'network_error' || !kept || (!kept.covered && !kept.results.length)) throw error;
    return { word: kept.word, results: kept.results, missing: null };
  }
}

/** The definitions of a word, kept for the rest of the visit (the last 60 words). */
export function lookupWord(word, lang) {
  const key = `${lang || ''}\n${word}`;
  if (!cache.has(key)) {
    const asked = ask(word, lang);
    asked.catch(() => cache.delete(key));
    cache.set(key, asked);
    if (cache.size > 60) cache.delete(cache.keys().next().value);
  }
  return cache.get(key);
}

export function forgetLookups() {
  cache.clear();
}

/**
 * A language's name for a Wiktionary code (pt, roa-gpm), in the interface's
 * language: capitalized as a title or a tab, or as the language writes it
 * in a sentence (inglês, but Englisch) when inSentence.
 */
export function dictionaryLanguageName(code, inSentence = false) {
  try {
    const name = new Intl.DisplayNames([language()], { type: 'language', fallback: 'none' }).of(code);
    if (name) return inSentence ? name : name.charAt(0).toLocaleUpperCase(language()) + name.slice(1);
  } catch {
    // Not a code Intl knows.
  }
  return code;
}

const ALLOWED = new Set(['P', 'BR', 'B', 'STRONG', 'I', 'EM', 'U', 'SUB', 'SUP', 'SMALL', 'OL', 'UL', 'LI', 'DL', 'DT', 'DD', 'H4', 'H5',
  'BLOCKQUOTE', 'TABLE', 'THEAD', 'TBODY', 'TR', 'TD', 'TH', 'DIV', 'SPAN', 'A']);

/**
 * A definition as elements: the server already kept only text, lists and
 * tables; this reads it with an inert parser and builds the same tags again,
 * with nothing but the links to other words.
 */
function definitionNodes(source, onWord) {
  const body = new DOMParser().parseFromString(source, 'text/html').body;
  const build = (node, key) => {
    if (node.nodeType === Node.TEXT_NODE) return node.data;
    if (node.nodeType !== Node.ELEMENT_NODE || !ALLOWED.has(node.nodeName)) return null;
    const children = [...node.childNodes].map(build);
    const tag = node.nodeName.toLowerCase();
    if (tag === 'a') {
      const word = node.getAttribute('data-word');
      if (!word) return h('span', { key }, children);
      return h('a', { key, href: '#', class: 'dict-link', onClick: (event) => { event.preventDefault(); onWord(word); } }, children);
    }
    if (tag === 'span') return h('span', { key, class: node.classList.contains('ipa') ? 'ipa' : undefined }, children);
    const props = { key };
    if (tag === 'td' || tag === 'th') {
      for (const name of ['colspan', 'rowspan']) {
        const value = Number(node.getAttribute(name));
        if (value > 1 && value < 100) props[name] = value;
      }
    }
    return h(tag, props, children);
  };
  return [...body.childNodes].map(build);
}

/**
 * What the card and the sheet show for a word: its definitions with a tab
 * per language of the definitions, or why there are none.
 */
function Definitions({ word, lang, admin, actions, onAsk, onLoaded }) {
  // The words opened from links in the definitions, to go back through.
  const [trail, setTrail] = useState([word]);
  const [state, setState] = useState({ loading: true });
  const [tab, setTab] = useState(0);
  const [installing, setInstalling] = useState(null);
  const shown = trail[trail.length - 1];

  useEffect(() => {
    setTrail([word]);
  }, [word]);

  useEffect(() => {
    let current = true;
    setState({ loading: true });
    setTab(0);
    lookupWord(shown, lang).then(
      (found) => current && setState({ found }),
      (error) => current && setState({ error }),
    );
    return () => {
      current = false;
    };
  }, [shown, lang, installing?.done]);

  useLayoutEffect(() => {
    onLoaded?.();
  }, [state]);

  const groups = [];
  for (const result of state.found?.results || []) {
    const group = groups.find((existing) => existing.definitions === result.definitions);
    if (group) group.entries.push(...result.entries);
    else groups.push({ definitions: result.definitions, words: result.words, entries: [...result.entries] });
  }
  const group = groups[Math.min(tab, groups.length - 1)];
  const headword = group?.entries[0]?.word || state.found?.word || shown;
  const bookBase = String(lang || '').split('-')[0].toLowerCase();
  const other = group && bookBase && group.words !== bookBase ? dictionaryLanguageName(group.words) : null;
  const missing = state.found?.missing;
  const open = (next) => setTrail((list) => [...list, next]);

  async function install() {
    setInstalling({ done: 0, total: missing.ids.length });
    try {
      for (const [index, id] of missing.ids.entries()) {
        await api('dictionaries/install', { id });
        setInstalling({ done: index + 1, total: missing.ids.length });
      }
      forgetLookups();
      setInstalling({ done: 'all' });
    } catch (error) {
      setInstalling({ error });
    }
  }

  return html`
    <div class="dict-head">
      ${trail.length > 1 && html`
        <button type="button" class="icon-button dict-back" aria-label=${t('dictionary.back')} title=${t('dictionary.back')}
          onClick=${() => setTrail((list) => list.slice(0, -1))}>
          <span class="icon icon-back" aria-hidden="true"></span>
        </button>`}
      <h2 class="dict-word" lang=${lang || undefined}>${headword}</h2>
      <div class="dict-actions">
        ${actions}
        ${onAsk && html`
          <button type="button" class="icon-button dict-ask" aria-label=${t('reader.ask')} title=${t('reader.ask')} onClick=${() => onAsk(shown)}>
            <span class="icon icon-auto-awesome" aria-hidden="true"></span>
          </button>`}
      </div>
    </div>
    ${other && html`<p class="dict-other">${other}</p>`}
    ${groups.length > 1 && html`
      <div class="dict-tabs" role="tablist">
        ${groups.map((each, index) => html`
          <button type="button" role="tab" class=${`dict-tab ${each === group ? 'on' : ''}`} aria-selected=${each === group}
            onClick=${() => setTab(index)}>${dictionaryLanguageName(each.definitions)}</button>`)}
      </div>`}
    <div class="dict-body">
      ${state.loading && html`<div class="dict-loading"><span class="spinner" aria-hidden="true"></span></div>`}
      ${state.error && html`<p class="dict-empty">${errorText(state.error)}</p>`}
      ${group && group.entries.map((entry, index) => html`
        <div class="dict-entry" key=${`${group.definitions}-${index}`} lang=${group.definitions}>
          ${group.entries.length > 1 && html`<p class="dict-entry-word" lang=${lang || undefined}>${entry.word}</p>`}
          ${definitionNodes(entry.html, open)}
        </div>`)}
      ${state.found && !group && !missing && html`<p class="dict-empty">${t('dictionary.notFound', { word: state.found.word || shown })}</p>`}
      ${state.found && !group && missing && html`
        <p class="dict-empty">${t('dictionary.missing', { language: dictionaryLanguageName(missing.words, true) })}</p>
        ${admin && missing.ids.length > 0 && !installing && html`
          <button type="button" class="button primary dict-download" onClick=${install}>
            <span class="icon icon-download" aria-hidden="true"></span>${t('dictionary.download', { language: dictionaryLanguageName(missing.words, true) })}
            <span class="dict-size">${formatBytes(missing.size)}</span>
          </button>`}
        ${installing && installing.done !== 'all' && !installing.error && html`
          <div class="dict-progress" role="progressbar" aria-label=${t('dictionary.downloading')}><span></span></div>
          <p class="dict-note">${t('dictionary.downloadingCount', { done: installing.done + 1, total: installing.total })}</p>`}
        ${installing?.error && html`<p class="dict-empty">${errorText(installing.error)}</p>`}`}
    </div>`;
}

/** The card under a word double-clicked, with its arrow at the word; above it when there is no room below. */
export function DictionaryCard({ word, host, admin, onAsk, onClose }) {
  const ref = useRef(null);
  const [place, setPlace] = useState(null);

  function measure() {
    const card = ref.current;
    const box = host?.getBoundingClientRect();
    if (!card || !box) return;
    const width = Math.min(CARD_WIDTH, box.width - MARGIN * 2);
    const middle = (word.left + word.right) / 2;
    const left = Math.max(MARGIN, Math.min(box.width - width - MARGIN, middle - 60));
    const below = box.height - word.bottom - CARD_GAP - MARGIN;
    const above = word.top - CARD_GAP - MARGIN;
    const height = card.scrollHeight;
    const down = below >= Math.min(height, 260) || below >= above;
    const room = Math.max(160, down ? below : above);
    setPlace({ left, width, down, top: down ? word.bottom + CARD_GAP : null, bottom: down ? null : box.height - word.top + CARD_GAP,
      max: room, arrow: Math.max(18, Math.min(width - 18, middle - left)) });
  }

  useLayoutEffect(measure, [word.left, word.top, word.bottom]);

  // A press anywhere else on the page closes it (in the book, the frame says so).
  useEffect(() => {
    const press = (event) => {
      if (ref.current && !ref.current.contains(event.target)) onClose();
    };
    document.addEventListener('pointerdown', press, true);
    return () => document.removeEventListener('pointerdown', press, true);
  }, []);

  const style = place ? {
    left: `${place.left}px`, width: `${place.width}px`, maxHeight: `${place.max}px`, '--arrow': `${place.arrow}px`,
    top: place.top === null ? 'auto' : `${place.top}px`, bottom: place.bottom === null ? 'auto' : `${place.bottom}px`,
  } : { visibility: 'hidden', left: '0px', top: '0px', width: `${CARD_WIDTH}px` };

  return html`
    <div class=${`dict-card ${place?.down === false ? 'above' : 'below'}`} ref=${ref} style=${style} role="dialog" aria-label=${word.text}>
      <${Definitions} word=${word.text} lang=${word.lang} admin=${admin} onAsk=${onAsk} onLoaded=${measure} />
    </div>`;
}

/**
 * The sheet for a word held on a touch screen: pulled down it goes away,
 * pulled up it takes more of the screen. A passage marked instead of a word
 * shows its text, to copy or to ask the AI about.
 */
export function DictionarySheet({ word, admin, onAsk, onClose }) {
  const ref = useRef(null);
  const [tall, setTall] = useState(false);
  const [copied, setCopied] = useState(false);
  const passage = /\s/.test(word.text.trim()) || word.text.length > 60;
  useSheetDrag(ref, () => {
    onClose();
    return true;
  });

  // Pulled up by the handle, the sheet grows.
  useEffect(() => {
    const grip = ref.current?.querySelector('.sheet-handle');
    if (!grip) return undefined;
    let from = null;
    const down = (event) => {
      from = event.clientY;
    };
    const move = (event) => {
      if (from !== null && from - event.clientY > 30) {
        setTall(true);
        from = null;
      }
    };
    const up = () => {
      from = null;
    };
    grip.addEventListener('pointerdown', down);
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    return () => {
      grip.removeEventListener('pointerdown', down);
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
    };
  }, []);

  async function copy() {
    try {
      await navigator.clipboard.writeText(word.text);
      setCopied(true);
      setTimeout(() => setCopied(false), 1500);
    } catch {
      // No clipboard here (an address without https): nothing to say.
    }
  }

  const copyButton = html`
    <button type="button" class="icon-button" aria-label=${copied ? t('dictionary.copied') : t('dictionary.copy')}
      title=${copied ? t('dictionary.copied') : t('dictionary.copy')} onClick=${copy}>
      <span class=${`icon ${copied ? 'icon-check' : 'icon-copy'}`} aria-hidden="true"></span>
    </button>`;

  return html`
    <div class=${`dict-sheet ${tall ? 'tall' : ''}`} ref=${ref} role="dialog" aria-label=${word.text}>
      <div class="sheet-handle" aria-hidden="true"></div>
      ${passage ? html`
        <div class="dict-head">
          <p class="dict-passage">${word.text}</p>
          <div class="dict-actions">
            ${copyButton}
            ${onAsk && html`
              <button type="button" class="icon-button dict-ask" aria-label=${t('reader.ask')} title=${t('reader.ask')} onClick=${() => onAsk(word.text)}>
                <span class="icon icon-auto-awesome" aria-hidden="true"></span>
              </button>`}
          </div>
        </div>`
        : html`<${Definitions} word=${word.text} lang=${word.lang} admin=${admin} actions=${copyButton} onAsk=${onAsk} />`}
    </div>`;
}

/** The word marked on a touch screen, with the handles that move its edges. */
export function WordMark({ word, onMove, onMoved }) {
  const lines = word.lines?.length ? word.lines : [{ left: word.left, right: word.right, top: word.top, bottom: word.bottom }];
  const first = lines[0];
  const last = lines[lines.length - 1];
  const drag = (edge) => (event) => {
    event.preventDefault();
    const target = event.currentTarget;
    target.setPointerCapture?.(event.pointerId);
    const host = target.parentElement.getBoundingClientRect();
    // The finger holds the handle's knob, under (or over) the line: the point moved is on the line itself.
    const lift = edge === 'start' ? 12 : -12;
    const move = (next) => onMove(edge, next.clientX - host.left, next.clientY - host.top + lift);
    const up = () => {
      target.removeEventListener('pointermove', move);
      target.removeEventListener('pointerup', up);
      target.removeEventListener('pointercancel', up);
      onMoved();
    };
    target.addEventListener('pointermove', move);
    target.addEventListener('pointerup', up);
    target.addEventListener('pointercancel', up);
  };
  return html`
    ${lines.map((line, index) => html`
      <div class="word-mark" key=${index} style=${{ left: `${line.left - 2}px`, top: `${line.top}px`, width: `${line.right - line.left + 4}px`, height: `${line.bottom - line.top}px` }}></div>`)}
    <div class="word-handle start" style=${{ left: `${first.left - 2}px`, top: `${first.top}px`, height: `${first.bottom - first.top}px` }}
      onPointerDown=${drag('start')}></div>
    <div class="word-handle end" style=${{ left: `${last.right + 1}px`, top: `${last.top}px`, height: `${last.bottom - last.top}px` }}
      onPointerDown=${drag('end')}></div>`;
}

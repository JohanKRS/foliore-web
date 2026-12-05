// Settings › Dictionaries (docs/dictionaries.md): the languages of the words,
// each with the dictionaries it has, one per language its definitions are
// written in (fr-pt and fr-en for French, with definitions in Portuguese and
// English). Administrators add a language with the definitions they tick,
// and change them on its line; the server downloads each dictionary from the
// dictionaries' release on GitHub, in the background.
// Under each language, where it is: only on the server, or also kept in this
// browser for offline use (offline-dictionaries.js), which anyone can choose.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { formatBytes } from '../format.js';
import { ConfirmDialog, Dialog, Notice, sheetWidth } from './common.js';
import { usePopover } from './popover.js';
import { dictionaryLanguageName, forgetLookups } from './dictionary.js';
import { canKeepDictionaries, dropLanguage, keepLanguage, keptDictionaries, onKeptDictionaries, syncKept } from '../offline-dictionaries.js';

const listOf = (codes) => {
  const names = codes.map((code) => dictionaryLanguageName(code, true));
  try {
    return new Intl.ListFormat(language(), { type: 'conjunction' }).format(names);
  } catch {
    return names.join(', ');
  }
};

const size = (bytes) => formatBytes(bytes).replace(/\s/g, '\u00a0');

/** "Definitions in Portuguese and English · 50 MB": the languages of a language's definitions, and their size on the server. */
const describe = (items) => `${t('dictionary.in', { languages: listOf(items.map((item) => item.definitions)) })}\u00a0·\u00a0${
  size(items.reduce((sum, item) => sum + item.bytes, 0))}`;

/** The language's code as a monogram: Pt, En, Fr. */
const initials = (code) => code.charAt(0).toUpperCase() + code.slice(1, 2);

/** The dictionaries grouped by the language of their words, sorted by its name; in each, the definitions in the order chosen. */
function byWords(list, chosen = []) {
  const groups = new Map();
  for (const item of list) {
    if (!groups.has(item.words)) groups.set(item.words, { words: item.words, name: dictionaryLanguageName(item.words), items: [] });
    groups.get(item.words).items.push(item);
  }
  const rank = (item) => (chosen.includes(item.definitions) ? chosen.indexOf(item.definitions) : chosen.length);
  for (const group of groups.values()) group.items.sort((a, b) => rank(a) - rank(b));
  return [...groups.values()].sort((a, b) => a.name.localeCompare(b.name, language()));
}

/** A language's dictionaries, one per language of the definitions: those here, and those the catalog has. */
function choices(words, installed, catalog) {
  const byDefinitions = new Map();
  for (const item of catalog) if (item.words === words) byDefinitions.set(item.definitions, item);
  for (const item of installed) if (item.words === words) byDefinitions.set(item.definitions, item);
  return [...byDefinitions.values()];
}

/** What a language brings when it is added: the definitions chosen that it has, else English, else its biggest. */
function defaults(items, chosen) {
  const picked = items.filter((item) => chosen.includes(item.definitions));
  if (picked.length) return picked;
  const english = items.find((item) => item.definitions === 'en');
  return english ? [english] : [...items].sort((a, b) => b.bytes - a.bytes).slice(0, 1);
}

/**
 * The order of the boxes, taken once when they open so that they don't move
 * while ticked: those ticked first, as chosen, then the others by name.
 */
function boxOrder(items, ticked, chosen) {
  const name = (item) => dictionaryLanguageName(item.definitions);
  const rank = (item) => (chosen.includes(item.definitions) ? chosen.indexOf(item.definitions) : chosen.length);
  const byName = (a, b) => name(a).localeCompare(name(b), language());
  return {
    first: items.filter((item) => ticked.has(item.definitions)).sort((a, b) => rank(a) - rank(b) || byName(a, b)).map((item) => item.definitions),
    rest: items.filter((item) => !ticked.has(item.definitions)).sort(byName).map((item) => item.definitions),
  };
}

/** A box for each language of the definitions, with its size; working is the dictionary being downloaded. */
function DefinitionBoxes({ items, order, ticked, onToggle, disabled = false, working = null, keepOne = false }) {
  const byCode = new Map(items.map((item) => [item.definitions, item]));
  const box = (code) => {
    const item = byCode.get(code);
    if (!item) return null;
    const on = ticked.has(code);
    return html`
      <label class="dict-def" key=${code}>
        <input type="checkbox" checked=${on} disabled=${disabled || (keepOne && on && ticked.size === 1)}
          onChange=${(event) => onToggle(item, event.currentTarget.checked)} />
        <span class="name">${dictionaryLanguageName(code)}</span>
        <span class=${`size${working === item.id ? ' working' : ''}`}>${working === item.id ? t('dictionary.downloading') : size(item.bytes)}</span>
      </label>`;
  };
  return html`
    ${order.first.map(box)}
    ${order.first.length > 0 && order.rest.length > 0 && html`<hr />`}
    ${order.rest.map(box)}`;
}

/**
 * A language's line, "Definitions in Portuguese and English · 50 MB": for
 * administrators it opens the boxes that add or take out each one, under it
 * on a computer and in a sheet on a phone.
 */
function DefinitionsLine({ group, items, chosen, busy, onToggle }) {
  const [open, setOpen] = useState(false);
  const [order, setOrder] = useState(null);
  const [sheet] = useState(sheetWidth);
  const root = useRef(null);
  usePopover(open && !sheet, setOpen, root, false);
  // The box being worked on shows what it will be.
  const ticked = new Set(group.items.map((item) => item.definitions));
  const working = busy?.id && busy.what === group.words ? items.find((item) => item.id === busy.id) : null;
  if (working) {
    if (busy.removing) ticked.delete(working.definitions);
    else ticked.add(working.definitions);
  }
  const boxes = order && html`
    <${DefinitionBoxes} items=${items} order=${order} ticked=${ticked} onToggle=${onToggle} disabled=${Boolean(busy)}
      working=${working && !busy.removing ? working.id : null} keepOne=${true} />`;
  return html`
    <div class="dict-defs-line" ref=${root}>
      <button type="button" class="dict-defs" aria-expanded=${open} onClick=${() => {
        if (!open) setOrder(boxOrder(items, ticked, chosen));
        setOpen(!open);
      }}>
        <span>${describe(group.items)}</span><span class="icon icon-expand-more" aria-hidden="true"></span>
      </button>
      ${open && !sheet && html`<div class="dict-pick">${boxes}</div>`}
      ${open && sheet && html`
        <${Dialog} title=${group.name} onClose=${() => setOpen(false)} className="dict-pick-dialog">
          <span class="dict-label">${t('dictionary.definitionsIn')}</span>
          <div class="dict-pick-list">${boxes}</div>
        <//>`}
    </div>`;
}

export function DictionariesSection() {
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [info, setInfo] = useState(false);
  // What is being downloaded or taken out: the language of its words (or '*' for all of them), the dictionary, and how far.
  const [busy, setBusy] = useState(null);
  const [adding, setAdding] = useState(false);
  const [removing, setRemoving] = useState(null);

  useEffect(() => {
    api('dictionaries', undefined, { catalog: 1 }).then(setData, setError);
  }, []);

  // What this browser keeps: followed while the page is open; a visit also resumes a saving and takes updates.
  const [here, setHere] = useState(null);
  useEffect(() => {
    if (!canKeepDictionaries()) return undefined;
    const follow = () => keptDictionaries().then(setHere, () => {});
    follow();
    const stop = onKeptDictionaries(follow);
    syncKept().catch(() => {});
    return stop;
  }, []);

  const admin = Boolean(data?.admin);
  const installed = data?.installed || [];
  const catalog = data?.catalog || [];
  const chosen = data?.definitions || [];
  const groups = byWords(installed, chosen);
  // A language being added shows in the list from the start, with its progress.
  const pending = busy && busy.what !== '*' && !groups.some((group) => group.words === busy.what)
    ? { words: busy.what, name: dictionaryLanguageName(busy.what) } : null;

  /** Downloads ids one after the other; the list follows each. */
  async function install(ids, what) {
    setError(null);
    setBusy({ what, done: 0, total: ids.length });
    try {
      for (const [index, id] of ids.entries()) {
        setBusy({ what, id, done: index, total: ids.length });
        setData(await api('dictionaries/install', { id }));
      }
      forgetLookups();
      syncKept().catch(() => {});
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(null);
    }
  }

  async function remove(ids) {
    let next = data;
    for (const id of ids) next = await api('dictionaries/remove', { id });
    // The answer has no catalog: the one here stays, with what was updated.
    const update = new Map(installed.map((item) => [item.id, item.update]));
    setData({ ...next, installed: next.installed.map((item) => ({ ...item, update: Boolean(update.get(item.id)) })), catalog: data.catalog });
    forgetLookups();
    syncKept().catch(() => {});
  }

  /** One box of a language's definitions ticked or not: that dictionary downloaded or taken out. */
  async function toggle(group, item, on) {
    setError(null);
    if (on) {
      await install([item.id], group.words);
      return;
    }
    setBusy({ what: group.words, id: item.id, removing: true });
    try {
      await remove([item.id]);
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(null);
    }
  }

  const updates = installed.filter((item) => item.update);

  return html`
    <section class="settings-section" id="dictionaries-settings">
      <h2 class="section-title with-info">
        <span>${t('dictionary.title')}</span>
        <button type="button" class="title-info" aria-expanded=${info} aria-label=${t('dictionary.about')} title=${t('dictionary.about')}
          onClick=${() => setInfo(!info)}>
          <span class="icon icon-info" aria-hidden="true"></span>
        </button>
      </h2>
      ${data && admin && html`<p class="dict-intro">${t('dictionary.intro')}</p>`}
      ${info && html`<p class="small muted">${t('dictionary.what')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${here?.error && html`<${Notice} tone="danger">${errorText(here.error)}<//>`}
      ${data?.catalogError && admin && html`<${Notice} tone="warning">${errorText({ code: data.catalogError })}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${data && groups.length === 0 && !pending && html`<p class="shares-none">${t('dictionary.none')}</p>`}
      ${(groups.length > 0 || pending) && html`
        <ul class="dict-list">
          ${groups.map((group) => {
            const working = busy && (busy.what === group.words || busy.what === '*');
            const stale = group.items.filter((item) => item.update);
            return html`
              <li key=${group.words}>
                <span class="dict-initials" aria-hidden="true">${initials(group.words)}</span>
                <div class="dict-text">
                  <strong>${group.name}</strong>
                  ${admin
                    ? html`<${DefinitionsLine} group=${group} items=${choices(group.words, installed, catalog)} chosen=${chosen} busy=${busy}
                        onToggle=${(item, on) => toggle(group, item, on)} />`
                    : html`<span>${describe(group.items)}</span>`}
                  ${working && !busy.removing && html`<div class="dict-progress" role="progressbar" aria-label=${t('dictionary.downloading')}><span></span></div>`}
                  ${here && html`<${KeptHere} words=${group.words} here=${here} />`}
                </div>
                ${admin && stale.length > 0 && html`
                  <button type="button" class="button small" disabled=${Boolean(busy)}
                    onClick=${() => install(stale.map((item) => item.id), group.words)}>${t('dictionary.update')}</button>`}
                ${admin && html`
                  <button type="button" class="button small" disabled=${Boolean(busy)} onClick=${() => setRemoving(group)}>${t('dictionary.remove')}</button>`}
              </li>`;
          })}
          ${pending && html`
            <li key=${pending.words}>
              <span class="dict-initials" aria-hidden="true">${initials(pending.words)}</span>
              <div class="dict-text">
                <strong>${pending.name}</strong>
                <span>${t('dictionary.downloadingCount', { done: Math.min(busy.done + 1, busy.total), total: busy.total })}</span>
                <div class="dict-progress" role="progressbar" aria-label=${t('dictionary.downloading')}><span></span></div>
              </div>
            </li>`}
        </ul>`}
      ${admin && html`
        <div class="actions">
          <button type="button" class="button primary" disabled=${Boolean(busy) || !data.catalog} onClick=${() => setAdding(true)}>${t('dictionary.add')}</button>
          ${updates.length > 1 && html`
            <button type="button" class="button" disabled=${Boolean(busy)} onClick=${() => install(updates.map((item) => item.id), '*')}>${t('dictionary.updateAll')}</button>`}
        </div>`}
      ${adding && html`
        <${AddLanguage} catalog=${catalog} installed=${installed} chosen=${chosen} onClose=${() => setAdding(false)}
          onAdd=${(words, ids) => {
            setAdding(false);
            install(ids, words);
          }} />`}
      ${removing && html`
        <${ConfirmDialog} title=${t('dictionary.removeTitle', { language: dictionaryLanguageName(removing.words, true) })}
          body=${t('dictionary.removeBody', { language: dictionaryLanguageName(removing.words, true) })}
          confirmLabel=${t('dictionary.remove')} onClose=${() => setRemoving(null)}
          onConfirm=${async () => {
            await remove(removing.items.map((item) => item.id));
            setRemoving(null);
          }} />`}
    </section>`;
}

/**
 * Where a language's dictionaries are: only on the server, being saved in
 * this browser, or available offline here.
 */
function KeptHere({ words, here }) {
  const kept = here.languages.includes(words);
  const language = dictionaryLanguageName(words, true);
  if (here.ready.includes(words)) {
    return html`
      <div class="dict-where">
        <span class="where here"><span class="icon icon-download-done" aria-hidden="true"></span>${t('dictionary.offline')}</span>
        <button type="button" class="link quiet" aria-label=${t('dictionary.unkeepLabel', { language })}
          onClick=${() => dropLanguage(words)}>${t('dictionary.unkeep')}</button>
      </div>`;
  }
  if (kept && here.busy) {
    const saving = here.saving?.words === words ? here.saving : null;
    const percent = saving && saving.total ? Math.min(99, Math.floor((saving.done * 100) / saving.total)) : 0;
    return html`
      <div class="dict-where">
        <span class="where here">${t('dictionary.saving', { percent })}</span>
        <button type="button" class="link quiet" onClick=${() => dropLanguage(words)}>${t('action.cancel')}</button>
        <div class="dict-progress steady" role="progressbar" aria-valuenow=${percent} aria-valuemin="0" aria-valuemax="100"
          aria-label=${t('dictionary.saving', { percent })}><span style=${{ width: `${percent}%` }}></span></div>
      </div>`;
  }
  return html`
    <div class="dict-where">
      <span class="where"><span class="icon icon-cloud" aria-hidden="true"></span>${t('dictionary.serverOnly')}</span>
      <button type="button" class="link" onClick=${() => keepLanguage(words).catch(() => {})}>${t('dictionary.keepOffline')}</button>
    </div>`;
}

/**
 * The languages that can be added: those the catalog has dictionaries of and
 * that aren't here yet. Each says what it brings at first; chosen, it opens
 * its boxes, one per language of the definitions, and the button that adds
 * the ones ticked.
 */
function AddLanguage({ catalog, installed, chosen, onAdd, onClose }) {
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(null);
  const here = new Set(installed.map((item) => item.words));
  const groups = byWords(catalog.filter((item) => !here.has(item.words)), chosen);
  const fold = (text) => text.normalize('NFD').replace(/\p{M}+/gu, '').toLocaleLowerCase();
  const wanted = fold(query.trim());
  const shown = wanted ? groups.filter((group) => fold(group.name).includes(wanted) || group.words === wanted) : groups;

  function choose(group) {
    if (open?.words === group.words) {
      setOpen(null);
      return;
    }
    const ticked = new Set(defaults(group.items, chosen).map((item) => item.definitions));
    setOpen({ words: group.words, ticked, order: boxOrder(group.items, ticked, chosen) });
  }

  function tick(item, on) {
    const ticked = new Set(open.ticked);
    if (on) ticked.add(item.definitions);
    else ticked.delete(item.definitions);
    setOpen({ ...open, ticked });
  }

  return html`
    <${Dialog} title=${t('dictionary.add')} onClose=${onClose} className="dict-add-dialog">
      <label class="covers-search dict-search">
        <span class="icon icon-search" aria-hidden="true"></span>
        <input type="search" placeholder=${t('dictionary.search')} aria-label=${t('dictionary.search')}
          value=${query} onInput=${(event) => setQuery(event.currentTarget.value)} />
      </label>
      <ul class="dict-list choose">
        ${shown.map((group) => {
          const opened = open?.words === group.words;
          const picked = opened ? group.items.filter((item) => open.ticked.has(item.definitions)) : defaults(group.items, chosen);
          return html`
            <li key=${group.words} class=${opened ? 'open' : ''}>
              <button type="button" class="dict-choice" aria-expanded=${opened} onClick=${() => choose(group)}>
                <span class="dict-initials" aria-hidden="true">${initials(group.words)}</span>
                <span class="dict-text">
                  <strong>${group.name}</strong>
                  <span>${picked.length ? describe(picked) : t('dictionary.in', { languages: '…' })}</span>
                </span>
              </button>
              ${opened && html`
                <div class="dict-add-open">
                  <${DefinitionBoxes} items=${group.items} order=${open.order} ticked=${open.ticked} onToggle=${tick} />
                  <button type="button" class="button primary" disabled=${picked.length === 0}
                    onClick=${() => onAdd(group.words, picked.map((item) => item.id))}>
                    ${t('dictionary.addSize', { size: size(picked.reduce((sum, item) => sum + item.bytes, 0)) })}
                  </button>
                </div>`}
            </li>`;
        })}
      </ul>
      ${shown.length === 0 && html`<p class="muted">${t('dictionary.noneFound')}</p>`}
    <//>`;
}

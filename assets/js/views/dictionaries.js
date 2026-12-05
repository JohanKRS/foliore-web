// Settings › Dictionaries (docs/dictionaries.md): the languages of the
// definitions, as chips, and the languages of the words, each with the
// dictionaries it brought (fr-pt and fr-en for French, with definitions in
// Portuguese and English). Administrators add and remove them; the server
// downloads each from the dictionaries' release on GitHub, in the background.
// Under each language, where it is: only on the server, or also kept in this
// browser for offline use (offline-dictionaries.js), which anyone can choose.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { formatBytes } from '../format.js';
import { ConfirmDialog, Dialog, Notice } from './common.js';
import { usePopover } from './popover.js';
import { dictionaryLanguageName, forgetLookups } from './dictionary.js';
import { canKeepDictionaries, dropLanguage, keepLanguage, keptDictionaries, onKeptDictionaries, syncKept } from '../offline-dictionaries.js';

/** The languages the catalog has definitions in: Foliore's own (DictionariesController::DEFINITIONS). */
const DEFINITIONS = ['en', 'pt', 'es', 'fr', 'de', 'it', 'ja', 'zh'];

const listOf = (codes) => {
  const names = codes.map((code) => dictionaryLanguageName(code, true));
  try {
    return new Intl.ListFormat(language(), { type: 'conjunction' }).format(names);
  } catch {
    return names.join(', ');
  }
};

/** "In Portuguese and English · 50 MB": the languages of a language's definitions, and their size on the server. */
const describe = (group) => `${t('dictionary.in', { languages: listOf(group.items.map((item) => item.definitions)) })}\u00a0·\u00a0${
  formatBytes(group.items.reduce((sum, item) => sum + item.bytes, 0)).replace(/\s/g, '\u00a0')}`;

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

export function DictionariesSection() {
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [info, setInfo] = useState(false);
  // What is being downloaded: the language of its words (or '*' for a language of definitions) and how far.
  const [busy, setBusy] = useState(null);
  const [adding, setAdding] = useState(false);
  const [removing, setRemoving] = useState(null);
  const [dropping, setDropping] = useState(null);
  const [menu, setMenu] = useState(false);
  const menuRoot = useRef(null);
  const closeMenu = usePopover(menu, setMenu, menuRoot, false);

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
        setData(await api('dictionaries/install', { id }));
        setBusy({ what, done: index + 1, total: ids.length });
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
    setData({ ...next, catalog: data.catalog });
    forgetLookups();
    syncKept().catch(() => {});
  }

  /** A language of the definitions added: its dictionaries for the languages already here. */
  async function addDefinitions(code) {
    closeMenu();
    setError(null);
    try {
      const saved = await api('dictionaries/definitions', { definitions: [...chosen, code] });
      setData(saved);
      const here = new Set(installed.map((item) => item.words));
      const ids = catalog.filter((item) => item.definitions === code && here.has(item.words)).map((item) => item.id);
      if (ids.length) await install(ids, '*');
    } catch (failure) {
      setError(failure);
    }
  }

  async function dropDefinitions(code) {
    await remove(installed.filter((item) => item.definitions === code).map((item) => item.id));
    setData((now) => ({ ...now, definitions: chosen.filter((each) => each !== code) }));
    const saved = await api('dictionaries/definitions', { definitions: chosen.filter((each) => each !== code) });
    setData(saved);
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
      ${info && html`<p class="small muted">${t('dictionary.what')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${here?.error && html`<${Notice} tone="danger">${errorText(here.error)}<//>`}
      ${data?.catalogError && admin && html`<${Notice} tone="warning">${errorText({ code: data.catalogError })}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${data && admin && html`
        <div class="dict-definitions" ref=${menuRoot}>
          <span class="dict-label">${t('dictionary.definitionsIn')}</span>
          <div class="dict-chips">
            ${chosen.map((code) => html`
              <button type="button" class="dict-chip" key=${code} disabled=${Boolean(busy)} onClick=${() => setDropping(code)}
                aria-label=${t('dictionary.dropDefinitions', { language: dictionaryLanguageName(code, true) })}>${dictionaryLanguageName(code)}</button>`)}
            ${DEFINITIONS.some((code) => !chosen.includes(code)) && html`
              <button type="button" class="dict-chip add" aria-label=${t('dictionary.addDefinitions')} title=${t('dictionary.addDefinitions')}
                aria-expanded=${menu} disabled=${Boolean(busy) || !data.catalog} onClick=${() => setMenu(!menu)}>
                <span class="icon icon-add" aria-hidden="true"></span>
              </button>`}
            ${menu && html`
              <div class="dict-menu" role="menu">
                ${DEFINITIONS.filter((code) => !chosen.includes(code))
                  .sort((a, b) => dictionaryLanguageName(a).localeCompare(dictionaryLanguageName(b), language()))
                  .map((code) => html`
                    <button type="button" role="menuitem" key=${code} onClick=${() => addDefinitions(code)}>${dictionaryLanguageName(code)}</button>`)}
              </div>`}
          </div>
        </div>`}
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
                  <span>${describe(group)}</span>
                  ${working && html`<div class="dict-progress" role="progressbar" aria-label=${t('dictionary.downloading')}><span></span></div>`}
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
          onAdd=${(group) => {
            setAdding(false);
            install(group.items.map((item) => item.id), group.words);
          }} />`}
      ${removing && html`
        <${ConfirmDialog} title=${t('dictionary.removeTitle', { language: dictionaryLanguageName(removing.words, true) })}
          body=${t('dictionary.removeBody', { language: dictionaryLanguageName(removing.words, true) })}
          confirmLabel=${t('dictionary.remove')} onClose=${() => setRemoving(null)}
          onConfirm=${async () => {
            await remove(removing.items.map((item) => item.id));
            setRemoving(null);
          }} />`}
      ${dropping && html`
        <${ConfirmDialog} title=${t('dictionary.dropTitle', { language: dictionaryLanguageName(dropping, true) })}
          body=${t('dictionary.dropBody', { language: dictionaryLanguageName(dropping, true) })}
          confirmLabel=${t('dictionary.remove')} onClose=${() => setDropping(null)}
          onConfirm=${async () => {
            await dropDefinitions(dropping);
            setDropping(null);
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

/** The languages that can be added: those the catalog has dictionaries of, with definitions in the languages chosen. */
function AddLanguage({ catalog, installed, chosen, onAdd, onClose }) {
  const [query, setQuery] = useState('');
  const here = new Set(installed.map((item) => item.id));
  const groups = byWords(catalog.filter((item) => chosen.includes(item.definitions) && !here.has(item.id)), chosen);
  const fold = (text) => text.normalize('NFD').replace(/\p{M}+/gu, '').toLocaleLowerCase();
  const wanted = fold(query.trim());
  const shown = wanted ? groups.filter((group) => fold(group.name).includes(wanted) || group.words === wanted) : groups;
  return html`
    <${Dialog} title=${t('dictionary.add')} onClose=${onClose} className="dict-add-dialog">
      <label class="covers-search dict-search">
        <span class="icon icon-search" aria-hidden="true"></span>
        <input type="search" placeholder=${t('dictionary.search')} aria-label=${t('dictionary.search')}
          value=${query} onInput=${(event) => setQuery(event.currentTarget.value)} />
      </label>
      <ul class="dict-list choose">
        ${shown.map((group) => html`
          <li key=${group.words}>
            <button type="button" class="dict-choice" onClick=${() => onAdd(group)}>
              <span class="dict-initials" aria-hidden="true">${initials(group.words)}</span>
              <span class="dict-text">
                <strong>${group.name}</strong>
                <span>${describe(group)}</span>
              </span>
            </button>
          </li>`)}
      </ul>
      ${shown.length === 0 && html`<p class="muted">${t('dictionary.noneFound')}</p>`}
    <//>`;
}

// Interface text. Each language is a flat JSON file in assets/i18n; anything
// missing falls back to English, then to the key itself.

import { assetUrl } from './lib.js';

export const LANGUAGES = {
  en: 'English',
  'pt-BR': 'Português (Brasil)',
  es: 'Español',
  fr: 'Français',
  de: 'Deutsch',
  it: 'Italiano',
  ja: '日本語',
  'zh-CN': '中文（简体）',
};

let strings = {};
let english = {};
let current = 'en';
let plurals = new Intl.PluralRules('en');
const loaded = new Map();

function fetchStrings(language) {
  const existing = loaded.get(language);
  if (existing) return existing;
  const request = fetch(assetUrl(`assets/i18n/${language}.json`)).then((response) => {
    if (!response.ok) throw new Error(`Missing language ${language}`);
    return response.json();
  }).catch((error) => {
    loaded.delete(language);
    throw error;
  });
  loaded.set(language, request);
  return request;
}

/** The service worker caches the catalogues. Reuse them lazily without switching the UI language. */
export function searchDictionaries() {
  return Promise.all(Object.keys(LANGUAGES).map((code) => fetchStrings(code).catch(() => ({}))));
}

export async function loadLanguage(language) {
  const code = Object.hasOwn(LANGUAGES, language) ? language : 'en';
  const needEnglish = !Object.keys(english).length;
  if (code === 'en') {
    if (needEnglish) english = await fetchStrings('en');
    strings = english;
  } else {
    const [enDict, targetDict] = await Promise.all([
      needEnglish ? fetchStrings('en') : english,
      fetchStrings(code).catch(() => null),
    ]);
    english = enDict;
    strings = targetDict || english;
  }
  current = code;
  plurals = new Intl.PluralRules(code);
  document.documentElement.lang = code;
  fitFieldNames();
  return code;
}

// The names of a book's fields (its page, Edit), which stand in a column of their own beside the values.
const FIELD_NAMES = [
  'edit.field.title', 'edit.field.subtitle', 'edit.field.authors', 'edit.field.sortAuthor', 'edit.field.series',
  'edit.field.seriesIndex', 'batch.seriesStart', 'edit.field.language', 'edit.field.publisher', 'edit.field.publishedDate',
  'edit.field.tags', 'edit.field.isbn', 'edit.aboutLabel', 'book.revision', 'book.fileSize', 'book.importedAt',
];

/**
 * A field's name is never hyphenated or cut inside a word: its column is at
 * least as wide as the longest word among the names, in this language and in
 * this device's own font (--field-names, which the columns' widths take).
 * Chinese and Japanese break between any two characters, so only the runs of
 * other letters count.
 */
function fitFieldNames() {
  if (!document.body) return;
  const probe = document.createElement('span');
  probe.className = 'meta-label';
  probe.style.cssText = 'position: absolute; visibility: hidden; white-space: nowrap; padding: 0';
  document.body.append(probe);
  let widest = 0;
  for (const key of FIELD_NAMES) {
    for (const word of t(key).match(/[^\s\u3000-\u9fff\uf900-\ufaff\uff00-\uffef]+/g) || []) {
      probe.textContent = word;
      widest = Math.max(widest, probe.getBoundingClientRect().width);
    }
  }
  probe.remove();
  // The name's own room after it (.meta-label's padding), as much again before the value, and a pixel for rounding.
  document.documentElement.style.setProperty('--field-names', `${Math.ceil(widest) + 17}px`);
}

export function language() {
  return current;
}

/** t(key, {name: 'x'}) replaces {name}; a numeric {count} picks key.one / key.other first. */
export function t(key, params = {}) {
  let text;
  if (typeof params.count === 'number') {
    const pluralKey = `${key}.${plurals.select(params.count)}`;
    text = strings[pluralKey] ?? english[pluralKey] ?? strings[`${key}.other`] ?? english[`${key}.other`];
  }
  text = text ?? strings[key] ?? english[key] ?? key;
  return text.replace(/\{(\w+)\}/g, (match, name) => (name in params ? String(params[name]) : match));
}

/** Text for an API error: its translated code (with the server's details, such as {list}), else what the server said. */
export function errorText(error) {
  const key = `error.${error.code}`;
  const translated = t(key, error.details || {});
  if (translated !== key) return translated;
  return error.message && error.message !== error.code ? error.message : t('error.unknown');
}

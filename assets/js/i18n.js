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

async function fetchStrings(language) {
  const response = await fetch(assetUrl(`assets/i18n/${language}.json`), { cache: 'no-cache' });
  if (!response.ok) throw new Error(`Missing language ${language}`);
  return response.json();
}

export async function loadLanguage(language) {
  const code = Object.hasOwn(LANGUAGES, language) ? language : 'en';
  if (!Object.keys(english).length) {
    english = await fetchStrings('en');
  }
  strings = code === 'en' ? english : await fetchStrings(code).catch(() => english);
  current = code;
  plurals = new Intl.PluralRules(code);
  document.documentElement.lang = code;
  return code;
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

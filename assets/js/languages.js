// Book languages are stored as BCP 47 codes (pt-BR, en, ja), like the EPUB
// standard and the Android app, and shown with their names in the interface
// language. A name typed in the editor, in any of the interface languages or
// in the language itself, is turned back into its code.

import { LANGUAGES, language } from './i18n.js';

// ISO 639-1, plus the regional variants books use most.
const CODES = (
  'aa ab af ak am an ar as av ay az ba be bg bi bm bn bo br bs ca ce ch co cr cs cu cv cy da de dv dz ee el en eo es '
  + 'et eu fa ff fi fj fo fr fy ga gd gl gn gu gv ha he hi ho hr ht hu hy hz ia id ie ig ii ik io is it iu ja jv ka kg '
  + 'ki kj kk kl km kn ko kr ks ku kv kw ky la lb lg li ln lo lt lu lv mg mh mi mk ml mn mr ms mt my na nb nd ne ng nl '
  + 'nn no nr nv ny oc oj om or os pa pi pl ps pt qu rm rn ro ru rw sa sc sd se sg si sk sl sm sn so sq sr ss st su sv '
  + 'sw ta te tg th ti tk tl tn to tr ts tt tw ty ug uk ur uz ve vi vo wa wo xh yi yo za zh zu fil '
  + 'pt-BR pt-PT en-US en-GB es-ES es-419 es-MX fr-CA zh-CN zh-TW zh-Hans zh-Hant'
).split(' ');

// ISO 639-2 codes, found in many EPUBs, for the languages that have a 639-1 one.
const THREE_LETTER = {
  afr: 'af', alb: 'sq', ara: 'ar', arm: 'hy', baq: 'eu', ben: 'bn', bod: 'bo', bul: 'bg', bur: 'my', cat: 'ca',
  ces: 'cs', chi: 'zh', cym: 'cy', cze: 'cs', dan: 'da', deu: 'de', dut: 'nl', ell: 'el', eng: 'en', epo: 'eo',
  est: 'et', eus: 'eu', fas: 'fa', fin: 'fi', fra: 'fr', fre: 'fr', geo: 'ka', ger: 'de', gle: 'ga', glg: 'gl',
  gre: 'el', heb: 'he', hin: 'hi', hrv: 'hr', hun: 'hu', hye: 'hy', ice: 'is', ind: 'id', isl: 'is', ita: 'it',
  jpn: 'ja', kat: 'ka', kor: 'ko', lat: 'la', lav: 'lv', lit: 'lt', mac: 'mk', may: 'ms', mkd: 'mk', msa: 'ms',
  mya: 'my', nld: 'nl', nno: 'nn', nob: 'nb', nor: 'no', per: 'fa', pol: 'pl', por: 'pt', ron: 'ro', rum: 'ro',
  rus: 'ru', slk: 'sk', slo: 'sk', slv: 'sl', spa: 'es', sqi: 'sq', srp: 'sr', swa: 'sw', swe: 'sv', tam: 'ta',
  tel: 'te', tha: 'th', tib: 'bo', tur: 'tr', ukr: 'uk', urd: 'ur', vie: 'vi', wel: 'cy', zho: 'zh',
};

const key = (value) => value.normalize('NFD').replace(/\p{M}+/gu, '').toLowerCase().trim();

// Fast lookup for standard ISO 639-1/639-2/BCP-47 codes so rendering book languages never has to build aliasMap().
const CODE_LOOKUP = new Map();
for (const code of CODES) CODE_LOOKUP.set(code.toLowerCase(), code);
for (const [three, code] of Object.entries(THREE_LETTER)) CODE_LOOKUP.set(three, code);
CODE_LOOKUP.set('und', 'und');

const namerCache = new Map();
function namer(locale) {
  if (namerCache.has(locale)) return namerCache.get(locale);
  let instance = null;
  try {
    instance = new Intl.DisplayNames([locale], { type: 'language', languageDisplay: 'standard', fallback: 'none' });
  } catch {
    instance = null;
  }
  namerCache.set(locale, instance);
  return instance;
}

let aliases = null;

function aliasMap() {
  if (aliases) return aliases;
  aliases = new Map();
  const add = (name, code) => {
    if (name && !aliases.has(key(name))) aliases.set(key(name), code);
  };
  const namers = Object.keys(LANGUAGES).map(namer).filter(Boolean);
  for (const code of CODES) {
    add(code, code);
    for (const names of namers) add(names.of(code), code);
    add(namer(code)?.of(code), code);
  }
  for (const [three, code] of Object.entries(THREE_LETTER)) add(three, code);
  // What the app writes when a book has no language.
  add('und', 'und');
  return aliases;
}

function canonical(tag) {
  try {
    return Intl.getCanonicalLocales(tag)[0];
  } catch {
    return null;
  }
}

/** The BCP 47 code for a code or a language name, or null when it is not recognised. */
export function languageCode(value) {
  const raw = (value ?? '').trim();
  if (!raw) return null;
  const clean = raw.slice(raw.lastIndexOf('/') + 1).replace(/_/g, '-');
  const lower = clean.toLowerCase();
  const direct = CODE_LOOKUP.get(lower);
  if (direct) return direct;
  const [first, ...rest] = clean.split('-');
  if (rest.length && rest.every((part) => /^[A-Za-z0-9]{2,8}$/.test(part))) {
    const directBase = CODE_LOOKUP.get(first.toLowerCase());
    if (directBase) return canonical([directBase, ...rest].join('-'));
  }
  const known = aliasMap().get(key(clean));
  if (known) return known;
  const base = aliasMap().get(key(first));
  if (base && rest.length && rest.every((part) => /^[A-Za-z0-9]{2,8}$/.test(part))) {
    return canonical([base, ...rest].join('-'));
  }
  return null;
}

/** "pt-BR" → "Portuguese (Brazil)" in the interface language; unknown values are shown as they are. */
export function languageName(value) {
  const code = languageCode(value);
  if (!code) return value ?? '';
  const lang = language();
  const name = namer(lang)?.of(code);
  if (!name) return value;
  return name.charAt(0).toLocaleUpperCase(lang) + name.slice(1);
}

/** What the editor saves for what was typed: the code, or the text itself when no language matches. */
export function languageFromName(typed, previous) {
  if (typed.trim() === languageName(previous)) return languageCode(previous) ?? previous;
  return languageCode(typed) ?? (typed.trim() || null);
}

const choicesCache = new Map();

/** Every known language by name, for the editor's suggestions. */
export function languageChoices() {
  const lang = language();
  const cached = choicesCache.get(lang);
  if (cached) return cached;
  const seen = new Set();
  const collator = new Intl.Collator(lang);
  const list = CODES.map((code) => languageName(code))
    .filter((name) => name && !seen.has(name) && seen.add(name))
    .sort((a, b) => collator.compare(a, b));
  choicesCache.set(lang, list);
  return list;
}

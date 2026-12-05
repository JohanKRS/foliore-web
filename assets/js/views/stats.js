// #/stats: the library in numbers. What is in it (books, authors, series,
// languages, genres, when the books were published), what was read and when
// (books read to their end by month, as piles of spines in their covers'
// colours), how the reading goes (the days read, the streak, the hours of the
// day) and the ratings. Everything comes from the library's list but the time
// spent reading, which the reader counts and GET stats returns.

import { html, useEffect, useLayoutEffect, useMemo, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { authorsLabel, coverUrl, placeholderTone } from '../format.js';
import { languageName } from '../languages.js';
import { DAY_MS, dayKey, leftOn, libraryStats, shiftDay, yearRows } from '../stats-model.js';
import { Notice } from './common.js';
import { BottomBar, Ornament, TopChrome, useWide } from './chrome.js';
import { Cover, backToStats, seriesHref } from './library.js';

// The placeholder covers' colours (app.css, .cover.placeholder.tone-N), for books with no cover of their own.
const TONES = ['#a87335', '#4f6b58', '#9a5b43', '#4d5f78', '#6f5470'];
const TONES_KEY = 'foliore.stats.tones';

// The page as it was left for a book or a series opened from it, to find it the same on the way back:
// where it was scrolled to, the year on the shelf, all the series or a few.
let place = null;
// The time read, as GET stats last gave it: on the way back the page is whole at once, in its place.
let knownTime = null;

/** Whoever signs in next sees their own numbers, from the top. */
export function forgetStats() {
  place = null;
  knownTime = null;
}

// ---- Numbers, dates and durations in the interface language ----

const formatters = new Map();
function formatter(key, build) {
  const id = `${language()}:${key}`;
  if (!formatters.has(id)) formatters.set(id, build(language()));
  return formatters.get(id);
}
const number = (value, digits = 0) => formatter(`n${digits}`, (locale) => new Intl.NumberFormat(locale, { maximumFractionDigits: digits })).format(value);
const monthName = (month, style = 'long') => formatter(`m${style}`, (locale) => new Intl.DateTimeFormat(locale, { month: style, timeZone: 'UTC' }))
  .format(new Date(Date.UTC(2000, month, 1)));
const dayLabel = (ms) => formatter('day', (locale) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long' })).format(new Date(ms));
const dayYearLabel = (ms) => formatter('dayYear', (locale) => new Intl.DateTimeFormat(locale, { dateStyle: 'medium' })).format(new Date(ms));
const leftLabel = (ms, withYear) => formatter(withYear ? 'leftYear' : 'left', (locale) => new Intl.DateTimeFormat(locale, withYear ? { month: 'short', year: 'numeric' } : { month: 'short' })).format(new Date(ms));
const weekdayLabel = (ms) => formatter('weekday', (locale) => new Intl.DateTimeFormat(locale, { weekday: 'short' })).format(new Date(ms));
const unit = (value, name) => formatter(`u${name}`, (locale) => new Intl.NumberFormat(locale, { style: 'unit', unit: name, unitDisplay: 'short', maximumFractionDigits: 0 })).format(value);

/** 3725 → "1 h 2 min"; under a minute, "1 min". */
export function duration(seconds) {
  const minutes = Math.max(1, Math.round(seconds / 60));
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  if (!hours) return unit(rest, 'minute');
  return rest ? `${unit(hours, 'hour')} ${unit(rest, 'minute')}` : unit(hours, 'hour');
}

/** The first day of the week where the interface's language is spoken: 0 Sunday, 1 Monday. */
function weekStart() {
  try {
    const locale = new Intl.Locale(language());
    const info = locale.getWeekInfo ? locale.getWeekInfo() : locale.weekInfo;
    if (info && info.firstDay) return info.firstDay % 7;
  } catch {
    // Older browsers: Monday, but where Sunday is usual.
  }
  return /^(en|pt|ja|zh)/.test(language()) ? 0 : 1;
}

// ---- The colour of each cover, for spines and dots ----

const tones = new Map(Object.entries(savedTones()));
let saveTimer = 0;

function savedTones() {
  try {
    const saved = JSON.parse(localStorage.getItem(TONES_KEY) || '{}');
    return saved && typeof saved === 'object' ? saved : {};
  } catch {
    return {};
  }
}

function saveTones() {
  clearTimeout(saveTimer);
  saveTimer = setTimeout(() => {
    // Only the covers still in some library: a few hundred short strings at most.
    const entries = [...tones.entries()].slice(-2000);
    try { localStorage.setItem(TONES_KEY, JSON.stringify(Object.fromEntries(entries))); } catch { /* full: not kept */ }
  }, 400);
}

/** The colour that covers most of a picture: the fullest bucket of a small copy, averaged. */
function dominant(image) {
  const width = 24;
  const height = 36;
  const canvas = document.createElement('canvas');
  canvas.width = width;
  canvas.height = height;
  const context = canvas.getContext('2d', { willReadFrequently: true });
  context.drawImage(image, 0, 0, width, height);
  const { data } = context.getImageData(0, 0, width, height);
  const buckets = new Map();
  for (let i = 0; i < data.length; i += 4) {
    const key = ((data[i] >> 4) << 8) | ((data[i + 1] >> 4) << 4) | (data[i + 2] >> 4);
    const bucket = buckets.get(key) || [0, 0, 0, 0];
    bucket[0] += data[i];
    bucket[1] += data[i + 1];
    bucket[2] += data[i + 2];
    bucket[3] += 1;
    buckets.set(key, bucket);
  }
  let best = null;
  for (const bucket of buckets.values()) if (!best || bucket[3] > best[3]) best = bucket;
  const hex = (value) => Math.round(value / best[3]).toString(16).padStart(2, '0');
  return `#${hex(best[0])}${hex(best[1])}${hex(best[2])}`;
}

/** Each book's colour: its cover's, once measured (kept in this browser), else its placeholder's. */
function useTones(books) {
  const [, setVersion] = useState(0);
  useEffect(() => {
    let alive = true;
    const missing = books.filter((book) => book.cover && !tones.has(book.cover));
    let next = 0;
    // A few at a time: the covers are small and usually in the browser's cache already.
    const work = () => {
      if (!alive || next >= missing.length) return;
      const book = missing[next++];
      const image = new Image();
      image.decoding = 'async';
      image.onload = () => {
        try {
          tones.set(book.cover, dominant(image));
          saveTones();
          if (alive) setVersion((value) => value + 1);
        } catch {
          // A picture the canvas cannot read keeps the placeholder's colour.
        }
        work();
      };
      image.onerror = work;
      image.src = coverUrl(book.id, book.cover);
    };
    for (let i = 0; i < 4; i++) work();
    return () => { alive = false; };
  }, [books]);
  return (book) => (book.cover && tones.get(book.cover)) || TONES[placeholderTone(book.id)];
}

// ---- The tip that names what is under the pointer ----

// A tip waits a little before it shows (TIP_WAIT), as every tooltip does; once one is in sight, the next shows at once.
const TIP_WAIT = 500;
const TIP_WARM = 300;

function useTip() {
  const [tip, setTip] = useState(null);
  const area = useRef(null);
  const timer = useRef(0);
  const hidden = useRef(0);
  const shown = useRef(false);
  useEffect(() => () => clearTimeout(timer.current), []);
  const show = (event, content) => {
    const box = area.current?.getBoundingClientRect();
    const target = event.currentTarget.getBoundingClientRect();
    if (!box) return;
    const below = target.top < 150;
    const next = { content, x: target.left + target.width / 2 - box.left, y: (below ? target.bottom : target.top) - box.top, below };
    clearTimeout(timer.current);
    const put = () => {
      shown.current = true;
      setTip(next);
    };
    if (shown.current || performance.now() - hidden.current < TIP_WARM) put();
    else timer.current = setTimeout(put, TIP_WAIT);
  };
  const hide = () => {
    clearTimeout(timer.current);
    if (shown.current) hidden.current = performance.now();
    shown.current = false;
    setTip(null);
  };
  const props = (content) => ({
    onMouseEnter: (event) => show(event, content),
    onMouseLeave: hide,
    onFocus: (event) => show(event, content),
    onBlur: hide,
  });
  return { tip, area, props, show, hide };
}

function Tip({ tip, area }) {
  const ref = useRef(null);
  const [shift, setShift] = useState(0);
  useLayoutEffect(() => {
    if (!tip || !ref.current || !area.current) return;
    const own = ref.current.getBoundingClientRect();
    const box = area.current.getBoundingClientRect();
    const left = box.left + tip.x - own.width / 2;
    const room = document.documentElement.clientWidth - 12;
    setShift(left < 12 ? 12 - left : left + own.width > room ? room - (left + own.width) : 0);
  }, [tip]);
  if (!tip) return null;
  return html`
    <div ref=${ref} class=${`stats-tip ${tip.below ? 'below' : ''}`} role="tooltip"
      style=${{ left: `${tip.x + shift}px`, top: `${tip.y}px` }}>${tip.content}</div>`;
}

function BookTip({ book, lines }) {
  return html`
    <div class="stats-tip-book">
      <span class="stats-tip-cover">
        <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
      </span>
      <span class="stats-tip-text">
        <strong>${book.title}</strong>
        ${authorsLabel(book.authors) && html`<span>${authorsLabel(book.authors)}</span>`}
        ${lines.filter(Boolean).map((line) => html`<span class="muted">${line}</span>`)}
      </span>
    </div>`;
}

// ---- Pieces ----

const FIVE = [1, 2, 3, 4, 5];

/** A rating, or an average of them, in the stars of the book's page. */
function Stars({ value, size = 'small' }) {
  const row = FIVE.map((n) => html`<span key=${n} class="icon icon-star"></span>`);
  // The whole stars and their gaps, then the part of the next one.
  const whole = Math.floor(value);
  const width = `calc(${whole} * (var(--star) + 1px) + ${(value - whole).toFixed(3)} * var(--star))`;
  return html`
    <span class=${`stars ${size}`} role="img" aria-label=${t('rating.value', { count: number(value, 1) })}>
      <span class="stars-track" aria-hidden="true">${row}</span>
      <span class="stars-fill" aria-hidden="true" style=${{ width }}>${row}</span>
    </span>`;
}

/** Up to three covers in a fan, the first in front. */
function Fan({ books }) {
  const shown = books.slice(0, 3);
  return html`
    <span class=${`stats-fan n${shown.length}`} aria-hidden="true">
      ${shown.slice().reverse().map((book) => html`
        <span class="stats-fan-cover" key=${book.id}>
          <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
        </span>`)}
    </span>`;
}

function Section({ title, aside = null, className = '', children }) {
  return html`
    <section class=${`stats-section ${className}`}>
      <${Ornament} className="stats-ornament" />
      <header class="stats-head">
        <h2>${title}</h2>
        ${aside}
      </header>
      ${children}
    </section>`;
}

/** Ranked bars: one per part, largest first, a figure at each end. */
function Bars({ rows, tipFor = null, tip }) {
  const max = Math.max(1, ...rows.map((row) => row.count));
  return html`
    <ol class="stats-bars">
      ${rows.map((row) => html`
        <li key=${row.key} class="stats-bar-row" ...${tipFor ? tip.props(tipFor(row)) : {}} tabindex=${tipFor ? 0 : undefined}>
          <span class="stats-bar-label">${row.label}</span>
          <span class="stats-bar-track"><span class="stats-bar" style=${{ width: `${Math.max(2, (row.count / max) * 100)}%` }}></span></span>
          <span class="stats-bar-value">${number(row.count)}</span>
        </li>`)}
    </ol>`;
}

// ---- Sections ----

function Figures({ stats }) {
  const figures = [
    { key: 'books', value: stats.total },
    { key: 'read', value: stats.finished },
    { key: 'reading', value: stats.reading.length },
    stats.abandoned.length > 0 && { key: 'abandoned', value: stats.abandoned.length },
    { key: 'authors', value: stats.authors.length },
    { key: 'series', value: stats.series.length },
  ].filter(Boolean);
  if (stats.time.total > 0) figures.push({ key: 'hours', value: Math.round(stats.time.total / 3600) });
  return html`
    <dl class=${`stats-figures n${figures.length}`}>
      ${figures.map((figure) => html`
        <div class="stats-figure" key=${figure.key}>
          <dt>${t(`stats.figure.${figure.key}`, { count: figure.value })}</dt>
          <dd>${number(figure.value)}</dd>
        </div>`)}
    </dl>`;
}

function ReadingNow({ books }) {
  return html`
    <${Section} title=${t('stats.readingNow')} className="stats-now">
      <ul class="stats-now-list">
        ${books.slice(0, 6).map((book) => {
          const percent = Math.floor((book.reading.fraction || 0) * 100);
          return html`
            <li key=${book.id}>
              <a class="stats-now-book" href=${`#/book/${encodeURIComponent(book.id)}`}>
                <span class="stats-now-cover">
                  <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
                </span>
                <span class="stats-now-progress" aria-hidden="true"><span style=${{ width: `${percent}%` }}></span></span>
                <span class="stats-now-title">${book.title}</span>
                <span class="stats-now-meta">${t('stats.percent', { percent })}</span>
              </a>
            </li>`;
        })}
      </ul>
    <//>`;
}

/**
 * The books abandoned, the last left first, in a short list: each with how far
 * it got and the month it was left (when it was read here).
 */
function Abandoned({ books, now, kept }) {
  const [all, setShownAll] = useState(kept.allAbandoned);
  const setAll = (value) => {
    kept.allAbandoned = value;
    setShownAll(value);
  };
  const thisYear = new Date(now).getFullYear();
  const shown = all ? books : books.slice(0, 6);
  return html`
    <${Section} title=${t('stats.abandoned')} className="stats-abandoned">
      <ol class="stats-left-list">
        ${shown.map((book) => {
          const percent = Math.floor((book.reading.fraction || 0) * 100);
          const at = leftOn(book);
          const meta = [
            percent > 0 && t('stats.percent', { percent }),
            at !== null && leftLabel(at, new Date(at).getFullYear() !== thisYear),
          ].filter(Boolean).join(' · ');
          return html`
            <li key=${book.id}>
              <a class="stats-left" href=${`#/book/${encodeURIComponent(book.id)}`}>
                <span class="stats-left-cover">
                  <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
                </span>
                <span class="stats-left-text">
                  <strong>${book.title}</strong>
                  <span class="muted">${[authorsLabel(book.authors), meta].filter(Boolean).join(' · ')}</span>
                </span>
              </a>
            </li>`;
        })}
      </ol>
      ${books.length > 6 && html`
        <button type="button" class="link-button stats-more" onClick=${() => setAll(!all)}>
          ${all ? t('stats.showFewer') : t('stats.showAll', { count: books.length })}
        </button>`}
    <//>`;
}

/** A stable small number from a text, for each spine's own width and lean. */
function wobble(text, range) {
  let hash = 7;
  for (const char of String(text)) hash = (hash * 33 + char.codePointAt(0)) >>> 0;
  return (hash % 1000) / 1000 * range;
}

function YearShelf({ stats, tone, tip, now, kept }) {
  // The years with a book read, or abandoned.
  const years = [...new Set([...stats.years.keys(), ...stats.left.keys()])].sort((a, b) => a - b);
  const thisYear = new Date(now).getFullYear();
  if (!years.includes(thisYear)) years.push(thisYear);
  const [year, setShownYear] = useState(years.includes(kept.year) ? kept.year : years[years.length - 1]);
  const setYear = (value) => {
    kept.year = value;
    setShownYear(value);
  };
  const months = stats.years.get(year) || Array.from({ length: 12 }, () => []);
  // The books abandoned that year lie on the piles of the month they were left, apart from the count.
  const left = stats.left.get(year) || Array.from({ length: 12 }, () => []);
  const count = months.reduce((sum, month) => sum + month.length, 0);
  const leftCount = left.reduce((sum, month) => sum + month.length, 0);
  const max = Math.max(3, ...months.map((month, i) => month.length + left[i].length));
  // Spines get thinner when a month holds many books; the shelf is as tall as its tallest pile.
  const spine = Math.max(5, Math.min(14, Math.floor((176 - (max - 1) * 2) / max)));
  const shelf = max * (spine + 2) + 26;
  const index = years.indexOf(year);
  const elapsed = year === thisYear ? new Date(now).getMonth() + 1 : 12;
  const busiest = months.reduce((best, month, i) => (month.length > (best ? months[best].length : 0) ? i : best), null);
  const spans = months.flat().map(({ book, at }) => {
    const counted = stats.time.perBook.get(book.id);
    return counted && counted.first <= at ? Math.round((shiftDay(at, 0) - shiftDay(counted.first, 0)) / DAY_MS) + 1 : null;
  }).filter((value) => value !== null);
  const facts = [
    { value: number(count / elapsed, 1), label: t('stats.perMonth') },
    busiest !== null && { value: monthName(busiest), label: t('stats.busiestMonth', { count: months[busiest].length }) },
    spans.length > 0 && { value: t('stats.days', { count: Math.round(spans.reduce((a, b) => a + b, 0) / spans.length) }), label: t('stats.perBook') },
  ].filter(Boolean);

  const aside = years.length > 1 && html`
    <div class="stats-year-switch">
      <button type="button" class="stats-step" aria-label=${t('stats.previousYear')} disabled=${index <= 0} onClick=${() => setYear(years[index - 1])}>
        <span class="icon icon-chevron-left" aria-hidden="true"></span>
      </button>
      <button type="button" class="stats-step" aria-label=${t('stats.nextYear')} disabled=${index >= years.length - 1} onClick=${() => setYear(years[index + 1])}>
        <span class="icon icon-chevron-right" aria-hidden="true"></span>
      </button>
    </div>`;

  return html`
    <${Section} title=${t('stats.readIn', { year })} aside=${aside} className="stats-year">
      <div class="stats-year-body">
        <div class="stats-year-total">
          <strong>${number(count)}</strong>
          <span>${t('stats.booksRead', { count })}</span>
          ${leftCount > 0 && html`<span class="stats-year-left">${t('stats.abandonedCount', { count: leftCount })}</span>`}
        </div>
        <div class="stats-shelf" role="list" style=${{ '--spine': `${spine}px`, height: `${shelf}px` }}>
          ${months.map((month, i) => {
            const future = year === thisYear && i > new Date(now).getMonth();
            return html`
              <div class=${`stats-month ${future ? 'future' : ''} ${year === thisYear && i === new Date(now).getMonth() ? 'current' : ''}`} role="listitem" key=${i}>
                <span class="stats-pile">
                  ${month.length > 0 && html`<span class="stats-pile-count">${number(month.length)}</span>`}
                  ${left[i].slice().reverse().map(({ book, at }) => {
                    const percent = Math.floor((book.reading.fraction || 0) * 100);
                    const counted = stats.time.perBook.get(book.id);
                    const lines = [
                      t('stats.abandonedOn', { date: dayLabel(at) }),
                      [percent > 0 && t('stats.percent', { percent }), counted && t('stats.readFor', { time: duration(counted.seconds) })].filter(Boolean).join(' · '),
                    ];
                    return html`
                      <a key=${book.id} class="stats-spine abandoned" href=${`#/book/${encodeURIComponent(book.id)}`}
                        aria-label=${`${book.title}, ${t('stats.abandonedOn', { date: dayLabel(at) })}`}
                        style=${{ '--tone': tone(book), width: `${70 + wobble(book.id, 24)}%`, marginLeft: `${wobble(book.title, 12) - 6}%` }}
                        ...${tip.props(html`<${BookTip} book=${book} lines=${lines} />`)}></a>`;
                  })}
                  ${month.slice().reverse().map(({ book, at }) => {
                    const counted = stats.time.perBook.get(book.id);
                    const lines = [
                      t('stats.finishedOn', { date: dayLabel(at) }),
                      counted && t('stats.readFor', { time: duration(counted.seconds) }),
                    ];
                    return html`
                      <a key=${book.id} class="stats-spine" href=${`#/book/${encodeURIComponent(book.id)}`}
                        aria-label=${`${book.title}, ${t('stats.finishedOn', { date: dayLabel(at) })}`}
                        style=${{ '--tone': tone(book), width: `${70 + wobble(book.id, 24)}%`, marginLeft: `${wobble(book.title, 12) - 6}%` }}
                        ...${tip.props(html`<${BookTip} book=${book} lines=${[...lines, Number.isInteger(book.rating) && html`<${Stars} value=${book.rating} />`]} />`)}></a>`;
                  })}
                </span>
                <span class="stats-month-name" title=${monthName(i)}>
                  <span class="wide-only">${monthName(i, 'short').replace('.', '')}</span><span class="narrow-only">${monthName(i, 'narrow')}</span>
                </span>
              </div>`;
          })}
        </div>
        ${facts.length > 0 && html`
          <dl class="stats-facts">
            ${facts.map((fact) => html`<div key=${fact.label}><dt>${fact.label}</dt><dd>${fact.value}</dd></div>`)}
          </dl>`}
      </div>
    <//>`;
}

const LEVELS = [15 * 60, 30 * 60, 60 * 60];
function level(seconds, known) {
  if (seconds > 0) return 1 + LEVELS.filter((limit) => seconds >= limit).length;
  return known ? 1 : 0;
}

function Rhythm({ stats, books, tip, now, wide }) {
  const scroller = useRef(null);
  const first = weekStart();
  const today = shiftDay(now, 0);
  const offset = (new Date(today).getDay() - first + 7) % 7;
  const weeks = 53;
  const start = shiftDay(today, -(offset + (weeks - 1) * 7));
  const columns = [];
  for (let w = 0; w < weeks; w++) {
    const days = [];
    for (let d = 0; d < 7; d++) {
      const at = shiftDay(start, w * 7 + d);
      days.push(at > today ? null : at);
    }
    columns.push(days);
  }
  useLayoutEffect(() => {
    if (scroller.current) scroller.current.scrollLeft = scroller.current.scrollWidth;
  }, [wide]);

  const tiles = [
    { key: 'streak', value: t('stats.days', { count: stats.time.current }), label: t('stats.currentStreak') },
    { key: 'longest', value: t('stats.days', { count: stats.time.longest }), label: t('stats.longestStreak') },
    stats.time.total > 0 && { key: 'week', value: duration(stats.time.lastWeek), label: t('stats.lastWeek') },
    stats.time.year > 0 && { key: 'year', value: duration(stats.time.year), label: t('stats.thisYear', { year: new Date(now).getFullYear() }) },
  ].filter(Boolean);

  const peakHour = stats.time.hours.reduce((best, value, hour) => (value > stats.time.hours[best] ? hour : best), 0);
  const peak = stats.time.hours[peakHour];
  const weekOrder = [0, 1, 2, 3, 4, 5, 6].map((d) => (first + d) % 7);
  const peakDay = weekOrder.reduce((best, day) => (stats.time.weekdays[day] > stats.time.weekdays[best] ? day : best), weekOrder[0]);
  // A Sunday, a Monday... to name the days of the week.
  const sunday = new Date(2023, 0, 1).getTime();
  // "22h" where the language writes the hour as a bare number (pt, es, it); "10 PM", "22 Uhr" elsewhere.
  const hourLabel = (hour) => {
    const text = formatter('hour', (locale) => new Intl.DateTimeFormat(locale, { hour: 'numeric' })).format(new Date(2000, 0, 1, hour));
    return /^\d+$/.test(text) ? `${Number(text)}h` : text;
  };

  const cellTip = (at) => {
    const day = stats.time.days.get(dayKey(at));
    if (!day) {
      return html`<div class="stats-tip-line"><strong>${dayYearLabel(at)}</strong>
        <span class="muted">${stats.time.readDays.has(dayKey(at)) ? t('stats.readThatDay') : t('stats.noReading')}</span></div>`;
    }
    const titles = [...day.books.entries()].sort((a, b) => b[1] - a[1])
      .map(([id]) => stats.byId.get(id)?.title).filter(Boolean);
    return html`<div class="stats-tip-line"><strong>${dayYearLabel(at)}</strong>
      <span>${duration(day.seconds)}</span>
      ${titles.length > 0 && html`<span class="muted">${titles.join(' · ')}</span>`}</div>`;
  };

  return html`
    <${Section} title=${t('stats.rhythm')} className="stats-rhythm">
      <dl class="stats-tiles">
        ${tiles.map((tile) => html`<div key=${tile.key}><dt>${tile.label}</dt><dd>${tile.value}</dd></div>`)}
      </dl>
      <div class="stats-calendar-wrap" ref=${scroller}>
        <div class="stats-calendar" style=${{ '--weeks': weeks }}>
          <div class="stats-calendar-months" aria-hidden="true">
            ${columns.map((days, w) => {
              // A month's name over the week of its first day.
              const first = days.find((at) => at !== null && new Date(at).getDate() === 1);
              return html`<span key=${w}>${first !== undefined && w < weeks - 1 ? monthName(new Date(first).getMonth(), 'short').replace('.', '') : ''}</span>`;
            })}
          </div>
          <div class="stats-calendar-days" aria-hidden="true">
            ${[1, 3, 5].map((row) => html`<span key=${row} style=${{ gridRow: row + 1 }}>${weekdayLabel(shiftDay(start, row)).replace('.', '')}</span>`)}
          </div>
          <div class="stats-calendar-grid" role="grid" aria-label=${t('stats.rhythm')}>
            ${columns.map((days, w) => days.map((at, d) => (at === null ? null : html`
              <span key=${`${w}-${d}`} class=${`stats-day l${level(stats.time.days.get(dayKey(at))?.seconds || 0, stats.time.readDays.has(dayKey(at)))}`}
                style=${{ gridColumn: w + 1, gridRow: d + 1 }} tabindex="-1"
                onClick=${(event) => tip.show(event, cellTip(at))} ...${tip.props(cellTip(at))}></span>`)))}
          </div>
        </div>
      </div>
      <div class="stats-legend" aria-hidden="true">
        <span>${t('stats.less')}</span>
        ${[0, 1, 2, 3, 4].map((value) => html`<span key=${value} class=${`stats-day l${value}`}></span>`)}
        <span>${t('stats.more')}</span>
      </div>
      ${peak > 0 && html`
        <div class="stats-when">
          <div class="stats-hours">
            <h3>${t('stats.hours')}</h3>
            <div class="stats-columns hours">
              ${stats.time.hours.map((value, hour) => html`
                <span key=${hour} class=${`stats-column ${hour === peakHour ? 'peak' : ''}`} tabindex="0"
                  ...${tip.props(html`<div class="stats-tip-line"><strong>${hourLabel(hour)}</strong><span>${duration(value)}</span></div>`)}>
                  <span style=${{ height: `${Math.max(value > 0 ? 4 : 0, (value / peak) * 100)}%` }}></span>
                  ${hour === peakHour && html`<em>${hourLabel(hour)}</em>`}
                </span>`)}
            </div>
            <div class="stats-columns-axis" aria-hidden="true">
              ${[0, 6, 12, 18].map((hour) => html`<span key=${hour} style=${{ left: `${(hour / 24) * 100}%` }}>${hourLabel(hour)}</span>`)}
            </div>
          </div>
          <div class="stats-weekdays">
            <h3>${t('stats.weekdays')}</h3>
            <div class="stats-columns days">
              ${weekOrder.map((day) => {
                const value = stats.time.weekdays[day];
                const name = weekdayLabel(shiftDay(sunday, day)).replace('.', '');
                return html`
                  <span key=${day} class=${`stats-column ${day === peakDay ? 'peak' : ''}`} tabindex="0"
                    ...${tip.props(html`<div class="stats-tip-line"><strong>${name}</strong><span>${duration(value)}</span></div>`)}>
                    <span style=${{ height: `${Math.max(value > 0 ? 4 : 0, (value / Math.max(1, stats.time.weekdays[peakDay])) * 100)}%` }}></span>
                  </span>`;
              })}
            </div>
            <div class="stats-columns-names" aria-hidden="true">
              ${weekOrder.map((day) => html`<span key=${day} class=${day === peakDay ? 'peak' : ''}>${weekdayLabel(shiftDay(sunday, day)).replace('.', '')}</span>`)}
            </div>
          </div>
        </div>`}
    <//>`;
}

function Ratings({ stats }) {
  const { ratings } = stats;
  const max = Math.max(1, ...ratings.counts);
  return html`
    <${Section} title=${t('stats.ratings')} className="stats-ratings">
      <div class="stats-ratings-body">
        <div class="stats-average">
          <strong>${number(ratings.average, 1)}</strong>
          <${Stars} value=${ratings.average} size="large" />
          <span class="muted">${t('stats.rated', { count: ratings.count })}</span>
        </div>
        <ol class="stats-bars stats-rating-bars">
          ${[5, 4, 3, 2, 1].map((value) => html`
            <li key=${value} class="stats-bar-row">
              <span class="stats-bar-label">${value} <span class="star" aria-hidden="true">★</span></span>
              <span class="stats-bar-track"><span class="stats-bar" style=${{ width: `${(ratings.counts[value - 1] / max) * 100}%` }}></span></span>
              <span class="stats-bar-value">${number(ratings.counts[value - 1])}</span>
            </li>`)}
        </ol>
        ${ratings.best.length > 0 && html`
          <div class="stats-best">
            <h3>${t('stats.favourites')}</h3>
            <ul>
              ${ratings.best.slice(0, 6).map((book) => html`
                <li key=${book.id}>
                  <a href=${`#/book/${encodeURIComponent(book.id)}`} title=${book.title}>
                    <${Cover} title=${book.title} authors=${book.authors} src=${coverUrl(book.id, book.cover)} toneKey=${book.id} />
                  </a>
                </li>`)}
            </ul>
          </div>`}
      </div>
    <//>`;
}

function People({ stats, kept }) {
  const [allSeries, setShownSeries] = useState(kept.allSeries);
  const setAllSeries = (value) => {
    kept.allSeries = value;
    setShownSeries(value);
  };
  const authors = stats.authors.slice(0, 6);
  const series = allSeries ? stats.series : stats.series.slice(0, 6);
  return html`
    <div class="stats-pair">
      ${authors.length > 0 && html`
        <${Section} title=${t('stats.authors')} className="stats-authors">
          <ol class="stats-people">
            ${authors.map((author) => html`
              <li key=${author.key} class="stats-person">
                <${Fan} books=${author.books} />
                <span class="stats-person-text">
                  <strong>${author.label}</strong>
                  <span class="muted">${t('stats.bookCount', { count: author.count })}${author.read > 0 ? ` · ${t('stats.readCount', { count: author.read })}` : ''}</span>
                </span>
                <span class="stats-meter" aria-hidden="true"><span style=${{ width: `${(author.read / author.count) * 100}%` }}></span></span>
              </li>`)}
          </ol>
        <//>`}
      ${stats.series.length > 0 && html`
        <${Section} title=${t('stats.series')} className="stats-series">
          <ol class="stats-people">
            ${series.map((entry) => html`
              <li key=${entry.key}>
                <a class="stats-person" href=${seriesHref(entry.label)}>
                  <${Fan} books=${entry.books} />
                  <span class="stats-person-text">
                    <strong>${entry.label}${entry.read === entry.count && html`<span class="icon icon-done stats-done" role="img" aria-label=${t('stats.seriesDone')}></span>`}</strong>
                    <span class="muted">${t('stats.ofRead', { read: entry.read, count: entry.count })}</span>
                  </span>
                  <span class="stats-volumes" aria-hidden="true">
                    ${entry.books.map((book) => {
                      const done = book.reading && book.reading.finishedAt && !(book.reading.lastReadAt > book.reading.finishedAt && book.reading.fraction < 0.995);
                      const part = !done && book.reading && book.reading.lastReadAt ? book.reading.fraction || 0 : 0;
                      return html`<span key=${book.id} class=${done ? 'done' : ''}>${part > 0 && html`<span style=${{ width: `${part * 100}%` }}></span>`}</span>`;
                    })}
                  </span>
                </a>
              </li>`)}
          </ol>
          ${stats.series.length > 6 && html`
            <button type="button" class="link-button stats-more" onClick=${() => setAllSeries(!allSeries)}>
              ${allSeries ? t('stats.showFewer') : t('stats.showAll', { count: stats.series.length })}
            </button>`}
        <//>`}
    </div>`;
}

function Collection({ stats, tone, tip, wide, kept }) {
  const languages = stats.languages.map((row) => ({ ...row, label: languageName(row.label) }));
  const shownLanguages = languages.length > 6
    ? [...languages.slice(0, 5), { key: 'other', label: t('stats.other'), count: languages.slice(5).reduce((sum, row) => sum + row.count, 0) }]
    : languages;
  const tags = stats.tags.slice(0, 8);
  const published = stats.published;
  return html`
    <div class="stats-pair">
      ${shownLanguages.length > 0 && html`
        <${Section} title=${t('stats.languages')} className="stats-languages">
          <${Bars} rows=${shownLanguages} tip=${tip} />
        <//>`}
      ${tags.length > 0 && html`
        <${Section} title=${t('stats.genres')} className="stats-genres">
          <${Bars} rows=${tags} tip=${tip} />
        <//>`}
    </div>
    ${published.length > 1 && (wide
      ? html`<${Timeline} entries=${published} tone=${tone} tip=${tip} />`
      : html`<${TouchTimeline} entries=${published} tone=${tone} kept=${kept} />`)}`;
}

/** When the books came out: one dot per book, piled by year, the axis marked by decade or more. */
function Timeline({ entries, tone, tip }) {
  const from = Math.floor(entries[0].year / 10) * 10;
  const to = Math.floor(entries[entries.length - 1].year / 10) * 10 + 10;
  // A pile per year; the axis keeps its decades.
  const years = new Map();
  for (const entry of entries) {
    if (!years.has(entry.year)) years.set(entry.year, []);
    years.get(entry.year).push(entry);
  }
  const span = Math.max(10, to - from);
  const position = (year) => `${((year - from) / span) * 100}%`;
  const step = span > 300 ? 100 : span > 120 ? 50 : span > 50 ? 20 : 10;
  const ticks = [];
  for (let year = Math.ceil(from / step) * step; year <= to; year += step) ticks.push(year);
  const oldest = entries[0];
  const newest = entries[entries.length - 1];
  const tallest = Math.max(...[...years.values()].map((list) => list.length));
  return html`
    <${Section} title=${t('stats.published')} className="stats-timeline">
      <div class="stats-timeline-plot" style=${{ '--years': span, '--rows': Math.max(4, tallest) }}>
        <div class="stats-timeline-chart">
          ${[...years.entries()].map(([year, list]) => html`
            <span key=${year} class="stats-timeline-year" style=${{ left: position(year + 0.5) }}>
              ${list.map(({ book }) => html`
                <a key=${book.id} class="stats-dot" href=${`#/book/${encodeURIComponent(book.id)}`} style=${{ '--tone': tone(book) }}
                  aria-label=${`${book.title}, ${year}`} ...${tip.props(html`<${BookTip} book=${book} lines=${[String(year)]} />`)}></a>`)}
            </span>`)}
        </div>
        <div class="stats-timeline-axis" aria-hidden="true">
          ${ticks.map((year) => html`<span key=${year} style=${{ left: position(year) }}>${year}</span>`)}
        </div>
      </div>
      <p class="stats-ends">
        <span><strong>${oldest.book.title}</strong> <span class="muted">${oldest.year}</span></span>
        <span><strong>${newest.book.title}</strong> <span class="muted">${newest.year}</span></span>
      </p>
    <//>`;
}

// ---- The years of publication on a phone or a tablet held upright ----
// The chart runs down the screen, a row for a year or a few, with dots a finger can see. A touch on it
// shows the nearest book in a card of covers; a finger held on it (or moved sideways) runs through the
// books, and once it lets go the card's covers slide through all of them, in the order they came out.

// How long a finger rests on the chart before it runs through the books; moved further first, it scrolls the page.
const HOLD_MS = 280;
const HOLD_SLOP = 8;
// The card's covers: each one's room in the row, and the one in the middle a little larger.
const FLIP_PITCH = 66;

function TouchTimeline({ entries, tone, kept }) {
  const at = (id) => entries.findIndex((entry) => entry.book.id === id);
  const [chosen, setChosen] = useState(() => (kept.published ? at(kept.published.id) : -1));
  const [card, setCard] = useState(() => (kept.published && at(kept.published.id) >= 0 ? kept.published.top : null));
  const [holding, setHolding] = useState(false);
  const chart = useRef(null);
  const cardRef = useRef(null);
  const latest = useRef({});
  latest.current = { chosen, card, entries };

  const choose = (index, top = latest.current.card) => {
    setChosen(index);
    setCard(top);
    kept.published = index >= 0 ? { id: latest.current.entries[index].book.id, top } : null;
  };

  // Where the card goes: above the finger, or under it when there is no room above (the hand is below it).
  const cardTop = (clientY) => {
    const page = chart.current?.closest('.page-body');
    if (!page) return 0;
    const height = cardRef.current?.offsetHeight || 236;
    const header = document.querySelector('.top-chrome')?.getBoundingClientRect().bottom ?? 0;
    const box = page.getBoundingClientRect();
    const above = clientY - height - 28;
    return (above > header + 8 ? above : clientY + 36) - box.top;
  };

  useEffect(() => {
    const element = chart.current;
    if (!element) return undefined;
    let timer = 0;
    let start = null;
    let running = false;
    let dots = [];
    // The dots' places, measured once a touch starts (the page does not move while a finger runs through them).
    const measure = () => {
      dots = [...element.querySelectorAll('.stats-dot')].map((dot) => {
        const box = dot.getBoundingClientRect();
        return { index: Number(dot.dataset.index), x: box.left + box.width / 2, y: box.top + box.height / 2 };
      });
    };
    const nearest = (x, y) => {
      let best = -1;
      let distance = Infinity;
      for (const dot of dots) {
        // The rows count more than the side: the finger stays on its row as it moves along it.
        const d = Math.hypot(dot.x - x, (dot.y - y) * 1.6);
        if (d < distance) {
          distance = d;
          best = dot.index;
        }
      }
      return best;
    };
    const pick = (x, y) => {
      const index = nearest(x, y);
      if (index < 0) return;
      if (index !== latest.current.chosen && running) navigator.vibrate?.(4);
      // The card follows the finger up and down.
      choose(index, cardTop(y));
    };
    const run = (x, y) => {
      running = true;
      setHolding(true);
      navigator.vibrate?.(10);
      pick(x, y);
    };
    const touchStart = (event) => {
      if (event.touches.length !== 1) return;
      const touch = event.touches[0];
      start = { x: touch.clientX, y: touch.clientY };
      measure();
      clearTimeout(timer);
      timer = setTimeout(() => { if (start) run(start.x, start.y); }, HOLD_MS);
    };
    const touchMove = (event) => {
      const touch = event.touches[0];
      if (running) {
        event.preventDefault();
        pick(touch.clientX, touch.clientY);
        return;
      }
      if (!start) return;
      const dx = Math.abs(touch.clientX - start.x);
      const dy = Math.abs(touch.clientY - start.y);
      if (dx > HOLD_SLOP && dx > dy * 1.5) {
        // Sideways: nothing to scroll there, the finger runs through the books at once.
        clearTimeout(timer);
        event.preventDefault();
        run(touch.clientX, touch.clientY);
      } else if (dx > HOLD_SLOP || dy > HOLD_SLOP) {
        // A scroll of the page.
        clearTimeout(timer);
        start = null;
      }
    };
    const touchEnd = (event) => {
      clearTimeout(timer);
      if (running) {
        running = false;
        setHolding(false);
        // No click after the run.
        if (event.cancelable) event.preventDefault();
      }
      start = null;
    };
    // A tap (or a click, on a narrow window): the nearest book, or the one a screen reader named.
    const click = (event) => {
      event.preventDefault();
      const named = event.target.closest?.('.stats-dot');
      if (named && !event.detail) {
        const box = named.getBoundingClientRect();
        choose(Number(named.dataset.index), cardTop(box.top));
        return;
      }
      measure();
      pick(event.clientX, event.clientY);
    };
    const menu = (event) => event.preventDefault();
    element.addEventListener('touchstart', touchStart, { passive: true });
    element.addEventListener('touchmove', touchMove, { passive: false });
    element.addEventListener('touchend', touchEnd);
    element.addEventListener('touchcancel', touchEnd);
    element.addEventListener('click', click);
    element.addEventListener('contextmenu', menu);
    return () => {
      clearTimeout(timer);
      element.removeEventListener('touchstart', touchStart);
      element.removeEventListener('touchmove', touchMove);
      element.removeEventListener('touchend', touchEnd);
      element.removeEventListener('touchcancel', touchEnd);
      element.removeEventListener('click', click);
      element.removeEventListener('contextmenu', menu);
    };
  }, []);

  // Back closes the card, as it closes the menus: an entry in the history of its own, or the one it had when
  // it opens again on the way back from a book. A tap away from the card and the chart, or Esc, closes it too.
  const open = card !== null && chosen >= 0;
  useEffect(() => {
    if (!open) return undefined;
    if (!history.state?.folioreCard) history.pushState({ folioreCard: true }, '');
    const back = () => {
      // Not when a book opened from the card is what took the entry's place.
      if (location.hash === '#/stats' && !history.state?.folioreCard) choose(-1, null);
    };
    const close = () => {
      if (history.state?.folioreCard) history.back();
      else choose(-1, null);
    };
    const away = (event) => {
      if (cardRef.current?.contains(event.target) || chart.current?.contains(event.target) || event.target.closest?.('a')) return;
      close();
    };
    const key = (event) => {
      if (event.key !== 'Escape') return;
      event.preventDefault();
      event.stopPropagation();
      close();
    };
    window.addEventListener('popstate', back);
    document.addEventListener('click', away, true);
    document.addEventListener('keydown', key, true);
    return () => {
      window.removeEventListener('popstate', back);
      document.removeEventListener('click', away, true);
      document.removeEventListener('keydown', key, true);
    };
  }, [open]);

  const dot = ({ book, year, index }) => html`
    <a key=${book.id} class=${`stats-dot ${index === chosen ? 'chosen' : ''}`} data-index=${index}
      href=${`#/book/${encodeURIComponent(book.id)}`} draggable="false" aria-label=${`${book.title}, ${year}`}
      style=${{ '--tone': tone(book) }}></a>`;

  const rows = yearRows(entries);
  const chosenRow = chosen >= 0 ? rows.findIndex((row) => row.entries.some((entry) => entry.index === chosen)) : -1;
  return html`
    <${Section} title=${t('stats.published')} className="stats-timeline">
      <ol class="stats-years-down" ref=${chart}>
        ${rows.map((row, i) => html`
          <li key=${row.start} class=${`stats-years-row ${i === chosenRow ? 'chosen' : ''}`}>
            <span class="stats-years-label">${i === chosenRow ? entries[chosen].year : row.label ? row.start : ''}</span>
            <span class="stats-years-dots">${row.entries.map(dot)}</span>
          </li>`)}
      </ol>
      ${card !== null && chosen >= 0 && html`
        <${FlipCard} entries=${entries} chosen=${chosen} top=${card} holding=${holding} cardRef=${cardRef}
          onChoose=${(index) => choose(index, latest.current.card)} />`}
    <//>`;
}

/**
 * The card over the chart: the books' covers in a row, in the order they came out, the chosen one in the
 * middle, with its title, author and year. The finger on the chart moves the row; once it lets go, the row
 * slides under the finger, through all of them. The middle cover opens the book.
 */
function FlipCard({ entries, chosen, top, holding, cardRef, onChoose }) {
  const track = useRef(null);
  const fromTrack = useRef(false);
  const shown = useRef(-1);
  const frame = useRef(0);

  // Each cover larger and clearer the nearer it is to the middle.
  const shape = () => {
    const element = track.current;
    if (!element) return;
    const middle = element.scrollLeft / FLIP_PITCH;
    const from = Math.max(0, Math.floor(middle) - 4);
    const to = Math.min(entries.length - 1, Math.ceil(middle) + 4);
    for (let i = from; i <= to; i++) {
      const item = element.children[i];
      if (!item) continue;
      const distance = Math.min(Math.abs(i - middle), 3);
      item.style.transform = `scale(${(1.3 - Math.min(distance, 1) * 0.42 - Math.max(0, distance - 1) * 0.08).toFixed(3)})`;
      item.style.opacity = (1 - Math.min(distance, 2.5) * 0.26).toFixed(3);
      item.style.zIndex = String(10 - Math.round(distance * 2));
    }
  };

  useLayoutEffect(() => {
    const element = track.current;
    if (!element) return;
    if (fromTrack.current) {
      fromTrack.current = false;
      return;
    }
    const left = chosen * FLIP_PITCH;
    // At once when the card appears; sliding when the finger moves on the chart.
    if (shown.current < 0 || !holding) element.scrollLeft = left;
    else element.scrollTo({ left, behavior: 'smooth' });
    shown.current = chosen;
    shape();
  }, [chosen]);

  const scrolled = () => {
    cancelAnimationFrame(frame.current);
    frame.current = requestAnimationFrame(() => {
      shape();
      if (holding) return;
      const index = Math.max(0, Math.min(entries.length - 1, Math.round(track.current.scrollLeft / FLIP_PITCH)));
      if (index !== chosen) {
        fromTrack.current = true;
        shown.current = index;
        onChoose(index);
      }
    });
  };

  const { book, year } = entries[chosen];
  return html`
    <div class=${`stats-flip ${holding ? 'holding' : ''}`} ref=${cardRef} style=${{ top: `${top}px` }}>
      <div class="stats-flip-track" ref=${track} onScroll=${scrolled}>
        ${entries.map((entry, i) => html`
          <a key=${entry.book.id} class="stats-flip-item" href=${`#/book/${encodeURIComponent(entry.book.id)}`}
            aria-label=${`${entry.book.title}, ${entry.year}`} tabindex=${i === chosen ? 0 : -1}
            onClick=${(event) => {
              if (i === chosen) return;
              event.preventDefault();
              track.current.scrollTo({ left: i * FLIP_PITCH, behavior: 'smooth' });
            }}>
            <${Cover} title=${entry.book.title} authors=${entry.book.authors} src=${coverUrl(entry.book.id, entry.book.cover)} toneKey=${entry.book.id} />
          </a>`)}
      </div>
      <a class="stats-flip-text" href=${`#/book/${encodeURIComponent(book.id)}`}>
        <strong>${book.title}</strong>
        <span class="muted">${[authorsLabel(book.authors), year].filter(Boolean).join(' · ')}</span>
      </a>
    </div>`;
}

// ---- The page ----

export function StatsView({ books, banner }) {
  const wide = useWide();
  const [time, setTime] = useState(knownTime);
  const [error, setError] = useState(null);
  const tip = useTip();
  const [now] = useState(() => Date.now());
  // Back from a book or a series opened here: the page as it was left. Opened otherwise: from its top.
  const [back] = useState(() => (backToStats() ? place : null));
  const kept = useRef({ year: back?.year ?? null, allSeries: back?.allSeries ?? false, allAbandoned: back?.allAbandoned ?? false, published: back?.published ?? null });

  useEffect(() => {
    let alive = true;
    api('stats').then((result) => {
      if (!alive) return;
      knownTime = result.time || [];
      setTime(knownTime);
    }, (failure) => { if (alive) setError(failure); });
    return () => { alive = false; };
  }, [books]);

  const list = books || [];
  const tone = useTones(list);
  const stats = useMemo(() => libraryStats(list, time || [], now, language()), [books, time, now]);
  const ready = books !== null && (time !== null || error);

  // The way back finds the page where it was, once it is all there (at once when its numbers are known).
  const placed = useRef(false);
  useLayoutEffect(() => {
    if (!ready || placed.current) return;
    placed.current = true;
    if (back && back.scroll > 0) window.scrollTo(0, back.scroll);
  }, [ready]);

  useLayoutEffect(() => {
    // As in the library: the browser's own restoring, on the way back, would scroll the book's page (still on
    // screen) to this page's place before this page is there. It is restored above instead.
    const restoring = history.scrollRestoration;
    if (restoring) history.scrollRestoration = 'manual';
    return () => {
      // By now the address is the next screen's: its entry gets the browser's restoring back.
      if (restoring) history.scrollRestoration = restoring;
      place = placed.current ? { scroll: window.scrollY, ...kept.current } : null;
    };
  }, []);

  return html`
    <${TopChrome} title=${t('nav.stats')} page="stats" />
    <section class="page-body stats" ref=${tip.area} onScroll=${tip.hide}>
      ${banner}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${!ready && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${ready && list.length === 0 && html`
        <div class="empty">
          <span class="icon icon-insights empty-icon" aria-hidden="true"></span>
          <h2>${t('stats.emptyTitle')}</h2>
          <p><a class="button" href="#/library">${t('trash.backToLibrary')}</a></p>
        </div>`}
      ${ready && list.length > 0 && html`
        <${Figures} stats=${stats} />
        ${stats.reading.length > 0 && html`<${ReadingNow} books=${stats.reading} />`}
        ${(stats.years.size > 0 || stats.left.size > 0) && html`<${YearShelf} stats=${stats} tone=${tone} tip=${tip} now=${now} kept=${kept.current} />`}
        ${stats.time.readDays.size > 0 && html`<${Rhythm} stats=${stats} books=${list} tip=${tip} now=${now} wide=${wide} />`}
        ${stats.ratings.count > 0 && html`<${Ratings} stats=${stats} />`}
        ${stats.abandoned.length > 0 && html`<${Abandoned} books=${stats.abandoned} now=${now} kept=${kept.current} />`}
        <${People} stats=${stats} kept=${kept.current} />
        <${Collection} stats=${stats} tone=${tone} tip=${tip} wide=${wide} kept=${kept.current} />`}
      <${Tip} tip=${tip.tip} area=${tip.area} />
    </section>
    <${BottomBar} active="stats" />`;
}

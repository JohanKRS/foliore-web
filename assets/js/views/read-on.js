// Read, on a book's page, and the day the reading of a book read ended. On a book not read, Read
// marks it read; on one read, it opens the day, to give or take away, and Mark as unread.

import { html, useEffect, useRef, useState } from '../lib.js';
import { language, t } from '../i18n.js';

const pad = (value) => String(value).padStart(2, '0');
/** The day of a time in this browser, as a date field holds it: "2026-12-04". */
const dayOf = (ms) => {
  const date = new Date(ms);
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};
// A day chosen is kept at its noon, in this browser's time, so that it stays that day.
const noonOf = (day) => {
  const [year, month, date] = day.split('-').map(Number);
  return new Date(year, month - 1, date, 12).getTime();
};

/** "3 October 2025". */
const longDay = (ms) => new Intl.DateTimeFormat(language(), { dateStyle: 'long' }).format(new Date(ms));

/** "3 Oct 2025", short enough to stand under Read: the words between day, month and year left out. */
export function shortDay(ms) {
  const parts = new Intl.DateTimeFormat(language(), { day: 'numeric', month: 'short', year: 'numeric' }).formatToParts(new Date(ms));
  return parts.map((part) => (part.type === 'literal' && /\p{Script=Latin}/u.test(part.value) ? ' ' : part.value))
    .join('').replace(/\s+/g, ' ').trim();
}

/**
 * Read, in one of three places: "toggle" beside the title on a phone or a tablet, the day under it;
 * "header" among a computer's header icons; "line" under the stars on a computer, a book read only,
 * saying the day. Each opens the same day, under it (above it for the line).
 */
export function ReadMark({ variant, finished, value, disabled = false, onToggle, onChange }) {
  const [open, setOpen] = useState(false);
  const [day, setDay] = useState('');
  const box = useRef(null);

  useEffect(() => {
    if (!finished) setOpen(false);
  }, [finished]);

  // A tap or click anywhere else closes it, as the account menu does.
  useEffect(() => {
    if (!open) return undefined;
    const away = (event) => {
      if (!box.current?.contains(event.target)) setOpen(false);
    };
    document.addEventListener('pointerdown', away);
    // Opened low on a phone's page, the day comes up above the bottom bar.
    const frame = requestAnimationFrame(() => box.current?.querySelector('.read-on-popup')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }));
    return () => {
      cancelAnimationFrame(frame);
      document.removeEventListener('pointerdown', away);
    };
  }, [open]);

  const press = () => {
    if (!finished) {
      onToggle();
    } else if (open) {
      setOpen(false);
    } else {
      setDay(value ? dayOf(value) : '');
      setOpen(true);
    }
  };
  const close = () => {
    setOpen(false);
    box.current?.querySelector('button')?.focus();
  };
  const save = (next) => {
    close();
    const same = next === null ? value === null : value !== null && dayOf(next) === dayOf(value);
    if (!same) onChange(next);
  };
  const unread = () => {
    close();
    onToggle();
  };
  // Esc closes the day before it leaves the page.
  const key = (event) => {
    if (event.key !== 'Escape' || !open) return;
    event.preventDefault();
    event.stopPropagation();
    close();
  };

  const said = finished ? (value ? t('book.readOn', { date: longDay(value) }) : t('book.finished')) : t('book.markRead');
  const icon = html`<span class=${`icon icon-${finished ? 'done' : 'done-outline'}`} aria-hidden="true"></span>`;
  const menu = finished ? { 'aria-expanded': open, 'aria-haspopup': 'dialog' } : {};
  const trigger = variant === 'header'
    ? html`
      <button type="button" class="chrome-button" aria-label=${said} title=${said} aria-pressed=${finished}
        disabled=${disabled} onClick=${press} ...${menu}>${icon}</button>`
    : variant === 'toggle'
      ? html`
        <button type="button" class="done-toggle" aria-pressed=${finished} title=${said}
          disabled=${disabled} onClick=${press} ...${menu}>
          ${icon}<span class="done-toggle-label">${t('book.finished')}</span>
        </button>`
      : html`
        <button type="button" class="read-on-button" disabled=${disabled} onClick=${press} ...${menu}>
          ${icon}${said}
        </button>`;

  return html`
    <div class=${`read-mark ${variant}`} ref=${box} onKeyDown=${key}>
      ${trigger}
      ${open && html`
        <form class="read-on-popup" onSubmit=${(event) => { event.preventDefault(); if (day) save(noonOf(day)); }}>
          <input type="date" value=${day} max=${dayOf(Date.now())} aria-label=${t('book.readOnField')}
            onInput=${(event) => setDay(event.currentTarget.value)} />
          <div class="read-on-actions">
            <button type="button" class="button quiet" onClick=${() => save(null)}>${t('book.noDate')}</button>
            <button type="submit" class="button primary" disabled=${!day}>${t('action.save')}</button>
          </div>
          <button type="button" class="read-on-unread" onClick=${unread}>
            <span class="icon icon-remove-done" aria-hidden="true"></span>${t('book.markUnread')}
          </button>
        </form>`}
    </div>
    ${variant === 'toggle' && finished && value && html`<span class="read-on-day">${shortDay(value)}</span>`}`;
}

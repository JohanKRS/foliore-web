// Read, on a book's page, and the day the reading of a book read ended. On a book not read, Read
// marks it read; on one read, it opens the day, to give or take away, Mark as abandoned and Mark as
// unread; on one abandoned (started and left), Mark as read and Mark as unread.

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
 * Read, or Abandoned, in one of three places: "toggle" beside the title on a phone or a tablet, the
 * day under it; "header" among a computer's header icons; "line" under the stars on a computer, a
 * book read or abandoned only, saying the day. state: 'read', 'abandoned' or 'unread'. On a book
 * not read it marks it read (onMark); on one read it opens the day, under it (above it for the
 * line), with Mark as abandoned and Mark as unread; on one abandoned, Mark as read and Mark as
 * unread. leftOn: when a book abandoned was last read, its day.
 */
export function ReadMark({ variant, state, value, leftOn = null, disabled = false, onMark, onChange }) {
  const [open, setOpen] = useState(false);
  const [day, setDay] = useState('');
  const box = useRef(null);
  const read = state === 'read';
  const abandoned = state === 'abandoned';

  useEffect(() => {
    setOpen(false);
  }, [state]);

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
    if (state === 'unread') {
      onMark('read');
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
  const mark = (status) => {
    close();
    onMark(status);
  };
  // Esc closes the day before it leaves the page.
  const key = (event) => {
    if (event.key !== 'Escape' || !open) return;
    event.preventDefault();
    event.stopPropagation();
    close();
  };

  const left = abandoned && leftOn > 0 ? leftOn : null;
  const said = read ? (value ? t('book.readOn', { date: longDay(value) }) : t('book.finished'))
    : abandoned ? (left ? t('book.abandonedOn', { date: longDay(left) }) : t('book.abandoned'))
      : t('book.markRead');
  const icon = html`<span class=${`icon icon-${read ? 'done' : abandoned ? 'abandoned' : 'done-outline'}`} aria-hidden="true"></span>`;
  const menu = state !== 'unread' ? { 'aria-expanded': open, 'aria-haspopup': 'dialog' } : {};
  const pressed = state !== 'unread';
  const trigger = variant === 'header'
    ? html`
      <button type="button" class=${`chrome-button ${abandoned ? 'abandoned' : ''}`} aria-label=${said} title=${said} aria-pressed=${pressed}
        disabled=${disabled} onClick=${press} ...${menu}>${icon}</button>`
    : variant === 'toggle'
      ? html`
        <button type="button" class=${`done-toggle ${abandoned ? 'abandoned' : ''}`} aria-pressed=${pressed} title=${said}
          disabled=${disabled} onClick=${press} ...${menu}>
          ${icon}<span class="done-toggle-label">${t(abandoned ? 'book.abandoned' : 'book.finished')}</span>
        </button>`
      : html`
        <button type="button" class=${`read-on-button ${abandoned ? 'abandoned' : ''}`} disabled=${disabled} onClick=${press} ...${menu}>
          ${icon}${said}
        </button>`;
  const choice = (status, iconName, label) => html`
    <button type="button" class="read-on-unread" onClick=${() => mark(status)}>
      <span class=${`icon icon-${iconName}`} aria-hidden="true"></span>${t(label)}
    </button>`;
  const shortLeft = left && shortDay(left);

  return html`
    <div class=${`read-mark ${variant}`} ref=${box} onKeyDown=${key}>
      ${trigger}
      ${open && read && html`
        <form class="read-on-popup" onSubmit=${(event) => { event.preventDefault(); if (day) save(noonOf(day)); }}>
          <input type="date" value=${day} max=${dayOf(Date.now())} aria-label=${t('book.readOnField')}
            onInput=${(event) => setDay(event.currentTarget.value)} />
          <div class="read-on-actions">
            <button type="button" class="button quiet" onClick=${() => save(null)}>${t('book.noDate')}</button>
            <button type="submit" class="button primary" disabled=${!day}>${t('action.save')}</button>
          </div>
          ${choice('abandoned', 'abandoned', 'book.markAbandoned')}
          ${choice('unread', 'remove-done', 'book.markUnread')}
        </form>`}
      ${open && abandoned && html`
        <div class="read-on-popup choices" role="dialog" aria-label=${said}>
          ${choice('read', 'done', 'book.markRead')}
          ${choice('unread', 'remove-done', 'book.markUnread')}
        </div>`}
    </div>
    ${variant === 'toggle' && read && value && html`<span class="read-on-day">${shortDay(value)}</span>`}
    ${variant === 'toggle' && shortLeft && html`<span class="read-on-day abandoned">${shortLeft}</span>`}`;
}

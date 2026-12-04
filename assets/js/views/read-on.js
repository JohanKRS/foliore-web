// When the reading of a book read ended, under its stars on its page: the day
// the reader reached the end, the one the person gives, or none known.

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

/** "Read on 3 October 2025", or "Read, no date": a tap opens the day, to change or take away. */
export function ReadOn({ value, onChange, disabled = false }) {
  const [open, setOpen] = useState(false);
  const [day, setDay] = useState('');
  const box = useRef(null);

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

  const show = () => {
    setDay(value ? dayOf(value) : '');
    setOpen(true);
  };
  const close = () => {
    setOpen(false);
    box.current?.querySelector('.read-on-button')?.focus();
  };
  const save = (next) => {
    close();
    const same = next === null ? value === null : value !== null && dayOf(next) === dayOf(value);
    if (!same) onChange(next);
  };
  // Esc closes the day before it leaves the page.
  const key = (event) => {
    if (event.key !== 'Escape' || !open) return;
    event.preventDefault();
    event.stopPropagation();
    close();
  };

  const label = value
    ? t('book.readOn', { date: new Intl.DateTimeFormat(language(), { dateStyle: 'long' }).format(new Date(value)) })
    : t('book.readNoDate');
  return html`
    <div class="read-on" ref=${box} onKeyDown=${key}>
      <button type="button" class="read-on-button" aria-expanded=${open} disabled=${disabled}
        onClick=${() => (open ? setOpen(false) : show())}>
        <span class="icon icon-done" aria-hidden="true"></span>${label}
      </button>
      ${open && html`
        <form class="read-on-popup" onSubmit=${(event) => { event.preventDefault(); if (day) save(noonOf(day)); }}>
          <input type="date" value=${day} max=${dayOf(Date.now())} aria-label=${t('book.readOnField')}
            onInput=${(event) => setDay(event.currentTarget.value)} />
          <div class="read-on-actions">
            <button type="button" class="button quiet" onClick=${() => save(null)}>${t('book.noDate')}</button>
            <button type="submit" class="button primary" disabled=${!day}>${t('action.save')}</button>
          </div>
        </form>`}
    </div>`;
}

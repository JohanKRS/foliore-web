// The person's rating of a book, 1 to 5 stars: given on its page (and, under
// a mouse, from the library), shown in the library with Organize › Show › Rating.

import { html, useState } from '../lib.js';
import { t } from '../i18n.js';

const STARS = [1, 2, 3, 4, 5];

/**
 * Five stars to give a rating. A star sets it; the star of the rating it
 * already has takes it away. Under the mouse the stars up to the pointed one
 * light up first. Arrows move it, 1 to 5 set it, Delete or 0 takes it away.
 * focusable false keeps it out of the Tab order (the library's, given with the
 * mouse; the book's page has it from the keyboard).
 */
export function RatingInput({ value, onChange, disabled = false, focusable = true, className = '' }) {
  const [preview, setPreview] = useState(null);
  const lit = preview ?? value ?? 0;
  const focusStar = (group, n) => group?.querySelectorAll('[role="radio"]')[n - 1]?.focus();
  const key = (event) => {
    const group = event.currentTarget;
    let next;
    if (event.key === 'ArrowRight' || event.key === 'ArrowUp') next = Math.min(5, (value || 0) + 1);
    else if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') next = Math.max(1, (value || 2) - 1);
    else if (event.key === 'Delete' || event.key === 'Backspace' || event.key === '0') next = null;
    else if (/^[1-5]$/.test(event.key)) next = Number(event.key);
    else return;
    event.preventDefault();
    event.stopPropagation();
    if (next !== value) onChange(next);
    if (next) focusStar(group, next);
  };
  return html`
    <div class=${`rating-input ${className}`} role="radiogroup" aria-label=${t('rating.label')}
      onPointerLeave=${() => setPreview(null)} onKeyDown=${disabled ? undefined : key}>
      ${STARS.map((n) => html`
        <button key=${n} type="button" role="radio" class=${`rating-star ${n <= lit ? 'on' : ''}`}
          aria-checked=${value === n} aria-label=${t('rating.stars', { count: n })}
          title=${value === n ? t('rating.clear') : t('rating.stars', { count: n })}
          tabIndex=${focusable && (value || 1) === n ? 0 : -1} disabled=${disabled}
          onPointerEnter=${(event) => { if (event.pointerType === 'mouse') setPreview(n); }}
          onClick=${(event) => { event.preventDefault(); event.stopPropagation(); onChange(value === n ? null : n); }}>
          <span class="icon icon-star" aria-hidden="true"></span>
        </button>`)}
    </div>`;
}

/** A rating as the library shows it: a star and the number. */
export function RatingStars({ value }) {
  if (!value) return null;
  return html`<span class="tile-rating" role="img" aria-label=${t('rating.value', { count: value })}>
    <span class="icon icon-star" aria-hidden="true"></span>${value}</span>`;
}

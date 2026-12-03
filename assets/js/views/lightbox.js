// A cover seen large, over everything else: the covers the AI drew or found
// and the ones of the cover history are small in their lists, and the words
// and details on a cover are only checked well at full size. Arrows (or a
// swipe on a phone) go through the other covers of the same list, and a
// cover that can be chosen is chosen from here too.

import { html, useEffect, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';

/**
 * The covers of a list seen large, from the one at start. Each item has the
 * image (src), what it is (label) and a line about it (note); with onPick,
 * the one shown can be chosen, and selected says which one is.
 */
export function Lightbox({ items, start = 0, selected = null, onPick, onClose }) {
  const ref = useRef(null);
  const [index, setIndex] = useState(Math.min(Math.max(start, 0), items.length - 1));
  const touch = useRef(null);
  const item = items[index];
  const many = items.length > 1;
  const go = (step) => setIndex((current) => (current + step + items.length) % items.length);

  useEffect(() => {
    const dialog = ref.current;
    if (!dialog) return undefined;
    const previous = document.activeElement;
    dialog.showModal();
    return () => {
      if (dialog.open) dialog.close();
      previous?.focus?.();
    };
  }, []);

  const keys = (event) => {
    if (event.key === 'ArrowRight' && many) {
      event.preventDefault();
      go(1);
    } else if (event.key === 'ArrowLeft' && many) {
      event.preventDefault();
      go(-1);
    }
  };
  // A swipe to the side goes to the next or the previous cover.
  const down = (event) => { touch.current = event.pointerType === 'mouse' ? null : { x: event.clientX, y: event.clientY }; };
  const up = (event) => {
    const from = touch.current;
    touch.current = null;
    if (!from || !many) return;
    const [dx, dy] = [event.clientX - from.x, event.clientY - from.y];
    if (Math.abs(dx) > 48 && Math.abs(dx) > 1.5 * Math.abs(dy)) go(dx < 0 ? 1 : -1);
  };
  if (!item) return null;
  const chosen = selected !== null && selected === item.id;

  return html`
    <dialog ref=${ref} class="lightbox" aria-label=${item.label}
      onCancel=${(event) => { event.preventDefault(); onClose(); }} onKeyDown=${keys}
      onClick=${(event) => { if (event.target === ref.current || event.target.classList.contains('lightbox-stage')) onClose(); }}>
      <button type="button" class="lightbox-close icon-button" aria-label=${t('action.close')} onClick=${onClose}>
        <span class="icon icon-close" aria-hidden="true"></span>
      </button>
      <div class="lightbox-stage" onPointerDown=${down} onPointerUp=${up} onPointerCancel=${() => { touch.current = null; }}>
        <img key=${item.src} src=${item.src} alt=${item.label} decoding="async" draggable="false" />
      </div>
      ${many && html`
        <button type="button" class="lightbox-step prev icon-button" aria-label=${t('ai.zoomPrevious')} onClick=${() => go(-1)}>
          <span class="icon icon-prev" aria-hidden="true"></span>
        </button>
        <button type="button" class="lightbox-step next icon-button" aria-label=${t('ai.zoomNext')} onClick=${() => go(1)}>
          <span class="icon icon-next" aria-hidden="true"></span>
        </button>`}
      <div class="lightbox-caption">
        <div class="lightbox-text">
          <strong>${item.label}</strong>
          ${item.note && html`<span>${item.note}</span>`}
          ${many && html`<span class="lightbox-count">${t('ai.zoomCount', { number: index + 1, total: items.length })}</span>`}
        </div>
        ${onPick && item.id && html`
          <button type="button" class=${`button ${chosen ? '' : 'primary'}`} disabled=${chosen} onClick=${() => onPick(item.id)}>
            ${chosen && html`<span class="icon icon-check" aria-hidden="true"></span>`}
            ${chosen ? t('ai.optionSelected') : t('ai.zoomPick')}
          </button>`}
      </div>
    </dialog>`;
}

/** The small button on a cover that opens it large. */
export function ZoomButton({ onClick, label }) {
  return html`
    <button type="button" class="cover-zoom" aria-label=${label || t('ai.zoom')} title=${label || t('ai.zoom')}
      onClick=${(event) => { event.stopPropagation(); onClick(); }}>
      <span class="icon icon-zoom-in" aria-hidden="true"></span>
    </button>`;
}

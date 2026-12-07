// Sheets that rise from the bottom of a phone's screen (the account's menu,
// the AI's list): pulled down by the handle, or by what is in them when it is
// scrolled to its top, they go away, as in an app.

import { useEffect, useRef } from '../lib.js';

// A sheet rises in this many milliseconds, and goes down in as many, its motion played backwards (app.css: sheet-rise, sheet-sink).
export const SHEET_TIME = 260;
// Let go far enough, it goes on down from there in this many.
export const LET_GO_TIME = 200;

// Let go past this much of the sheet's height (or this many pixels, whichever is less) and it closes.
const SHARE = 0.3;
const MOST = 160;
// A flick down closes it from less: pixels per millisecond.
const FLICK = 0.5;
// How far a finger moves before the gesture is a pull and not a tap.
const SLOP = 6;

/** The nearest element between target and the sheet that scrolls up and down, if any. */
function scrollerOf(target, sheet) {
  for (let node = target; node && node !== sheet.parentNode; node = node.parentElement) {
    if (node.scrollHeight > node.clientHeight + 1) {
      const overflow = getComputedStyle(node).overflowY;
      if (overflow === 'auto' || overflow === 'scroll') return node;
    }
    if (node === sheet) break;
  }
  return null;
}

const grabbed = (target) => Boolean(target.closest?.('.sheet-handle, [data-sheet-grab]'));
// A sheet opened over another one (Find covers over Edit) is inside it on the page: its pulls are its own, not the one under it's too.
const own = (target, sheet) => target.closest?.('[data-sheet-drag]') === sheet;
const working = (target) => Boolean(target.closest?.('button, a, input, select, textarea, label, [contenteditable]'));

/**
 * Lets the sheet in ref be pulled down: by its handle (and anything marked
 * data-sheet-grab), with a finger or the mouse; with a finger, also from
 * anywhere in it whose list is at its top. Let go far enough, or with a flick,
 * and dismiss() is called as the sheet goes on down; if dismiss() returns
 * false (or a promise of false) the sheet stayed open, and goes back up, as
 * it does after a short pull.
 */
export function useSheetDrag(ref, dismiss, enabled = true) {
  const latest = useRef(dismiss);
  latest.current = dismiss;

  useEffect(() => {
    const sheet = ref.current;
    if (!enabled || !sheet) return undefined;
    let drag = null;
    let touch = null;
    sheet.dataset.sheetDrag = '';

    function begin(y) {
      drag = { from: y, y, at: performance.now(), speed: 0 };
      sheet.style.transition = 'none';
      sheet.dataset.dragging = '';
    }

    function move(y) {
      const now = performance.now();
      const step = now - drag.at;
      if (step > 0) drag.speed = 0.7 * ((y - drag.y) / step) + 0.3 * drag.speed;
      drag.y = y;
      drag.at = now;
      sheet.style.translate = `0 ${Math.max(0, y - drag.from)}px`;
    }

    function end() {
      if (!drag) return;
      const pulled = Math.max(0, drag.y - drag.from);
      const flicked = drag.speed > FLICK && pulled > SLOP * 2 && performance.now() - drag.at < 120;
      drag = null;
      delete sheet.dataset.dragging;
      if (pulled > Math.min(sheet.offsetHeight * SHARE, MOST) || flicked) {
        // On its way down from where it was let go; the layer's own closing does not move it again.
        sheet.dataset.dragged = '';
        sheet.style.transition = `translate ${LET_GO_TIME}ms cubic-bezier(0.4, 0, 1, 1)`;
        sheet.style.translate = '0 calc(100% + 24px)';
        const result = latest.current();
        if (result === false) back(true);
        else if (result && typeof result.then === 'function') result.then((closed) => { if (closed === false) back(true); });
        return;
      }
      back(pulled > 0);
    }

    /** Puts the sheet back up, where it was before the pull (it stayed open). */
    function back(moved) {
      delete sheet.dataset.dragged;
      sheet.style.transition = moved ? 'translate 220ms cubic-bezier(0.2, 0.8, 0.2, 1)' : 'none';
      sheet.style.translate = '';
    }

    // The handle: a finger or the mouse, with nothing else of the page moving under it.
    function down(event) {
      if (event.button !== 0 || !own(event.target, sheet) || !grabbed(event.target) || (working(event.target) && !event.target.closest('.sheet-handle'))) return;
      sheet.setPointerCapture?.(event.pointerId);
      begin(event.clientY);
      drag.pointer = event.pointerId;
    }
    const pointerMove = (event) => {
      if (drag && drag.pointer === event.pointerId) move(event.clientY);
    };
    const up = (event) => {
      if (drag && drag.pointer === event.pointerId) end();
    };

    // The rest of the sheet, by finger: a pull down where nothing above is left to scroll moves the sheet instead.
    function touchStart(event) {
      if (event.touches.length !== 1 || drag || !own(event.target, sheet) || grabbed(event.target) || event.target.closest?.('input, textarea, select, [contenteditable]')) {
        touch = null;
        return;
      }
      const point = event.touches[0];
      touch = { x: point.clientX, y: point.clientY, scroller: scrollerOf(event.target, sheet) };
    }
    function touchMove(event) {
      if (!touch) return;
      const point = event.touches[0];
      if (!drag) {
        const dx = point.clientX - touch.x;
        const dy = point.clientY - touch.y;
        if (Math.abs(dx) < SLOP && Math.abs(dy) < SLOP) return;
        if (dy > 0 && dy > Math.abs(dx) && !(touch.scroller && touch.scroller.scrollTop > 0)) {
          begin(touch.y);
        } else {
          touch = null;
          return;
        }
      }
      if (event.cancelable) event.preventDefault();
      move(point.clientY);
    }
    function touchEnd() {
      if (touch && drag && drag.pointer === undefined) end();
      touch = null;
    }

    sheet.addEventListener('pointerdown', down);
    sheet.addEventListener('pointermove', pointerMove);
    sheet.addEventListener('pointerup', up);
    sheet.addEventListener('pointercancel', up);
    sheet.addEventListener('touchstart', touchStart, { passive: true });
    sheet.addEventListener('touchmove', touchMove, { passive: false });
    sheet.addEventListener('touchend', touchEnd);
    sheet.addEventListener('touchcancel', touchEnd);
    return () => {
      delete sheet.dataset.sheetDrag;
      sheet.removeEventListener('pointerdown', down);
      sheet.removeEventListener('pointermove', pointerMove);
      sheet.removeEventListener('pointerup', up);
      sheet.removeEventListener('pointercancel', up);
      sheet.removeEventListener('touchstart', touchStart);
      sheet.removeEventListener('touchmove', touchMove);
      sheet.removeEventListener('touchend', touchEnd);
      sheet.removeEventListener('touchcancel', touchEnd);
    };
  }, [enabled]);
}

// The copies of sheets on their way down (sinkAway).
const sinking = new Set();

/**
 * A sheet that has closed goes down as it rose, in the same time, its motion
 * played backwards, while the shade behind it fades as it came: a copy of it
 * does, as the sheet itself goes with whatever drew it. The copy shows what
 * the sheet showed (where it was scrolled to, what was typed in it), over
 * everything, and takes no touch. A sheet already pulled down by the finger
 * has gone; one put in another's place takes the copy away (dropSinking).
 */
export function sinkAway(dialog) {
  if (!dialog.isConnected || !dialog.open || 'dragged' in dialog.dataset) return;
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  const box = dialog.getBoundingClientRect();
  if (!box.height) return;
  const copy = dialog.cloneNode(true);
  const from = [dialog, ...dialog.querySelectorAll('*')];
  const to = [copy, ...copy.querySelectorAll('*')];
  const scrolled = [];
  from.forEach((node, index) => {
    const twin = to[index];
    if (!twin) return;
    if (node.scrollTop || node.scrollLeft) scrolled.push([twin, node.scrollTop, node.scrollLeft]);
    if (node instanceof HTMLTextAreaElement) twin.value = node.value;
    else if (node instanceof HTMLSelectElement) twin.selectedIndex = node.selectedIndex;
    else if (node instanceof HTMLCanvasElement) {
      try { twin.getContext('2d')?.drawImage(node, 0, 0); } catch { /* a picture it may not copy */ }
    }
    // Nothing in the copy takes the focus, or a choice from the sheet's own radio buttons.
    twin.removeAttribute('autofocus');
    if (node instanceof HTMLInputElement && node.type === 'radio') twin.removeAttribute('name');
  });
  copy.dataset.swapped = '';
  delete copy.dataset.dragging;
  copy.removeAttribute('aria-labelledby');
  Object.assign(copy.style, {
    position: 'fixed', inset: 'auto', left: `${box.left}px`, top: `${box.top}px`, width: `${box.width}px`,
    height: `${box.height}px`, maxWidth: 'none', maxHeight: 'none', margin: '0', overflow: 'hidden', translate: 'none',
  });
  const shade = document.createElement('div');
  shade.className = 'sheet-sinking-shade';
  const layer = document.createElement('div');
  layer.className = 'sheet-sinking';
  layer.setAttribute('aria-hidden', 'true');
  layer.inert = true;
  const lang = dialog.closest('[lang]')?.getAttribute('lang');
  if (lang) layer.setAttribute('lang', lang);
  layer.append(shade, copy);
  // Over everything, other sheets still open included: the top layer, where the browser can put it there.
  if (typeof layer.showPopover === 'function') layer.popover = 'manual';
  document.body.append(layer);
  try { layer.showPopover?.(); } catch { /* shown as a fixed layer instead */ }
  for (const [twin, top, left] of scrolled) {
    twin.scrollTop = top;
    twin.scrollLeft = left;
  }
  sinking.add(layer);
  setTimeout(() => {
    layer.remove();
    sinking.delete(layer);
  }, SHEET_TIME + 40);
}

/** Takes away at once the copies of sheets going down: another sheet opened in their place. */
export function dropSinking() {
  for (const layer of sinking) layer.remove();
  sinking.clear();
}

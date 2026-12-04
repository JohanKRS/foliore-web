// Sheets that rise from the bottom of a phone's screen (the account's menu,
// the AI's list): pulled down by the handle, or by what is in them when it is
// scrolled to its top, they go away, as in an app.

import { useEffect, useRef } from '../lib.js';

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
        sheet.style.transition = 'translate 200ms cubic-bezier(0.4, 0, 1, 1)';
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
      if (event.button !== 0 || !grabbed(event.target) || (working(event.target) && !event.target.closest('.sheet-handle'))) return;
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
      if (event.touches.length !== 1 || drag || grabbed(event.target) || event.target.closest?.('input, textarea, select, [contenteditable]')) {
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

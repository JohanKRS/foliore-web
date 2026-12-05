// Small windows under a header's button (the ✦'s list, the library's
// filters), as a computer's menus are: a click outside, Esc or the button
// again closes them. On a tablet held upright, which is touched rather than
// pointed at, they behave as an app's menus too: the tap outside only closes
// the window (a book under it does not open) and Back closes it, with an
// entry of its own in the history.

import { useEffect, useRef } from '../lib.js';

/**
 * The tap that closes a small window on a touch screen only closes it, as a
 * menu's does: a book under it does not open while Back is taking the
 * window's entry out of the history.
 */
export function swallowNextClick() {
  const swallow = (event) => {
    event.preventDefault();
    event.stopPropagation();
  };
  document.addEventListener('click', swallow, { capture: true, once: true });
  // A scroll ends without a click: the next real tap is not lost.
  setTimeout(() => document.removeEventListener('click', swallow, { capture: true }), 600);
}

/**
 * Keeps a small window open while open is true and closes it (setOpen(false))
 * on a click outside root or Esc, which gives the focus back to root's first
 * button (the one that opens it). With touch, as above. Returns close(),
 * which takes the history's entry out too; the window's own controls use it.
 */
export function usePopover(open, setOpen, root, touch) {
  const closeRef = useRef(() => setOpen(false));
  useEffect(() => {
    if (!open) return undefined;
    let entry = false;
    let closing = false;
    function close() {
      if (closing) return;
      closing = true;
      if (entry) history.back();
      else setOpen(false);
    }
    closeRef.current = close;
    const away = (event) => {
      if (root.current?.contains(event.target)) return;
      if (touch) swallowNextClick();
      close();
    };
    const key = (event) => {
      if (event.key !== 'Escape') return;
      event.preventDefault();
      event.stopPropagation();
      close();
      root.current?.querySelector('button')?.focus();
    };
    const back = () => {
      entry = false;
      setOpen(false);
    };
    if (touch) {
      history.pushState({ folioreMenu: true }, '');
      entry = true;
      window.addEventListener('popstate', back);
    }
    document.addEventListener('pointerdown', away);
    document.addEventListener('keydown', key, true);
    return () => {
      closeRef.current = () => setOpen(false);
      document.removeEventListener('pointerdown', away);
      document.removeEventListener('keydown', key, true);
      window.removeEventListener('popstate', back);
      if (entry && history.state?.folioreMenu) history.back();
    };
  }, [open, touch]);
  return () => closeRef.current();
}

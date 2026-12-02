// Keyboard shortcuts, for a computer (or a tablet with a keyboard). They
// stay out of the way: none fires while something is being typed, while a
// dialog is open (Esc closes it, as the browser does) or with Ctrl, Cmd or
// Alt held, unless a shortcut asks for one (Ctrl+S on a book's page).

// Whether the last thing the person did was a key, not a click or a touch:
// a screen they reach from the keyboard puts the focus where they were.
let keyboard = false;
window.addEventListener('keydown', () => { keyboard = true; }, true);
window.addEventListener('pointerdown', () => { keyboard = false; }, true);

export const usingKeyboard = () => keyboard;

/** A box the person types into: its keys are its own, Esc included. */
export function typing(target) {
  return Boolean(target?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])'));
}

export const dialogOpen = () => Boolean(document.querySelector('dialog[open]'));

/** Whether a plain key (no Ctrl, Cmd or Alt) may act as a shortcut here. */
export function shortcut(event) {
  if (event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return false;
  return !typing(event.target) && !dialogOpen();
}

/** Nothing has the focus: Enter is free for the page's main action. */
export function nothingFocused(event) {
  return event.target === document.body || event.target === document.documentElement;
}

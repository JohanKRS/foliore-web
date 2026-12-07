// A cover for a book from an image copied, dropped or picked: Edit › Covers
// takes Ctrl+V and an image dropped on it, and its upload button opens a
// panel, named after the book, where one is pasted (Ctrl+V or Paste, which
// a phone has), dropped or picked from the device.

import { html, useEffect, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';
import { Dialog, Notice } from './common.js';
import { imageFiles } from './pasted.js';

/** A field takes what is pasted in it itself (text, or the AI's reference images). */
export const inField = (target) => Boolean(target && target.closest
  && target.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"]'));

/** The dialog on top: the one opened last. */
const topDialog = () => [...document.querySelectorAll('dialog[open]')].pop() || null;

/** Whether an event happens in this dialog with nothing opened over it. */
export function inThisDialog(event, dialog) {
  if (!dialog) return false;
  const target = event.target && event.target.closest ? event.target.closest('dialog') : null;
  return (target || topDialog()) === dialog && topDialog() === dialog;
}

const hasFiles = (event) => [...(event.dataTransfer?.types || [])].includes('Files');

/** Whether the clipboard can be read on a button (a phone's way to paste). */
const canRead = () => typeof navigator !== 'undefined' && Boolean(navigator.clipboard && navigator.clipboard.read);

/** The clipboard's image, read when Paste is pressed (the browser may ask first); null without one. */
async function clipboardImage() {
  for (const item of await navigator.clipboard.read()) {
    const type = item.types.find((one) => one.startsWith('image/'));
    if (type) return new File([await item.getType(type)], 'clipboard', { type });
  }
  return null;
}

/**
 * Ctrl+V in the dialog `ref` is in (while it is on top), outside its
 * fields: the image copied goes to onImage. on: while it listens.
 */
export function usePastedCover(ref, on, onImage) {
  const latest = useRef(onImage);
  latest.current = onImage;
  useEffect(() => {
    if (!on) return undefined;
    const paste = (event) => {
      const dialog = ref.current && ref.current.closest('dialog');
      if (event.defaultPrevented || inField(event.target) || !inThisDialog(event, dialog)) return;
      const files = imageFiles(event.clipboardData);
      if (!files.length) return;
      event.preventDefault();
      latest.current(files[0], event);
    };
    document.addEventListener('paste', paste);
    return () => document.removeEventListener('paste', paste);
  }, [on]);
}

/**
 * Files dragged over the dialog `ref` is in, while it is on top: `over`
 * while they are over it, onDrop(dataTransfer, event) when dropped. Boxes
 * that take images themselves (the AI's request) stop them before here.
 */
export function useDialogDrop(ref, on, onDrop) {
  const [over, setOver] = useState(false);
  const latest = useRef(onDrop);
  latest.current = onDrop;
  useEffect(() => {
    const dialog = ref.current && ref.current.closest('dialog');
    if (!on || !dialog) return undefined;
    let depth = 0;
    const enter = (event) => {
      if (!hasFiles(event) || topDialog() !== dialog) return;
      depth += 1;
      setOver(true);
    };
    const move = (event) => {
      if (!hasFiles(event) || topDialog() !== dialog) return;
      event.preventDefault();
      event.dataTransfer.dropEffect = 'copy';
    };
    const leave = (event) => {
      if (!hasFiles(event)) return;
      depth = Math.max(0, depth - 1);
      if (depth === 0) setOver(false);
    };
    const drop = (event) => {
      depth = 0;
      setOver(false);
      if (!hasFiles(event) || topDialog() !== dialog) return;
      event.preventDefault();
      latest.current(event.dataTransfer, event);
    };
    dialog.addEventListener('dragenter', enter);
    dialog.addEventListener('dragover', move);
    dialog.addEventListener('dragleave', leave);
    dialog.addEventListener('drop', drop);
    return () => {
      dialog.removeEventListener('dragenter', enter);
      dialog.removeEventListener('dragover', move);
      dialog.removeEventListener('dragleave', leave);
      dialog.removeEventListener('drop', drop);
      setOver(false);
    };
  }, [on]);
  return over;
}

/** An image dragged over the dialog `ref` is in: onImage(file, event) when dropped. */
export function useDroppedCover(ref, on, onImage) {
  return useDialogDrop(ref, on, (transfer, event) => {
    const files = imageFiles(transfer);
    if (files.length) onImage(files[0], event);
  });
}

/** What shows over a dialog while an image is dragged over it. */
export function CoverDropOverlay() {
  return html`
    <div class="drop-overlay cover-drop-overlay" aria-hidden="true">
      <div class="drop-target">
        <span class="icon icon-image" aria-hidden="true"></span>
        <strong>${t('coverDrop.release')}</strong>
      </div>
    </div>`;
}

/**
 * The panel of a book's upload button: an image pasted (Ctrl+V, or Paste
 * where the clipboard can be read), dropped on it or picked from the device
 * goes to onImage, and the panel closes.
 */
export function CoverDropPanel({ title, onImage, onClose }) {
  const body = useRef(null);
  const input = useRef(null);
  const [error, setError] = useState(null);
  const [reading, setReading] = useState(false);
  const take = (file) => {
    setError(null);
    onImage(file);
    onClose();
  };
  usePastedCover(body, true, take);
  const over = useDroppedCover(body, true, take);
  async function paste() {
    setReading(true);
    setError(null);
    try {
      const file = await clipboardImage();
      if (file) take(file);
      else setError(t('coverDrop.noImage'));
    } catch {
      setError(t('coverDrop.noImage'));
    }
    setReading(false);
  }
  return html`
    <${Dialog} title=${title} onClose=${onClose} className="small cover-drop-panel">
      <div ref=${body} class=${`cover-drop-zone ${over ? 'over' : ''}`}>
        <span class="icon icon-image" aria-hidden="true"></span>
        <strong class="cover-drop-ways">${t('coverDrop.ways')}</strong>
        <div class="cover-drop-buttons">
          ${canRead() && html`
            <button type="button" class="button" disabled=${reading} onClick=${paste}>
              <span class="icon icon-paste" aria-hidden="true"></span>${t('coverDrop.paste')}
            </button>`}
          <button type="button" class="button" onClick=${() => input.current.click()}>
            <span class="icon icon-folder" aria-hidden="true"></span>${t('coverDrop.choose')}
          </button>
        </div>
      </div>
      ${error && html`<${Notice} tone="warning">${error}<//>`}
      <input ref=${input} type="file" accept="image/*" class="visually-hidden" tabindex="-1" aria-hidden="true"
        onChange=${(event) => { const file = event.currentTarget.files[0]; event.currentTarget.value = ''; if (file) take(file); }} />
    <//>`;
}


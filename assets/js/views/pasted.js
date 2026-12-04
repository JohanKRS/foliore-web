// Images the person pastes, drops or picks as references for the AI's
// covers: made smaller in the browser, kept by the server for a few hours
// (ai/reference-image), and sent by their ids with the covers, plans and
// messages they go with.

import { html, useEffect, useRef, useState } from '../lib.js';
import { apiBinary } from '../api.js';
import { t } from '../i18n.js';

/** Images that go with a request or a message at most (CoverDesign::MAX_PASTED). */
export const MAX_PASTED = 4;
/** The longer side an image is sent at, and the side of the one shown. */
const LONGEST = 1536;
const SHOWN = 160;
let counter = 0;

/** The image files among what was pasted or dropped. */
export function imageFiles(transfer) {
  if (!transfer) return [];
  const files = [...(transfer.files || [])].filter((file) => file.type.startsWith('image/'));
  if (files.length) return files;
  return [...(transfer.items || [])].filter((item) => item.kind === 'file' && item.type.startsWith('image/'))
    .map((item) => item.getAsFile()).filter(Boolean);
}

/** The image drawn at most this large, on white (a transparent PNG becomes a JPEG). */
function drawn(bitmap, longest) {
  const scale = Math.min(1, longest / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(bitmap.height * scale));
  const context = canvas.getContext('2d');
  context.fillStyle = '#ffffff';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.imageSmoothingQuality = 'high';
  context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  return canvas;
}

/** The image to send, as a JPEG, and a small one to show. */
async function prepare(file) {
  const bitmap = await createImageBitmap(file);
  try {
    const blob = await new Promise((resolve, reject) => drawn(bitmap, LONGEST).toBlob((made) => (made ? resolve(made) : reject(new Error('toBlob'))), 'image/jpeg', 0.9));
    return { blob, shown: drawn(bitmap, SHOWN).toDataURL('image/jpeg', 0.8) };
  } finally {
    bitmap.close();
  }
}

/**
 * The images of one box: each one is made smaller and sent as soon as it
 * is added; ready ones have the id the requests send.
 */
export function usePasted() {
  const [images, setImages] = useState([]);
  const alive = useRef(true);
  const count = useRef(0);
  count.current = images.length;
  useEffect(() => () => { alive.current = false; }, []);
  const update = (key, change) => setImages((now) => now.map((image) => (image.key === key ? { ...image, ...change } : image)));

  const add = (files) => {
    const room = Math.max(0, MAX_PASTED - count.current);
    files.slice(0, room).forEach(async (file) => {
      const key = `p${++counter}`;
      count.current += 1;
      setImages((now) => [...now, { key, id: null, shown: null, state: 'working' }]);
      try {
        const { blob, shown } = await prepare(file);
        if (!alive.current) return;
        update(key, { shown });
        const { image } = await apiBinary('ai/reference-image', {}, blob);
        if (alive.current) update(key, { id: image.id, state: 'ready' });
      } catch {
        if (alive.current) update(key, { state: 'failed' });
      }
    });
  };
  const ready = images.filter((image) => image.state === 'ready');
  return {
    images,
    ready,
    ids: ready.map((image) => image.id),
    working: images.some((image) => image.state === 'working'),
    add,
    remove: (key) => setImages((now) => now.filter((image) => image.key !== key)),
    /** Takes the images out of the box, to go with a message. */
    take: () => {
      setImages([]);
      return ready.map(({ id, shown }) => ({ id, shown }));
    },
    /** Puts back the images of a message that could not be sent. */
    putBack: (list) => setImages((now) => [...list.map((image) => ({ ...image, key: `p${++counter}`, state: 'ready' })), ...now].slice(0, MAX_PASTED)),
  };
}

/** What a box needs to take images pasted into it or dropped on it. */
export function pasteHandlers(pasted, disabled) {
  return {
    onPaste: (event) => {
      const files = imageFiles(event.clipboardData);
      if (!files.length) return;
      event.preventDefault();
      if (!disabled) pasted.add(files);
    },
    onDragOver: (event) => {
      if ([...(event.dataTransfer?.types || [])].includes('Files')) {
        event.preventDefault();
        event.stopPropagation();
      }
    },
    onDrop: (event) => {
      const files = imageFiles(event.dataTransfer);
      if (!files.length) return;
      event.preventDefault();
      event.stopPropagation();
      if (!disabled) pasted.add(files);
    },
  };
}

/** The images of a box, small, each with a button to take it out. */
export function PastedImages({ images, onRemove, disabled }) {
  if (!images.length) return null;
  return html`
    <div class="pasted-images">
      ${images.map((image) => html`
        <span key=${image.key || image.id} class=${`pasted-image ${image.state || 'ready'}`} title=${image.state === 'failed' ? t('ai.imageFailed') : null}>
          ${image.shown ? html`<img src=${image.shown} alt="" />` : html`<span class="pasted-wait"></span>`}
          ${image.state === 'failed' && html`<span class="icon icon-info" aria-hidden="true"></span>`}
          ${onRemove && html`
            <button type="button" class="pasted-remove" aria-label=${t('ai.removeImage')} disabled=${disabled} onClick=${() => onRemove(image.key)}>
              <span class="icon icon-close" aria-hidden="true"></span>
            </button>`}
        </span>`)}
    </div>`;
}

/** A button that picks images from the device, for where pasting is awkward (a phone). */
export function AddImageButton({ pasted, disabled }) {
  const input = useRef(null);
  return html`
    <button type="button" class="icon-button add-image" aria-label=${t('ai.addImage')} data-tip=${t('ai.addImage')}
      disabled=${disabled || pasted.images.length >= MAX_PASTED} onClick=${() => input.current.click()}>
      <span class="icon icon-add-photo" aria-hidden="true"></span>
    </button>
    <input ref=${input} type="file" accept="image/png,image/jpeg,image/webp,image/gif" multiple hidden
      onChange=${(event) => {
        pasted.add([...event.currentTarget.files]);
        event.currentTarget.value = '';
      }} />`;
}

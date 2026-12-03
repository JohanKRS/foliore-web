// An account's photo, or its initial where it has none.

import { html, useState } from '../lib.js';

/** The photo is kept as a square 256 pixels wide; twice that goes up, so the server draws it down once. */
const SIDE = 512;

/**
 * The round avatar: the account's photo when it has one (and it loads), else
 * the first letter of its name. size: 'small' in the bottom bar, 'large' in
 * the menu, 'huge' in Settings, none in the header.
 */
export function Avatar({ account, size = '' }) {
  const [failed, setFailed] = useState(null);
  const name = (account && account.username) || '';
  const src = account && account.avatar && failed !== account.avatar ? account.avatar : null;
  return html`
    <span class=${`account-avatar ${size} ${src ? 'photo' : ''}`} aria-hidden="true">
      ${src ? html`<img src=${src} alt="" draggable=${false} onError=${() => setFailed(src)} />` : name.slice(0, 1).toUpperCase()}
    </span>`;
}

/**
 * The middle square of a picture as a JPEG, upright (a phone's photo carries
 * its rotation apart from the pixels) and small enough for any host. A format
 * this browser cannot draw goes up as it is, and the server decides.
 */
export async function photoForUpload(file) {
  let bitmap;
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
  } catch {
    return file;
  }
  const canvas = document.createElement('canvas');
  try {
    const side = Math.min(bitmap.width, bitmap.height);
    canvas.width = Math.min(SIDE, side);
    canvas.height = canvas.width;
    const context = canvas.getContext('2d');
    if (!context) return file;
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, (bitmap.width - side) / 2, (bitmap.height - side) / 2, side, side, 0, 0, canvas.width, canvas.height);
    return await new Promise((resolve) => canvas.toBlob((blob) => resolve(blob || file), 'image/jpeg', 0.9));
  } finally {
    bitmap.close();
    canvas.width = 0;
    canvas.height = 0;
  }
}

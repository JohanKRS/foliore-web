// Settings › Devices: the reading devices signed in to this account (Foliore
// for Kindle, docs/devices.md), each with a button to sign it out, and the
// six-digit code a new one signs in with. Each can get a name of its own. The code is shown once, with the
// address the device types; the page then watches for the device to arrive.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import { formatDateTime } from '../format.js';
import { ConfirmDialog, Dialog, Notice } from './common.js';

/** How often the page asks whether the device used the code. */
const WATCH_MS = 3000;

const deviceName = (device) => device.name || t('devices.unnamed');

/** The code's last minute, as a clock shows it: it lasts ten minutes, so the day goes without saying. */
const clock = (millis) => new Intl.DateTimeFormat(language(), { timeStyle: 'short' }).format(new Date(millis));

export function DevicesSection() {
  const [data, setData] = useState(null);
  const [error, setError] = useState(null);
  const [code, setCode] = useState(null);
  const [arrived, setArrived] = useState(null);
  const [expired, setExpired] = useState(false);
  const [signingOut, setSigningOut] = useState(null);
  const [renaming, setRenaming] = useState(null);
  const [info, setInfo] = useState(false);
  const known = useRef(new Set());

  const remember = (result) => {
    known.current = new Set(result.devices.map((device) => device.id));
    setData(result);
  };

  useEffect(() => {
    api('devices').then(remember, setError);
  }, []);

  // While the code shows: the device that signs in with it appears here, or the code runs out.
  useEffect(() => {
    if (!code) return undefined;
    const timer = setInterval(async () => {
      try {
        const result = await api('devices');
        if (result.code) return;
        const added = result.devices.find((device) => !known.current.has(device.id));
        remember(result);
        setCode(null);
        if (added) setArrived(added);
        else setExpired(true);
      } catch {
        // A moment offline: the next round asks again.
      }
    }, WATCH_MS);
    return () => clearInterval(timer);
  }, [code]);

  async function makeCode() {
    setError(null);
    setArrived(null);
    setExpired(false);
    try {
      const result = await api('devices/code', {});
      remember(result);
      setCode(result.code);
    } catch (failure) {
      setError(failure);
    }
  }

  async function cancelCode() {
    setCode(null);
    try {
      remember(await api('devices/code-cancel', {}));
    } catch (failure) {
      setError(failure);
    }
  }

  async function signOut(device) {
    remember(await api('devices/sign-out', { id: device.id }));
    setSigningOut(null);
    if (arrived?.id === device.id) setArrived(null);
  }

  const digits = code && `${code.value.slice(0, 3)} ${code.value.slice(3)}`;

  return html`
    <section class="settings-section" id="devices-settings">
      <h2 class="section-title with-info">
        <span>${t('devices.title')}</span>
        <button type="button" class="title-info" aria-expanded=${info} aria-label=${t('devices.about')} title=${t('devices.about')}
          onClick=${() => setInfo(!info)}>
          <span class="icon icon-info" aria-hidden="true"></span>
        </button>
      </h2>
      ${info && html`<p class="small muted">${t('devices.what')}</p>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${!data && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${data && data.devices.length === 0 && !code && html`<p class="shares-none">${t('devices.none')}</p>`}
      ${data && data.devices.length > 0 && html`
        <ul class="shares-list devices-list">
          ${data.devices.map((device) => html`
            <li key=${device.id}>
              <span class="icon icon-tablet" aria-hidden="true"></span>
              <div class="shares-text">
                <strong>${deviceName(device)}</strong>
                <span>${device.lastUsedAt
                  ? t('devices.used', { used: formatDateTime(device.lastUsedAt) })
                  : t('devices.unused', { created: formatDateTime(device.createdAt) })}</span>
              </div>
              <div class="devices-actions">
                <button type="button" class="button small" onClick=${() => setRenaming(device)}>${t('devices.rename')}</button>
                <button type="button" class="button small" onClick=${() => setSigningOut(device)}>${t('devices.signOut')}</button>
              </div>
            </li>`)}
        </ul>`}
      ${arrived && html`<${Notice} tone="success">${t('devices.arrived', { name: deviceName(arrived) })}<//>`}
      ${expired && html`<${Notice} tone="warning">${t('devices.expired')}<//>`}
      ${code && html`
        <div class="device-code" role="group" aria-label=${t('devices.code')}>
          <div class="device-code-part">
            <span class="device-code-label">${t('devices.address')}</span>
            <span class="device-code-address" translate="no">${data.address}</span>
          </div>
          <div class="device-code-part">
            <span class="device-code-label">${t('devices.code')}</span>
            <span class="device-code-digits" translate="no" aria-label=${code.value.split('').join(' ')}>${digits}</span>
          </div>
          <p class="device-code-until">${t('devices.until', { time: clock(code.expiresAt) })}</p>
        </div>`}
      ${data && html`
        <div class="actions">
          ${code
            ? html`<button type="button" class="button" onClick=${cancelCode}>${t('action.cancel')}</button>`
            : html`<button type="button" class="button primary" onClick=${makeCode}>${t('devices.connect')}</button>`}
        </div>`}
      ${renaming && html`
        <${RenameDialog} device=${renaming} onClose=${() => setRenaming(null)}
          onDone=${(result) => { remember(result); setRenaming(null); }} />`}
      ${signingOut && html`
        <${ConfirmDialog} title=${t('devices.signOutTitle', { name: deviceName(signingOut) })} body=${t('devices.signOutBody')}
          confirmLabel=${t('devices.signOut')} onClose=${() => setSigningOut(null)} onConfirm=${() => signOut(signingOut)} />`}
    </section>`;
}

function RenameDialog({ device, onClose, onDone }) {
  const [name, setName] = useState(device.name || '');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onDone(await api('devices/rename', { id: device.id, name: name.trim() }));
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <${Dialog} title=${t('devices.renameTitle')} onClose=${busy ? () => {} : onClose} className="small">
      <form onSubmit=${submit}>
        <div class="field">
          <label for="rename-device">${t('devices.name')}</label>
          <input id="rename-device" value=${name} onInput=${(event) => setName(event.currentTarget.value)}
            autocomplete="off" maxlength="64" required autofocus />
        </div>
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions end">
          <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
          <button type="submit" class="button primary" disabled=${busy || name.trim() === ''}>${t('action.save')}</button>
        </div>
      </form>
    <//>`;
}

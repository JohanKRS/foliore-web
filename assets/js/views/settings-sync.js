// Settings that travel with the synced library (docs/settings-sync.md): the
// Kindle address and the SMTP sender go to the other installations, and the
// SMTP password and the OpenAI key only go sealed with a passphrase typed once
// on each installation. Shown inside the Google Drive section once it is connected.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { ConfirmDialog, Notice, PasswordField } from './common.js';

export function SettingsSyncBlock({ sync, stamp, onSynced }) {
  const [state, setState] = useState(null);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);
  const [passphrase, setPassphrase] = useState('');
  const [changing, setChanging] = useState(false);
  const [mismatch, setMismatch] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const running = Boolean(sync.progress);
  const mounted = useRef(false);

  function loaded(result) {
    setState(result.settingsSync);
    onSynced(result);
  }

  useEffect(() => {
    // Opening the page reads what the other installations saved. A full sync runs the
    // channel itself, so while one is under way the page waits for it instead.
    if (!running) api('settings-sync/run', {}).then(loaded, setError);
  }, []);

  useEffect(() => {
    if (!mounted.current) {
      mounted.current = true;
      return;
    }
    if (!running) api('settings-sync').then(loaded, setError);
  }, [running, stamp]);

  async function save(replace) {
    const result = await api('settings-sync/passphrase', { passphrase, replace });
    loaded(result);
    setPassphrase('');
    setChanging(false);
    setMismatch(false);
    setConfirming(false);
    setError(null);
  }

  async function submit(event) {
    event.preventDefault();
    setNotice(null);
    if (changing) {
      setConfirming(true);
      return;
    }
    setBusy(true);
    setError(null);
    setMismatch(false);
    try {
      await save(false);
    } catch (failure) {
      setError(failure);
      setMismatch(failure.code === 'passphrase_mismatch');
    } finally {
      setBusy(false);
    }
  }

  async function forget() {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      loaded(await api('settings-sync/forget', {}));
      setNotice(t('settingsSync.forgotten'));
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  function cancelChange() {
    setChanging(false);
    setPassphrase('');
    setError(null);
  }

  const heading = html`
    <h3 class="group-title">${t('settingsSync.title')}</h3>
    <p>${t('settingsSync.intro')}</p>`;

  if (!state) {
    return html`
      <div class="settings-sync" id="settings-sync">
        ${heading}
        ${error ? html`<${Notice} tone="danger">${errorText(error)}<//>` : html`<p class="muted">${t('status.loading')}</p>`}
      </div>`;
  }

  const locked = state.locked.length > 0;
  // What waits for the passphrase, said for each group this server uses.
  const lockedText = { smtp: t('settingsSync.locked'), openai: t('settingsSync.lockedAi') };
  const pendingText = { smtp: t('settingsSync.pending'), openai: t('settingsSync.pendingAi') };
  const showForm = !state.hasPassphrase || locked || changing;
  const label = changing ? t('settingsSync.newPassphrase') : t('settingsSync.passphrase');
  const hint = changing ? t('settingsSync.changeHint')
    : locked && state.hasPassphrase ? t('settingsSync.lockedHint') : t('settingsSync.passphraseHint');

  return html`
    <div class="settings-sync" id="settings-sync">
      ${heading}
      ${!state.available && html`<p class="muted">${t('settingsSync.afterFirstSync')}</p>`}
      ${state.outcome === 'failed' && html`<${Notice} tone="warning">${t('settingsSync.failed')}<//>`}
      ${state.locked.filter((group) => lockedText[group]).map((group) => html`<${Notice} tone="warning">${lockedText[group]}<//>`)}
      ${state.pending.filter((group) => pendingText[group]).map((group) => html`<${Notice}>${pendingText[group]}<//>`)}
      ${showForm
        ? html`
          <form onSubmit=${submit}>
            ${!state.hasPassphrase && html`<p class="sync-state">${t('settingsSync.none')}</p>`}
            <${PasswordField} id="settings-passphrase" label=${label} value=${passphrase} onInput=${setPassphrase}
              autocomplete=${state.hasPassphrase || locked ? 'current-password' : 'new-password'} maxLength=${1024} hint=${hint} />
            <div class="actions">
              <button type="submit" class="button primary" disabled=${busy || passphrase.trim().length < 8}>
                ${changing ? t('settingsSync.change') : t('settingsSync.save')}
              </button>
              ${changing && html`<button type="button" class="button" disabled=${busy} onClick=${cancelChange}>${t('action.cancel')}</button>`}
              ${!changing && state.hasPassphrase && html`
                <button type="button" class="button quiet" disabled=${busy} onClick=${forget}>${t('settingsSync.forget')}</button>`}
            </div>
            ${mismatch && html`
              <p class="hint">
                <button type="button" class="link-button" onClick=${() => setConfirming(true)}>${t('settingsSync.useNew')}</button>
              </p>`}
          </form>`
        : html`
          <p class="sync-state ready">${t('settingsSync.ready')}</p>
          <div class="actions">
            <button type="button" class="button" disabled=${busy} onClick=${() => { setChanging(true); setNotice(null); }}>
              ${t('settingsSync.change')}
            </button>
            <button type="button" class="button quiet" disabled=${busy} onClick=${forget}>${t('settingsSync.forget')}</button>
          </div>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${notice && html`<${Notice} tone="success">${notice}<//>`}
      ${confirming && html`
        <${ConfirmDialog} title=${t('settingsSync.replaceTitle')} body=${t('settingsSync.replaceBody')}
          confirmLabel=${t('settingsSync.replace')} danger=${false}
          onClose=${() => setConfirming(false)} onConfirm=${() => save(true)} />`}
    </div>`;
}

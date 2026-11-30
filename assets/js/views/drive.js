import { html, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { formatBytes, formatDateTime } from '../format.js';
import { needsAttention, progressText, progressValue } from '../sync.js';
import { ConfirmDialog, Notice, Progress } from './common.js';

const REDIRECT_ADDRESS = 'http://127.0.0.1:8765';

/** The Google Drive card of the settings page. */
export function DriveCard({ sync }) {
  const [disconnecting, setDisconnecting] = useState(false);
  const { status, progress, failure } = sync;

  if (!status) {
    return html`
      <section class="card section drive">
        <h2>${t('sync.title')}</h2>
        ${sync.statusError
          ? html`<${Notice} tone="danger">${errorText(sync.statusError)}<//>`
          : html`<p class="muted">${t('status.loading')}</p>`}
      </section>`;
  }

  if (!status.available) {
    return html`
      <section class="card section drive">
        <h2>${t('sync.title')}</h2>
        <p>${t('sync.intro')}</p>
        <${Notice}>${t('sync.notConfigured')}<//>
      </section>`;
  }

  if (!status.connected) {
    return html`
      <section class="card section drive">
        <h2>${t('sync.title')}</h2>
        <p>${t('sync.intro')}</p>
        <${ConnectFlow} label=${t('sync.connect')} onConnected=${(next) => { sync.update(next); sync.run(); }} />
      </section>`;
  }

  const last = status.last;
  const signInAgain = last && last.outcome === 'error' && last.reason === 'authorization';
  return html`
    <section class="card section drive">
      <h2>${t('sync.title')}</h2>
      <p>${t('sync.connectedAs', { account: status.account })}</p>
      ${progress
        ? html`
          <div class="sync-progress" aria-live="polite">
            <p>${progressText(progress)}</p>
            <${Progress} value=${progressValue(progress)} label=${t('sync.progressLabel')} />
          </div>`
        : html`<${LastSync} last=${last} />`}
      ${!progress && last && last.outcome === 'remote_removed' && html`
        <${Notice} tone="warning" title=${t('sync.removedTitle')}>
          <p>${t('sync.removedBody')}</p>
          ${last.files > 0 && html`<p>${t('sync.removedLeftovers', { count: last.files, size: formatBytes(last.bytes) })}</p>`}
          <div class="actions tight">
            <button type="button" class="button primary" onClick=${() => sync.run({ recreate: true })}>${t('sync.recreate')}</button>
          </div>
          <p class="hint">${t('sync.recreateHint')}</p>
        <//>`}
      ${!progress && signInAgain && html`
        <${Notice} tone="warning" title=${t('sync.signInTitle')}>
          <p>${t('sync.signInBody')}</p>
          <${ConnectFlow} label=${t('sync.signInAgain')} onConnected=${(next) => { sync.update(next); sync.run(); }} />
        <//>`}
      ${failure && html`<${Notice} tone="danger">${errorText(failure)}<//>`}
      ${!progress && status.unsynced > 0 && html`<p class="muted">${t('sync.unsynced', { count: status.unsynced })}</p>`}
      <div class="actions">
        <button type="button" class="button primary" disabled=${Boolean(progress)} onClick=${() => sync.run()}>
          ${progress ? t('sync.running') : t('sync.now')}
        </button>
        <button type="button" class="button" disabled=${Boolean(progress)} onClick=${() => setDisconnecting(true)}>
          ${t('sync.disconnect')}
        </button>
      </div>
      ${disconnecting && html`
        <${ConfirmDialog} title=${t('sync.disconnectTitle')} body=${t('sync.disconnectBody')} confirmLabel=${t('sync.disconnect')}
          danger=${false} onClose=${() => setDisconnecting(false)}
          onConfirm=${async () => {
            sync.update(await api('sync/google/disconnect', {}));
            setDisconnecting(false);
          }} />`}
    </section>`;
}

function LastSync({ last }) {
  if (!last) return html`<p class="muted">${t('sync.never')}</p>`;
  const time = formatDateTime(last.at * 1000);
  if (last.outcome === 'synced') {
    return html`<p class="muted">${t('sync.lastSynced', {
      time, uploaded: last.uploaded, downloaded: last.downloaded, conflicted: last.conflicted,
    })}</p>`;
  }
  if (last.outcome === 'error' && last.reason !== 'authorization') {
    return html`<${Notice} tone="danger" title=${t('sync.lastFailed', { time })}>${t(`sync.reason.${last.reason}`)}<//>`;
  }
  return null;
}

/**
 * Google sign-in for a server that is not on Google's list of addresses:
 * Google sends the person to 127.0.0.1, which does not load, and they paste
 * that address here.
 */
function ConnectFlow({ label, onConnected }) {
  const [url, setUrl] = useState(null);
  const [pasted, setPasted] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function begin() {
    setBusy(true);
    setError(null);
    try {
      setUrl((await api('sync/google/start', {})).url);
      setPasted('');
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  async function finish(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      onConnected(await api('sync/google/finish', { url: pasted.trim() }));
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  if (!url) {
    return html`
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions tight">
        <button type="button" class="button primary" disabled=${busy} onClick=${begin}>${label}</button>
      </div>`;
  }

  return html`
    <form class="connect-steps" onSubmit=${finish}>
      <ol>
        <li>
          <p>${t('sync.connectStep1')}</p>
          <a class="button primary small" href=${url} target="_blank" rel="noopener noreferrer">${t('sync.openGoogle')}</a>
        </li>
        <li>
          <p>${t('sync.connectStep2', { address: REDIRECT_ADDRESS })}</p>
          <div class="field">
            <label for="google-return">${t('sync.pasteLabel')}</label>
            <input id="google-return" type="url" inputmode="url" value=${pasted} placeholder=${`${REDIRECT_ADDRESS}/?state=…&code=…`}
              onInput=${(event) => setPasted(event.currentTarget.value)} autocomplete="off" spellcheck="false" autocapitalize="off"
              maxlength="4096" required />
          </div>
        </li>
      </ol>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions tight">
        <button type="submit" class="button primary" disabled=${busy || pasted.trim() === ''}>
          ${busy ? t('sync.connecting') : t('sync.finish')}
        </button>
        <button type="button" class="button" disabled=${busy} onClick=${() => { setUrl(null); setError(null); }}>${t('action.cancel')}</button>
      </div>
    </form>`;
}

/** The sync in the top bar: shown while it runs, or when it needs a look. */
export function SyncIndicator({ sync }) {
  const { status, progress, failure } = sync;
  if (!status || !status.available || !status.connected) return null;
  if (progress) {
    return html`
      <a class="sync-indicator running" href="#/settings" title=${progressText(progress)} aria-label=${t('sync.running')}>
        <span class="icon icon-sync" aria-hidden="true"></span>
        <span class="label">${t('sync.running')}</span>
      </a>`;
  }
  const paused = needsAttention(status);
  if (!paused && !failure && !(status.last && status.last.outcome === 'error')) return null;
  return html`
    <a class="sync-indicator attention" href="#/settings" aria-label=${paused ? t('sync.paused') : t('sync.failed')}>
      <span class="icon icon-sync-problem" aria-hidden="true"></span>
      <span class="label">${paused ? t('sync.paused') : t('sync.failed')}</span>
    </a>`;
}

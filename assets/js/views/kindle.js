// Kindle in Settings (KindleSettingsDialog in the app, here as a section) and
// what a send reports: a notice for one book, the app's result dialog for several.

import { html, useEffect, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { amazonDocumentsUrl } from '../kindle.js';
import { Dialog, Notice, PasswordField, Snackbar } from './common.js';
import { openSettingsAt } from './chrome.js';

export function KindleSection({ synced = null, onSaved = () => {} }) {
  const [status, setStatus] = useState(null);
  const [error, setError] = useState(null);
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);
  const [email, setEmail] = useState('');
  const [smtp, setSmtp] = useState(null);

  function loaded(next) {
    setStatus(next);
    setSmtp({
      sender: next.senderEmail || '',
      host: next.smtpHost,
      port: String(next.smtpPort),
      username: next.smtpUsername || '',
      password: '',
    });
  }

  useEffect(() => {
    api('kindle').then((result) => loaded(result.kindle), setError);
  }, []);

  useEffect(() => {
    // Another installation's settings arrived: show them (the form starts over only when something changed).
    if (synced && status && JSON.stringify(synced) !== JSON.stringify(status)) loaded(synced);
  }, [synced]);

  async function run(route, body, message, after) {
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      loaded((await api(route, body)).kindle);
      setNotice(message);
      if (after) after();
      onSaved();
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  const saveEmail = (event) => {
    event.preventDefault();
    run('kindle/email', { email }, t('kindle.emailSaved'), () => setEmail(''));
  };
  const saveSmtp = (event) => {
    event.preventDefault();
    run('kindle/smtp', smtp, t('kindle.smtpSaved'));
  };
  const bind = (name) => ({
    value: smtp[name],
    onInput: (event) => {
      const value = event.currentTarget.value;
      setSmtp((current) => ({ ...current, [name]: value }));
    },
  });

  if (!status || !smtp) {
    return html`
      <section class="settings-section kindle" id="kindle-settings">
        <h2 class="section-title">${t('kindle.title')}</h2>
        ${error ? html`<${Notice} tone="danger">${errorText(error)}<//>` : html`<p class="muted">${t('status.loading')}</p>`}
      </section>`;
  }

  const smtpState = status.smtpReady ? t('kindle.smtpConfigured')
    : status.hasSmtpPassword || status.senderEmail ? t('kindle.smtpIncomplete') : t('kindle.smtpMissing');
  const smtpComplete = smtp.sender.trim() !== '' && smtp.host.trim() !== '' && smtp.port.trim() !== ''
    && smtp.username.trim() !== '' && (smtp.password.trim() !== '' || status.hasSmtpPassword);

  return html`
    <section class="settings-section kindle" id="kindle-settings">
      <h2 class="section-title">${t('kindle.title')}</h2>
      <p>${t('kindle.description')}</p>

      <form class="kindle-group" onSubmit=${saveEmail}>
        <h3 class="group-title">${t('kindle.emailHeading')}</h3>
        <p class=${`kindle-state ${status.kindleEmail ? 'ready' : ''}`}>
          ${status.kindleEmail ? t('kindle.emailConfigured', { email: status.kindleEmail }) : t('kindle.emailMissing')}
        </p>
        <div class="field">
          <label for="kindle-email">${t('kindle.emailLabel')}</label>
          <input id="kindle-email" type="email" autocomplete="off" spellcheck="false" autocapitalize="off" maxlength="320"
            placeholder=${t('kindle.emailPlaceholder')} value=${email} onInput=${(event) => setEmail(event.currentTarget.value)} />
        </div>
        <div class="actions">
          <button type="submit" class="button primary" disabled=${busy || email.trim() === ''}>${t('kindle.emailSave')}</button>
          <button type="button" class="button quiet" disabled=${busy || !status.kindleEmail}
            onClick=${() => run('kindle/email-clear', {}, t('kindle.emailCleared'))}>${t('kindle.emailClear')}</button>
        </div>
      </form>

      <p class="hint kindle-approval">
        ${t('kindle.approvalHint')}${' '}
        <a href=${amazonDocumentsUrl()} target="_blank" rel="noopener noreferrer">${t('kindle.approvalLink')}</a>
      </p>

      <form class="kindle-group" onSubmit=${saveSmtp}>
        <h3 class="group-title">${t('kindle.smtpHeading')}</h3>
        <p class=${`kindle-state ${status.smtpReady ? 'ready' : ''}`}>${smtpState}</p>
        <div class="field">
          <label for="kindle-sender">${t('kindle.senderLabel')}</label>
          <input id="kindle-sender" type="email" autocomplete="email" spellcheck="false" autocapitalize="off" maxlength="320"
            placeholder=${t('kindle.senderPlaceholder')} ...${bind('sender')} />
        </div>
        <div class="field-row smtp-server">
          <div class="field">
            <label for="kindle-host">${t('kindle.hostLabel')}</label>
            <input id="kindle-host" type="text" autocomplete="off" spellcheck="false" autocapitalize="off" maxlength="253" ...${bind('host')} />
          </div>
          <div class="field port">
            <label for="kindle-port">${t('kindle.portLabel')}</label>
            <input id="kindle-port" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" maxlength="5" ...${bind('port')} />
          </div>
        </div>
        <div class="field">
          <label for="kindle-user">${t('kindle.userLabel')}</label>
          <input id="kindle-user" type="text" autocomplete="off" spellcheck="false" autocapitalize="off" maxlength="320"
            placeholder=${t('kindle.userPlaceholder')} ...${bind('username')} />
        </div>
        <${PasswordField} id="kindle-password" label=${status.hasSmtpPassword ? t('kindle.passwordKeepLabel') : t('kindle.passwordLabel')}
          value=${smtp.password} onInput=${(password) => setSmtp((current) => ({ ...current, password }))}
          autocomplete="new-password" required=${false} maxLength=${1024} />
        <div class="actions">
          <button type="submit" class="button primary" disabled=${busy || !smtpComplete}>${t('kindle.smtpSave')}</button>
          <button type="button" class="button quiet" disabled=${busy || !(status.senderEmail || status.smtpUsername || status.hasSmtpPassword)}
            onClick=${() => run('kindle/smtp-clear', {}, t('kindle.smtpCleared'))}>${t('kindle.smtpClear')}</button>
        </div>
      </form>

      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${notice && html`<${Notice} tone="success">${notice}<//>`}
    </section>`;
}

/** Why one send did not go through, in words, with the server's own answer when there is one. */
export function failureText(failure) {
  if (!failure) return t('kindle.sendFailed');
  if (failure.error) return errorText(failure.error);
  if (failure.result === 'unknown') return t('kindle.unknown');
  if (failure.result === 'too_large') return t('kindle.tooLarge');
  const reason = failure.reason && t(`kindle.reason.${failure.reason}`);
  return reason && reason !== `kindle.reason.${failure.reason}` ? reason : t('kindle.sendFailed');
}

/** While a send runs: which book is being readied, then the e-mail going out. */
export function KindleProgress({ progress }) {
  const text = progress.preparing && progress.total > 1
    ? t('kindle.preparing', { done: Math.min(progress.done + 1, progress.total), total: progress.total })
    : t('kindle.sending');
  return html`<${Snackbar}><p>${text}</p><//>`;
}

/** The outcome of sending one book, or why sending could not start. */
export function KindleResult({ report, onClose }) {
  const item = report.items[0];
  const sent = report.items.length === 1 && item.delivery === 'sent';
  useEffect(() => {
    // Good news goes away on its own, like the app's notices; a failure waits to be read.
    if (!sent) return undefined;
    const timer = setTimeout(onClose, 6000);
    return () => clearTimeout(timer);
  }, [report]);
  if (sent) {
    return html`
      <${Snackbar} tone="success" onClose=${onClose}>
        <p>${t('kindle.sent')}</p><p class="small">${t('kindle.deliveryHint')}</p>
      <//>`;
  }
  const failure = report.failure;
  const text = item.delivery === 'too_large' ? t('kindle.tooLarge')
    : item.delivery === 'preparation_failed' ? t('kindle.delivery.preparation_failed')
      : failureText(failure);
  return html`
    <${Snackbar} tone=${item.delivery === 'unknown' ? 'warning' : 'danger'} onClose=${onClose}>
      <p>${text}</p>
      ${failure && failure.detail && html`<p class="small server-reply">${t('kindle.serverSaid', { detail: failure.detail })}</p>`}
      ${failure && failure.error && failure.error.code === 'kindle_not_configured' && html`
        <button type="button" class="button small" onClick=${() => { onClose(); openSettingsAt('kindle-settings'); }}>${t('nav.settings')}</button>`}
    <//>`;
}

/** A send that could not start (not set up, signed out): reported for every book as failed. */
export function kindleFailure(ids, error) {
  return { items: ids.map((id) => ({ id, delivery: 'failed' })), emailCount: 0, sentCount: 0, retryable: ids, failure: { result: 'failed', reason: null, error } };
}

/** KindleBatchResultDialog: how many books went out, and what became of each. */
export function KindleBatchDialog({ report, titles, onClose }) {
  const failure = report.failure;
  return html`
    <${Dialog} title=${t('kindle.batchSend')} onClose=${onClose} className="small kindle-report">
      <p>${t('kindle.batchSummary', { sent: report.sentCount, total: report.items.length, emails: report.emailCount })}</p>
      ${failure && failure.result === 'unknown' && html`<p class="hint">${t('kindle.batchUnknownHint')}</p>`}
      ${failure && failure.result !== 'unknown' && html`<p class="hint">${failureText(failure)}</p>`}
      ${failure && failure.detail && html`<p class="hint server-reply">${t('kindle.serverSaid', { detail: failure.detail })}</p>`}
      ${report.sentCount > 0 && html`<p class="hint">${t('kindle.deliveryHint')}</p>`}
      <ul class="kindle-items">
        ${report.items.map((item) => html`
          <li key=${item.id}>
            <span class="kindle-item-title">${titles.get(item.id) || item.id}</span>
            <span class=${`kindle-item-state ${item.delivery}`}>${t(`kindle.delivery.${item.delivery}`)}</span>
          </li>`)}
      </ul>
      <div class="actions end">
        <button type="button" class="button primary" onClick=${onClose} autofocus>${t('action.close')}</button>
      </div>
    <//>`;
}

import { html, useState } from '../lib.js';
import { api } from '../api.js';
import { t } from '../i18n.js';
import { Dialog } from './common.js';

export const SUPPORT_EMAIL = 'foliore@johankrs.com';
const MAX_MESSAGE = 4000;

/**
 * The app's Support form: only the message goes, through this server, to the
 * same Foliore address the app uses. When that fails, the text stays and the
 * person's own mail program can send it to the same inbox.
 */
export function SupportDialog({ onClose }) {
  const [message, setMessage] = useState('');
  const [sending, setSending] = useState(false);
  const [outcome, setOutcome] = useState(null);

  async function send(event) {
    event.preventDefault();
    setSending(true);
    try {
      await api('support/report', { message });
      setOutcome('sent');
    } catch {
      setOutcome('failed');
    }
    setSending(false);
  }

  const subject = `Foliore Web · ${t('support.title')}`;
  const mailto = `mailto:${SUPPORT_EMAIL}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(message)}`;
  const sent = outcome === 'sent';
  return html`
    <${Dialog} title=${t('support.title')} onClose=${sending ? () => {} : onClose} className="support-dialog">
      <form onSubmit=${send}>
        <p class="support-address"><a href=${`mailto:${SUPPORT_EMAIL}`}>${SUPPORT_EMAIL}</a></p>
        <p>${t('support.description')}</p>
        <div class="field">
          <label for="support-message">${t('support.message')}</label>
          <textarea id="support-message" rows="6" maxLength=${MAX_MESSAGE} value=${message} disabled=${sending || sent}
            onInput=${(event) => setMessage(event.currentTarget.value)}></textarea>
        </div>
        ${outcome && html`
          <p class=${`support-outcome ${outcome}`} role="status">${t(sent ? 'support.success' : 'support.failure')}</p>`}
        <div class="actions end">
          ${outcome === 'failed' && html`
            <a class="button" href=${mailto}>${t('support.email')}</a>`}
          ${sent
            ? html`<button type="button" class="button primary" onClick=${onClose}>${t('action.close')}</button>`
            : html`
              <button type="submit" class="button primary" disabled=${sending || message.trim() === ''}>
                ${sending ? t('support.sending') : t('support.send')}
              </button>`}
        </div>
      </form>
    <//>`;
}

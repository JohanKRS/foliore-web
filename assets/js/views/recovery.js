import { html, useEffect, useState } from '../lib.js';
import { t } from '../i18n.js';
import { Notice } from './common.js';

/**
 * Shows a new recovery key once. The books are encrypted with the password;
 * if it is forgotten, this key is the only way to open them again.
 */
export function RecoveryKeyPanel({ recoveryKey, onDone, doneLabel }) {
  const [saved, setSaved] = useState(false);
  const [copied, setCopied] = useState(false);
  const [fileUrl, setFileUrl] = useState(null);

  useEffect(() => {
    const text = `${t('recovery.fileHeading')}\n\n${recoveryKey}\n\n${t('recovery.fileBody', { address: location.origin + location.pathname })}\n`;
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain;charset=utf-8' }));
    setFileUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [recoveryKey]);

  async function copy() {
    try {
      await navigator.clipboard.writeText(recoveryKey);
      setCopied(true);
    } catch {
      // Without clipboard access (plain HTTP), the key can still be selected and copied by hand.
      const selection = window.getSelection();
      const range = document.createRange();
      range.selectNodeContents(document.getElementById('recovery-key-value'));
      selection.removeAllRanges();
      selection.addRange(range);
    }
  }

  return html`
    <div class="recovery">
      <h2>${t('recovery.title')}</h2>
      <p>${t('recovery.body')}</p>
      <p class="recovery-key" id="recovery-key-value" translate="no">${recoveryKey}</p>
      <div class="actions">
        <button type="button" class="button" onClick=${copy}>${copied ? t('recovery.copied') : t('action.copy')}</button>
        ${fileUrl && html`<a class="button" href=${fileUrl} download=${t('recovery.fileName')}>${t('recovery.download')}</a>`}
      </div>
      <${Notice} tone="warning">${t('recovery.warning')}<//>
      <label class="check-row">
        <input type="checkbox" checked=${saved} onChange=${(event) => setSaved(event.currentTarget.checked)} />
        <span>${t('recovery.confirm')}</span>
      </label>
      <div class="actions">
        <button type="button" class="button primary" disabled=${!saved} onClick=${onDone}>${doneLabel || t('action.continue')}</button>
      </div>
    </div>`;
}

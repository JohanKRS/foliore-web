import { html, useState } from '../lib.js';
import { api, setCsrf } from '../api.js';
import { errorText, t } from '../i18n.js';
import { InsecureNotice, Notice, PasswordField, Wordmark, formatWait, useCountdown } from './common.js';

export function LoginView({ state, onSignedIn }) {
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [wait, startWait] = useCountdown();

  async function signIn(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const result = await api('auth/login', { password });
      setCsrf(result.csrf);
      await onSignedIn();
    } catch (failure) {
      setError(failure);
      if (failure.details && failure.details.retryAfter) startWait(failure.details.retryAfter);
      setPassword('');
      setBusy(false);
    }
  }

  return html`
    <main class="center-page">
      <form class="card narrow login" onSubmit=${signIn}>
        <${Wordmark} />
        <p class="lede">${t('login.intro')}</p>
        <${InsecureNotice} state=${state} />
        <${PasswordField} id="password" label=${t('field.password')} value=${password} onInput=${setPassword}
          autocomplete="current-password" autofocus=${true} />
        ${error && html`<${Notice} tone="danger">
          ${errorText(error)}${wait > 0 ? ` ${t('login.waitFor', { time: formatWait(wait) })}` : ''}
        <//>`}
        <div class="actions">
          <button type="submit" class="button primary wide" disabled=${busy || wait > 0 || password === ''}>
            ${busy ? t('status.signingIn') : t('login.submit')}
          </button>
        </div>
        <details class="forgot">
          <summary>${t('login.forgot')}</summary>
          <p>${t('login.forgotHelp')}</p>
        </details>
      </form>
    </main>`;
}

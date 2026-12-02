import { html, useEffect, useState } from '../lib.js';
import { api, setCsrf } from '../api.js';
import { errorText, t } from '../i18n.js';
import {
  InsecureNotice, Notice, PasswordField, PhpMissingNotice, Wordmark, formatWait, rememberedUsername, useCountdown,
} from './common.js';
import { RecoveryKeyPanel } from './recovery.js';

/**
 * Sign-in with the user name, which this browser remembers, and the password.
 * An account whose password an administrator chose goes on to ChoosePassword
 * before the library opens.
 */
export function LoginView({ state, onSignedIn }) {
  const [username, setUsername] = useState(rememberedUsername);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [wait, startWait] = useCountdown();
  const [recoveryKey, setRecoveryKey] = useState(null);
  // The server's answer when the password was chosen by an administrator: { reason, libraryLocked }.
  const [change, setChange] = useState(null);
  // A remembered name goes straight to the password.
  const [nameFirst] = useState(() => username === '');

  useEffect(() => {
    // autofocus only works when the page loads, not after signing out.
    document.getElementById(nameFirst ? 'username' : 'password')?.focus();
  }, []);

  async function finish(result) {
    setCsrf(result.csrf);
    // A new library key (first sign-in, a library from before encryption, or one that started over).
    if (result.recoveryKey) {
      setRecoveryKey(result.recoveryKey);
      return;
    }
    await onSignedIn();
  }

  async function signIn(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      await finish(await api('auth/login', { username, password }));
    } catch (failure) {
      if (failure.code === 'password_change_required') {
        setChange(failure.details);
        setBusy(false);
        return;
      }
      setError(failure);
      if (failure.details && failure.details.retryAfter) startWait(failure.details.retryAfter);
      setPassword('');
      setBusy(false);
    }
  }

  if (recoveryKey) {
    return html`
      <main class="center-page">
        <section class="card install">
          <${Wordmark} />
          <${Notice} tone="info">${t('recovery.loginNotice')}<//>
          <${RecoveryKeyPanel} recoveryKey=${recoveryKey} onDone=${onSignedIn} doneLabel=${t('recovery.openLibrary')} />
        </section>
      </main>`;
  }

  if (change) {
    return html`<${ChoosePassword} change=${change} username=${username} password=${password} onDone=${finish}
      onCancel=${() => { setChange(null); setPassword(''); }} />`;
  }

  const wrong = error && error.code === 'wrong_password';
  return html`
    <main class="center-page">
      <form class="card narrow login" onSubmit=${signIn}>
        <${Wordmark} />
        <p class="lede">${t('login.introAccounts')}</p>
        <${InsecureNotice} state=${state} />
        ${(state.phpMissing || []).length > 0 && html`<${PhpMissingNotice} missing=${state.phpMissing} />`}
        <div class="field">
          <label for="username">${t('field.username')}</label>
          <input id="username" value=${username} onInput=${(event) => setUsername(event.currentTarget.value)}
            autocomplete="username" autofocus=${nameFirst} spellcheck="false" autocapitalize="off" maxlength="64" required />
        </div>
        <${PasswordField} id="password" label=${t('field.password')} value=${password} onInput=${setPassword}
          autocomplete="current-password" autofocus=${!nameFirst} />
        ${error && html`<${Notice} tone="danger">
          ${wrong ? t('login.wrongNameOrPassword') : errorText(error)}${wait > 0 ? ` ${t('login.waitFor', { time: formatWait(wait) })}` : ''}
        <//>`}
        <div class="actions">
          <button type="submit" class="button primary wide"
            disabled=${busy || wait > 0 || password === '' || username.trim() === ''}>
            ${busy ? t('status.signingIn') : t('login.submit')}
          </button>
        </div>
        <details class="forgot">
          <summary>${t('login.forgot')}</summary>
          <p>${t('login.forgotUsername')}</p>
          <p>${t('login.forgotAccounts')}</p>
          <p><strong>${t('login.forgotInstaller')}</strong> ${t('login.forgotHelp')}</p>
        </details>
      </form>
    </main>`;
}

/**
 * The first sign-in with a password an administrator chose. The person picks
 * their own, which is what locks their books. After a reset, the books open
 * again with the recovery key, or the library starts over empty.
 */
function ChoosePassword({ change, username, password, onDone, onCancel }) {
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [recoveryKey, setRecoveryKey] = useState('');
  const [startOver, setStartOver] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const mismatch = confirm !== '' && confirm !== next;
  const locked = change.reason === 'reset' && change.libraryLocked;

  async function submit(event) {
    event.preventDefault();
    if (mismatch) return;
    setBusy(true);
    setError(null);
    try {
      await onDone(await api('auth/login', {
        username, password, newPassword: next, recoveryKey: locked && !startOver ? recoveryKey : '', startOver: locked && startOver,
      }));
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <main class="center-page">
      <form class="card install" onSubmit=${submit}>
        <${Wordmark} />
        <h2>${t('login.chooseTitle')}</h2>
        <p>${change.reason === 'reset' ? t('login.chooseReset') : t('login.chooseNew')}</p>
        <${PasswordField} id="choose-password" label=${t('field.newPassword')} value=${next} onInput=${setNext}
          autocomplete="new-password" autofocus=${true} hint=${t('password.rules')} />
        <${PasswordField} id="choose-password-confirm" label=${t('field.passwordConfirm')} value=${confirm} onInput=${setConfirm}
          autocomplete="new-password" hint=${mismatch ? t('error.passwords_do_not_match') : ''} />
        ${locked && html`
          <div class="field">
            <label for="login-recovery-key">${t('recovery.fieldLabel')}</label>
            <input id="login-recovery-key" class="mono-input" value=${recoveryKey} disabled=${startOver}
              onInput=${(event) => setRecoveryKey(event.currentTarget.value)}
              autocomplete="off" spellcheck="false" autocapitalize="characters" />
            <p class="hint">${t('login.recoveryHint')}</p>
          </div>
          <label class="check-row">
            <input type="checkbox" checked=${startOver} onChange=${(event) => setStartOver(event.currentTarget.checked)} />
            <span>${t('login.startOver')}</span>
          </label>
          ${startOver && html`<${Notice} tone="warning">${t('login.startOverWarning')}<//>`}`}
        ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
        <div class="actions">
          <button type="button" class="button" onClick=${onCancel} disabled=${busy}>${t('action.back')}</button>
          <button type="submit" class="button primary"
            disabled=${busy || next.length < 8 || mismatch || confirm === '' || (locked && !startOver && recoveryKey.trim() === '')}>
            ${busy ? t('status.signingIn') : t('login.chooseSubmit')}
          </button>
        </div>
      </form>
    </main>`;
}

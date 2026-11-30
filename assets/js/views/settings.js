import { html, useEffect, useState, applyTheme } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import {
  ChoiceGroup, LanguageSelect, Notice, PasswordField, formatWait, themeOptions, useCountdown,
} from './common.js';
import { RecoveryKeyPanel } from './recovery.js';
import { DriveCard } from './drive.js';

export function SettingsView({ sync, onSignedOut, onLanguage }) {
  const [settings, setSettings] = useState(null);
  const [error, setError] = useState(null);

  async function reload() {
    try {
      setSettings(await api('settings'));
    } catch (failure) {
      if (failure.code === 'not_signed_in') return onSignedOut();
      setError(failure);
    }
    return undefined;
  }

  useEffect(() => {
    reload();
  }, []);

  if (error) return html`<section class="page"><${Notice} tone="danger">${errorText(error)}<//></section>`;
  if (!settings) return html`<section class="page"><p class="muted">${t('status.loading')}</p></section>`;

  return html`
    <section class="page settings">
      <h1 class="page-title">${t('nav.settings')}</h1>
      <${Appearance} settings=${settings} onChange=${setSettings} onLanguage=${onLanguage} />
      <${DriveCard} sync=${sync} />
      <${ChangePassword} onChanged=${reload} />
      <${RecoveryKeyCard} />
      <${SessionsCard} settings=${settings} onChanged=${reload} onSignedOut=${onSignedOut} />
      <${About} settings=${settings} />
    </section>`;
}

function Appearance({ settings, onChange, onLanguage }) {
  const [error, setError] = useState(null);

  async function save(changes) {
    setError(null);
    try {
      const saved = await api('settings/preferences', changes);
      onChange({ ...settings, ...saved });
      if (changes.theme) applyTheme(saved.theme);
      if (changes.language) await onLanguage(saved.language);
    } catch (failure) {
      setError(failure);
    }
  }

  return html`
    <section class="card section">
      <h2>${t('settings.appearance')}</h2>
      <${ChoiceGroup} name="theme" label=${t('settings.theme')} options=${themeOptions()} value=${settings.theme}
        onChange=${(theme) => save({ theme })} />
      <${LanguageSelect} id="language" value=${language()} onChange=${(code) => save({ language: code })} />
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
    </section>`;
}

function ChangePassword({ onChanged }) {
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [done, setDone] = useState(null);
  const [wait, startWait] = useCountdown();
  const mismatch = confirm !== '' && confirm !== next;

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    setDone(null);
    try {
      const result = await api('settings/password', { current, new: next, confirm });
      setCurrent('');
      setNext('');
      setConfirm('');
      setDone(result);
      onChanged();
    } catch (failure) {
      setError(failure);
      if (failure.details && failure.details.retryAfter) startWait(failure.details.retryAfter);
    } finally {
      setBusy(false);
    }
  }

  return html`
    <form class="card section" onSubmit=${submit}>
      <h2>${t('settings.password')}</h2>
      <${PasswordField} id="current-password" label=${t('field.currentPassword')} value=${current} onInput=${setCurrent}
        autocomplete="current-password" />
      <${PasswordField} id="next-password" label=${t('field.newPassword')} value=${next} onInput=${setNext}
        autocomplete="new-password" hint=${t('password.rules')} />
      <${PasswordField} id="confirm-next-password" label=${t('field.passwordConfirm')} value=${confirm} onInput=${setConfirm}
        autocomplete="new-password" hint=${mismatch ? t('error.passwords_do_not_match') : ''} />
      ${error && html`<${Notice} tone="danger">
        ${errorText(error)}${wait > 0 ? ` ${t('login.waitFor', { time: formatWait(wait) })}` : ''}
      <//>`}
      ${done && html`<${Notice} tone="success">
        ${t('settings.passwordChanged')} ${done.signedOutOthers > 0 ? t('settings.othersSignedOut', { count: done.signedOutOthers }) : ''}
      <//>`}
      <div class="actions">
        <button type="submit" class="button primary"
          disabled=${busy || wait > 0 || current === '' || next.length < 8 || mismatch || confirm === ''}>
          ${t('settings.changePassword')}
        </button>
      </div>
    </form>`;
}

function RecoveryKeyCard() {
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [created, setCreated] = useState(null);
  const [wait, startWait] = useCountdown();

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      const result = await api('settings/recovery-key', { password });
      setPassword('');
      setCreated(result.recoveryKey);
    } catch (failure) {
      setError(failure);
      if (failure.details && failure.details.retryAfter) startWait(failure.details.retryAfter);
    } finally {
      setBusy(false);
    }
  }

  if (created) {
    return html`
      <section class="card section">
        <${RecoveryKeyPanel} recoveryKey=${created} onDone=${() => setCreated(null)} doneLabel=${t('action.done')} />
      </section>`;
  }

  return html`
    <form class="card section" onSubmit=${submit}>
      <h2>${t('recovery.settingsTitle')}</h2>
      <p>${t('recovery.settingsBody')}</p>
      <${PasswordField} id="recovery-password" label=${t('field.password')} value=${password} onInput=${setPassword}
        autocomplete="current-password" />
      ${error && html`<${Notice} tone="danger">
        ${errorText(error)}${wait > 0 ? ` ${t('login.waitFor', { time: formatWait(wait) })}` : ''}
      <//>`}
      <div class="actions">
        <button type="submit" class="button" disabled=${busy || wait > 0 || password === ''}>${t('recovery.settingsCreate')}</button>
      </div>
    </form>`;
}

function SessionsCard({ settings, onChanged, onSignedOut }) {
  const [message, setMessage] = useState(null);
  const [error, setError] = useState(null);

  async function signOutOthers() {
    setError(null);
    try {
      const result = await api('auth/logout-others', {});
      setMessage(t('settings.othersSignedOut', { count: result.signedOut }));
      onChanged();
    } catch (failure) {
      setError(failure);
    }
  }

  async function signOut() {
    try {
      await api('auth/logout', {});
    } catch {
      // Signed out already, or the session expired: either way, show the sign-in page.
    }
    onSignedOut();
  }

  return html`
    <section class="card section">
      <h2>${t('settings.sessions')}</h2>
      <p>${t('settings.sessionCount', { count: settings.sessions })}</p>
      ${message && html`<${Notice} tone="success">${message}<//>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions">
        <button class="button" disabled=${settings.sessions < 2} onClick=${signOutOthers}>${t('settings.signOutOthers')}</button>
        <button class="button danger" onClick=${signOut}>${t('settings.signOut')}</button>
      </div>
    </section>`;
}

function About({ settings }) {
  return html`
    <section class="card section about">
      <h2>${t('settings.about')}</h2>
      <dl>
        <dt>${t('settings.version')}</dt><dd>Foliore Web ${settings.version}</dd>
        <dt>${t('settings.server')}</dt><dd>PHP ${settings.phpVersion}</dd>
        <dt>${t('settings.deviceId')}</dt><dd class="mono">${settings.deviceId}</dd>
        <dt>${t('settings.dataFolder')}</dt>
        <dd>${settings.dataInsideWebFolder ? t('settings.dataInside') : t('settings.dataOutside')}</dd>
      </dl>
      <p>${t('settings.license')}</p>
      <p class="links">
        <a href="https://github.com/JohanKRS/foliore-web" target="_blank" rel="noopener noreferrer">${t('settings.sourceCode')}</a>
        <a href="LICENSE" target="_blank" rel="noopener">${t('settings.licenseText')}</a>
      </p>
    </section>`;
}

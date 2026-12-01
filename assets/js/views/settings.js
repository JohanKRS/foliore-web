import { html, useEffect, useState, applyTheme } from '../lib.js';
import { api } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import {
  ChoiceGroup, LanguageSelect, Notice, PasswordField, formatWait, themeOptions, darkBackgroundOptions, useCountdown,
} from './common.js';
import { RecoveryKeyPanel } from './recovery.js';
import { DriveCard } from './drive.js';
import { BottomBar, Ornament, TopChrome, takeSettingsFocus } from './chrome.js';
import { KindleSection } from './kindle.js';
import { AiSection } from './ai.js';
import { AboutSection } from './about.js';
import { PublicDomainLinks } from './public-domain.js';
import { AccountsSection, roleLabel } from './accounts.js';

export function SettingsView({ sync, banner, bookCount = 0, trashCount = 0, onSignedOut, onLanguage }) {
  const [settings, setSettings] = useState(null);
  const [error, setError] = useState(null);
  // Kindle and AI settings brought by another installation, and a tick after each change made here.
  const [synced, setSynced] = useState(null);
  const [settingsStamp, setSettingsStamp] = useState(0);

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

  useEffect(() => {
    // Sync in the bottom bar opens this page at the Google Drive section when it needs a look,
    // and Kindle at its own section when it is not set up yet.
    const focus = settings && takeSettingsFocus();
    if (focus) requestAnimationFrame(() => document.getElementById(focus)?.scrollIntoView({ block: 'start' }));
  }, [Boolean(settings)]);

  const page = (body) => html`
    <${TopChrome} title=${t('nav.settings')} />
    <section class="page-body settings">
      ${banner}
      ${body}
    </section>
    <${BottomBar} active="settings" sync=${sync} />`;

  if (error) return page(html`<${Notice} tone="danger">${errorText(error)}<//>`);
  if (!settings) return page(html`<p class="muted">${t('status.loading')}</p>`);

  // The app's settings: a short title over each part, with the ornament between them.
  return page(html`
    <${Appearance} settings=${settings} onChange=${setSettings} onLanguage=${onLanguage} />
    <${Ornament} className="section-ornament" />
    <${KindleSection} synced=${synced && synced.kindle} onSaved=${() => setSettingsStamp((stamp) => stamp + 1)} />
    <${Ornament} className="section-ornament" />
    <${AiSection} synced=${synced && synced.ai} onSaved=${() => setSettingsStamp((stamp) => stamp + 1)} />
    <${Ornament} className="section-ornament" />
    <${DriveCard} sync=${sync} settingsStamp=${settingsStamp} onSynced=${setSynced} />
    <${Ornament} className="section-ornament" />
    <${TrashSection} count=${trashCount} />
    <${Ornament} className="section-ornament" />
    <${ChangePassword} onChanged=${reload} />
    <${Ornament} className="section-ornament" />
    <${RecoveryKeyCard} />
    <${Ornament} className="section-ornament" />
    <${SessionsCard} settings=${settings} onChanged=${reload} onSignedOut=${onSignedOut} />
    ${settings.account.role === 'admin' && html`
      <${Ornament} className="section-ornament" />
      <${AccountsSection} onSignedOut=${onSignedOut} />`}
    <${Ornament} className="section-ornament" />
    <${AboutSection} settings=${settings} />
    ${bookCount > 0 && html`
      <${Ornament} className="section-ornament" />
      <${PublicDomainLinks} />`}`);
}

/** Where the Trash is when the library has nothing in it to show the header's button. */
function TrashSection({ count }) {
  return html`
    <section class="settings-section" id="trash-settings">
      <h2 class="section-title">${t('nav.trash')}</h2>
      <p class="muted">${t('trash.settingsBody')}</p>
      <div class="actions">
        <a class="button" href="#/trash">
          <span class="icon icon-delete" aria-hidden="true"></span>${count > 0 ? t('trash.openCount', { count }) : t('trash.open')}
        </a>
      </div>
    </section>`;
}

function Appearance({ settings, onChange, onLanguage }) {
  const [error, setError] = useState(null);

  async function save(changes) {
    setError(null);
    try {
      const saved = await api('settings/preferences', changes);
      onChange({ ...settings, ...saved });
      if (changes.theme || changes.darkBackground) applyTheme(saved.theme, saved.darkBackground);
      if (changes.language) await onLanguage(saved.language);
    } catch (failure) {
      setError(failure);
    }
  }

  return html`
    <section class="settings-section">
      <h2 class="section-title">${t('settings.appearance')}</h2>
      <${ChoiceGroup} name="theme" label=${t('settings.theme')} options=${themeOptions()} value=${settings.theme}
        onChange=${(theme) => save({ theme })} />
      <${ChoiceGroup} name="dark-background" label=${t('settings.darkBackground')} options=${darkBackgroundOptions()}
        value=${settings.darkBackground || 'standard'} disabled=${settings.theme === 'light'}
        onChange=${(darkBackground) => save({ darkBackground })} />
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
    <form class="settings-section" onSubmit=${submit}>
      <h2 class="section-title">${t('settings.password')}</h2>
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
      <section class="settings-section">
        <${RecoveryKeyPanel} recoveryKey=${created} onDone=${() => setCreated(null)} doneLabel=${t('action.done')} />
      </section>`;
  }

  return html`
    <form class="settings-section" onSubmit=${submit}>
      <h2 class="section-title">${t('recovery.settingsTitle')}</h2>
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
    <section class="settings-section">
      <h2 class="section-title">${t('settings.sessions')}</h2>
      <p>${t('settings.signedInAs', { name: settings.account.username, role: roleLabel(settings.account.role) })}</p>
      <p>${t('settings.sessionCount', { count: settings.sessions })}</p>
      ${message && html`<${Notice} tone="success">${message}<//>`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions">
        <button class="button" disabled=${settings.sessions < 2} onClick=${signOutOthers}>${t('settings.signOutOthers')}</button>
        <button class="button danger" onClick=${signOut}>${t('settings.signOut')}</button>
      </div>
    </section>`;
}

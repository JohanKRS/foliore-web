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

// The section shown on a computer, kept while the page stays open.
let lastSection = 'appearance';

export function SettingsView({ sync, banner, bookCount = 0, trashCount = 0, onSignedOut, onLanguage }) {
  const [settings, setSettings] = useState(null);
  const [error, setError] = useState(null);
  // Kindle and AI settings brought by another installation, and a tick after each change made here.
  const [synced, setSynced] = useState(null);
  const [settingsStamp, setSettingsStamp] = useState(0);
  const [current, setCurrent] = useState(lastSection);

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

  function show(id) {
    lastSection = id;
    setCurrent(id);
  }

  useEffect(() => {
    // Sync in the bottom bar opens this page at the Google Drive section when it needs a look,
    // and Kindle at its own section when it is not set up yet.
    const focus = settings && takeSettingsFocus();
    if (!focus) return;
    const group = document.getElementById(focus)?.closest('.settings-group');
    if (group) show(group.dataset.section);
    requestAnimationFrame(() => document.getElementById(focus)?.scrollIntoView({ block: 'start' }));
  }, [Boolean(settings)]);

  const page = (body) => html`
    <${TopChrome} title=${t('nav.settings')} page="settings" />
    <section class=${`page-body settings ${settings ? 'with-nav' : ''}`}>
      ${banner}
      ${body}
    </section>
    <${BottomBar} active="settings" sync=${sync} />`;

  if (error) return page(html`<${Notice} tone="danger">${errorText(error)}<//>`);
  if (!settings) return page(html`<p class="muted">${t('status.loading')}</p>`);

  const savedHere = () => setSettingsStamp((stamp) => stamp + 1);
  // The app's settings: a short title over each part, with the ornament between them. On a
  // phone they follow one another; on a computer a list on the left shows one group at a time.
  const groups = [
    { id: 'appearance', icon: 'palette', label: t('settings.appearance'),
      parts: [html`<${Appearance} settings=${settings} onChange=${setSettings} onLanguage=${onLanguage} />`] },
    { id: 'kindle', icon: 'mail', label: t('kindle.title'),
      parts: [html`<${KindleSection} synced=${synced && synced.kindle} onSaved=${savedHere} />`] },
    { id: 'ai', icon: 'auto-awesome', label: t('ai.title'),
      parts: [html`<${AiSection} synced=${synced && synced.ai} onSaved=${savedHere} />`] },
    { id: 'sync', icon: 'sync', label: t('sync.title'),
      parts: [html`<${DriveCard} sync=${sync} settingsStamp=${settingsStamp} onSynced=${setSynced} />`] },
    { id: 'trash', icon: 'delete', label: t('nav.trash'), parts: [html`<${TrashSection} count=${trashCount} />`] },
    { id: 'security', icon: 'lock', label: t('settings.security'),
      parts: [
        html`<${ChangePassword} onChanged=${reload} />`,
        html`<${RecoveryKeyCard} />`,
        html`<${SessionsCard} settings=${settings} onChanged=${reload} onSignedOut=${onSignedOut} />`,
      ] },
    settings.account.role === 'admin' && { id: 'accounts', icon: 'group', label: t('accounts.title'),
      parts: [html`<${AccountsSection} onSignedOut=${onSignedOut} />`] },
    { id: 'about', icon: 'info', label: t('settings.about'),
      parts: [html`<${AboutSection} settings=${settings} />`, bookCount > 0 && html`<${PublicDomainLinks} />`].filter(Boolean) },
  ].filter(Boolean);
  const shown = groups.some((group) => group.id === current) ? current : groups[0].id;

  return page(html`
    <div class="settings-layout">
      <nav class="settings-nav" aria-label=${t('settings.sections')}>
        <ul>
          ${groups.map((group) => html`
            <li key=${group.id}>
              <button type="button" class="settings-nav-item" aria-current=${group.id === shown ? 'true' : undefined}
                onClick=${() => { show(group.id); window.scrollTo({ top: 0 }); }}>
                <span class=${`icon icon-${group.icon}`} aria-hidden="true"></span>
                <span>${group.label}</span>
              </button>
            </li>`)}
        </ul>
        <p class="settings-nav-account">${t('settings.signedInAs', { name: settings.account.username, role: roleLabel(settings.account.role) })}</p>
      </nav>
      <div class="settings-groups">
        ${groups.map((group, index) => html`
          ${index > 0 && html`<${Ornament} className="section-ornament between-groups" />`}
          <div key=${group.id} class=${`settings-group ${group.id === shown ? 'current' : ''}`} data-section=${group.id}>
            ${group.parts.map((part, partIndex) => html`
              ${partIndex > 0 && html`<${Ornament} className="section-ornament" />`}
              ${part}`)}
          </div>`)}
      </div>
    </div>`);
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

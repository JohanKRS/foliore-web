import { html, useContext, useEffect, useRef, useState, applyTheme } from '../lib.js';
import { api, apiBinary } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import {
  ChoiceGroup, LanguageSelect, Notice, PasswordField, formatWait, themeOptions, darkBackgroundOptions, useCountdown,
} from './common.js';
import { formatBytes } from '../format.js';
import { forgetBooks, keepsBooks, keptBooks, setKeepsBooks } from '../offline.js';
import { useInstall } from '../pwa.js';
import { RecoveryKeyPanel } from './recovery.js';
import { BottomBar, ChromeContext, Ornament, TopChrome, signOutHere } from './chrome.js';
import { pageReady } from '../transition.js';
import { Avatar, photoForUpload } from './avatar.js';
import { KindleSection } from './kindle.js';
import { AiSection } from './ai.js';
import { McpSection } from './mcp.js';
import { DevicesSection } from './devices.js';
import { DictionariesSection } from './dictionaries.js';
import { AboutSection } from './about.js';
import { PublicDomainLinks } from './public-domain.js';
import { AccountsSection, roleLabel } from './accounts.js';
import { SharesSection } from './share.js';
import { UpdatesSection, takeReopenUpdates } from './updates.js';

// The section shown on a computer, kept while the page stays open.
let lastSection = 'profile';
// The section a phone opened from Settings' list: its Back goes back to the list the way it came.
let openedFromList = null;

export function resetSettingsSection() {
  lastSection = 'profile';
  openedFromList = null;
}

// The list beside the sections: on a computer, a tablet turned sideways and a big tablet held upright. Elsewhere Settings
// is a list, and each section a page of its own.
const SPLIT = '(min-width: 960px), (min-width: 840px) and (hover: hover), (min-width: 840px) and (orientation: landscape)';

function useSplitSettings() {
  const [split, setSplit] = useState(() => window.matchMedia(SPLIT).matches);
  useEffect(() => {
    const query = window.matchMedia(SPLIT);
    const update = () => setSplit(query.matches);
    query.addEventListener('change', update);
    return () => query.removeEventListener('change', update);
  }, []);
  return split;
}

/**
 * Settings, at #/settings and #/settings/<section>. On a computer a list on the left shows one section at a time; on a
 * phone #/settings is that list and each section opens as a page, with Back to the list.
 */
export function SettingsView({ section = null, banner, bookCount = 0, trashCount = 0, onSignedOut, onLanguage }) {
  const chrome = useContext(ChromeContext);
  const split = useSplitSettings();
  const [settings, setSettings] = useState(null);
  const [error, setError] = useState(null);
  const opened = useRef(new Set());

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
    // An update reloads the page at #/settings and asks for Updates (a version put back may only know that address).
    if (takeReopenUpdates()) location.replace('#/settings/updates');
    return () => {
      openedFromList = null;
    };
  }, []);

  useEffect(() => {
    window.scrollTo({ top: 0 });
    pageReady();
    // Back on the list: the next section opened from it goes back to it.
    if (!section) openedFromList = null;
  }, [section]);

  /** A section chosen in the computer's list: the address follows, without a step for Back. */
  function choose(id) {
    lastSection = id;
    location.replace(`#/settings/${id}`);
  }

  /** A phone's Back: to the list it came from, or to the list in place of a section opened by a link. */
  function backToList(event) {
    event.preventDefault();
    if (openedFromList && openedFromList === section) history.back();
    else location.replace('#/settings');
  }

  const page = (body, header = html`<${TopChrome} title=${t('nav.settings')} page="settings" />`) => html`
    ${header}
    <section class=${`page-body settings ${settings && split ? 'with-nav' : ''}`}>
      ${banner}
      ${body}
    </section>
    <${BottomBar} active="settings" />`;

  if (error) return page(html`<${Notice} tone="danger">${errorText(error)}<//>`);
  if (!settings) return page(html`<p class="muted">${t('status.loading')}</p>`);

  // The app's settings: a short title over each part, with the ornament between them. A section whose first part is
  // titled with its own name (repeats) shows no title under the same name on a phone's page.
  const groups = [
    { id: 'profile', icon: 'person', label: t('profile.title'), repeats: true, render: () => [html`<${ProfileSection} />`] },
    { id: 'appearance', icon: 'palette', label: t('settings.appearance'), repeats: true,
      render: () => [html`<${Appearance} settings=${settings} onChange=${setSettings} onLanguage=${onLanguage} />`] },
    // Its title carries the "i".
    { id: 'dictionaries', icon: 'language', label: t('dictionary.title'), render: () => [html`<${DictionariesSection} />`] },
    { id: 'kindle', icon: 'mail', label: t('kindle.title'), repeats: true, render: () => [html`<${KindleSection} />`] },
    // Its title carries the "i".
    { id: 'devices', icon: 'tablet', label: t('devices.title'), render: () => [html`<${DevicesSection} />`] },
    { id: 'sharing', icon: 'share', label: t('shares.title'), repeats: true, render: () => [html`<${SharesSection} />`] },
    { id: 'ai', icon: 'auto-awesome', label: t('ai.title'), repeats: true, render: () => [html`<${AiSection} />`] },
    // Its title carries the "i".
    { id: 'mcp', icon: 'power', label: t('mcp.title'), render: () => [html`<${McpSection} />`] },
    { id: 'app', icon: 'install', label: t('pwa.title'), repeats: true,
      render: () => [html`<${InstallSection} />`, html`<${OfflineSection} account=${settings.account} />`] },
    { id: 'security', icon: 'lock', label: t('settings.security'),
      render: () => [
        html`<${ChangePassword} onChanged=${reload} />`,
        html`<${RecoveryKeyCard} />`,
        html`<${SessionsCard} settings=${settings} onChanged=${reload} onSignedOut=${onSignedOut} />`,
      ] },
    settings.account.role === 'admin' && { id: 'accounts', icon: 'group', label: t('accounts.title'), repeats: true,
      render: () => [html`<${AccountsSection} onSignedOut=${onSignedOut} />`] },
    settings.account.role === 'admin' && { id: 'updates', icon: 'update', label: t('updates.title'), repeats: true,
      dot: chrome.update ? t('updates.footer', { version: chrome.update.version }) : null, render: () => [html`<${UpdatesSection} />`] },
    // On a phone the list opens the Trash itself.
    { id: 'trash', icon: 'delete', label: t('nav.trash'), href: '#/trash', count: trashCount, repeats: true,
      render: () => [html`<${TrashSection} count=${trashCount} />`] },
    { id: 'about', icon: 'info', label: t('settings.about'), repeats: true,
      render: () => [html`<${AboutSection} settings=${settings} />`, bookCount > 0 && html`<${PublicDomainLinks} />`].filter(Boolean) },
  ].filter(Boolean);
  const known = (id) => groups.some((group) => group.id === id && (split || !group.href));
  // A phone shows the list until a section is chosen; a computer always shows a section.
  const shown = known(section) ? section : split ? (known(lastSection) ? lastSection : groups[0].id) : null;
  const current = groups.find((group) => group.id === shown);
  if (shown) lastSection = shown;
  // A section is mounted the first time it is shown, not all at once, and then stays (hidden by the CSS), so what is
  // typed in it, or an update running in it, goes on.
  if (shown) opened.current.add(shown);
  const mounted = groups.filter((group) => opened.current.has(group.id) && (split || !group.href));

  const sections = html`
    <div class="settings-groups">
      ${mounted.map((group) => {
        const parts = group.render();
        // Keyed as a whole, so a section mounted later does not remount the ones after it.
        return html`
          <div key=${group.id} class=${`settings-group ${group.id === shown ? 'current' : ''} ${group.repeats ? 'repeats' : ''}`}
            data-section=${group.id}>
            ${parts.map((part, partIndex) => html`
              ${partIndex > 0 && html`<${Ornament} className="section-ornament" />`}
              ${part}`)}
          </div>`;
      })}
    </div>`;

  if (!split) {
    const header = current
      ? html`<${TopChrome} title=${current.label} page="settings" backHref="#/settings" onBack=${backToList} />`
      : undefined;
    return page(html`
      <div class="settings-layout paged">
        ${!current && html`<${SettingsList} groups=${groups} account=${chrome.account} />`}
        ${sections}
      </div>`, header);
  }

  return page(html`
    <div class="settings-layout split">
      <nav class="settings-nav" aria-label=${t('settings.sections')}>
        <ul>
          ${groups.map((group) => html`
            <li key=${group.id}>
              <button type="button" class="settings-nav-item" aria-current=${group.id === shown ? 'true' : undefined}
                onClick=${() => choose(group.id)}>
                <span class=${`icon icon-${group.icon}`} aria-hidden="true"></span>
                <span>${group.label}</span>
                ${group.dot && html`<span class="nav-dot" aria-label=${group.dot}></span>`}
              </button>
            </li>`)}
        </ul>
        <p class="settings-nav-account">${t('settings.signedInAs', { name: settings.account.username, role: roleLabel(settings.account.role) })}</p>
      </nav>
      ${sections}
    </div>`);
}

/**
 * Settings on a phone: the account on top, then each section, which opens as a page of its own. The Trash opens the
 * Trash itself, with how many books are in it.
 */
function SettingsList({ groups, account }) {
  const [profile, ...rest] = groups;
  const open = (group) => () => {
    openedFromList = group.href ? null : group.id;
  };
  return html`
    <nav class="settings-list" aria-label=${t('settings.sections')}>
      <a class="settings-list-account" href=${`#/settings/${profile.id}`} onClick=${open(profile)}>
        <${Avatar} account=${account} size="list" />
        <span class="account-who">
          <strong translate="no">${account.username}</strong>
          <span>${roleLabel(account.role)}</span>
        </span>
        <span class="icon icon-chevron-right" aria-hidden="true"></span>
      </a>
      <${Ornament} className="section-ornament" />
      <ul>
        ${rest.map((group) => html`
          <li key=${group.id}>
            <a class="settings-list-item" href=${group.href || `#/settings/${group.id}`} onClick=${open(group)}>
              <span class=${`icon icon-${group.icon}`} aria-hidden="true"></span>
              <span class="settings-list-label">${group.label}</span>
              ${group.dot && html`<span class="nav-dot" aria-label=${group.dot}></span>`}
              ${group.count > 0 && html`<span class="settings-list-count">${group.count}</span>`}
              <span class="icon icon-chevron-right" aria-hidden="true"></span>
            </a>
          </li>`)}
      </ul>
    </nav>`;
}

/** Who is signed in, and the photo the account shows in its menu. */
function ProfileSection() {
  const chrome = useContext(ChromeContext);
  const account = chrome.account;
  const input = useRef(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function run(work) {
    setBusy(true);
    setError(null);
    try {
      chrome.onAccount({ avatar: (await work()).avatar });
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  function chosen(event) {
    const file = event.currentTarget.files[0];
    event.currentTarget.value = '';
    if (file) run(async () => apiBinary('profile/avatar', {}, await photoForUpload(file)));
  }

  return html`
    <section class="settings-section" id="profile-settings">
      <h2 class="section-title">${t('profile.title')}</h2>
      <div class="profile-card">
        <${Avatar} account=${account} size="huge" />
        <div class="account-who">
          <strong translate="no">${account.username}</strong>
          <span>${roleLabel(account.role)}</span>
        </div>
      </div>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions">
        <button type="button" class="button" disabled=${busy} onClick=${() => input.current.click()}>
          <span class="icon icon-image" aria-hidden="true"></span>${t(account.avatar ? 'profile.changePhoto' : 'profile.choosePhoto')}
        </button>
        ${account.avatar && html`
          <button type="button" class="button" disabled=${busy} onClick=${() => run(() => api('profile/avatar-clear', {}))}>
            ${t('profile.removePhoto')}
          </button>`}
      </div>
      <input ref=${input} type="file" accept="image/*" class="visually-hidden" tabindex="-1" aria-hidden="true" onChange=${chosen} />
      <p class="hint">${t('profile.photoHint')}</p>
    </section>`;
}

/** Foliore as an app on this device: installed, the browser's offer, or how to install it. */
function InstallSection() {
  const install = useInstall();
  let body;
  if (install.installed) body = html`<${Notice} tone="success">${t('pwa.installed')}<//>`;
  else if (install.canPrompt) {
    body = html`
      <div class="actions">
        <button type="button" class="button primary" onClick=${() => install.install()}>
          <span class="icon icon-install" aria-hidden="true"></span>${t('pwa.install')}
        </button>
      </div>`;
  } else if (!install.secure) body = html`<${Notice} tone="warning">${t('pwa.needsHttps')}<//>`;
  else body = html`<p class="muted">${t(install.apple ? 'pwa.appleHint' : 'pwa.browserHint')}</p>`;
  return html`
    <section class="settings-section" id="app-settings">
      <h2 class="section-title">${t('pwa.title')}</h2>
      <p>${t('pwa.intro')}</p>
      ${body}
    </section>`;
}

/** The books this browser keeps for reading without a connection. */
function OfflineSection({ account }) {
  const [keep, setKeep] = useState(keepsBooks);
  const [kept, setKept] = useState(null);
  const available = typeof caches !== 'undefined' && window.isSecureContext;

  async function load() {
    setKept(await keptBooks(account.id));
  }

  useEffect(() => {
    load();
  }, []);

  async function change(on) {
    setKeep(on);
    await setKeepsBooks(on);
    await load();
  }

  async function forget() {
    await forgetBooks();
    await load();
  }

  const size = (kept || []).reduce((total, book) => total + (book.size || 0), 0);
  return html`
    <section class="settings-section" id="offline-settings">
      <h2 class="section-title">${t('offline.title')}</h2>
      <p>${t('offline.intro')}</p>
      ${available ? html`
        <label class="check-row">
          <input type="checkbox" checked=${keep} onChange=${(event) => change(event.currentTarget.checked)} />
          <span>${t('offline.keepBooks')}</span>
        </label>
        <p class="muted">${kept && kept.length
          ? t('offline.kept', { count: kept.length, size: formatBytes(size) })
          : t('offline.none')}</p>
        <div class="actions">
          <button type="button" class="button" disabled=${!kept || !kept.length} onClick=${forget}>${t('offline.forget')}</button>
        </div>` : html`<${Notice} tone="warning">${t('pwa.needsHttps')}<//>`}
    </section>`;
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
    // What the field holds: a password manager may fill it without telling the page.
    const typed = fieldValue(event.currentTarget, 'current-password', current);
    setBusy(true);
    setError(null);
    setDone(null);
    try {
      const result = await api('settings/password', { current: typed, new: next, confirm });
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
          disabled=${busy || wait > 0 || next.length < 8 || mismatch || confirm === ''}>
          ${t('settings.changePassword')}
        </button>
      </div>
    </form>`;
}

/**
 * A new recovery key, in two steps: the button first, then the password, in a
 * field of its own that opens focused, so it is never mistaken for the one of
 * "Change password" just above.
 */
function RecoveryKeyCard() {
  const [asking, setAsking] = useState(false);
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [empty, setEmpty] = useState(false);
  const [created, setCreated] = useState(null);
  const [wait, startWait] = useCountdown();

  const focusField = () => requestAnimationFrame(() => document.getElementById('recovery-password')?.focus());

  function ask() {
    setAsking(true);
    setError(null);
    setEmpty(false);
    focusField();
  }

  function stop() {
    setAsking(false);
    setPassword('');
    setError(null);
    setEmpty(false);
  }

  async function submit(event) {
    event.preventDefault();
    const typed = fieldValue(event.currentTarget, 'recovery-password', password);
    if (typed === '') {
      setEmpty(true);
      focusField();
      return;
    }
    setBusy(true);
    setError(null);
    setEmpty(false);
    try {
      const result = await api('settings/recovery-key', { password: typed });
      stop();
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

  if (!asking) {
    return html`
      <section class="settings-section">
        <h2 class="section-title">${t('recovery.settingsTitle')}</h2>
        <p>${t('recovery.settingsBody')}</p>
        <div class="actions">
          <button type="button" class="button" onClick=${ask}>${t('recovery.settingsCreate')}</button>
        </div>
      </section>`;
  }

  return html`
    <form class="settings-section" onSubmit=${submit} novalidate>
      <h2 class="section-title">${t('recovery.settingsTitle')}</h2>
      <p>${t('recovery.askPassword')}</p>
      <${PasswordField} id="recovery-password" label=${t('field.password')} value=${password}
        onInput=${(value) => { setPassword(value); if (value !== '') setEmpty(false); }}
        autocomplete="current-password" required=${false} />
      ${empty && html`<${Notice} tone="danger">${t('recovery.passwordNeeded')}<//>`}
      ${error && html`<${Notice} tone="danger">
        ${errorText(error)}${wait > 0 ? ` ${t('login.waitFor', { time: formatWait(wait) })}` : ''}
      <//>`}
      <div class="actions">
        <button type="submit" class="button primary" disabled=${busy || wait > 0}>${t('recovery.settingsConfirm')}</button>
        <button type="button" class="button" disabled=${busy} onClick=${stop}>${t('action.cancel')}</button>
      </div>
    </form>`;
}

/**
 * The value a form's field shows. A password manager or the phone's autofill
 * may fill a field without the events the page listens to; the field is
 * required, so the browser asks for it when it is empty.
 */
function fieldValue(form, id, fallback) {
  const field = form.querySelector(`#${id}`);
  return field ? field.value : fallback;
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

  const signOut = () => signOutHere(onSignedOut);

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

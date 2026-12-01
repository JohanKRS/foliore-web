// The frame around every signed-in screen.
//
// On a phone it is the app's (ui/TopChromeContent.kt and the bottom bar of
// navigation/FolioreNavHost.kt): the screen's title in Cormorant at the top
// with its actions on the right and the ornament under it, and at the bottom
// the bar with Library, Sync and Settings, the sync's progress line and, on a
// book's page, its actions.
//
// On a tablet or computer (840 px and wider) the navigation is at the top, as
// desktop apps have it: Foliore and the screen's name on the left; Library, the
// screen's own actions and the account's menu (Settings, the sync and Sign out)
// on the right. A thin strip at the bottom shows the sync, the version and the
// Trash. Both edges line up with the library's grid.

import { assetUrl, createContext, html, useContext, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { t } from '../i18n.js';
import { formatDateTime } from '../format.js';
import { needsAttention, progressText, progressValue } from '../sync.js';
import { roleLabel } from './accounts.js';

/** What the signed-in screens share with their frame: the sync, the account, the Trash's count, the version and signing out. */
export const ChromeContext = createContext(null);

const WIDE = '(min-width: 840px)';

/** True on a tablet or computer, where the navigation is at the top and a thin strip at the bottom. */
export function useWide() {
  const [wide, setWide] = useState(() => window.matchMedia(WIDE).matches);
  useEffect(() => {
    const query = window.matchMedia(WIDE);
    const change = () => setWide(query.matches);
    query.addEventListener('change', change);
    change();
    return () => query.removeEventListener('change', change);
  }, []);
  return wide;
}

/** The app's EditorialDivider: a hairline with a small diamond in the middle. */
export function Ornament({ className = '' }) {
  return html`<div class=${`ornament ${className}`} aria-hidden="true"><span></span></div>`;
}

/**
 * FolioreTopLevelHeader: the title, the actions on the right, and what opens
 * under them. The library's title, Foliore, comes with the app's own icon.
 * page names the screen for the wide header: library, trash, settings or book.
 */
export function TopChrome({ title, actions, children, brand = false, page }) {
  const wide = useWide();
  const chrome = useContext(ChromeContext);
  if (wide && chrome) return html`<${WideChrome} page=${page} title=${title} actions=${actions}>${children}<//>`;
  return html`
    <header class="top-chrome">
      <div class="top-chrome-row">
        ${brand && html`<img class="chrome-icon" src=${assetUrl('assets/img/icon-96.png')} alt="" width="34" height="34" />`}
        <h1 class="chrome-title">${title}</h1>
        ${actions && html`<div class="chrome-actions">${actions}</div>`}
      </div>
      ${children}
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/**
 * The book page's top bar: Back on the left, the screen's name in the middle.
 * On a wide screen it is the same header as everywhere else, with the book's
 * actions on the right; onLeave may stop a move away (unsaved changes ask first).
 */
export function BackChrome({ title, onBack, actions, onLeave }) {
  const wide = useWide();
  const chrome = useContext(ChromeContext);
  if (wide && chrome) return html`<${WideChrome} page="book" title=${title} actions=${actions} onLeave=${onLeave} />`;
  return html`
    <header class="top-chrome back">
      <div class="top-chrome-row">
        <a class="chrome-back" href="#/library" onClick=${onBack}>
          <span class="icon icon-back" aria-hidden="true"></span><span>${t('action.back')}</span>
        </a>
        <h1 class="chrome-title compact">${title}</h1>
        <span class="chrome-balance" aria-hidden="true"></span>
      </div>
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/**
 * The wide header: Foliore, which also goes back to the library, the screen's
 * name (Settings, the Trash, a book), then on the right Library, the screen's
 * actions and the account's menu.
 */
function WideChrome({ page, title, actions, children, onLeave }) {
  const chrome = useContext(ChromeContext);
  const go = (event, href) => {
    if (onLeave && onLeave(href)) event.preventDefault();
  };
  const library = page === 'library';
  return html`
    <header class="top-chrome wide">
      <div class="top-chrome-row">
        <a class="chrome-brand" href="#/library" aria-label=${library ? undefined : t('nav.library')}
          aria-current=${library ? 'page' : undefined} onClick=${(event) => go(event, '#/library')}>
          <img class="chrome-icon" src=${assetUrl('assets/img/icon-96.png')} alt="" width="32" height="32" />
          <span class="chrome-wordmark">Foliore</span>
        </a>
        <h1 class=${library ? 'visually-hidden' : 'chrome-page-title'}>${title}</h1>
        <span class="chrome-spacer"></span>
        <nav class="app-tabs" aria-label=${t('nav.label')}>
          <a href="#/library" class=${`app-tab ${library ? 'active' : ''}`} aria-current=${library ? 'page' : undefined}
            onClick=${(event) => go(event, '#/library')}>
            <span class="icon icon-collection" aria-hidden="true"></span><${SteadyLabel} text=${t('nav.library')} />
          </a>
        </nav>
        ${actions && html`<div class="chrome-actions">${actions}</div>`}
        <${AccountMenu} chrome=${chrome} page=${page} onLeave=${onLeave} />
      </div>
      ${children}
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/** Where the sync stands, for its button, the account's menu and the bottom strip. */
function syncState(sync) {
  const status = sync && sync.status;
  const running = Boolean(sync && sync.progress);
  const connected = Boolean(status && status.available && status.connected);
  const ready = connected && !needsAttention(status);
  const attention = connected && !running
    && (!ready || Boolean(sync.failure) || Boolean(status.last && status.last.outcome === 'error'));
  const label = running ? t('sync.running') : attention ? (ready ? t('sync.failed') : t('sync.paused')) : t('sync.now');
  return { status, running, connected, ready, attention, label };
}

/** Sync runs the sync of a connected library, as the app's button does, and otherwise opens its settings. */
function startSync(sync, state, onLeave) {
  if (state.ready) sync.run();
  else if (!onLeave || !onLeave('#/settings')) openSyncSettings();
}

/**
 * The account at the header's right: its initial and name, and a menu with
 * who is signed in, Settings, the sync and Sign out. A dot on the initial says
 * the sync needs a look.
 */
function AccountMenu({ chrome, page, onLeave }) {
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const account = chrome.account || {};
  const name = account.username || '';
  const sync = syncState(chrome.sync);

  useEffect(() => {
    if (!open) return undefined;
    const items = () => [...(root.current?.querySelectorAll('[role=menuitem]:not(:disabled)') || [])];
    const away = (event) => {
      if (!root.current?.contains(event.target)) setOpen(false);
    };
    const key = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        setOpen(false);
        root.current?.querySelector('.account-button')?.focus();
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const list = items();
        if (!list.length) return;
        event.preventDefault();
        const at = list.indexOf(document.activeElement);
        const next = event.key === 'ArrowDown' ? (at + 1) % list.length : (at - 1 + list.length) % list.length;
        list[next].focus();
      } else if (event.key === 'Tab') {
        setOpen(false);
      }
    };
    document.addEventListener('pointerdown', away);
    document.addEventListener('keydown', key, true);
    requestAnimationFrame(() => items()[0]?.focus());
    return () => {
      document.removeEventListener('pointerdown', away);
      document.removeEventListener('keydown', key, true);
    };
  }, [open]);

  function go(href) {
    setOpen(false);
    if (onLeave && onLeave(href)) return;
    if (location.hash === href) return;
    location.hash = href;
  }

  function syncNow() {
    setOpen(false);
    startSync(chrome.sync, sync, onLeave);
  }

  async function signOut() {
    setOpen(false);
    try {
      await api('auth/logout', {});
    } catch {
      // Signed out already, or the session expired: either way, show the sign-in page.
    }
    chrome.onSignedOut();
  }

  const syncText = !sync.connected ? t('library.emptySyncSetup') : sync.label;
  return html`
    <div class="account-menu" ref=${root}>
      <button type="button" class=${`account-button ${page === 'settings' ? 'current' : ''}`} aria-haspopup="menu" aria-expanded=${open}
        title=${t('nav.account', { name })} onClick=${() => setOpen(!open)}>
        <span class=${`account-avatar ${sync.attention ? 'attention' : ''}`} aria-hidden="true">${name.slice(0, 1).toUpperCase()}</span>
        <span class="account-name">${name}</span>
        <span class="icon icon-expand-more" aria-hidden="true"></span>
      </button>
      ${open && html`
        <div class="account-popup" role="menu" aria-label=${t('nav.account', { name })}>
          <div class="account-head">
            <span class="account-avatar large" aria-hidden="true">${name.slice(0, 1).toUpperCase()}</span>
            <span class="account-who">
              <strong>${name}</strong>
              <span>${account.role ? roleLabel(account.role) : ''}</span>
            </span>
          </div>
          <a role="menuitem" class=${`menu-item ${page === 'settings' ? 'current' : ''}`} href="#/settings"
            onClick=${(event) => { event.preventDefault(); go('#/settings'); }}>
            <span class="icon icon-settings" aria-hidden="true"></span>${t('nav.settings')}
          </a>
          <button type="button" role="menuitem" class=${`menu-item ${sync.attention ? 'attention' : ''}`} disabled=${sync.running} onClick=${syncNow}>
            <span class=${`icon ${sync.attention ? 'icon-sync-problem' : 'icon-sync'}`} aria-hidden="true"></span>${syncText}
          </button>
          <div class="menu-divider" role="separator"></div>
          <button type="button" role="menuitem" class="menu-item" onClick=${signOut}>
            <span class="icon icon-logout" aria-hidden="true"></span>${t('settings.signOut')}
          </button>
        </div>`}
    </div>`;
}

/** A label that keeps its width when the hover makes it bold. */
function SteadyLabel({ text }) {
  return html`<span class="steady-label" data-label=${text}>${text}</span>`;
}

/**
 * The wide header's text action, with no background: a link (href), a submit
 * button for a form (form) or a button (onClick). The hover makes it bold.
 */
export function ChromeTextButton({ icon, label, href, form, onClick, disabled = false }) {
  const inside = html`<span class=${`icon icon-${icon}`} aria-hidden="true"></span><${SteadyLabel} text=${label} />`;
  if (href) return html`<a class="chrome-text-button" href=${href}>${inside}</a>`;
  return html`
    <button type=${form ? 'submit' : 'button'} form=${form} class="chrome-text-button" disabled=${disabled} onClick=${onClick}>${inside}</button>`;
}

/** One of the header's icon buttons (40 px, a 21 px icon), named for screen readers. */
export function ChromeButton({ icon, label, onClick, pressed, disabled = false }) {
  return html`
    <button type="button" class="chrome-button" aria-label=${label} title=${label} aria-pressed=${pressed}
      disabled=${disabled} onClick=${onClick}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
    </button>`;
}

let settingsFocus = null;

/** Opens Settings at one of its sections, by the section's id. */
export function openSettingsAt(sectionId) {
  settingsFocus = sectionId;
  if (location.hash === '#/settings') window.dispatchEvent(new HashChangeEvent('hashchange'));
  else location.hash = '#/settings';
}

/** Opens Settings at the Google Drive section, where a sync that needs a look is set up. */
export function openSyncSettings() {
  openSettingsAt('sync-settings');
}

/** The section Settings should open at, if any; asked once. */
export function takeSettingsFocus() {
  const focus = settingsFocus;
  settingsFocus = null;
  return focus;
}

/**
 * The bottom bar. Sync runs the sync of a connected library, as the app's
 * button does, and otherwise opens its settings. onLeave, when given, may stop
 * a move to another screen (a book with unsaved changes asks first). On a wide
 * screen the navigation is in the header, a book's actions are under its cover,
 * and this is a thin strip with the sync, the version and the Trash.
 */
export function BottomBar({ active, sync, actions, onLeave }) {
  const wide = useWide();
  const chrome = useContext(ChromeContext);
  if (wide && chrome) return html`<${FooterStrip} sync=${sync} chrome=${chrome} active=${active} onLeave=${onLeave} />`;
  const state = syncState(sync);
  const { running, attention } = state;

  function go(event, href) {
    if (onLeave && onLeave(href)) event.preventDefault();
  }

  function syncNow(event) {
    event.preventDefault();
    startSync(sync, state, onLeave);
  }

  const item = (name, icon) => html`
    <a href=${`#/${name}`} class=${`nav-item ${active === name ? 'active' : ''}`}
      aria-current=${active === name ? 'page' : undefined} onClick=${(event) => go(event, `#/${name}`)}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
      <span class="nav-label">${t(`nav.${name}`)}</span>
    </a>`;

  return html`
    <div class=${`bottom-bar ${actions ? 'with-actions' : ''}`}>
      ${running && html`<p class="sync-status" aria-live="polite">${progressText(sync.progress)}</p>`}
      <${SyncLine} running=${running} value=${progressValue(sync.progress)} />
      ${actions && html`<div class="action-strip">${actions}</div>`}
      <nav class="bottom-nav" aria-label=${t('nav.label')}>
        ${item('library', 'library')}
        <button type="button" class=${`nav-item sync ${running ? 'running' : ''} ${attention ? 'attention' : ''}`}
          disabled=${running} title=${state.label} aria-label=${state.label} onClick=${syncNow}>
          <span class=${`icon ${attention ? 'icon-sync-problem' : 'icon-sync'}`} aria-hidden="true"></span>
          <span class="nav-label">${t('nav.sync')}</span>
        </button>
        ${item('settings', 'settings')}
      </nav>
    </div>`;
}

/**
 * The wide screens' bottom strip: the sync's line, what it is doing or when it
 * last ran (a click runs it, or opens its settings), the version and the Trash
 * with its count.
 */
function FooterStrip({ sync, chrome, active, onLeave }) {
  const count = chrome.trashCount || 0;
  const inTrash = active === 'trash';
  const openTrash = (event) => {
    if (onLeave && onLeave('#/trash')) event.preventDefault();
  };
  const state = syncState(sync);
  const { status, running, attention, connected } = state;
  let text = '';
  if (running) text = progressText(sync.progress);
  else if (!status || !status.available) text = '';
  else if (!connected) text = t('library.emptySyncSetup');
  else if (attention) text = state.label;
  else if (status.last && status.last.at) text = t('sync.lastAt', { time: formatDateTime(status.last.at * 1000) });
  else text = t('sync.never');
  return html`
    <footer class="footer-strip">
      <${SyncLine} running=${running} value=${progressValue(sync.progress)} />
      <div class="footer-row">
        ${text && html`
          <button type="button" class=${`footer-sync ${running ? 'running' : ''} ${attention ? 'attention' : ''}`}
            disabled=${running} title=${connected ? state.label : text} aria-live="polite" onClick=${() => startSync(sync, state, onLeave)}>
            <span class=${`icon ${attention ? 'icon-sync-problem' : 'icon-sync'}`} aria-hidden="true"></span>
            <span class="footer-text">${text}</span>
          </button>`}
        ${state.ready && !running && !attention && html`
          <button type="button" class="footer-link-button" onClick=${() => sync.run()}>${t('sync.now')}</button>`}
        <span class="chrome-spacer"></span>
        <span class="footer-version">Foliore Web ${chrome.version}</span>
        <a class=${`footer-trash ${inTrash ? 'current' : ''}`} href="#/trash" aria-current=${inTrash ? 'page' : undefined}
          aria-label=${count > 0 ? t('trash.openCount', { count }) : undefined} onClick=${openTrash}>
          <span class="icon icon-delete" aria-hidden="true"></span>${t('nav.trash')}
          ${count > 0 && html`<span class="footer-count" aria-hidden="true">${count}</span>`}
        </a>
      </div>
    </footer>`;
}

/** SyncProgressDivider: the bar's top line, which fills while a sync runs. */
function SyncLine({ running, value }) {
  const percent = typeof value === 'number' ? Math.round(Math.min(1, Math.max(0, value)) * 100) : null;
  return html`
    <div class=${`sync-line ${running ? 'running' : ''} ${running && percent === null ? 'indeterminate' : ''}`}
      role=${running ? 'progressbar' : undefined} aria-label=${running ? t('sync.progressLabel') : undefined}
      aria-valuemin=${running ? '0' : undefined} aria-valuemax=${running ? '100' : undefined}
      aria-valuenow=${running && percent !== null ? percent : undefined}>
      ${running && html`<span style=${percent === null ? undefined : { width: `${percent}%` }}></span>`}
    </div>`;
}

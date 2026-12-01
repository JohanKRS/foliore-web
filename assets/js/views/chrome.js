// The app's frame around every screen (ui/TopChromeContent.kt and the bottom
// bar of navigation/FolioreNavHost.kt): the screen's title in Cormorant at the
// top with its actions on the right and the ornament under it, and at the
// bottom the bar with Library, Sync and Settings, the sync's progress line and,
// on a book's page, its actions.

import { assetUrl, html } from '../lib.js';
import { t } from '../i18n.js';
import { needsAttention, progressText, progressValue } from '../sync.js';

/** The app's EditorialDivider: a hairline with a small diamond in the middle. */
export function Ornament({ className = '' }) {
  return html`<div class=${`ornament ${className}`} aria-hidden="true"><span></span></div>`;
}

/**
 * FolioreTopLevelHeader: the title, the actions on the right, and what opens
 * under them. The library's title, Foliore, comes with the app's own icon.
 */
export function TopChrome({ title, actions, children, brand = false }) {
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

/** The book page's top bar: Back on the left, the screen's name in the middle. */
export function BackChrome({ title, onBack }) {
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
 * a move to another screen (a book with unsaved changes asks first).
 */
export function BottomBar({ active, sync, actions, onLeave }) {
  const status = sync.status;
  const running = Boolean(sync.progress);
  const connected = Boolean(status && status.available && status.connected);
  const ready = connected && !needsAttention(status);
  const attention = connected && !running
    && (!ready || Boolean(sync.failure) || Boolean(status.last && status.last.outcome === 'error'));

  function go(event, href) {
    if (onLeave && onLeave(href)) event.preventDefault();
  }

  function syncNow(event) {
    event.preventDefault();
    if (ready) sync.run();
    else if (!onLeave || !onLeave('#/settings')) openSyncSettings();
  }

  const syncLabel = running ? t('sync.running') : attention ? (ready ? t('sync.failed') : t('sync.paused')) : t('sync.now');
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
          disabled=${running} title=${syncLabel} aria-label=${syncLabel} onClick=${syncNow}>
          <span class=${`icon ${attention ? 'icon-sync-problem' : 'icon-sync'}`} aria-hidden="true"></span>
          <span class="nav-label">${t('nav.sync')}</span>
        </button>
        ${item('settings', 'settings')}
      </nav>
    </div>`;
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

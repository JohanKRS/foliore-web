// The frame around every signed-in screen.
//
// On a phone it is the app's (ui/TopChromeContent.kt and the bottom bar of
// navigation/FolioreNavHost.kt): the screen's title in Cormorant at the top
// with its actions on the right and the ornament under it, and at the bottom
// the bar with Library and the account (whose menu has All covers, the
// Conversations, Settings, the Trash, Install and Sign out) at its ends and,
// between them, the book being read or, on a book's page, its actions. The
// AI's work is the ✦ in the header, before the screen's actions (ai-activity.js).
// A tablet held upright (840 px and wider) keeps it, with the app's tablet bar,
// but what its header opens opens under it, as on a computer (ROOMY in lib.js):
// the ✦'s list and the library's filters are small windows under their
// buttons, the library's search a field always open, the conversation about
// the library a column at the right. The book in its bar is the computer's
// size (see MEDAL_WIDTH).
//
// On a computer, or a tablet turned sideways, the navigation is at the top, as
// desktop apps have it: Foliore and the screen's name on the left; Library, the
// screen's own actions, the AI's work (see ai-activity.js) and the account's
// menu (All covers, the Conversations, Settings, Install and Sign out) on the
// right. A thin strip at the bottom has the connection, the version and the
// Trash on its left and, at the page's centre, the book being read, its cover
// standing up out of the strip as on the phone's bar, with Continue reading and
// how far it was read. On a book's page that is the book itself, as the phone's
// bar has it: Start reading, or Continue reading. Both edges line up with the
// library's grid.

import { ROOMY, WIDE, assetUrl, createContext, html, useContext, useEffect, useLayoutEffect, useMedia, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { useAiStatus } from './ai.js';
import { t } from '../i18n.js';
import { forgetAccount, useOnline } from '../offline.js';
import { useInstall } from '../pwa.js';
import { roleLabel } from './accounts.js';
import { Avatar } from './avatar.js';
import { AiActivity, AiSheet } from './ai-activity.js';
import { SHEET_TIME, useSheetDrag } from './sheet.js';

/**
 * What the signed-in screens share with their frame: the account, the Trash's
 * count, the version, signing out, the book being read ({ id, title, cover,
 * fraction }, or null) and the library's books (null while they load).
 */
export const ChromeContext = createContext(null);

/** True on a computer or a tablet turned sideways, where the navigation is at the top and a thin strip at the bottom. */
export const useWide = () => useMedia(WIDE);

/** True on a tablet held upright and wider: what the header opens opens under it (see ROOMY in lib.js). */
export const useRoomy = () => useMedia(ROOMY);

/**
 * Library and Foliore, on the library itself, and on a phone the library's title: the whole library
 * from its top (LibraryView clears its search and goes up).
 */
export const LIBRARY_HOME = 'foliore:library-home';

function onLibraryNow() {
  const path = location.hash.replace(/^#\/?/, '');
  return path === '' || path === 'library';
}

function goHome() {
  window.dispatchEvent(new CustomEvent(LIBRARY_HOME));
}

/** On the library its own links do not reload it: they bring it home. False elsewhere, where they go to it. */
function homeOnLibrary(event) {
  if (!onLibraryNow()) return false;
  event.preventDefault();
  goHome();
  return true;
}

/** The app's EditorialDivider: a hairline with a small diamond in the middle. */
export function Ornament({ className = '' }) {
  return html`<div class=${`ornament ${className}`} aria-hidden="true"><span></span></div>`;
}

/**
 * FolioreTopLevelHeader: the title, the actions on the right, and what opens
 * under them. On a phone or an upright tablet the header stands on the sides
 * of what is under it: in the library the title starts where the first column
 * of covers does and the last action ends where the last column does. The
 * app's own icon stands next to Foliore only in the wide header.
 * page names the screen for the wide header: library, trash, settings or book.
 *
 * While books are being chosen, selection takes the header over, as an app's
 * action mode does: a button to stop, how many are chosen and "select all";
 * on a computer the selection's actions too (on a phone they are in the
 * bottom bar). selection: { title, hint, closeLabel, onClose, all, actions },
 * all and each action being { icon, label, onClick, disabled, pressed, danger },
 * and on a computer key (kept while its icon changes), short (the word shown,
 * label then being its tip) and labels (every word it can show, to keep the
 * room of the widest).
 *
 * On a phone a search takes the header over the same way: a button to close it
 * and the field where the title was. search: { query, label, placeholder,
 * closeLabel, inputRef, onInput, onClose }. lead is what comes before Library
 * in the wide header (the library's search field); on an upright tablet it
 * comes before the screen's actions. On a phone backHref puts
 * Back before the title (a series, a section of Settings); onBack may take the
 * click over.
 */
export function TopChrome({ title, actions, lead = null, children, page, selection = null, search = null, backHref = null, onBack }) {
  const wide = useWide();
  const roomy = useRoomy();
  const chrome = useContext(ChromeContext);
  // Coming back from a selection or a search, the header's own row fades in instead of popping.
  const selected = useRef(false);
  if (selection || search) selected.current = true;
  const back = selected.current && !selection && !search ? 'after-selection' : '';
  if (wide && chrome) {
    return html`<${WideChrome} page=${page} title=${title} actions=${actions} lead=${lead} selection=${selection} back=${back}>${children}<//>`;
  }
  // The AI's ✦ comes before the screen's actions; the Conversations' own screen has no need of it.
  // Its list rises from the bottom on a phone and opens under it on an upright tablet, as on a computer.
  const ai = chrome && page !== 'conversations' && html`<${AiActivity} books=${chrome.books} sheet=${!roomy} />`;
  return html`
    <header class=${`top-chrome ${page === 'library' || page === 'series' ? 'on-library' : ''} ${selection ? 'selecting' : search ? 'searching' : ''}`}>
      ${selection
        ? html`
          <div class="top-chrome-row selection-row" key="selection">
            <${ChromeButton} icon="close" label=${selection.closeLabel} onClick=${selection.onClose} />
            <h1 class="chrome-title selection-title" role="status">${selection.title}</h1>
            <div class="chrome-actions">
              <${ChromeButton} icon="select-all" label=${selection.all.label} pressed=${selection.all.pressed}
                disabled=${selection.all.disabled} onClick=${selection.all.onClick} />
            </div>
          </div>`
        : search
          ? html`<${SearchRow} title=${title} search=${search} />`
          : html`
          <div class=${`top-chrome-row ${back}`} key="title">
            ${backHref && html`
              <a class="chrome-button chrome-up" href=${backHref} aria-label=${t('action.back')} title=${t('action.back')} onClick=${onBack}>
                <span class="icon icon-back" aria-hidden="true"></span>
              </a>`}
            <h1 class=${`chrome-title ${backHref ? 'compact after-up' : ''}`}>
              ${page === 'library' && !backHref
                ? html`<button type="button" class="chrome-title-button" onClick=${goHome}>${title}</button>`
                : title}
            </h1>
            ${lead && html`<div class="chrome-actions chrome-lead">${lead}</div>`}
            ${(actions || ai) && html`<div class="chrome-actions">${ai}${actions}</div>`}
          </div>`}
      ${children}
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/** The search's own header row: a button to close it, and the field where the title was. */
function SearchRow({ title, search }) {
  return html`
    <div class="top-chrome-row selection-row search-row" key="search">
      <h1 class="visually-hidden">${title}</h1>
      <${ChromeButton} icon="close" label=${search.closeLabel} onClick=${search.onClose} />
      <input ref=${search.inputRef} class="search-field" type="search" value=${search.query} placeholder=${search.placeholder}
        aria-label=${search.label} autocomplete="off" spellcheck="false" onInput=${(event) => search.onInput(event.currentTarget.value)}
        onKeyDown=${(event) => {
          if (event.key !== 'Escape') return;
          event.preventDefault();
          search.onClose();
        }} />
    </div>`;
}

/**
 * The book page's top bar: Back on the left, the screen's name in the middle.
 * On a wide screen it is the same header as everywhere else, with the book's
 * actions on the right (Read is the book in the strip at the bottom, see
 * BottomBar); onLeave may stop a move away (unsaved changes ask first).
 */
export function BackChrome({ title, onBack, actions, onLeave, backHref = '#/library' }) {
  const wide = useWide();
  const roomy = useRoomy();
  const chrome = useContext(ChromeContext);
  if (wide && chrome) return html`<${WideChrome} page="book" title=${title} actions=${actions} onLeave=${onLeave} />`;
  return html`
    <header class="top-chrome back">
      <div class="top-chrome-row">
        <a class="chrome-back" href=${backHref} onClick=${onBack}>
          <span class="icon icon-back" aria-hidden="true"></span><span>${t('action.back')}</span>
        </a>
        <h1 class="chrome-title compact">${title}</h1>
        <div class="chrome-balance">${chrome && html`<${AiActivity} books=${chrome.books} onLeave=${onLeave} sheet=${!roomy} />`}</div>
      </div>
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/**
 * The wide header: Foliore, which also goes back to the library, the screen's
 * name (Settings, the Trash, a book), the screen's main thing in the middle
 * (the library's search), then on the right Library, the screen's actions,
 * the AI's work and the account's menu.
 */
function WideChrome({ page, title, actions, lead = null, children, onLeave, selection = null, back = '' }) {
  const chrome = useContext(ChromeContext);
  const go = (event, href) => {
    if (onLeave && onLeave(href)) event.preventDefault();
  };
  const library = page === 'library';
  // A series' screen is part of the library.
  const shelf = library || page === 'series';
  if (selection) {
    // The selection's own header: stop, how many, and what to do with them.
    return html`
      <header class="top-chrome wide selecting">
        <div class="top-chrome-row selection-row" key="selection">
          <${ChromeButton} icon="close" label=${selection.closeLabel} onClick=${selection.onClose} />
          <h1 class="chrome-page-title selection-title" role="status">${selection.title}</h1>
          ${selection.hint && html`<p class="selection-hint"><span>${selection.hint}</span></p>`}
          <span class="chrome-spacer"></span>
          <div class="selection-actions" role="toolbar" aria-label=${selection.label}>
            ${[selection.all, ...selection.actions].map((action) => html`
              <${ChromeTextButton} key=${action.key || action.icon} icon=${action.icon} label=${action.short || action.label}
                title=${action.short && action.short !== action.label ? action.label : undefined} labels=${action.labels}
                disabled=${action.disabled} danger=${action.danger} onClick=${action.onClick} />`)}
          </div>
        </div>
        ${children}
        <${Ornament} className="chrome-ornament" />
      </header>`;
  }
  return html`
    <header class="top-chrome wide">
      <div class=${`top-chrome-row ${back}`} key="title">
        <a class="chrome-brand" href="#/library" aria-label=${library ? undefined : t('nav.library')}
          aria-current=${library ? 'page' : undefined} onClick=${(event) => homeOnLibrary(event) || go(event, '#/library')}>
          <img class="chrome-icon" src=${assetUrl('assets/img/icon-96.png')} alt="" width="32" height="32" />
          <span class="chrome-wordmark">Foliore</span>
        </a>
        <h1 class=${library ? 'visually-hidden' : 'chrome-page-title'}>${title}</h1>
        <span class="chrome-spacer"></span>
        ${lead && html`<div class="chrome-actions chrome-lead">${lead}</div>`}
        <nav class="app-tabs" aria-label=${t('nav.label')}>
          <a href="#/library" class=${`app-tab ${shelf ? 'active' : ''}`} aria-current=${library ? 'page' : undefined}
            onClick=${(event) => homeOnLibrary(event) || go(event, '#/library')}>
            <span class="icon icon-collection" aria-hidden="true"></span><span>${t('nav.library')}</span>
          </a>
        </nav>
        <div class="chrome-actions">${actions}<${AiActivity} books=${chrome.books} onLeave=${onLeave} /></div>
        <${AccountMenu} chrome=${chrome} page=${page} onLeave=${onLeave} />
      </div>
      ${children}
      <${Ornament} className="chrome-ornament" />
    </header>`;
}

/** Signs out here, and deletes what this browser kept for the account. */
export async function signOutHere(onSignedOut) {
  try {
    await api('auth/logout', {});
  } catch {
    // Signed out already, the session expired or no connection: either way, show the sign-in page.
  }
  await forgetAccount();
  onSignedOut();
}

/**
 * The account at the header's right: its initial and name, and a menu with
 * who is signed in, All covers, Settings, Install (when the browser offers
 * it) and Sign out.
 */
function AccountMenu({ chrome, page, onLeave }) {
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const account = chrome.account || {};
  const name = account.username || '';
  const install = useInstall();
  // The Conversations are the AI's: without an API key there are none to show.
  const ai = useAiStatus();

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

  function installApp() {
    setOpen(false);
    install.install();
  }

  function signOut() {
    setOpen(false);
    signOutHere(chrome.onSignedOut);
  }

  return html`
    <div class="account-menu" ref=${root}>
      <button type="button" class=${`account-button ${page === 'stats' || page === 'settings' || page === 'covers' || page === 'conversations' ? 'current' : ''}`} aria-haspopup="menu" aria-expanded=${open}
        title=${t('nav.account', { name })} onClick=${() => setOpen(!open)}>
        <${Avatar} account=${account} />
        <span class="account-name">${name}</span>
        <span class="icon icon-expand-more" aria-hidden="true"></span>
      </button>
      ${open && html`
        <div class="account-popup" role="menu" aria-label=${t('nav.account', { name })}>
          <div class="account-head">
            <${Avatar} account=${account} size="large" />
            <span class="account-who">
              <strong>${name}</strong>
              <span>${account.role ? roleLabel(account.role) : ''}</span>
            </span>
          </div>
          <a role="menuitem" class=${`menu-item ${page === 'stats' ? 'current' : ''}`} href="#/stats"
            onClick=${(event) => { event.preventDefault(); go('#/stats'); }}>
            <span class="icon icon-insights" aria-hidden="true"></span>${t('nav.stats')}
          </a>
          <a role="menuitem" class=${`menu-item ${page === 'covers' ? 'current' : ''}`} href="#/covers"
            onClick=${(event) => { event.preventDefault(); go('#/covers'); }}>
            <span class="icon icon-image" aria-hidden="true"></span>${t('nav.covers')}
          </a>
          ${ai?.hasApiKey && html`
            <a role="menuitem" class=${`menu-item ${page === 'conversations' ? 'current' : ''}`} href="#/conversations"
              onClick=${(event) => { event.preventDefault(); go('#/conversations'); }}>
              <span class="icon icon-forum" aria-hidden="true"></span>${t('nav.conversations')}
            </a>`}
          <a role="menuitem" class=${`menu-item ${page === 'settings' ? 'current' : ''}`} href="#/settings"
            onClick=${(event) => { event.preventDefault(); go('#/settings'); }}>
            <span class="icon icon-settings" aria-hidden="true"></span>${t('nav.settings')}
          </a>
          ${install.canPrompt && !install.installed && html`
            <button type="button" role="menuitem" class="menu-item" onClick=${installApp}>
              <span class="icon icon-install" aria-hidden="true"></span>${t('pwa.install')}
            </button>`}
          <div class="menu-divider" role="separator"></div>
          <button type="button" role="menuitem" class="menu-item" onClick=${signOut}>
            <span class="icon icon-logout" aria-hidden="true"></span>${t('settings.signOut')}
          </button>
        </div>`}
    </div>`;
}

/**
 * A label that keeps the room of the widest of its other words (labels), so
 * that changing it (Read, Abandoned, Unread) moves nothing beside it.
 */
function SteadyLabel({ text, labels = null }) {
  const others = (labels || []).filter((label) => label !== text);
  if (!others.length) return html`<span class="steady-label">${text}</span>`;
  return html`
    <span class="steady-label">
      <span>${text}</span>
      ${others.map((label) => html`<span key=${label} aria-hidden="true">${label}</span>`)}
    </span>`;
}

/**
 * The wide header's text action, with no background, an icon over its name as
 * in the bottom bar: a link (href), a submit button for a form (form) or a
 * button (onClick). The pointer only darkens it. labels: every word it can
 * show, so that it keeps the widest one's room.
 */
export function ChromeTextButton({ icon, label, labels = null, title, href, form, onClick, disabled = false, danger = false }) {
  const inside = html`<span class=${`icon icon-${icon}`} aria-hidden="true"></span><${SteadyLabel} text=${label} labels=${labels} />`;
  if (href) return html`<a class="chrome-text-button" href=${href} title=${title}>${inside}</a>`;
  return html`
    <button type=${form ? 'submit' : 'button'} form=${form} class=${`chrome-text-button ${danger ? 'danger' : ''}`}
      title=${title} disabled=${disabled} onClick=${onClick}>${inside}</button>`;
}

/** One of the header's icon buttons (40 px, a 21 px icon), named for screen readers. */
export function ChromeButton({ icon, label, onClick, pressed, disabled = false }) {
  return html`
    <button type="button" class="chrome-button" aria-label=${label} title=${label} aria-pressed=${pressed}
      disabled=${disabled} onClick=${onClick}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span>
    </button>`;
}

/** Opens Settings at one of its sections ('kindle', 'updates'...): its own page on a phone, chosen in the list on a computer. */
export function openSettingsAt(section) {
  location.hash = `#/settings/${section}`;
}

/**
 * One action in the bottom bar, in the tabs' own shape: a link (href), a form's
 * submit button (form) or a button. The main one (primary) is a small book
 * standing in the middle of the bar, which rises around it: the book's cover
 * (cover) with how far it was read along its foot (progress, 0 to 1; null for
 * a book not opened yet), or the action's icon on a plain cover.
 */
function barAction(action, index) {
  const className = `nav-item nav-action ${action.primary ? 'primary' : `act-${index + 1}`} ${action.danger ? 'danger' : ''}`;
  const icon = html`<span class=${`icon icon-${action.icon}`} aria-hidden="true"></span>`;
  const progress = typeof action.progress === 'number' ? Math.min(1, Math.max(0, action.progress)) : null;
  // On a tablet the book is as high as its cover's proportions make it (onShape, see BottomBar).
  const onLoad = action.onShape && ((event) => action.onShape(action.cover, event.currentTarget));
  const mark = action.primary
    ? html`
      <span class=${`nav-medal ${action.cover ? 'has-cover' : ''}`} style=${{ '--read': progress || 0 }}>
        ${action.cover ? html`<img src=${action.cover} alt="" draggable=${false} onLoad=${onLoad} />` : icon}
        ${action.cover && progress !== null && html`<span class="nav-read" aria-hidden="true"></span>`}
      </span>`
    : icon;
  const inside = html`
    <span class="nav-icon">${mark}</span>
    <span class="nav-label">${action.short || action.label}</span>`;
  const label = action.short || action.title ? action.title || action.label : undefined;
  if (action.href) return html`<a key=${action.key || action.icon} class=${className} href=${action.href} aria-label=${label}>${inside}</a>`;
  return html`
    <button key=${action.key || action.icon} type=${action.form ? 'submit' : 'button'} form=${action.form} class=${className}
      aria-label=${label} disabled=${action.disabled} onClick=${action.onClick}>${inside}</button>`;
}

/**
 * The bottom bar: Library on one side, the account on the other, and between
 * them what the screen is for. On a book's page that is the book's actions,
 * Read in the middle (actions); everywhere else, the book being read, to go
 * on with it (the frame knows which, see ChromeContext). The account's tab
 * opens its menu: Settings, the Trash, Install and Sign out. onLeave, when
 * given, may stop a move to another screen (a book with unsaved changes asks
 * first). On a computer the navigation is in the header, and this is a thin
 * strip with the connection, the version, the Trash and, in the middle, the
 * book being read or, on a book's page, the book itself (book: { id, title,
 * cover, shape, fraction, label, href }, label being Start reading's, Continue
 * reading's or Read again's key; fraction null for no progress to show; href
 * the reader's address when it is not the plain one).
 *
 * While books are being chosen, the bar holds what to do with them instead of
 * the tabs (selection: { label, actions }, see TopChrome). Each action is
 * { icon, label, short, title, href, form, onClick, disabled, danger, primary, cover, shape, progress },
 * shape being the cover's proportions when they are known ('600/900').
 */
export function BottomBar({ active, actions = null, book = null, selection = null, onLeave }) {
  const wide = useWide();
  const roomy = useRoomy();
  const chrome = useContext(ChromeContext);
  const online = useOnline();
  const [menu, setMenu] = useState(null);
  // Coming back from a selection, the tabs fade in instead of popping.
  const selected = useRef(false);
  if (selection) selected.current = true;
  const reading = chrome && chrome.reading;
  const middle = actions || (reading ? [{
    icon: 'read', label: t('book.continueReading'), title: t('book.continueTitle', { title: reading.title }),
    href: `index.php?read=${encodeURIComponent(reading.id)}`, primary: true, cover: reading.cover, shape: reading.shape, progress: reading.fraction,
  }] : []);
  // On a tablet held upright the book in the middle is the computer's: as wide, and as high as its cover makes it.
  const primary = middle.find((action) => action.primary);
  const tall = roomy && !wide && !selection && primary ? primary : null;
  const [height, onShape] = useMedalHeight(tall);
  useBarRim(tall ? medalRim(height) : null);
  if (wide && chrome) {
    return html`<${FooterStrip} chrome=${chrome} active=${active} online=${online} onLeave=${onLeave} reading=${actions ? book : chrome.reading} />`;
  }
  const account = (chrome && chrome.account) || {};
  const name = account.username || '';
  const library = active === 'library' && !actions;
  // Settings, the Trash and the covers are the account's own screens.
  const mine = active === 'stats' || active === 'settings' || active === 'trash' || active === 'covers' || active === 'conversations';
  const status = !online && html`
    <p class="bar-status" role="status"><span class="icon icon-cloud-off" aria-hidden="true"></span>${t('offline.bar')}</p>`;

  if (selection) {
    return [
      html`
      <div class="bottom-bar selecting">
        ${status}
        <div class="bar-line"></div>
        <div class="bottom-nav selection-nav" key="selection" role="toolbar" aria-label=${selection.label}>
          ${selection.actions.map(barAction)}
        </div>
      </div>`,
      null,
    ];
  }

  return [
    html`
    <div class=${`bottom-bar ${middle.length ? 'with-actions' : ''} ${primary ? 'has-medal' : ''} ${tall ? 'tall' : ''} ${online ? '' : 'offline'}`}>
      ${status}
      <div class="bar-line"></div>
      <nav class=${`bottom-nav ${selected.current ? 'after-selection' : ''}`} key="tabs" aria-label=${t('nav.label')}>
        <a href="#/library" class=${`nav-item nav-library ${library ? 'active' : ''}`} aria-current=${library ? 'page' : undefined}
          onClick=${(event) => { if (!homeOnLibrary(event) && onLeave && onLeave('#/library')) event.preventDefault(); }}>
          <span class="nav-icon"><span class="icon icon-collection" aria-hidden="true"></span></span>
          <span class="nav-label">${t('nav.library')}</span>
        </a>
        ${middle.map((action, index) => barAction(action === tall ? { ...action, onShape } : action, index))}
        ${chrome && html`
          <button type="button" class=${`nav-item nav-account ${mine ? 'active' : ''}`} aria-haspopup="menu" aria-expanded=${Boolean(menu)}
            aria-label=${t('nav.account', { name })} onClick=${(event) => setMenu(event.currentTarget.getBoundingClientRect())}>
            <span class="nav-icon"><${Avatar} account=${account} size="small" />${chrome.update && html`<span class="nav-dot on-avatar"></span>`}</span>
            <span class="nav-label" aria-hidden="true">${name}</span>
          </button>`}
      </nav>
    </div>`,
    menu && html`<${AccountSheet} chrome=${chrome} active=${active} from=${menu} onClose=${() => setMenu(null)} onLeave=${onLeave} />`,
    chrome && html`<${AiSheet} books=${chrome.books} onLeave=${onLeave} />`,
  ];
}

/**
 * The account's menu from the bottom bar: who is signed in, All covers,
 * Settings, the Trash with its count, Install (when the browser offers it) and Sign out. On
 * a phone it is a sheet that rises from the bottom; on a tablet, a small menu
 * over the account's tab. The phone's Back closes it, as in an app.
 */
function AccountSheet({ chrome, active, from, onClose, onLeave }) {
  const root = useRef(null);
  const leaving = useRef(null);
  const ended = useRef(false);
  const account = chrome.account || {};
  const name = account.username || '';
  const count = chrome.trashCount || 0;
  const install = useInstall();
  const ai = useAiStatus();
  const [closing, setClosing] = useState(false);
  const [phone] = useState(() => window.innerWidth < 840);
  useSheetDrag(root, () => close(), phone);

  useEffect(() => {
    // An entry in the history of its own, so that Back closes the menu and stays on the screen.
    history.pushState({ folioreMenu: true }, '');
    let closeTimer = 0;
    const back = () => {
      ended.current = true;
      const then = leaving.current;
      leaving.current = null;
      setClosing(true);
      closeTimer = setTimeout(() => {
        onClose();
        if (then) then();
      }, phone ? SHEET_TIME : 90);
    };
    const key = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        close();
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const list = root.current ? [...root.current.querySelectorAll('[role=menuitem]')] : [];
        if (!list.length) return;
        event.preventDefault();
        const at = list.indexOf(document.activeElement);
        list[(at + (event.key === 'ArrowDown' ? 1 : list.length - 1)) % list.length].focus();
      }
    };
    window.addEventListener('popstate', back);
    document.addEventListener('keydown', key, true);
    requestAnimationFrame(() => root.current?.querySelector('[role=menuitem]')?.focus({ preventScroll: true }));
    return () => {
      clearTimeout(closeTimer);
      window.removeEventListener('popstate', back);
      document.removeEventListener('keydown', key, true);
      if (!ended.current && history.state?.folioreMenu) {
        ended.current = true;
        history.back();
      }
    };
  }, []);

  /** Closes the menu (taking its entry out of the history), then does then(). */
  function close(then = null) {
    if (ended.current) return;
    ended.current = true;
    leaving.current = then;
    history.back();
  }

  function go(event, href) {
    event.preventDefault();
    close(() => {
      if (onLeave && onLeave(href)) return;
      if (location.hash !== href) location.hash = href;
    });
  }

  const link = (key, icon, label, extra = null) => html`
    <a role="menuitem" class=${`menu-item ${active === key ? 'current' : ''}`} href=${`#/${key}`} onClick=${(event) => go(event, `#/${key}`)}>
      <span class=${`icon icon-${icon}`} aria-hidden="true"></span><span class="menu-label">${label}</span>${extra}
    </a>`;

  // On a tablet the menu opens over the account's tab, centred on it and kept on the screen.
  const width = 280;
  const style = phone ? undefined
    : `left:${Math.max(16, Math.min(window.innerWidth - width - 16, from.left + from.width / 2 - width / 2))}px;`
      + `bottom:${window.innerHeight - from.top + 10}px;width:${width}px`;

  return html`
    <div class=${`sheet-layer ${phone ? 'phone' : 'tablet'} ${closing ? 'closing' : ''}`}>
      <div class="sheet-scrim" onClick=${() => close()}></div>
      <div class="account-sheet" role="menu" aria-label=${t('nav.account', { name })} ref=${root} style=${style}>
        ${phone && html`<div class="sheet-handle" aria-hidden="true"></div>`}
        <div class="account-head">
          <${Avatar} account=${account} size="large" />
          <span class="account-who">
            <strong>${name}</strong>
            <span>${account.role ? roleLabel(account.role) : ''}</span>
          </span>
        </div>
        ${link('stats', 'insights', t('nav.stats'))}
        ${link('covers', 'image', t('nav.covers'))}
        ${ai?.hasApiKey && link('conversations', 'forum', t('nav.conversations'))}
        ${link('settings', 'settings', t('nav.settings'))}
        ${chrome.update && html`
          <a role="menuitem" class="menu-item menu-update" href="#/settings/updates"
            onClick=${(event) => { event.preventDefault(); close(() => openSettingsAt('updates')); }}>
            <span class="icon icon-update" aria-hidden="true"></span>
            <span class="menu-label">${t('updates.footer', { version: chrome.update.version })}</span>
          </a>`}
        ${link('trash', 'delete', t('nav.trash'), count > 0 && html`
          <span class="menu-count" aria-label=${t('trash.openCount', { count })}>${count > 99 ? '99+' : count}</span>`)}
        ${install.canPrompt && !install.installed && html`
          <button type="button" role="menuitem" class="menu-item" onClick=${() => close(() => install.install())}>
            <span class="icon icon-install" aria-hidden="true"></span><span class="menu-label">${t('pwa.install')}</span>
          </button>`}
        <div class="menu-divider" role="separator"></div>
        <button type="button" role="menuitem" class="menu-item" onClick=${() => close(() => signOutHere(chrome.onSignedOut))}>
          <span class="icon icon-logout" aria-hidden="true"></span><span class="menu-label">${t('settings.signOut')}</span>
        </button>
      </div>
    </div>`;
}

/**
 * The wide screens' bottom strip: the book being read (reading, as the frame
 * has it; on a book's page, the book itself), whether there is a connection
 * (only when there is none), the version and the Trash with its count.
 */
function FooterStrip({ chrome, active, online, onLeave, reading }) {
  const count = chrome.trashCount || 0;
  const inTrash = active === 'trash';
  const openTrash = (event) => {
    if (onLeave && onLeave('#/trash')) event.preventDefault();
  };
  const [height, onShape] = useMedalHeight(reading);
  const rim = reading ? medalRim(height) : undefined;
  // The rise's outline on the page too, for the strip's glass while the screen changes (::view-transition-group(fl-footer.rim) in app.css).
  useLayoutEffect(() => {
    if (!rim) return undefined;
    const root = document.documentElement.style;
    root.setProperty('--strip-rim', rim['--rim']);
    root.setProperty('--strip-rim-rise', rim['--rim-rise']);
    root.setProperty('--strip-rim-width', rim['--rim-width']);
    return () => {
      root.removeProperty('--strip-rim');
      root.removeProperty('--strip-rim-rise');
      root.removeProperty('--strip-rim-width');
    };
  }, [rim?.['--rim']]);
  return html`
    <footer class=${`footer-strip ${reading ? 'has-medal' : ''}`} style=${rim}>
      <div class="bar-line"></div>
      <div class="footer-row">
        <span class="footer-info">
          <span class="footer-version">Foliore ${chrome.version}</span>
          ${chrome.update && html`
            <a class="footer-update" href="#/settings/updates" onClick=${(event) => { event.preventDefault(); openSettingsAt('updates'); }}>
              <span class="icon icon-update" aria-hidden="true"></span>${t('updates.footer', { version: chrome.update.version })}
            </a>`}
          <a class=${`footer-trash ${inTrash ? 'current' : ''}`} href="#/trash" aria-current=${inTrash ? 'page' : undefined}
            aria-label=${count > 0 ? t('trash.openCount', { count }) : undefined} onClick=${openTrash}>
            <span class="icon icon-delete" aria-hidden="true"></span>${t('nav.trash')}
            ${count > 0 && html`<span class="footer-count" aria-hidden="true">${count}</span>`}
          </a>
          ${!online && html`
            <span class="footer-offline" role="status">
              <span class="icon icon-cloud-off" aria-hidden="true"></span>${t('offline.bar')}
            </span>`}
        </span>
        ${reading && html`<${FooterContinue} reading=${reading} onShape=${onShape} />`}
      </div>
    </footer>`;
}

/*
 * The book in the strip, and in an upright tablet's bar, is 48 px wide, and as
 * high as its cover's own proportions make it (2:3 until they are known, a book
 * without a cover 2:3 too). Its foot stays where it is: a longer cover stands
 * higher over the strip or the bar.
 */
const MEDAL_WIDTH = 48;
const MEDAL_RIM = 5;
const MEDAL_FOOT = 6;
// From a square to twice as high as wide.
const MEDAL_LOW = MEDAL_WIDTH;
const MEDAL_HIGH = 2 * MEDAL_WIDTH;
// The strip's height (--bottom-bar on a computer, app.css).
const STRIP = 42;
/*
 * The strip's row is (STRIP - 1) px and the cover's foot 5 px over its bottom,
 * so the rim rises (height - SUNK) px over the hairline. In the tablet's bar
 * the foot is on the icons' line, 37 px under the hairline (.nav-medal), and
 * with its 5 px of rim that comes to the same.
 */
const MEDAL_SUNK = STRIP - 10;

function medalHeight(shape) {
  const [width, height] = String(shape || '').split('/').map(Number);
  const ratio = width > 0 && height > 0 ? height / width : 1.5;
  return Math.min(MEDAL_HIGH, Math.max(MEDAL_LOW, Math.round(MEDAL_WIDTH * ratio)));
}

/**
 * The height of a book standing in the strip or the bar (book: { cover, shape },
 * or null for none): from the cover's proportions the library already saw, then
 * the image's own when it loads (onShape, from the image's load event).
 */
function useMedalHeight(book) {
  const [loaded, setLoaded] = useState(null);
  const shape = (book && loaded && loaded.src === book.cover ? loaded.shape : null) || book?.shape || null;
  const height = book ? medalHeight(book.cover ? shape : null) : 0;
  const onShape = (src, image) => {
    if (image.naturalWidth && image.naturalHeight) setLoaded({ src, shape: `${image.naturalWidth}/${image.naturalHeight}` });
  };
  return [height, onShape];
}

/**
 * The upright tablet's bar around its book (rim, from medalRim, or null for the
 * phone's), on the page: app.css draws the bar's rise from --bar-rim and the
 * rest (its phone values are the page's own), and so does the bar's glass while
 * the screen changes (::view-transition-group(fl-bar.rim)), which only sees
 * what is set on the page.
 */
function useBarRim(rim) {
  useLayoutEffect(() => {
    if (!rim) return undefined;
    const values = {
      '--bar-medal-width': rim['--medal-width'],
      '--bar-medal-height': rim['--medal-height'],
      '--bar-rim-width': rim['--rim-width'],
      '--bar-rim-rise': rim['--rim-rise'],
      '--bar-rim': rim['--rim'],
      '--bar-rim-line': rim['--rim-line'],
    };
    const root = document.documentElement.style;
    for (const [name, value] of Object.entries(values)) root.setProperty(name, value);
    return () => {
      for (const name of Object.keys(values)) root.removeProperty(name);
    };
  }, [rim?.['--rim']]);
}

// Stretched to any height (the rise while the screen changes, see ::view-transition-group(fl-footer.rim)).
const svgUrl = (width, height, body) => `url("data:image/svg+xml,${encodeURIComponent(
  `<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 ${width} ${height}' preserveAspectRatio='none'>${body}</svg>`)}")`;
const num = (value) => String(Math.round(value * 100) / 100);

/**
 * The strip's rise around the book, for a book of that height: the glass's
 * shape (--rim) and its hairline (--rim-line), each `width` wide and
 * (rise + 1) high, the strip's own top at y = rise. A rim 5 px around the
 * cover, round at the top (7 px) and curving into the strip at its foot
 * (5.5 px); a short cover gets smaller curves.
 */
function medalRim(height) {
  const rise = Math.max(2, height - MEDAL_SUNK);
  const width = MEDAL_WIDTH + 2 * (MEDAL_RIM + MEDAL_FOOT);
  const k = Math.min(1, rise / 12.5);
  const top = 7 * k;
  const foot = 5.5 * k;
  const side = MEDAL_FOOT;
  const right = width - side;
  const glass = `M0 ${num(rise)}H${num(side - foot)}A${num(foot)} ${num(foot)} 0 0 0 ${side} ${num(rise - foot)}`
    + `V${num(top)}A${num(top)} ${num(top)} 0 0 1 ${num(side + top)} 0H${num(right - top)}`
    + `A${num(top)} ${num(top)} 0 0 1 ${right} ${num(top)}V${num(rise - foot)}`
    + `A${num(foot)} ${num(foot)} 0 0 0 ${num(right + foot)} ${num(rise)}H${width}v1H0z`;
  const line = `M0 ${num(rise + 0.5)}H${num(side - foot)}A${num(foot + 0.5)} ${num(foot + 0.5)} 0 0 0 ${num(side + 0.5)} ${num(rise - foot)}`
    + `V${num(top)}A${num(top - 0.5)} ${num(top - 0.5)} 0 0 1 ${num(side + top)} .5H${num(right - top)}`
    + `A${num(top - 0.5)} ${num(top - 0.5)} 0 0 1 ${num(right - 0.5)} ${num(top)}V${num(rise - foot)}`
    + `A${num(foot + 0.5)} ${num(foot + 0.5)} 0 0 0 ${num(right + foot)} ${num(rise + 0.5)}H${width}`;
  return {
    '--medal-width': `${MEDAL_WIDTH}px`,
    '--rim-width': `${width}px`,
    '--medal-height': `${height}px`,
    '--rim-rise': `${rise}px`,
    '--rim': svgUrl(width, rise + 1, `<path d='${glass}'/>`),
    '--rim-line': svgUrl(width, rise + 1, `<path d='${line}' fill='none' stroke='#000'/>`),
  };
}

/**
 * Continue reading in the wide screens' strip: the cover standing up out of
 * the strip at the page's centre, with the strip's rim and hairline around it
 * as on the phone's bar, then a quiet Continue reading and how far the book
 * was read, on to the strip's right end. On a book's page, the book's own
 * Start reading, Continue reading or Read again (reading.label).
 */
function FooterContinue({ reading, onShape }) {
  const fraction = typeof reading.fraction === 'number' ? Math.min(1, Math.max(0, reading.fraction)) : null;
  const label = reading.label || 'nav.continueReading';
  return html`
    <a class="footer-continue" href=${reading.href || `index.php?read=${encodeURIComponent(reading.id)}`}
      aria-label=${t(label === 'nav.continueReading' ? 'book.continueTitle' : 'book.openReader', { title: reading.title })}
      title=${reading.title}>
      <span class=${`footer-medal ${reading.cover ? 'has-cover' : ''}`} aria-hidden="true">
        ${reading.cover ? html`<img src=${reading.cover} alt="" draggable=${false}
          onLoad=${(event) => onShape(reading.cover, event.currentTarget)} />` : html`<span class="icon icon-read"></span>`}
      </span>
      <span class="footer-continue-label" aria-hidden="true">
        <span class="icon icon-read"></span>${t(label)}
      </span>
      ${fraction !== null && html`
        <span class="footer-progress" aria-hidden="true">
          <span class="footer-progress-track" style=${{ '--read': fraction }}></span>
          <span class="footer-percent">${t('reader.percent', { percent: Math.floor(fraction * 100) })}</span>
        </span>`}
    </a>`;
}

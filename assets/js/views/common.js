import { assetUrl, html, useEffect, useId, useLayoutEffect, useRef, useState } from '../lib.js';
import { LANGUAGES, errorText, t } from '../i18n.js';
import { LET_GO_TIME, dropSinking, sinkAway, useSheetDrag } from './sheet.js';

/** The name with the app's own icon (the "Day" launcher icon, as Settings shows it in the app). */
export function Wordmark({ tag = 'h1' }) {
  return tag === 'h1'
    ? html`<h1 class="wordmark"><img src=${assetUrl('assets/img/icon-96.png')} alt="" width="40" height="40" />Foliore</h1>`
    : html`<span class="wordmark small"><img src=${assetUrl('assets/img/icon-96.png')} alt="" width="28" height="28" />Foliore</span>`;
}

export function Notice({ tone = 'info', title, children }) {
  return html`
    <div class=${`notice ${tone}`} role=${tone === 'danger' ? 'alert' : 'status'}>
      ${title && html`<strong>${title}</strong>`}
      <div>${children}</div>
    </div>`;
}

/**
 * Extensions Foliore needs that the server's PHP lacks: without sodium no
 * book, cover or sign-in opens. Hosts often turn some off when another PHP
 * version is chosen.
 */
export function PhpMissingNotice({ missing }) {
  const params = { list: missing.join(', '), count: missing.length };
  return html`<${Notice} tone="danger" title=${t('php.missingTitle', params)}>${t('php.missing', params)}<//>`;
}

/**
 * A password field as wide as the others, with an eye inside it that shows
 * or hides what was typed. The eye keeps the focus in the field, so a phone's
 * keyboard stays open.
 */
export function PasswordField({ id, label, value, onInput, autocomplete, autofocus, hint, required = true, maxLength = 256 }) {
  const [visible, setVisible] = useState(false);
  const toggle = visible ? t('action.hide') : t('action.show');
  return html`
    <div class="field">
      <label for=${id}>${label}</label>
      <div class="password-input">
        <input
          id=${id}
          type=${visible ? 'text' : 'password'}
          value=${value}
          onInput=${(event) => onInput(event.currentTarget.value)}
          onChange=${(event) => onInput(event.currentTarget.value)}
          autocomplete=${autocomplete}
          autofocus=${autofocus}
          spellcheck="false"
          autocapitalize="off"
          maxlength=${maxLength}
          required=${required}
        />
        <button type="button" class="password-toggle" aria-pressed=${visible} aria-label=${toggle} title=${toggle}
          aria-controls=${id} onMouseDown=${(event) => event.preventDefault()} onClick=${() => setVisible(!visible)}>
          <span class=${`icon ${visible ? 'icon-visibility-off' : 'icon-visibility'}`} aria-hidden="true"></span>
        </button>
      </div>
      ${hint && html`<p class="hint">${hint}</p>`}
    </div>`;
}

/** Radio buttons in a row; an option may carry a second line (detail) or be unavailable (disabled). */
export function ChoiceGroup({ name, label, options, value, onChange, disabled = false, after = null }) {
  // What goes beside the options on their line (after), such as what the chosen one means.
  const segmented = (inside) => (after ? html`<div class="choices-row">${inside}${after}</div>` : inside);
  return html`
    <fieldset class="choices" disabled=${disabled}>
      <legend>${label}</legend>
      ${segmented(html`<div class="segmented">
        ${options.map(
          (option) => html`
            <label class=${[option.value === value ? 'selected' : '', option.disabled ? 'unavailable' : ''].filter(Boolean).join(' ')}>
              <input
                type="radio"
                name=${name}
                value=${option.value}
                checked=${option.value === value}
                disabled=${Boolean(option.disabled)}
                onChange=${() => onChange(option.value)}
              />
              <span>${option.label}</span>
              ${option.detail && html`<small class="choice-detail">${option.detail}</small>`}
            </label>`,
        )}
      </div>`)}
    </fieldset>`;
}

export function themeOptions() {
  return [
    { value: 'system', label: t('theme.system') },
    { value: 'light', label: t('theme.light') },
    { value: 'dark', label: t('theme.dark') },
  ];
}

/** The dark theme's background: as it is, or a little darker (not black) for screens where it looks light. */
export function darkBackgroundOptions() {
  return [
    { value: 'standard', label: t('theme.darkStandard') },
    { value: 'darker', label: t('theme.darkDarker') },
  ];
}

export function LanguageSelect({ id, value, onChange }) {
  return html`
    <div class="field">
      <label for=${id}>${t('settings.language')}</label>
      <select id=${id} value=${value} onChange=${(event) => onChange(event.currentTarget.value)}>
        ${Object.entries(LANGUAGES).map(([code, name]) => html`<option value=${code} lang=${code}>${name}</option>`)}
      </select>
    </div>`;
}

/** Counts down a server-imposed wait (after too many wrong passwords). */
export function useCountdown() {
  const [until, setUntil] = useState(0);
  const [now, setNow] = useState(Date.now());
  useEffect(() => {
    if (until <= now) return undefined;
    const timer = setTimeout(() => setNow(Date.now()), 1000);
    return () => clearTimeout(timer);
  }, [until, now]);
  const remaining = Math.max(0, Math.ceil((until - now) / 1000));
  return [remaining, (seconds) => {
    setNow(Date.now());
    setUntil(Date.now() + seconds * 1000);
  }];
}

export function formatWait(seconds) {
  if (seconds < 60) return t('time.seconds', { count: seconds });
  return t('time.minutes', { count: Math.ceil(seconds / 60) });
}

/** The HTTPS warning, shown everywhere a password is typed over plain HTTP. */
export function InsecureNotice({ state }) {
  if (state.https) return null;
  return state.localNetwork
    ? html`<${Notice} tone="info">${t('security.httpLocal')}<//>`
    : html`<${Notice} tone="warning" title=${t('security.httpTitle')}>${t('security.httpPublic')}<//>`;
}

// Below this width a dialog is a sheet that rises from the bottom, as the account's menu and the AI's list are.
const SHEET = '(max-width: 839px)';
// When the last dialog went away: one opened in the same moment takes its place (Edit's ways) and does not rise again.
let lastClosed = -Infinity;

/** True where dialogs (and small windows such as Organize) are sheets from the bottom: a phone. */
export const sheetWidth = () => window.matchMedia(SHEET).matches;

/**
 * A modal dialog, open while it is rendered. Escape, the close button and,
 * when dismissable, a click outside call onClose. An aside (the conversation
 * with the AI) goes beside the body. On a phone it is a sheet from the bottom
 * with a handle, and pulling it down calls onClose too (it goes back up if it
 * stays open); however it closes, it goes down as it rose. Without a title it
 * has no header, and label names it.
 */
export function Dialog({ title, label, onClose, children, className = '', dismissable = true, aside = null, actions = null }) {
  const ref = useRef(null);
  const titleId = useId();
  const [sheet] = useState(sheetWidth);
  const closing = useRef(onClose);
  closing.current = onClose;
  // Opened before the page is drawn: one dialog put in another's place (Edit's ways) shows no gap between them.
  useLayoutEffect(() => {
    const dialog = ref.current;
    const opener = document.activeElement;
    if (performance.now() - lastClosed < 80) {
      dialog.dataset.swapped = '';
      dropSinking();
    }
    dialog.showModal();
    return () => {
      lastClosed = performance.now();
      if (sheet) sinkAway(dialog);
      if (dialog.open) dialog.close();
      if (opener && opener.isConnected) opener.focus();
    };
  }, []);
  // Pulled down: it goes on down, then closes; if it is still open (changes not saved, work going on), it comes back.
  useSheetDrag(ref, () => new Promise((resolve) => {
    setTimeout(() => {
      closing.current();
      setTimeout(() => resolve(!(ref.current && ref.current.isConnected && ref.current.open) || false), 80);
    }, LET_GO_TIME);
  }), sheet);
  const close = html`
    <button type="button" class="icon-button dialog-close" aria-label=${t('action.close')} onClick=${onClose}>
      <span class="icon icon-close" aria-hidden="true"></span>
    </button>`;
  return html`
    <dialog ref=${ref} class=${`dialog ${className}`} aria-labelledby=${title ? titleId : undefined} aria-label=${title ? undefined : label}
      onCancel=${(event) => { event.preventDefault(); onClose(); }}
      onClick=${(event) => { if (dismissable && event.target === ref.current) onClose(); }}>
      ${sheet && html`<div class="sheet-handle" aria-hidden="true"></div>`}
      <div class="dialog-body">
        ${title && html`
          <header class="dialog-header" data-sheet-grab=${sheet ? '' : undefined}>
            <h2 id=${titleId}>${title}</h2>
            ${actions ? html`<span class="dialog-header-actions">${actions}${close}</span>` : close}
          </header>`}
        ${children}
      </div>
      ${aside}
    </dialog>`;
}

/** Asks before something that cannot be undone. onConfirm may be async; its error is shown. */
export function ConfirmDialog({ title, body, confirmLabel, danger = true, onConfirm, onClose }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  async function confirm() {
    setBusy(true);
    setError(null);
    try {
      await onConfirm();
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }
  return html`
    <${Dialog} title=${title} onClose=${busy ? () => {} : onClose} className="small">
      <p>${body}</p>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
        <button type="button" class=${`button ${danger ? 'danger-fill' : 'primary'}`} onClick=${confirm} disabled=${busy} autofocus>
          ${confirmLabel}
        </button>
      </div>
    <//>`;
}

/** A thin progress bar; without a value it shows that something is under way. */
export function Progress({ value, label }) {
  const percent = typeof value === 'number' ? Math.round(Math.min(1, Math.max(0, value)) * 100) : null;
  return html`
    <div class=${`progress ${percent === null ? 'indeterminate' : ''}`} role="progressbar" aria-label=${label}
      aria-valuemin="0" aria-valuemax="100" aria-valuenow=${percent ?? undefined}>
      <span style=${percent === null ? undefined : { width: `${percent}%` }}></span>
    </div>`;
}

/**
 * A short message floating over the bottom bar, like the app's snackbar, for
 * what a button in the bottom bar started. onClose adds a close button.
 */
export function Snackbar({ tone = 'info', onClose, children }) {
  return html`
    <div class=${`snackbar ${tone}`} role=${tone === 'danger' ? 'alert' : 'status'} aria-live="polite">
      <div class="snackbar-body">${children}</div>
      ${onClose && html`
        <button type="button" class="icon-button" aria-label=${t('action.close')} onClick=${onClose}>
          <span class="icon icon-close" aria-hidden="true"></span>
        </button>`}
    </div>`;
}

/** A link that opens another site in a new tab, with the app's open-in-new mark. */
export function ExternalLink({ href, children }) {
  return html`
    <a class="external-link" href=${href} target="_blank" rel="noopener noreferrer">
      ${children}<span class="icon icon-open-in-new" aria-hidden="true"></span>
    </a>`;
}

const USERNAME_KEY = 'foliore.username';

/** The last user name signed in on this browser, for the sign-in page. */
export function rememberedUsername() {
  try {
    return localStorage.getItem(USERNAME_KEY) || '';
  } catch {
    return '';
  }
}

export function rememberUsername(name) {
  try {
    if (name) localStorage.setItem(USERNAME_KEY, name);
  } catch {
    // Private windows may refuse; the name is then typed again.
  }
}

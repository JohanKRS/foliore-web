import { html, useEffect, useState } from '../lib.js';
import { LANGUAGES, t } from '../i18n.js';

export function Wordmark({ tag = 'h1' }) {
  return tag === 'h1'
    ? html`<h1 class="wordmark"><img src="assets/img/icon.svg" alt="" width="40" height="40" />Foliore</h1>`
    : html`<span class="wordmark small"><img src="assets/img/icon.svg" alt="" width="28" height="28" />Foliore</span>`;
}

export function Notice({ tone = 'info', title, children }) {
  return html`
    <div class=${`notice ${tone}`} role=${tone === 'danger' ? 'alert' : 'status'}>
      ${title && html`<strong>${title}</strong>`}
      <div>${children}</div>
    </div>`;
}

export function PasswordField({ id, label, value, onInput, autocomplete, autofocus, hint }) {
  const [visible, setVisible] = useState(false);
  return html`
    <div class="field">
      <label for=${id}>${label}</label>
      <div class="input-row">
        <input
          id=${id}
          type=${visible ? 'text' : 'password'}
          value=${value}
          onInput=${(event) => onInput(event.currentTarget.value)}
          autocomplete=${autocomplete}
          autofocus=${autofocus}
          spellcheck="false"
          autocapitalize="off"
          maxlength="256"
          required
        />
        <button type="button" class="ghost" aria-pressed=${visible} onClick=${() => setVisible(!visible)}>
          ${visible ? t('action.hide') : t('action.show')}
        </button>
      </div>
      ${hint && html`<p class="hint">${hint}</p>`}
    </div>`;
}

export function ChoiceGroup({ name, label, options, value, onChange }) {
  return html`
    <fieldset class="choices">
      <legend>${label}</legend>
      <div class="segmented">
        ${options.map(
          (option) => html`
            <label class=${option.value === value ? 'selected' : ''}>
              <input
                type="radio"
                name=${name}
                value=${option.value}
                checked=${option.value === value}
                onChange=${() => onChange(option.value)}
              />
              <span>${option.label}</span>
            </label>`,
        )}
      </div>
    </fieldset>`;
}

export function themeOptions() {
  return [
    { value: 'system', label: t('theme.system') },
    { value: 'light', label: t('theme.light') },
    { value: 'dark', label: t('theme.dark') },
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

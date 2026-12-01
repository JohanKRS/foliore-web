import { html, useEffect, useState, applyTheme } from '../lib.js';
import { api, isPubliclyReadable, DATA_PROBE_TEXT, setCsrf } from '../api.js';
import { errorText, language, t } from '../i18n.js';
import {
  ChoiceGroup, InsecureNotice, LanguageSelect, Notice, PasswordField, Wordmark, themeOptions,
} from './common.js';
import { RecoveryKeyPanel } from './recovery.js';

/**
 * First run, in three steps: the server check, the data folder (with a check
 * from this browser that it is really hidden), then the first account, an
 * administrator.
 */
export function InstallView({ state, onInstalled, onLanguage }) {
  const [step, setStep] = useState(1);
  const [requirements, setRequirements] = useState(null);
  const [loadError, setLoadError] = useState(null);
  const [folder, setFolder] = useState(null);
  const [recoveryKey, setRecoveryKey] = useState(null);

  useEffect(() => {
    api('install/requirements').then(setRequirements, setLoadError);
  }, []);

  return html`
    <main class="center-page">
      <section class="card install">
        <header class="install-header">
          <${Wordmark} />
          <p class="lede">${t('install.welcome')}</p>
          <ol class="steps" aria-label=${t('install.steps')}>
            ${[1, 2, 3].map((number) => html`
              <li class=${number === step ? 'current' : number < step ? 'done' : ''} aria-current=${number === step ? 'step' : undefined}>
                <span class="step-number">${number}</span>${t(`install.step${number}`)}
              </li>`)}
          </ol>
        </header>
        <${InsecureNotice} state=${state} />
        ${loadError && html`<${Notice} tone="danger">${errorText(loadError)}<//>`}
        ${!requirements && !loadError && html`<p class="muted">${t('status.loading')}</p>`}
        ${requirements && step === 1 && html`<${RequirementsStep} requirements=${requirements} onNext=${() => setStep(2)} />`}
        ${requirements && step === 2 && html`
          <${FolderStep} folder=${folder} suggested=${requirements.dataDir || 'data'} onFolder=${setFolder}
            onBack=${() => setStep(1)} onNext=${() => setStep(3)} />`}
        ${requirements && step === 3 && !recoveryKey && html`
          <${PasswordStep} folder=${folder} onBack=${() => setStep(2)} onLanguage=${onLanguage}
            onInstalled=${(key) => (key ? setRecoveryKey(key) : onInstalled())} />`}
        ${recoveryKey && html`<${RecoveryKeyPanel} recoveryKey=${recoveryKey} onDone=${onInstalled} doneLabel=${t('recovery.openLibrary')} />`}
      </section>
    </main>`;
}

function RequirementsStep({ requirements, onNext }) {
  const required = requirements.items.filter((item) => item.required);
  const optional = requirements.items.filter((item) => !item.required);
  const row = (item) => html`
    <li class=${item.ok ? 'ok' : item.required ? 'fail' : 'warn'}>
      <span class="mark" aria-hidden="true">${item.ok ? '✓' : item.required ? '✕' : '!'}</span>
      <span class="label">${t(`requirement.${item.id}`, { value: item.value })}</span>
      ${!item.ok && html`<span class="detail">${t(`requirement.${item.id}.missing`, { value: item.value })}</span>`}
    </li>`;
  return html`
    <div class="step-body">
      <h2>${t('install.step1')}</h2>
      <ul class="checks">${required.map(row)}</ul>
      <h3>${t('install.optional')}</h3>
      <ul class="checks">${optional.map(row)}</ul>
      ${!requirements.ok && html`<${Notice} tone="danger">${t('install.requirementsMissing')}<//>`}
      <div class="actions">
        <button class="button primary" disabled=${!requirements.ok} onClick=${onNext}>${t('action.continue')}</button>
      </div>
    </div>`;
}

function FolderStep({ folder, suggested, onFolder, onBack, onNext }) {
  const [path, setPath] = useState(folder ? folder.requested : suggested);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);

  async function prepare(event) {
    event.preventDefault();
    setBusy(true);
    setError(null);
    onFolder(null);
    try {
      const prepared = await api('install/prepare', { dataDir: path });
      let exposed = false;
      if (prepared.probeUrl) {
        exposed = await isPubliclyReadable(prepared.probeUrl, DATA_PROBE_TEXT);
      }
      onFolder({ ...prepared, requested: path, exposed });
    } catch (failure) {
      setError(failure);
    } finally {
      setBusy(false);
    }
  }

  return html`
    <form class="step-body" onSubmit=${prepare}>
      <h2>${t('install.step2')}</h2>
      <p>${t('install.folderIntro')}</p>
      <div class="field">
        <label for="data-dir">${t('install.folderLabel')}</label>
        <input id="data-dir" value=${path} onInput=${(event) => { setPath(event.currentTarget.value); onFolder(null); }}
          spellcheck="false" autocapitalize="off" autocomplete="off" />
        <p class="hint">${t('install.folderHint')}</p>
      </div>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${folder && folder.exposed && html`
        <${Notice} tone="danger" title=${t('install.folderExposedTitle')}>
          <p>${t('install.folderExposed')}</p>
          <p>${t('install.folderExposedFix')}</p>
        <//>`}
      ${folder && !folder.exposed && html`
        <${Notice} tone="success" title=${t('install.folderReady')}>
          <p class="path">${folder.dataDir}</p>
          <p>${folder.insideWebFolder ? t('install.folderProtected') : t('install.folderOutside')}</p>
          ${folder.existingLibrary && html`<p><strong>${t('install.existingLibrary')}</strong></p>`}
        <//>`}
      <div class="actions">
        <button type="button" class="button" onClick=${onBack}>${t('action.back')}</button>
        <button type="submit" class="button" disabled=${busy}>${busy ? t('status.checking') : t('install.folderCheck')}</button>
        <button type="button" class="button primary" disabled=${!folder || folder.exposed} onClick=${onNext}>${t('action.continue')}</button>
      </div>
    </form>`;
}

function PasswordStep({ folder, onBack, onInstalled, onLanguage }) {
  const [username, setUsername] = useState('admin');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [recoveryKey, setRecoveryKey] = useState('');
  const [theme, setTheme] = useState('system');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const mismatch = confirm !== '' && confirm !== password;

  function chooseTheme(value) {
    setTheme(value);
    applyTheme(value);
  }

  async function install(event) {
    event.preventDefault();
    if (mismatch) return;
    setBusy(true);
    setError(null);
    try {
      const result = await api('install/finish', {
        dataDir: folder.requested,
        username,
        password,
        passwordConfirm: confirm,
        language: language(),
        theme,
        recoveryKey: folder.needsRecoveryKey ? recoveryKey : '',
      });
      setCsrf(result.csrf);
      await onInstalled(result.recoveryKey || null);
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  return html`
    <form class="step-body" onSubmit=${install}>
      <h2>${t('install.step3')}</h2>
      <p>${t('install.passwordIntro')}</p>
      ${folder.existingLibrary && html`<${Notice} tone="info">${t('install.existingLibraryPassword')}<//>`}
      <div class="field">
        <label for="install-username">${t('field.username')}</label>
        <input id="install-username" value=${username} onInput=${(event) => setUsername(event.currentTarget.value)}
          autocomplete="username" spellcheck="false" autocapitalize="off" maxlength="64" required />
        <p class="hint">${t('install.usernameHint')}</p>
      </div>
      ${folder.needsRecoveryKey && html`
        <div class="field">
          <label for="recovery-key">${t('recovery.fieldLabel')}</label>
          <input id="recovery-key" class="mono-input" value=${recoveryKey} onInput=${(event) => setRecoveryKey(event.currentTarget.value)}
            autocomplete="off" spellcheck="false" autocapitalize="characters" required />
          <p class="hint">${t('recovery.fieldHint')}</p>
        </div>`}
      <${PasswordField} id="new-password" label=${t('field.password')} value=${password} onInput=${setPassword}
        autocomplete="new-password" hint=${t('password.rules')} />
      <${PasswordField} id="confirm-password" label=${t('field.passwordConfirm')} value=${confirm} onInput=${setConfirm}
        autocomplete="new-password" hint=${mismatch ? t('error.passwords_do_not_match') : ''} />
      <${LanguageSelect} id="install-language" value=${language()} onChange=${onLanguage} />
      <${ChoiceGroup} name="install-theme" label=${t('settings.theme')} options=${themeOptions()} value=${theme} onChange=${chooseTheme} />
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions">
        <button type="button" class="button" onClick=${onBack} disabled=${busy}>${t('action.back')}</button>
        <button type="submit" class="button primary"
          disabled=${busy || username.trim() === '' || password.length < 8 || mismatch || confirm === ''
            || (folder.needsRecoveryKey && recoveryKey.trim() === '')}>
          ${busy ? t('status.installing') : t('install.finish')}
        </button>
      </div>
    </form>`;
}

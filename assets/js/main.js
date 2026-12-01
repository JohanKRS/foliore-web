import { html, render, useState, applyTheme } from './lib.js';
import { api, setCsrf } from './api.js';
import { loadLanguage, t } from './i18n.js';
import { rememberUsername } from './views/common.js';
import { InstallView } from './views/install.js';
import { LoginView } from './views/login.js';
import { SignedInView } from './views/signed-in.js';

async function loadState() {
  const state = await api('state');
  setCsrf(state.csrf);
  applyTheme(state.theme, state.darkBackground);
  // The sign-in page offers it next time, also after an update from before accounts.
  if (state.account) rememberUsername(state.account.username);
  await loadLanguage(state.language);
  return state;
}

// index.php?read=<book>: the reader, a page of its own (see Shell.php).
const readerBook = document.documentElement.dataset.page === 'reader' ? new URLSearchParams(location.search).get('read') : null;
let ReaderView = null;

function App({ initial }) {
  const [state, setState] = useState(initial);
  // Bumped after a language change so every view picks up the new text.
  const [, setLanguageVersion] = useState(0);

  async function refresh() {
    setState(await loadState());
  }

  async function changeLanguage(code) {
    await loadLanguage(code);
    setLanguageVersion((value) => value + 1);
  }

  if (!state.installed) {
    return html`<${InstallView} state=${state} onInstalled=${refresh} onLanguage=${changeLanguage} />`;
  }
  if (!state.authenticated) {
    return html`<${LoginView} state=${state} onSignedIn=${refresh} />`;
  }
  if (readerBook && ReaderView) {
    return html`<${ReaderView} id=${readerBook} />`;
  }
  return html`<${SignedInView} state=${state} onSignedOut=${refresh} onLanguage=${changeLanguage} />`;
}

function BootError({ error }) {
  return html`
    <main class="center-page">
      <section class="card narrow">
        <h1 class="wordmark">Foliore</h1>
        <p>${t('boot.error')}</p>
        <p class="muted small">${error.message}</p>
        <button class="button" onClick=${() => location.reload()}>${t('action.retry')}</button>
      </section>
    </main>`;
}

async function boot() {
  const root = document.getElementById('app');
  const show = (vnode) => {
    // Preact would keep the placeholder from the HTML next to the app.
    root.textContent = '';
    render(vnode, root);
  };
  try {
    if (readerBook) ({ ReaderView } = await import('./views/reader.js'));
    const state = await loadState();
    show(html`<${App} initial=${state} />`);
  } catch (error) {
    await loadLanguage(navigator.language).catch(() => {});
    show(html`<${BootError} error=${error} />`);
  }
}

boot();

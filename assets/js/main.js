import { html, render, useState, useEffect, applyTheme } from './lib.js';
import { api, setCsrf } from './api.js';
import { loadLanguage, t } from './i18n.js';
import { rememberUsername } from './views/common.js';
import { followAccount, keptFor, sendPending } from './offline.js';
import { forgetBooks, startEarly } from './books.js';
import { checkKeptSoon } from './offline-dictionaries.js';
import { registerServiceWorker } from './pwa.js';
import { installTooltips } from './tooltips.js';
import { installAppBack } from './app-back.js';
import { installOverscroll } from './overscroll.js';

installTooltips();
installAppBack();
installOverscroll();

// An image that does not load (a cover deleted while a page still shows it, in a conversation say) leaves its frame
// empty rather than showing the browser's broken-image mark; one that loads later shows again.
document.addEventListener('error', (event) => {
  if (event.target instanceof HTMLImageElement) event.target.dataset.broken = '';
}, true);
document.addEventListener('load', (event) => {
  if (event.target instanceof HTMLImageElement && 'broken' in event.target.dataset) delete event.target.dataset.broken;
}, true);

// The account signed in here; places it read offline go to the server when the connection is back.
let account = null;
window.addEventListener('online', () => { sendPending(account); });

// index.php?read=<book>: the reader, a page of its own (see Shell.php).
const readerBook = document.documentElement.dataset.page === 'reader' ? new URLSearchParams(location.search).get('read') : null;
const views = { install: null, login: null, signedIn: null, reader: null };

function loadView(name) {
  if (views[name]) return Promise.resolve(views[name]);
  const loaders = {
    install: () => import('./views/install.js').then((m) => { views.install = m.InstallView; return views.install; }),
    login: () => import('./views/login.js').then((m) => { views.login = m.LoginView; return views.login; }),
    signedIn: () => import('./views/signed-in.js').then((m) => { views.signedIn = m.SignedInView; return views.signedIn; }),
    reader: () => import('./views/reader.js').then((m) => { views.reader = m.ReaderView; return views.reader; }),
  };
  return loaders[name]();
}

function viewNameFor(state) {
  if (!state.installed) return 'install';
  if (!state.authenticated) return 'login';
  if (readerBook) return 'reader';
  return 'signedIn';
}

async function loadState(earlyLang = null) {
  const state = await api('state');
  setCsrf(state.csrf);
  applyTheme(state.theme, state.darkBackground);
  // The sign-in page offers it next time, also after an update from before accounts.
  if (state.account) rememberUsername(state.account.username);
  // What this browser kept offline belongs to the account signed in, and goes with it.
  await followAccount(state);
  account = state.authenticated && state.account ? state.account.id : null;
  // What started loading with the page belonged to whoever was signed in before.
  if (!account) forgetBooks();
  sendPending(account, state);
  // The dictionaries kept here for offline use follow the server's, now and then.
  if (account) checkKeptSoon();
  const needView = loadView(viewNameFor(state));
  const needLang = earlyLang && earlyLang.code === state.language ? earlyLang.promise : loadLanguage(state.language);
  await Promise.all([needView, needLang]);
  return state;
}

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

  const name = viewNameFor(state);
  const View = views[name];
  useEffect(() => {
    if (!View) loadView(name).then(() => setLanguageVersion((v) => v + 1));
  }, [name, View]);

  if (!View) {
    return html`<div class="boot"><span class="wordmark">Foliore</span></div>`;
  }
  if (name === 'install') {
    return html`<${View} state=${state} onInstalled=${refresh} onLanguage=${changeLanguage} />`;
  }
  if (name === 'login') {
    return html`<${View} state=${state} onSignedIn=${refresh} />`;
  }
  if (name === 'reader') {
    return html`<${View} id=${readerBook} account=${state.account} />`;
  }
  return html`<${View} state=${state} onSignedOut=${refresh} onLanguage=${changeLanguage} />`;
}

function BootError({ error }) {
  return html`
    <main class="center-page">
      <section class="card narrow">
        <h1 class="wordmark">Foliore</h1>
        <p>${navigator.onLine === false ? t('offline.boot') : t('boot.error')}</p>
        <p class="muted small">${error.message}</p>
        <button class="button" onClick=${() => location.reload()}>${t('action.retry')}</button>
      </section>
    </main>`;
}

async function boot() {
  registerServiceWorker(() => Boolean(account));
  const root = document.getElementById('app');
  const show = (vnode) => {
    // Preact would keep the placeholder from the HTML next to the app.
    root.textContent = '';
    render(vnode, root);
  };
  try {
    // Start loading the server-resolved language and the likely view in parallel with api('state').
    const initialLang = document.documentElement.lang || 'en';
    const earlyLang = { code: initialLang, promise: loadLanguage(initialLang).catch(() => {}) };
    if (keptFor()) {
      startEarly(readerBook);
      loadView(readerBook ? 'reader' : 'signedIn').catch(() => {});
    } else if (readerBook) {
      loadView('reader').catch(() => {});
    }
    const state = await loadState(earlyLang);
    show(html`<${App} initial=${state} />`);
  } catch (error) {
    await loadLanguage(navigator.language).catch(() => {});
    show(html`<${BootError} error=${error} />`);
  }
}

boot();

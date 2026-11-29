import { html, useEffect, useState } from '../lib.js';
import { DATA_PROBE_TEXT, isPubliclyReadable } from '../api.js';
import { t } from '../i18n.js';
import { Notice, Wordmark } from './common.js';
import { LibraryView } from './library.js';
import { SettingsView } from './settings.js';

const PAGES = ['library', 'settings'];

function pageFromHash() {
  const page = location.hash.replace(/^#\/?/, '');
  return PAGES.includes(page) ? page : 'library';
}

export function SignedInView({ state, onSignedOut, onLanguage }) {
  const [page, setPage] = useState(pageFromHash());
  const [dataExposed, setDataExposed] = useState(false);

  useEffect(() => {
    const update = () => setPage(pageFromHash());
    window.addEventListener('hashchange', update);
    return () => window.removeEventListener('hashchange', update);
  }, []);

  useEffect(() => {
    // Re-checked on every visit: a server move or a new web server can expose the data folder.
    if (state.dataProbeUrl) {
      isPubliclyReadable(state.dataProbeUrl, DATA_PROBE_TEXT).then(setDataExposed);
    }
  }, [state.dataProbeUrl]);

  useEffect(() => {
    document.title = `${t(`nav.${page}`)} · Foliore`;
  }, [page]);

  const nav = html`
    <nav class="main-nav" aria-label=${t('nav.label')}>
      ${PAGES.map((name) => html`
        <a href=${`#/${name}`} class=${page === name ? 'active' : ''} aria-current=${page === name ? 'page' : undefined}>
          <span class=${`icon icon-${name}`} aria-hidden="true"></span>
          <span>${t(`nav.${name}`)}</span>
        </a>`)}
    </nav>`;

  return html`
    <div class="layout">
      <header class="topbar">
        <a href="#/library" class="home"><${Wordmark} tag="span" /></a>
        ${nav}
      </header>
      <main class="content">
        ${dataExposed && html`
          <${Notice} tone="danger" title=${t('security.dataExposedTitle')}>${t('security.dataExposed')}<//>`}
        ${!state.https && !state.localNetwork && html`
          <${Notice} tone="warning" title=${t('security.httpTitle')}>${t('security.httpPublic')}<//>`}
        ${page === 'library' && html`<${LibraryView} />`}
        ${page === 'settings' && html`<${SettingsView} onSignedOut=${onSignedOut} onLanguage=${onLanguage} />`}
      </main>
    </div>`;
}

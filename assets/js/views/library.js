import { html } from '../lib.js';
import { t } from '../i18n.js';

/** The library. In this first version it is always empty: importing comes next. */
export function LibraryView() {
  return html`
    <section class="page">
      <h1 class="page-title">${t('nav.library')}</h1>
      <div class="empty card">
        <div class="empty-art" aria-hidden="true">
          <span></span><span></span><span></span>
        </div>
        <h2>${t('library.emptyTitle')}</h2>
        <p>${t('library.emptyBody')}</p>
        <p class="muted small">${t('library.comingSoon')}</p>
      </div>
    </section>`;
}

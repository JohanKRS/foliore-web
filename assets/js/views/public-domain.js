import { html } from '../lib.js';
import { language, t } from '../i18n.js';
import { ExternalLink } from './common.js';

/**
 * Where to find free EPUBs, as in the app: Project Gutenberg in the page's
 * language, plus a source of public domain books for that language where the
 * app has one. The names are the sites' own and are not translated.
 */
export function publicDomainLinks(code = language()) {
  const lang = code.split('-')[0];
  const links = [{
    label: 'Project Gutenberg',
    url: lang === 'en' || !['pt', 'es', 'fr', 'de', 'it', 'ja', 'zh'].includes(lang)
      ? 'https://www.gutenberg.org/'
      : `https://www.gutenberg.org/browse/languages/${lang}`,
  }];
  if (lang === 'en') links.push({ label: 'Wikisource · EPUB', url: 'https://en.wikisource.org/wiki/Category:Ready_for_export' });
  if (lang === 'fr') {
    links.push({ label: 'Ebooks libres et gratuits', url: 'https://www.ebooksgratuits.com/' });
    links.push({ label: 'Wikisource · EPUB', url: 'https://fr.wikisource.org/wiki/Cat%C3%A9gorie:Bon_pour_export' });
  }
  if (lang === 'es') links.push({ label: 'Elejandría', url: 'https://www.elejandria.com/' });
  if (lang === 'it') links.push({ label: 'Liber Liber', url: 'https://liberliber.it/' });
  return links;
}

/** The links with a short title: an invitation in the empty library, a reminder at the end of Settings. */
export function PublicDomainLinks({ empty = false }) {
  return html`
    <section class=${`public-domain ${empty ? 'start' : ''}`}>
      <h2 class="public-domain-title">${t(empty ? 'publicDomain.startTitle' : 'publicDomain.title')}</h2>
      <p class="public-domain-hint">${t(empty ? 'publicDomain.startHint' : 'publicDomain.hint')}</p>
      <ul class="public-domain-links">
        ${publicDomainLinks().map((link) => html`
          <li key=${link.url}><${ExternalLink} href=${link.url}>${link.label}<//></li>`)}
      </ul>
    </section>`;
}

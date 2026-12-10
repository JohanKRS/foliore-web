import { html, useEffect, useState } from '../lib.js';
import { language, t } from '../i18n.js';
import { Dialog, ExternalLink } from './common.js';

/** Public repository with Foliore Web's source code, as the GPL-3.0 requires. */
export const SOURCE_URL = 'https://github.com/JohanKRS/foliore-web';

const GPL = { title: 'GNU General Public License v3', path: 'LICENSE' };
// The Apache License 2.0 text, the file htm ships with.
const APACHE = { title: 'Apache License 2.0', path: 'assets/vendor/htm/LICENSE' };

/** What this version includes, with the licence texts that travel with it. */
const COMPONENTS = [
  {
    id: 'preact', name: 'Preact', license: 'MIT License', url: 'https://preactjs.com/',
    notices: [{ title: 'MIT License', path: 'assets/vendor/preact/LICENSE' }],
  },
  { id: 'htm', name: 'htm', license: 'Apache License 2.0', url: 'https://github.com/developit/htm', notices: [APACHE] },
  {
    id: 'libmobi', name: 'libmobi', license: 'LGPL-3.0-or-later', url: 'https://github.com/bfabiszewski/libmobi',
    credit: 'Copyright (c) 2014-2022 Bartek Fabiszewski',
    notices: [
      { title: 'GNU Lesser General Public License v3', path: 'assets/vendor/libmobi/LICENSE' },
      GPL,
      { titleKey: 'about.sourceNotice', path: 'third-party/libmobi/INTEGRATION.txt' },
    ],
  },
  {
    id: 'miniz', name: 'miniz', license: 'Unlicense (public domain)', url: 'https://github.com/richgel999/miniz',
    credit: 'Rich Geldreich',
    notices: [{ title: 'Unlicense', path: 'assets/vendor/libmobi/miniz.txt' }],
  },
];

const FONT = {
  id: 'cormorant', name: 'Cormorant Garamond', license: 'SIL Open Font License 1.1', url: 'https://github.com/CatharsisFonts/Cormorant',
  notices: [{ title: 'SIL Open Font License 1.1', path: 'assets/fonts/OFL.txt' }],
};
const ICONS = {
  id: 'material-icons', name: 'Material Icons', license: 'Apache License 2.0', url: 'https://github.com/google/material-design-icons',
  notices: [APACHE],
};

const SECTIONS = ['metadata', 'libraries', 'design', 'integrations'];

/** The last part of Settings: this installation, the licence, then the credits, terms and privacy. Help goes through the repository's issues. */
export function AboutSection({ settings }) {
  const [open, setOpen] = useState(null);
  const close = () => setOpen(null);
  return html`
    <section class="settings-section about" id="about">
      <h2 class="section-title">${t('settings.about')}</h2>
      <dl>
        <dt>${t('settings.version')}</dt><dd>Foliore Web ${settings.version}</dd>
        <dt>${t('settings.server')}</dt><dd>PHP ${settings.phpVersion}</dd>
        <dt>${t('settings.dataFolder')}</dt>
        <dd>${settings.dataInsideWebFolder ? t('settings.dataInside') : t('settings.dataOutside')}</dd>
      </dl>
      <p>${t('settings.license')}</p>
      <p class="links">
        <${ExternalLink} href=${SOURCE_URL}>${t('settings.sourceCode')}<//>
        <button type="button" class="link-button" onClick=${() => setOpen({ notice: GPL })}>${t('settings.licenseText')}</button>
      </p>
      <p class="about-thanks">${t('about.thanks')}</p>
      <ul class="about-rows">
        ${SECTIONS.map((section) => html`
          <li key=${section}>
            <${AboutRow} title=${t(`about.${section}`)} subtitle=${t(`about.${section}Summary`)} onClick=${() => setOpen({ section })} />
          </li>`)}
      </ul>
      <p class="links about-legal">
        <button type="button" class="link-button" onClick=${() => setOpen({ legal: 'terms' })}>${t('about.terms')}</button>
        <button type="button" class="link-button" onClick=${() => setOpen({ legal: 'privacy' })}>${t('about.privacy')}</button>
      </p>
      ${open && open.section && html`<${AboutDialog} section=${open.section} onClose=${close} />`}
      ${open && open.notice && html`<${NoticeDialog} notice=${open.notice} onClose=${close} />`}
      ${open && open.legal && html`<${LegalDialog} kind=${open.legal} onClose=${close} />`}
    </section>`;
}

function AboutRow({ title, subtitle, onClick }) {
  return html`
    <button type="button" class="about-row" onClick=${onClick}>
      <span class="about-row-text">
        <span class="about-row-title">${title}</span>
        <span class="about-row-subtitle">${subtitle}</span>
      </span>
      <span class="icon icon-chevron-right" aria-hidden="true"></span>
    </button>`;
}

function noticeTitle(notice) {
  return notice.titleKey ? t(notice.titleKey) : notice.title;
}

/** One part of the credits; a component opens its licences, and each licence its full text. */
function AboutDialog({ section, onClose }) {
  const [component, setComponent] = useState(null);
  const [notice, setNotice] = useState(null);
  const back = () => (notice ? setNotice(null) : setComponent(null));
  const title = notice ? noticeTitle(notice) : component ? component.name : t(`about.${section}`);
  return html`
    <${Dialog} title=${title} onClose=${onClose} className="wide about-dialog">
      ${notice
        ? html`<${NoticeText} path=${notice.path} />`
        : component
          ? html`<${ComponentDetails} component=${component} onNotice=${setNotice} />`
          : html`<${SectionBody} section=${section} onComponent=${setComponent} />`}
      ${(notice || component) && html`
        <div class="actions end">
          <button type="button" class="button" onClick=${back}>${t('action.back')}</button>
        </div>`}
    <//>`;
}

function SectionBody({ section, onComponent }) {
  const row = (component, subtitle = component.license) => html`
    <li key=${component.id}><${AboutRow} title=${component.name} subtitle=${subtitle} onClick=${() => onComponent(component)} /></li>`;
  if (section === 'metadata') {
    return html`
      <${Service} name="Open Library" text=${t('about.openLibrary')} url="https://openlibrary.org" terms="https://openlibrary.org/developers/licensing" />
      <${Service} name="Internet Archive" text=${t('about.internetArchive')} url="https://archive.org" terms="https://archive.org/about/terms" />
      <${Service} name="Bibliothèque nationale de France (BnF)" text=${t('about.bnf')} url="https://catalogue.bnf.fr"
        terms="https://www.bnf.fr/fr/conditions-de-reutilisations-des-donnees-de-la-bnf" />
      <${Service} name=${t('about.wiktionaryName')} text=${t('about.wiktionary')} url="https://github.com/xxyzz/wiktionary_stardict"
        terms="https://creativecommons.org/licenses/by-sa/4.0/" />
      <p class="small muted">${t('about.contentRights')}</p>`;
  }
  if (section === 'libraries') {
    return html`
      <p>${t('about.licensesIntro')}</p>
      <ul class="about-rows">${COMPONENTS.map((component) => row(component))}</ul>`;
  }
  if (section === 'design') {
    return html`
      <p>${t('about.fontCredit')}</p>
      <ul class="about-rows">${row(FONT)}</ul>
      <p>${t('about.iconsCredit')}</p>
      <ul class="about-rows">${row(ICONS)}</ul>`;
  }
  return html`
    <${Service} name="OpenAI" text=${t('about.openai')} url="https://openai.com" terms="https://openai.com/policies/services-agreement/" />
    <${Service} name="Anthropic" text=${t('about.anthropic')} url="https://www.anthropic.com" terms="https://www.anthropic.com/legal/commercial-terms" />
    <${Service} name="Google Gemini" text=${t('about.gemini')} url="https://aistudio.google.com" terms="https://aistudio.google.com/docs/terms" />
    <${Service} name="Kindle" text=${t('about.kindle')} url="https://www.amazon.com/sendtokindle" terms="https://www.amazon.com/sendtokindleterms" />
    <p class="small muted">${t('about.independent')}</p>`;
}

function Service({ name, text, url, terms }) {
  return html`
    <div class="about-service">
      <h3>${name}</h3>
      <p>${text}</p>
      <p class="links">
        <${ExternalLink} href=${url}>${t('about.website')}<//>
        <${ExternalLink} href=${terms}>${t('about.terms')}<//>
      </p>
    </div>`;
}

function ComponentDetails({ component, onNotice }) {
  return html`
    <p>${component.license}</p>
    ${component.credit && html`<p class="small muted">${component.credit}</p>`}
    <p class="links"><${ExternalLink} href=${component.url}>${t('about.website')}<//></p>
    <ul class="about-rows">
      ${component.notices.map((notice) => html`
        <li key=${notice.path}>
          <${AboutRow} title=${noticeTitle(notice)} subtitle=${t('about.readNotice')} onClick=${() => onNotice(notice)} />
        </li>`)}
    </ul>`;
}

/** A text file that comes with Foliore Web, read from this server. */
function useText(path) {
  const [state, setState] = useState(null);
  useEffect(() => {
    let current = true;
    setState(null);
    fetch(new URL(path, document.baseURI), { credentials: 'same-origin', cache: 'no-cache' })
      .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
      .then((text) => current && setState({ text }), () => current && setState({ failed: true }));
    return () => { current = false; };
  }, [path]);
  return state;
}

function NoticeText({ path }) {
  const state = useText(path);
  if (!state) return html`<p class="muted">${t('status.loading')}</p>`;
  if (state.failed) return html`<p>${t('about.loadError')}</p>`;
  return html`<pre class="license-text" tabindex="0">${state.text}</pre>`;
}

function NoticeDialog({ notice, onClose }) {
  return html`
    <${Dialog} title=${noticeTitle(notice)} onClose=${onClose} className="wide about-dialog">
      <${NoticeText} path=${notice.path} />
    <//>`;
}

/**
 * Headed paragraphs, as in the app: blocks separated by a blank line, where a
 * block of more than one line starts with its heading.
 */
function LegalText({ text }) {
  return html`
    <div class="legal-text">
      ${text.trim().split(/\n{2,}/).map((block, index) => {
        const [first, ...rest] = block.split('\n');
        return rest.length
          ? html`<section key=${index}><h3>${first}</h3><p>${rest.join(' ')}</p></section>`
          : html`<p key=${index}>${first}</p>`;
      })}
    </div>`;
}

/** The privacy notice comes in Portuguese and in English, like the app's single policy file. */
export function privacyPath(code = language()) {
  return code.startsWith('pt') ? 'assets/legal/privacy-pt-BR.txt' : 'assets/legal/privacy-en.txt';
}

function PrivacyText() {
  const state = useText(privacyPath());
  if (!state) return html`<p class="muted">${t('status.loading')}</p>`;
  if (state.failed) return html`<p>${t('about.loadError')}</p>`;
  return html`<${LegalText} text=${state.text} />`;
}

function LegalDialog({ kind, onClose }) {
  return html`
    <${Dialog} title=${t(kind === 'terms' ? 'about.terms' : 'about.privacy')} onClose=${onClose} className="wide about-dialog">
      ${kind === 'terms'
        ? html`<${LegalText} text=${t('about.termsBody', { source: SOURCE_URL })} />`
        : html`<${PrivacyText} />`}
    <//>`;
}

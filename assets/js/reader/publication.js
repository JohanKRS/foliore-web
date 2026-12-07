// An open EPUB for the reader, after EpubPublication.kt in the app: the
// spine, the table of contents, and each chapter made ready for the reading
// frame. A chapter keeps the book's text, styles, images and fonts, but loses
// its scripts, forms and anything that could reach outside the book; its
// files become blob: addresses, since the frame has no other way to them.

import { bookFraction, placeAt, sectionWeights } from './progress-model.js';
import { ZipArchive } from './zip.js';

const XML_BYTES = 16 * 1024 * 1024;
const MAX_SECTIONS = 10_000;
/** Links inside the book point here, so the reader can tell them from links out of it. */
export const BOOK_ORIGIN = 'https://book.foliore.invalid';
// The chapter stays hidden until runtime.js marks it ready; the same as BOOT_STYLE in the app's EpubPublication.kt.
const BOOT_STYLE = 'html:not(.foliore-ready),html:not(.foliore-ready) body{background:transparent!important}'
  + 'html:not(.foliore-ready) body{opacity:0!important}';
const HTML_TYPES = new Set(['application/xhtml+xml', 'text/html']);
const FONT_TYPES = new Set(['font/ttf', 'font/otf', 'font/woff', 'font/woff2', 'application/vnd.ms-opentype', 'application/font-sfnt', 'application/font-woff']);
const RESOURCE_TYPES = new Set(['text/css', 'image/jpeg', 'image/png', 'image/gif', 'image/svg+xml', 'image/webp', ...FONT_TYPES]);
const EXTENSION_TYPES = {
  css: 'text/css', jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', gif: 'image/gif', svg: 'image/svg+xml', webp: 'image/webp',
  woff: 'font/woff', woff2: 'font/woff2', ttf: 'font/ttf', otf: 'font/otf',
};

export function safePath(path) {
  return Boolean(path) && !path.startsWith('/') && !path.includes('\\') && !path.includes('\0')
    && path.split('/').every((part) => part !== '..' && part !== '.');
}

/** EpubPublication.resolve: a book path and fragment for a relative address, or null for anything outside the book. */
export function resolve(base, href) {
  const raw = String(href ?? '').trim().replace(/ /g, '%20');
  if (/^[a-z][a-z0-9+.-]*:/i.test(raw) || raw.startsWith('//')) return null;
  let url;
  try {
    url = new URL(raw, `${BOOK_ORIGIN}/${base.split('/').map(encodeURIComponent).join('/')}`);
  } catch {
    return null;
  }
  if (url.origin !== BOOK_ORIGIN) return null;
  let path;
  let fragment = null;
  try {
    path = decodeURIComponent(url.pathname.slice(1));
    if (url.hash.length > 1) fragment = decodeURIComponent(url.hash.slice(1));
  } catch {
    return null;
  }
  return safePath(path) ? [path, fragment] : null;
}

/** A link's address in a chapter: inside the book, under BOOK_ORIGIN. */
export function bookLink(path, fragment) {
  return `${BOOK_ORIGIN}/${path.split('/').map(encodeURIComponent).join('/')}${fragment ? `#${encodeURIComponent(fragment)}` : ''}`;
}

/** The path and fragment of a link made by bookLink, or null for a link out of the book. */
export function parseBookLink(href) {
  try {
    const url = new URL(href);
    if (url.origin !== BOOK_ORIGIN) return null;
    return [decodeURIComponent(url.pathname.slice(1)), url.hash.length > 1 ? decodeURIComponent(url.hash.slice(1)) : null];
  } catch {
    return null;
  }
}

const localName = (element) => element.localName.split(':').pop().toLowerCase();
function local(root, name) {
  const all = root.getElementsByTagName('*');
  const result = [];
  for (let i = 0; i < all.length; i += 1) {
    if (localName(all[i]) === name) result.push(all[i]);
  }
  return result;
}
const words = (value) => String(value || '').split(/\s+/).filter(Boolean);
const collapse = (text) => String(text || '').replace(/\s+/g, ' ').trim();

function parseXml(text) {
  const xml = new DOMParser().parseFromString(text, 'application/xml');
  if (!xml.getElementsByTagName('parsererror').length) return xml;
  // Like the app's lenient parser: a broken file is still read as well as it can be.
  return new DOMParser().parseFromString(text, 'text/html');
}

export class Publication {
  constructor(zip) {
    this.zip = zip;
    this.sections = [];
    this.sectionByHref = new Map();
    this.toc = [];
    this.rtl = false;
    this.mediaTypes = new Map();
    this.encrypted = new Set();
    this.fontKeys = new Map();
    this.coverImages = new Set();
    this.coverSections = new Set();
    this.urls = new Map();
    this.chapters = new Map();
    this.fragments = new Map();
    this.textCache = new Map();
    this.weights = sectionWeights([]);
  }

  sectionIndex(href) {
    return typeof href === 'string' && this.sectionByHref.has(href) ? this.sectionByHref.get(href) : -1;
  }

  static async open(buffer) {
    const publication = new Publication(ZipArchive.open(buffer));
    await publication.initialize();
    return publication;
  }

  async xml(path) {
    const text = await this.zip.text(path, XML_BYTES);
    if (text === null) throw new Error(`Missing ${path}`);
    return parseXml(text);
  }

  async initialize() {
    const container = await this.xml('META-INF/container.xml');
    const opf = local(container, 'rootfile')[0]?.getAttribute('full-path');
    if (!opf || !safePath(opf)) throw new Error('Missing package');
    const pkg = await this.xml(opf);
    const manifest = local(pkg, 'manifest')[0];
    if (!manifest) throw new Error('Missing manifest');
    const items = new Map();
    for (const item of local(manifest, 'item')) {
      const resolved = resolve(opf, item.getAttribute('href'));
      if (resolved) items.set(item.getAttribute('id') || '', { item, path: resolved[0] });
    }
    for (const { item, path } of items.values()) this.mediaTypes.set(path, item.getAttribute('media-type') || '');
    const legacyCover = local(pkg, 'meta').find((meta) => meta.getAttribute('name') === 'cover')?.getAttribute('content');
    for (const [id, { item, path }] of items) {
      if (id === legacyCover || words(item.getAttribute('properties')).includes('cover-image')) this.coverImages.add(path);
    }
    for (const reference of local(pkg, 'reference')) {
      if (reference.getAttribute('type') !== 'cover') continue;
      const resolved = resolve(opf, reference.getAttribute('href'));
      if (resolved) this.coverSections.add(resolved[0]);
    }
    await this.readFontObfuscation(pkg);
    const spine = local(pkg, 'spine')[0];
    if (!spine) throw new Error('Missing spine');
    this.rtl = spine.getAttribute('page-progression-direction') === 'rtl';
    const fixed = local(pkg, 'meta').some((meta) => meta.getAttribute('property') === 'rendition:layout' && meta.textContent.trim() === 'pre-paginated');
    this.sections = local(spine, 'itemref')
      .filter((ref) => ref.getAttribute('linear') !== 'no')
      .map((ref) => {
        const entry = items.get(ref.getAttribute('idref') || '');
        if (!entry || !['application/xhtml+xml', 'text/html', 'image/svg+xml'].includes(entry.item.getAttribute('media-type'))) return null;
        const properties = ref.getAttribute('properties') || '';
        const layout = properties.includes('rendition:layout-reflowable') ? false
          : properties.includes('rendition:layout-pre-paginated') ? true : fixed;
        return { href: entry.path, title: '', fixed: layout };
      })
      .filter(Boolean);
    if (!this.sections.length || this.sections.length > MAX_SECTIONS) throw new Error('No readable sections');

    let toc = [];
    const navEntry = [...items.values()].find(({ item }) => words(item.getAttribute('properties')).includes('nav'));
    if (navEntry) {
      try {
        const nav = await this.xml(navEntry.path);
        for (const link of local(nav, 'a')) {
          if (!words(link.getAttribute('epub:type')).includes('cover')) continue;
          const resolved = resolve(navEntry.path, link.getAttribute('href'));
          if (resolved) this.coverSections.add(resolved[0]);
        }
        const tocNav = local(nav, 'nav').find((element) => words(element.getAttribute('epub:type')).includes('toc')
          || element.getAttribute('role') === 'doc-toc');
        if (tocNav) {
          toc = local(tocNav, 'a').map((link) => {
            const resolved = resolve(navEntry.path, link.getAttribute('href'));
            if (!resolved) return null;
            let depth = -1;
            for (let node = link.parentElement; node; node = node.parentElement) if (localName(node) === 'ol') depth += 1;
            return { title: collapse(link.textContent).slice(0, 240), href: resolved[0], fragment: resolved[1], depth: Math.max(0, Math.min(6, depth)) };
          }).filter(Boolean);
        }
      } catch {
        toc = [];
      }
    }
    if (!toc.length) {
      const ncx = items.get(spine.getAttribute('toc') || '')
        || [...items.values()].find(({ item }) => item.getAttribute('media-type') === 'application/x-dtbncx+xml');
      if (ncx) {
        try {
          const doc = await this.xml(ncx.path);
          toc = local(doc, 'navpoint').map((point) => {
            const content = [...point.children].find((child) => localName(child) === 'content');
            const resolved = content && resolve(ncx.path, content.getAttribute('src'));
            if (!resolved) return null;
            let depth = 0;
            for (let node = point.parentElement; node; node = node.parentElement) if (localName(node) === 'navpoint') depth += 1;
            const label = local(point, 'navlabel')[0];
            return { title: collapse(label?.textContent).slice(0, 240), href: resolved[0], fragment: resolved[1], depth: Math.min(6, depth) };
          }).filter(Boolean);
        } catch {
          toc = [];
        }
      }
    }
    const sectionPaths = new Set(this.sections.map((section) => section.href));
    this.toc = toc.filter((entry) => sectionPaths.has(entry.href)).slice(0, 5000);
    const tocTitles = new Map();
    for (const entry of this.toc) {
      if (entry.title.trim() && !tocTitles.has(entry.href)) tocTitles.set(entry.href, entry.title);
    }
    this.sectionByHref = new Map();
    this.sections = this.sections.map((section, index) => {
      if (!this.sectionByHref.has(section.href)) this.sectionByHref.set(section.href, index);
      return { ...section, title: tocTitles.get(section.href) || String(index + 1) };
    });
    if (!this.toc.length) this.toc = this.sections.map((section) => ({ title: section.title, href: section.href, fragment: null, depth: 0 }));
    this.weights = sectionWeights(this.sections.map((section) => this.zip.size(section.href)));
  }

  /**
   * How far through the book (0 to 1) a place progression into a section is,
   * each section weighing as much as its file (progress-model.js); null for a
   * section not in the book.
   */
  fraction(section, progression) {
    return bookFraction(this.weights, section, progression);
  }

  /** The section and how far into it a fraction of the book falls on, the reverse of fraction(). */
  placeAt(fraction) {
    return placeAt(this.weights, fraction);
  }

  /** EPUB 3.3 §4.4: fonts obfuscated with the IDPF algorithm are restored in memory only. */
  async readFontObfuscation(pkg) {
    if (!this.zip.has('META-INF/encryption.xml')) return;
    const identifierId = local(pkg, 'package')[0]?.getAttribute('unique-identifier');
    const identifier = local(pkg, 'identifier').find((element) => element.getAttribute('id') === identifierId)?.textContent
      ?.replace(/[ \t\r\n]/g, '');
    const encryption = await this.xml('META-INF/encryption.xml');
    for (const data of local(encryption, 'encrypteddata')) {
      const uri = local(data, 'cipherreference')[0]?.getAttribute('URI');
      const resolved = uri && resolve('container', uri);
      if (!resolved) continue;
      const path = resolved[0];
      this.encrypted.add(path);
      const algorithm = local(data, 'encryptionmethod')[0]?.getAttribute('Algorithm');
      if (algorithm === 'http://www.idpf.org/2008/embedding' && identifier && FONT_TYPES.has(this.mediaTypes.get(path)) && crypto.subtle) {
        this.fontKeys.set(path, new Uint8Array(await crypto.subtle.digest('SHA-1', new TextEncoder().encode(identifier))));
      }
    }
  }

  mimeType(path) {
    const declared = this.mediaTypes.get(path);
    if (declared) return declared;
    return EXTENSION_TYPES[path.split('.').pop().toLowerCase()] || 'application/octet-stream';
  }

  /** A blob: address for one of the book's images, styles or fonts, or null for anything else. */
  async resourceUrl(path, depth = 0) {
    if (!safePath(path)) return null;
    if (this.urls.has(path)) return this.urls.get(path);
    const pending = (async () => {
      if (this.encrypted.has(path) && !this.fontKeys.has(path)) return null;
      const type = this.mimeType(path);
      if (HTML_TYPES.has(type) || !RESOURCE_TYPES.has(type)) return null;
      if (type === 'text/css') {
        const css = await this.zip.text(path, XML_BYTES);
        if (css === null) return null;
        return URL.createObjectURL(new Blob([await this.rewriteCss(css, path, depth)], { type }));
      }
      const bytes = await this.zip.read(path);
      if (bytes === null) return null;
      const key = this.fontKeys.get(path);
      if (key) for (let i = 0; i < Math.min(1040, bytes.length); i += 1) bytes[i] ^= key[i % key.length];
      return URL.createObjectURL(new Blob([bytes], { type }));
    })().catch(() => null);
    this.urls.set(path, pending);
    return pending;
  }

  /** CSS with its url() and @import addresses turned into the book's blob: addresses. */
  async rewriteCss(css, base, depth = 0) {
    const found = new Map();
    const pattern = /url\(\s*(['"]?)([^'")]*)\1\s*\)|@import\s+(['"])([^'"]*)\3/gi;
    for (const match of css.matchAll(pattern)) {
      const href = match[2] ?? match[4];
      if (!found.has(href)) found.set(href, null);
    }
    const jobs = [];
    for (const href of found.keys()) {
      if (/^data:/i.test(href.trim())) {
        found.set(href, href);
        continue;
      }
      const resolved = resolve(base, href);
      if (resolved && depth < 4) {
        jobs.push(this.resourceUrl(resolved[0], depth + 1).then((target) => found.set(href, target)));
      }
    }
    if (jobs.length) await Promise.all(jobs);
    return css.replace(pattern, (whole, quote, urlHref, importQuote, importHref) => {
      const target = found.get(urlHref ?? importHref);
      if (importHref !== undefined) return target ? `@import url("${target}")` : '@import url("about:invalid")';
      return target ? `url("${target}")` : 'url("about:invalid")';
    });
  }

  /** EpubPublication.sanitize: the chapter's document, without anything that could run or leave the book. */
  sanitize(source, path) {
    const doc = new DOMParser().parseFromString(source, 'text/html');
    doc.querySelectorAll('script, iframe, frame, frameset, object, embed, form, input, button, textarea, audio, video, base, meta[http-equiv]')
      .forEach((element) => element.remove());
    for (const element of doc.querySelectorAll('*')) {
      for (const attribute of [...element.attributes]) {
        const name = attribute.name.toLowerCase();
        if (name.startsWith('on') || name === 'srcdoc' || name === 'autofocus') element.removeAttribute(attribute.name);
      }
      for (const name of ['href', 'src', 'xlink:href', 'action']) {
        if ((element.getAttribute(name) || '').trim().toLowerCase().startsWith('javascript:')) element.removeAttribute(name);
      }
      if (words(element.getAttribute('epub:type')).includes('cover') || words(element.getAttribute('role')).includes('doc-cover')) {
        element.setAttribute('data-foliore-cover', 'true');
      }
    }
    const section = this.sections[this.sectionIndex(path)];
    const fixed = section?.fixed === true;
    const original = fixed ? doc.querySelector('meta[name=viewport]')?.getAttribute('content') : null;
    doc.head.querySelectorAll('meta[name=viewport]').forEach((element) => element.remove());
    const viewport = doc.createElement('meta');
    viewport.setAttribute('name', 'viewport');
    viewport.setAttribute('content', original || 'width=device-width, initial-scale=1.0');
    doc.head.prepend(viewport);
    // Hidden, over the reader's own background, until runtime.js has laid it out and shown the right page;
    // otherwise the publisher's colours and the chapter's first page flash before the reader's.
    const boot = doc.createElement('style');
    boot.id = 'foliore-boot';
    boot.textContent = BOOT_STYLE;
    doc.head.append(boot);
    const style = doc.createElement('style');
    style.id = 'foliore-style';
    doc.head.append(style);
    if (this.coverSections.has(path)) doc.body.setAttribute('data-foliore-cover', 'true');
    for (const image of doc.querySelectorAll('img[src]')) {
      if (this.coverImages.has(resolve(path, image.getAttribute('src'))?.[0])) image.setAttribute('data-foliore-cover', 'true');
    }
    // Calibre's cover page draws the cover image in an svg.
    for (const image of doc.querySelectorAll('svg image')) {
      const href = image.getAttribute('href') || image.getAttribute('xlink:href');
      if (this.coverImages.has(resolve(path, href)?.[0])) image.closest('svg')?.setAttribute('data-foliore-cover', 'true');
    }
    // A page with nothing but one picture, the book's cover image or the book's first page, is the cover page.
    if (!fixed && !doc.body.hasAttribute('data-foliore-cover')) {
      const pictures = doc.body.querySelectorAll('img, svg');
      const text = (doc.body.textContent || '').replace(/\s+/g, '').length;
      if (pictures.length === 1 && text <= 120 && (pictures[0].hasAttribute('data-foliore-cover') || this.sections[0]?.href === path)) {
        doc.body.setAttribute('data-foliore-cover', 'true');
      }
    }
    // A cover is shown whole: its svg keeps the picture's proportions in whatever box the page gives it.
    for (const svg of doc.querySelectorAll('body[data-foliore-cover] svg, [data-foliore-cover] svg, svg[data-foliore-cover]')) {
      svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');
    }
    doc.body.setAttribute('data-foliore-fixed', String(fixed));
    // The chapter runtime.js names in its positions; the scroll joins its neighbours to it.
    doc.body.setAttribute('data-foliore-href', path);
    return doc;
  }

  /**
   * A blob: address for a chapter, ready for the reading frame: its files
   * are blob: addresses, its links point at BOOK_ORIGIN, and it runs the
   * reader's scripts last, like the app. scripts are their addresses, or
   * { src, text } with the text already read (see buildChapter).
   */
  async chapterUrl(index, scripts) {
    if (this.chapters.has(index)) return this.chapters.get(index);
    const pending = this.buildChapter(index, scripts);
    this.chapters.set(index, pending);
    pending.catch(() => this.chapters.delete(index));
    return pending;
  }

  /**
   * A chapter that joins the scroll of the one open in the frame (FolioreReader.attach in runtime.js), like
   * EpubPublication.fragment in the app: its body with the book's blob: and link addresses, its stylesheets,
   * and its body's language, direction, classes and cover mark. Null for a fixed-layout chapter.
   */
  async chapterFragment(index) {
    const section = this.sections[index];
    if (!section || section.fixed) return null;
    if (!this.fragments.has(index)) {
      const pending = this.prepare(index).then((doc) => {
        const html = doc.documentElement;
        const attribute = (name) => [doc.body, html].map((element) => element.getAttribute(name) || element.getAttribute(`xml:${name}`) || '').find(Boolean) || '';
        return {
          href: section.href,
          html: doc.body.innerHTML,
          styles: [...doc.head.querySelectorAll('link, style')].filter((element) => element.id !== 'foliore-boot' && element.id !== 'foliore-style').map((element) => element.outerHTML),
          lang: attribute('lang'),
          dir: doc.body.getAttribute('dir') || html.getAttribute('dir') || '',
          className: doc.body.className,
          cover: doc.body.hasAttribute('data-foliore-cover'),
        };
      });
      this.fragments.set(index, pending);
      pending.catch(() => this.fragments.delete(index));
    }
    return this.fragments.get(index);
  }

  /** The chapter's sanitized document with the book's blob: and link addresses, before the reader's scripts. */
  async prepare(index) {
    const path = this.sections[index].href;
    const source = await this.zip.text(path, XML_BYTES);
    if (source === null) throw new Error(`Missing ${path}`);
    const doc = this.sanitize(source, path);
    const url = async (href) => {
      const value = String(href || '').trim();
      if (/^data:image\//i.test(value)) return value;
      const resolved = resolve(path, value);
      return resolved ? this.resourceUrl(resolved[0]) : null;
    };
    const jobs = [];
    for (const image of doc.querySelectorAll('img')) {
      image.removeAttribute('srcset');
      image.removeAttribute('sizes');
      jobs.push(url(image.getAttribute('src')).then((target) => (target ? image.setAttribute('src', target) : image.removeAttribute('src'))));
    }
    for (const image of doc.querySelectorAll('image')) {
      for (const name of ['href', 'xlink:href']) {
        if (!image.hasAttribute(name)) continue;
        jobs.push(url(image.getAttribute(name)).then((target) => (target ? image.setAttribute(name, target) : image.removeAttribute(name))));
      }
    }
    doc.querySelectorAll('picture source, source, track').forEach((element) => element.remove());
    for (const link of doc.querySelectorAll('link')) {
      if (!words(link.getAttribute('rel')).map((word) => word.toLowerCase()).includes('stylesheet')) {
        link.remove();
        continue;
      }
      jobs.push(url(link.getAttribute('href')).then((target) => (target ? link.setAttribute('href', target) : link.remove())));
    }
    for (const style of doc.querySelectorAll('style:not(#foliore-style)')) {
      jobs.push(this.rewriteCss(style.textContent, path).then((css) => { style.textContent = css; }));
    }
    for (const element of doc.querySelectorAll('[style]')) {
      const css = element.getAttribute('style');
      if (/url\(/i.test(css)) jobs.push(this.rewriteCss(css, path).then((value) => element.setAttribute('style', value)));
    }
    for (const anchor of doc.querySelectorAll('a[href]')) {
      const href = anchor.getAttribute('href').trim();
      if (/^(https?:|mailto:)/i.test(href)) continue;
      const resolved = resolve(path, href);
      if (resolved) anchor.setAttribute('href', bookLink(resolved[0], resolved[1]));
      else anchor.removeAttribute('href');
    }
    await Promise.all(jobs);
    return doc;
  }

  /**
   * The chapter's document. The reader's scripts go in with their text and
   * the page's nonce when the text was read already: a blob: frame's own
   * requests do not reach the service worker, so without a connection they
   * would fail. The page's policy, which the frame inherits, allows that
   * nonce; the chapter's own allows nothing else.
   */
  async buildChapter(index, scripts) {
    const doc = await this.prepare(index);
    const nonce = document.querySelector('script[nonce]')?.nonce || '';
    const inline = nonce !== '' && scripts.every((script) => typeof script === 'object' && typeof script.text === 'string');
    const address = (script) => new URL(typeof script === 'string' ? script : script.src, location.href).href;
    const allowed = inline ? `'nonce-${nonce}'` : scripts.map((script) => address(script).split('?')[0]).join(' ');
    const policy = doc.createElement('meta');
    policy.setAttribute('http-equiv', 'Content-Security-Policy');
    policy.setAttribute('content', `default-src 'none'; img-src blob: data:; style-src blob: 'unsafe-inline'; font-src blob: data:; `
      + `script-src ${allowed}; connect-src 'none'; frame-src 'none'; `
      + `base-uri 'none'; form-action 'none'`);
    doc.head.prepend(policy);
    for (const item of scripts) {
      const script = doc.createElement('script');
      if (inline) {
        script.setAttribute('nonce', nonce);
        script.textContent = item.text;
      } else {
        script.src = address(item);
      }
      doc.body.append(script);
    }
    const html = `<!DOCTYPE html>\n${doc.documentElement.outerHTML}`;
    return URL.createObjectURL(new Blob([html], { type: 'text/html' }));
  }

  /** EpubPublication.text: the chapter's text as the reader counts it, for search. */
  async text(index) {
    if (this.textCache.has(index)) return this.textCache.get(index);
    const pending = (async () => {
      const path = this.sections[index].href;
      const source = await this.zip.text(path, XML_BYTES);
      if (source === null) return '';
      const doc = new DOMParser().parseFromString(source, 'text/html');
      doc.querySelectorAll('script, style, nav, noscript, iframe, frame, frameset, object, embed, form, input, button, textarea, audio, video, mark[data-foliore-hidden]')
        .forEach((element) => element.remove());
      return doc.body?.textContent || '';
    })();
    this.textCache.set(index, pending);
    pending.catch(() => this.textCache.delete(index));
    return pending;
  }

  /** EpubPublication.linkedText: the text a link points at outside the reading order, such as a note. */
  async linkedText(path, fragment) {
    if (!safePath(path) || !HTML_TYPES.has(this.mediaTypes.get(path))) return null;
    const source = await this.zip.text(path, XML_BYTES);
    if (source === null) return null;
    const doc = new DOMParser().parseFromString(source, 'text/html');
    doc.querySelectorAll('script, style, noscript, iframe, object').forEach((element) => element.remove());
    const target = (fragment && doc.getElementById(fragment)) || doc.body;
    return collapse(target.textContent).slice(0, 16000);
  }

  close() {
    for (const pending of [...this.urls.values(), ...this.chapters.values()]) {
      Promise.resolve(pending).then((url) => { if (url && url.startsWith('blob:')) URL.revokeObjectURL(url); }, () => {});
    }
    this.urls.clear();
    this.chapters.clear();
    this.fragments.clear();
    this.textCache.clear();
  }
}

// MOBI and AZW3 books become EPUB in this browser, the way the app converts
// them on the phone (KindleEpubConverter): the same libmobi, compiled to
// WebAssembly, extracts the files; the markup is tidied as in the app's
// KindleMarkupNormalizer; and the files are packed into an EPUB with fixed
// dates. Nothing leaves the browser until the EPUB is ready. The server checks
// the EPUB again and keeps the original file next to it.

const ENTRY_BYTES = 32 * 1024 * 1024;
const EXPANDED_BYTES = 512 * 1024 * 1024;
const EPUB_BYTES = 256 * 1024 * 1024;
const ENTRIES = 10000;
const NAV_NAME = 'foliore-navigation.xhtml';
const XHTML = 'http://www.w3.org/1999/xhtml';
const OPS = 'http://www.idpf.org/2007/ops';
const XML_DECLARATION = '<?xml version="1.0" encoding="UTF-8"?>\n';

export const KINDLE_FORMATS = ['mobi', 'azw3'];

/** epub, mobi or azw3 from the file's name, or null for anything else. */
export function ebookFormat(name) {
  const extension = /\.([a-z0-9]+)$/i.exec(name)?.[1]?.toLowerCase();
  return extension === 'epub' || KINDLE_FORMATS.includes(extension) ? extension : null;
}

/** reason is drm_protected, too_large (the file), conversion_too_large or conversion_failed: the app's ImportFailureReason. */
export class ConversionError extends Error {
  constructor(reason) {
    super(reason);
    this.name = 'ConversionError';
    this.reason = reason;
  }
}

// The codes of mobi_wasm.c (the app's mobi_conversion.h), mapped as KindleEpubConverter does.
const EXTRACT_FAILURES = { 2: 'drm_protected', 4: 'conversion_too_large' };

let compiled = null;

function wasmModule() {
  if (!compiled) {
    // The same stamp as this script, so an update brings the new file too.
    const url = new URL(`../vendor/libmobi/mobi.wasm${new URL(import.meta.url).search}`, import.meta.url);
    compiled = fetch(url, { credentials: 'same-origin' })
      .then((response) => {
        if (!response.ok) throw new Error(`mobi.wasm: ${response.status}`);
        return response.arrayBuffer();
      })
      .then((bytes) => WebAssembly.compile(bytes))
      .catch((error) => {
        compiled = null;
        throw error;
      });
  }
  return compiled;
}

/** The files libmobi extracts, by the names the app gives them. */
async function extract(bytes) {
  const module = await wasmModule();
  const files = new Map();
  let memory = null;
  let expanded = 0;
  let overflow = false;
  const decoder = new TextDecoder();
  const unsupported = () => 52; // ENOSYS: libmobi only reads from memory here.
  const instance = await WebAssembly.instantiate(module, {
    wasi_snapshot_preview1: {
      fd_close: unsupported,
      fd_fdstat_get: unsupported,
      fd_seek: unsupported,
      // libmobi's debug messages: counted as written and dropped.
      fd_write(fd, iovs, count, written) {
        const view = new DataView(memory.buffer);
        let total = 0;
        for (let index = 0; index < count; index += 1) total += view.getUint32(iovs + index * 8 + 4, true);
        view.setUint32(written, total, true);
        return 0;
      },
    },
    foliore: {
      part(name, nameLength, data, size) {
        if (size > ENTRY_BYTES || expanded + size > EXPANDED_BYTES || files.size >= ENTRIES) {
          overflow = true;
          return 4;
        }
        const heap = new Uint8Array(memory.buffer);
        expanded += size;
        files.set(decoder.decode(heap.subarray(name, name + nameLength)), heap.slice(data, data + size));
        return 0;
      },
    },
  });
  try {
    memory = instance.exports.memory;
    instance.exports._initialize();
    const pointer = instance.exports.foliore_alloc(bytes.length);
    if (!pointer) throw new ConversionError('conversion_too_large');
    new Uint8Array(memory.buffer).set(bytes, pointer);
    const result = instance.exports.foliore_extract(pointer, bytes.length);
    if (overflow) throw new ConversionError('conversion_too_large');
    if (result !== 0) throw new ConversionError(EXTRACT_FAILURES[result] || 'conversion_failed');
    return files;
  } finally {
    memory = null;
  }
}

/** An XML file with one declaration (Chromium's serializer keeps the parsed one, others drop it). */
function xmlText(document) {
  return XML_DECLARATION + new XMLSerializer().serializeToString(document.documentElement);
}

function xmlDocument(text) {
  const document = new DOMParser().parseFromString(text, 'application/xml');
  if (document.getElementsByTagName('parsererror').length) throw new Error('Invalid XML');
  return document;
}

const children = (element) => [...element.children];
const child = (element, name) => children(element).find((item) => item.localName === name) || null;
const textOf = (element) => (element?.textContent || '').replace(/\s+/g, ' ').trim();

/** The element with another tag, keeping its attributes and contents (jsoup's tagName()). */
function retag(element, tag) {
  const replacement = element.ownerDocument.createElementNS(XHTML, tag);
  for (const attribute of [...element.attributes]) {
    try {
      replacement.setAttributeNS(attribute.namespaceURI, attribute.name, attribute.value);
    } catch {
      // A name XML does not allow: dropped, as it would be on output.
    }
  }
  while (element.firstChild) replacement.appendChild(element.firstChild);
  element.replaceWith(replacement);
  return replacement;
}

/** Existing author CSS takes precedence over presentational HTML attributes. */
function css(element, property, value) {
  element.setAttribute('style', `${property}:${value};${element.getAttribute('style') || ''}`);
}

const FONT_SIZES = ['0.63em', '0.82em', '1em', '1.13em', '1.5em', '2em', '3em'];
const BLOCK_SIZE = /^-?[0-9]+(?:\.[0-9]+)?(?:px|em|pt|%)?$/;
const BOX_SIZE = /^[0-9]+(?:\.[0-9]+)?(?:px|em|pt|%)?$/;
const XML_NAME = /^[A-Za-z_][A-Za-z0-9._-]*$/;
const withUnit = (value) => (/[0-9]$/.test(value) ? `${value}px` : value);

/** libmobi extracts both legacy HTML and KF8 HTML5: each becomes EPUB 3 XHTML. */
function normalizeHtml(text, title, exists) {
  // jsoup, like the app, closes a self-closing tag it does not know (<mbp:pagebreak/>);
  // browsers would put the rest of the chapter inside it.
  const source = text.replace(/<([A-Za-z][\w.-]*:[\w.-]+)(\s[^<>]*?)?\s*\/>/g, '<$1$2></$1>');
  const document = new DOMParser().parseFromString(source, 'text/html');
  if (!document.head.querySelector('title')) {
    const element = document.createElement('title');
    element.textContent = title;
    document.head.appendChild(element);
  }
  document.querySelectorAll('meta[http-equiv="Content-Type" i], meta[charset], guide').forEach((element) => element.remove());
  for (const element of [...document.getElementsByTagName('mbp:pagebreak')]) css(retag(element, 'div'), 'page-break-before', 'always');
  for (const element of [...document.getElementsByTagName('font')]) {
    const span = retag(element, 'span');
    const sizeText = span.getAttribute('size') || '';
    if (/^[+-]?[0-9]+$/.test(sizeText)) {
      const number = Number(sizeText);
      const size = /^[+-]/.test(sizeText) ? number + 3 : number;
      css(span, 'font-size', FONT_SIZES[Math.min(7, Math.max(1, size)) - 1]);
    }
    if (span.hasAttribute('face')) css(span, 'font-family', span.getAttribute('face'));
    if (span.hasAttribute('color')) css(span, 'color', span.getAttribute('color'));
    span.removeAttribute('size');
    span.removeAttribute('face');
    span.removeAttribute('color');
  }
  for (const element of [...document.getElementsByTagName('tt')]) css(retag(element, 'span'), 'font-family', 'monospace');
  // Other Kindle and Word tags (mbp:nu, o:p) have prefixes XML cannot declare: their text stays in a span.
  for (const element of [...document.querySelectorAll('*')]) {
    if (element.namespaceURI === XHTML && !XML_NAME.test(element.localName)) retag(element, 'span');
  }
  for (const element of document.querySelectorAll('*')) {
    const tag = element.localName;
    if (element.hasAttribute('align')) {
      const align = element.getAttribute('align').toLowerCase();
      if (tag === 'img' && (align === 'left' || align === 'right')) css(element, 'float', align);
      else if (tag === 'img') css(element, 'vertical-align', align === 'center' ? 'middle' : align);
      else if (tag === 'table' && align === 'center') {
        css(element, 'margin-left', 'auto');
        css(element, 'margin-right', 'auto');
      } else css(element, 'text-align', align);
      element.removeAttribute('align');
    }
    for (const [attribute, property] of [['valign', 'vertical-align'], ['bgcolor', 'background-color']]) {
      if (element.hasAttribute(attribute)) {
        css(element, property, element.getAttribute(attribute));
        element.removeAttribute(attribute);
      }
    }
    // MOBI block height/width encode spacing/indentation, not a fixed box.
    if (['p', 'div', 'blockquote', 'li', 'ul', 'ol'].includes(tag)) {
      for (const [attribute, property] of [['height', 'margin-top'], ['width', 'text-indent']]) {
        const value = element.getAttribute(attribute) || '';
        if (BLOCK_SIZE.test(value)) css(element, property, withUnit(value));
        element.removeAttribute(attribute);
      }
      if (tag !== 'li' || element.parentElement?.localName !== 'ol') element.removeAttribute('value');
    }
    if (['hr', 'table', 'td', 'th'].includes(tag)) {
      for (const attribute of ['width', 'height']) {
        const value = element.getAttribute(attribute) || '';
        if (BOX_SIZE.test(value)) css(element, attribute, withUnit(value));
        element.removeAttribute(attribute);
      }
      if (element.getAttribute('border') === '0') {
        css(element, 'border', '0');
        element.removeAttribute('border');
      }
    }
    element.removeAttribute('cid');
    // Attribute names XML does not allow cannot be written to XHTML.
    for (const attribute of [...element.attributes]) {
      if (!attribute.namespaceURI && !XML_NAME.test(attribute.name) && !/^xml:(lang|space)$/.test(attribute.name)) {
        element.removeAttribute(attribute.name);
      }
    }
  }
  document.querySelectorAll('img:not([alt])').forEach((element) => element.setAttribute('alt', ''));
  // libmobi renames resources but can retain obsolete favicon/cover link hints.
  document.querySelectorAll('link[href]').forEach((link) => {
    const href = link.getAttribute('href');
    const rel = (link.getAttribute('rel') || '').split(' ');
    if ((rel.includes('icon') || rel.includes('coverpage')) && !href.includes(':') && !exists(href.split('#')[0])) link.remove();
  });
  // Comments are dropped: one with "--" inside is not valid XML.
  const walker = document.createTreeWalker(document, NodeFilter.SHOW_COMMENT);
  const comments = [];
  while (walker.nextNode()) comments.push(walker.currentNode);
  comments.forEach((comment) => comment.remove());
  return document;
}

function serializeXhtml(document) {
  [...document.childNodes].filter((node) => node.nodeType === Node.DOCUMENT_TYPE_NODE).forEach((node) => node.remove());
  const body = new XMLSerializer().serializeToString(document.documentElement);
  const text = `<!DOCTYPE html>${body}`;
  // The reader opens these as XHTML: anything XML refuses fails the conversion here, not later.
  xmlDocument(text);
  return text;
}

/** Packs the extracted files as EPUB 3, as KindleMarkupNormalizer.normalize does. */
function normalize(files) {
  const encoder = new TextEncoder();
  const decoder = new TextDecoder();
  const opfBytes = files.get('content.opf');
  if (!opfBytes) throw new Error('No OPF');
  const opf = xmlDocument(decoder.decode(opfBytes));
  const pkg = opf.documentElement;
  if (pkg.localName !== 'package') throw new Error('No package');
  const metadata = child(pkg, 'metadata');
  const manifest = child(pkg, 'manifest');
  const spine = child(pkg, 'spine');
  if (!metadata || !manifest || !spine) throw new Error('Incomplete OPF');
  const title = textOf(metadata.getElementsByTagName('dc:title')[0]) || 'Book';
  const exists = (name) => files.has(name);

  const manifestByHref = new Map();
  const manifestById = new Map();
  for (const element of children(manifest)) {
    const href = element.getAttribute('href');
    const id = element.getAttribute('id');
    if (href) manifestByHref.set(href, element);
    if (id) manifestById.set(id, element);
  }

  for (const [name, bytes] of [...files]) {
    if (!/\.html$/.test(name)) continue;
    const page = normalizeHtml(decoder.decode(bytes), title, exists);
    const item = manifestByHref.get(name);
    if (item) {
      const properties = new Set((item.getAttribute('properties') || '').split(' ').filter(Boolean));
      if (page.querySelector('svg')) properties.add('svg');
      if (page.querySelector('math')) properties.add('mathml');
      if (properties.size) item.setAttribute('properties', [...properties].join(' '));
    }
    files.set(name, encoder.encode(serializeXhtml(page)));
  }

  pkg.setAttribute('version', '3.0');
  // A stable timestamp makes conversion hashes independent of device, timezone and retry.
  const modified = opf.createElementNS(pkg.namespaceURI, 'meta');
  modified.setAttribute('property', 'dcterms:modified');
  modified.textContent = '1980-01-01T00:00:00Z';
  metadata.appendChild(modified);
  for (const date of [...metadata.getElementsByTagName('dc:date')]) date.removeAttribute('opf:event');
  const coverId = children(metadata).find((element) => element.localName === 'meta' && (element.getAttribute('name') || '').toLowerCase() === 'cover')
    ?.getAttribute('content');
  if (coverId) manifestById.get(coverId)?.setAttribute('properties', 'cover-image');

  const nav = window.document.implementation.createDocument(XHTML, 'html', null);
  const html = nav.documentElement;
  const head = html.appendChild(nav.createElementNS(XHTML, 'head'));
  head.appendChild(nav.createElementNS(XHTML, 'title')).textContent = title;
  const navElement = html.appendChild(nav.createElementNS(XHTML, 'body')).appendChild(nav.createElementNS(XHTML, 'nav'));
  navElement.setAttributeNS(OPS, 'epub:type', 'toc');
  const list = navElement.appendChild(nav.createElementNS(XHTML, 'ol'));
  const link = (target, href, label) => {
    const item = target.appendChild(nav.createElementNS(XHTML, 'li'));
    const anchor = item.appendChild(nav.createElementNS(XHTML, 'a'));
    anchor.setAttribute('href', href);
    anchor.textContent = label;
    return item;
  };
  const addPoints = (parent, target) => {
    for (const point of children(parent).filter((element) => element.localName === 'navPoint')) {
      const href = child(point, 'content')?.getAttribute('src') || '';
      if (href.trim()) {
        const label = point.querySelector('navLabel text');
        const item = link(target, href, textOf(label) || title);
        if (children(point).some((element) => element.localName === 'navPoint')) {
          addPoints(point, item.appendChild(nav.createElementNS(XHTML, 'ol')));
        }
      }
    }
  };
  const ncxName = manifestById.get(spine.getAttribute('toc'))?.getAttribute('href');
  if (ncxName && !ncxName.includes('/') && !ncxName.includes('\\') && files.has(ncxName)) {
    const ncx = xmlDocument(decoder.decode(files.get(ncxName)));
    const order = new Map();
    for (const point of ncx.querySelectorAll('navPoint, navTarget, pageTarget')) {
      const target = child(point, 'content')?.getAttribute('src');
      if (target != null) {
        if (!order.has(target)) order.set(target, order.size + 1);
        point.setAttribute('playOrder', String(order.get(target)));
      }
    }
    files.set(ncxName, encoder.encode(xmlText(ncx)));
    const navMap = ncx.querySelector('navMap');
    if (navMap) addPoints(navMap, list);
  }
  if (!list.children.length) {
    for (const reference of children(spine)) {
      const item = manifestById.get(reference.getAttribute('idref'));
      if (item) link(list, item.getAttribute('href'), title);
    }
  }
  if (!list.children.length) throw new Error('No table of contents');
  if (files.has(NAV_NAME)) throw new Error('Navigation name taken');
  files.set(NAV_NAME, encoder.encode(`<!DOCTYPE html>${new XMLSerializer().serializeToString(nav.documentElement)}`));
  const navItem = opf.createElementNS(pkg.namespaceURI, 'item');
  navItem.setAttribute('id', 'foliore-navigation');
  navItem.setAttribute('href', NAV_NAME);
  navItem.setAttribute('media-type', 'application/xhtml+xml');
  navItem.setAttribute('properties', 'nav');
  manifest.appendChild(navItem);
  files.set('content.opf', encoder.encode(xmlText(opf)));
  return files;
}

const CRC_TABLE = (() => {
  const table = new Uint32Array(256);
  for (let n = 0; n < 256; n += 1) {
    let c = n;
    for (let k = 0; k < 8; k += 1) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    table[n] = c >>> 0;
  }
  return table;
})();

function crc32(bytes) {
  let crc = 0xffffffff;
  for (let index = 0; index < bytes.length; index += 1) crc = CRC_TABLE[(crc ^ bytes[index]) & 0xff] ^ (crc >>> 8);
  return (crc ^ 0xffffffff) >>> 0;
}

const ALREADY_COMPRESSED = /\.(?:jpe?g|png|webp|gif|woff2|mp3|mp4|m4a|ogg|aac)$/i;
const DEFLATE_CONCURRENCY = 6;

async function deflate(bytes) {
  if (typeof CompressionStream !== 'function') return null;
  try {
    const stream = new Blob([bytes]).stream().pipeThrough(new CompressionStream('deflate-raw'));
    return new Uint8Array(await new Response(stream).arrayBuffer());
  } catch {
    return null;
  }
}

function checkAborted(signal) {
  if (signal?.aborted) throw new DOMException('Aborted', 'AbortError');
}

/** A plain ZIP: mimetype first and stored, every entry dated 1 January 1980 like the app's. */
async function zip(entries, signal = null) {
  const encoder = new TextEncoder();
  // Compress text/XML entries in parallel with bounded concurrency; skip already-compressed media.
  const compressedList = new Array(entries.length).fill(null);
  let cursor = 0;
  const worker = async () => {
    while (cursor < entries.length) {
      checkAborted(signal);
      const index = cursor;
      cursor += 1;
      const [name, bytes, store] = entries[index];
      if (!store && bytes.length > 64 && !ALREADY_COMPRESSED.test(name)) {
        compressedList[index] = await deflate(bytes);
      }
    }
  };
  await Promise.all(Array.from({ length: Math.min(DEFLATE_CONCURRENCY, entries.length) }, worker));
  checkAborted(signal);

  const chunks = [];
  const central = [];
  let offset = 0;
  for (let index = 0; index < entries.length; index += 1) {
    const [name, bytes] = entries[index];
    const nameBytes = encoder.encode(name);
    const compressed = compressedList[index];
    const deflated = compressed !== null && compressed.length < bytes.length;
    const data = deflated ? compressed : bytes;
    const crc = crc32(bytes);
    const header = new DataView(new ArrayBuffer(30));
    header.setUint32(0, 0x04034b50, true);
    header.setUint16(4, deflated ? 20 : 10, true);
    header.setUint16(6, 0x0800, true); // UTF-8 names
    header.setUint16(8, deflated ? 8 : 0, true);
    header.setUint16(10, 0, true); // 00:00:00
    header.setUint16(12, 0x0021, true); // 1980-01-01
    header.setUint32(14, crc, true);
    header.setUint32(18, data.length, true);
    header.setUint32(22, bytes.length, true);
    header.setUint16(26, nameBytes.length, true);
    header.setUint16(28, 0, true);
    chunks.push(header, nameBytes, data);
    const record = new DataView(new ArrayBuffer(46));
    record.setUint32(0, 0x02014b50, true);
    record.setUint16(4, 20, true);
    record.setUint16(6, deflated ? 20 : 10, true);
    record.setUint16(8, 0x0800, true);
    record.setUint16(10, deflated ? 8 : 0, true);
    record.setUint16(12, 0, true);
    record.setUint16(14, 0x0021, true);
    record.setUint32(16, crc, true);
    record.setUint32(20, data.length, true);
    record.setUint32(24, bytes.length, true);
    record.setUint16(28, nameBytes.length, true);
    record.setUint32(42, offset, true);
    central.push(record, nameBytes);
    offset += 30 + nameBytes.length + data.length;
  }
  const centralSize = central.reduce((total, part) => total + part.byteLength, 0);
  const end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true);
  end.setUint16(8, entries.length, true);
  end.setUint16(10, entries.length, true);
  end.setUint32(12, centralSize, true);
  end.setUint32(16, offset, true);
  return new Blob([...chunks, ...central, end], { type: 'application/epub+zip' });
}

const CONTAINER = '<?xml version="1.0" encoding="UTF-8"?>\n'
  + '<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles>'
  + '<rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>';

/** The EPUB for a MOBI or AZW3 file, as a Blob. Throws ConversionError. */
export async function convertToEpub(file, signal = null) {
  checkAborted(signal);
  if (file.size <= 0) throw new ConversionError('conversion_failed');
  if (file.size > EPUB_BYTES) throw new ConversionError('too_large');
  try {
    const files = await extract(new Uint8Array(await file.arrayBuffer()));
    checkAborted(signal);
    let expanded = 0;
    for (const bytes of files.values()) {
      expanded += bytes.length;
      if (bytes.length > ENTRY_BYTES || expanded > EXPANDED_BYTES) throw new ConversionError('conversion_too_large');
    }
    normalize(files);
    checkAborted(signal);
    const names = [...files.keys()].sort();
    if (names.length < 1 || names.length > ENTRIES - 2 || !names.includes('content.opf')) throw new Error('Unexpected files');
    expanded = 0;
    for (const name of names) {
      expanded += files.get(name).length;
      if (files.get(name).length > ENTRY_BYTES || expanded > EXPANDED_BYTES) throw new ConversionError('conversion_too_large');
    }
    const encoder = new TextEncoder();
    const epub = await zip([
      ['mimetype', encoder.encode('application/epub+zip'), true],
      ['META-INF/container.xml', encoder.encode(CONTAINER), false],
      ...names.map((name) => [`OEBPS/${name}`, files.get(name), false]),
    ], signal);
    if (epub.size > EPUB_BYTES) throw new ConversionError('conversion_too_large');
    return epub;
  } catch (error) {
    if (error?.name === 'AbortError' || error instanceof ConversionError) throw error;
    if (error instanceof RangeError) throw new ConversionError('conversion_too_large');
    throw new ConversionError('conversion_failed');
  }
}

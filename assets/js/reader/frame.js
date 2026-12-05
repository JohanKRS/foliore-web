// The reading frame, after ReaderWebController.kt in the app: a chapter in a
// sandboxed frame, laid out by the app's own reader script
// (assets/reader/runtime.js), so pages, positions and bookmarks match the
// app's. When scrolling, the chapters around it join the same document as the
// reader nears them (need/attach), so the book reads as one scroll. The script
// talks back through window.FolioreBridge.

const WHEEL_PAUSE_MS = 350;

export class ReaderFrame {
  /**
   * @param {HTMLElement} host where the frame goes
   * @param {object} events onPosition(locator, page, pages, user, token), onChapter(direction), onToggleChrome(),
   *   onLink(href), onImage(src, alt) when imageOpenLabel is given, onKey(event) for the keys the book leaves alone, onError(error), onSelection(passage or null),
   *   onGesture() for each touch in the book, while it is still a gesture the browser can grant a full screen to
   */
  constructor(host, publication, scripts, events, { title = '', imageOpenLabel = '' } = {}) {
    this.host = host;
    this.publication = publication;
    this.scripts = scripts;
    this.events = events;
    this.imageOpenLabel = imageOpenLabel;
    this.navigation = null;
    this.settings = null;
    this.highlightQuery = '';
    this.appliedHighlight = '';
    // The chapter the frame loaded, and every chapter its document holds now.
    this.document = null;
    this.chapters = new Set();
    // The last place the script was sent to, with its fragment, to load it when that chapter is not in the document.
    this.target = null;
    this.loaded = false;
    this.disposed = false;
    this.lastWheel = 0;
    this.wheelDoc = null;
    this.onWheel = (event) => this.wheel(event);
    this.frame = document.createElement('iframe');
    this.frame.className = 'reader-frame';
    this.frame.title = title;
    // Same origin so this page can drive the reader script; the book's own scripts are taken out.
    this.frame.setAttribute('sandbox', 'allow-same-origin allow-scripts');
    this.frame.addEventListener('load', () => this.loadedFrame());
    host.append(this.frame);
    this.resize = new ResizeObserver(() => this.fit());
    this.resize.observe(host);
  }

  get window() {
    return this.loaded && !this.disposed ? this.frame.contentWindow : null;
  }

  async navigate(navigation, settings, search = '') {
    const changed = this.navigation?.token !== navigation.token;
    // A chapter already in the document, scrolled into or held by it, needs no new page.
    const sameDocument = navigation.locator.href === this.document || this.chapters.has(navigation.locator.href);
    this.navigation = navigation;
    this.settings = settings;
    this.highlightQuery = search;
    if (!changed) return;
    if (sameDocument && this.loaded) {
      this.configure();
      return;
    }
    await this.load(navigation);
  }

  async load(value) {
    // The chapter of the place itself: a place followed through the scroll can be in another section than the last navigation.
    const index = this.publication.sectionIndex(value.locator.href);
    const navigation = index >= 0 ? { ...value, section: index } : value;
    this.navigation = navigation;
    this.loaded = false;
    this.document = navigation.locator.href;
    this.chapters = new Set([navigation.locator.href]);
    try {
      const url = await this.publication.chapterUrl(navigation.section, this.scripts);
      if (this.disposed || this.navigation.token !== navigation.token) return;
      this.frame.src = url;
      // The chapters on either side, so turning into them does not wait.
      for (const next of [navigation.section + 1, navigation.section - 1]) {
        if (next >= 0 && next < this.publication.sections.length) this.publication.chapterUrl(next, this.scripts).catch(() => {});
      }
    } catch (error) {
      if (!this.disposed) this.events.onError(error);
    }
  }

  updateSettings(settings, current) {
    if (JSON.stringify(settings) === JSON.stringify(this.settings)) return;
    this.settings = settings;
    if (this.navigation) this.navigation = { ...this.navigation, locator: current || this.navigation.locator, fragment: null, user: false };
    if (this.loaded) this.configure();
  }

  syncWheel() {
    const doc = this.loaded && !this.disposed ? this.frame.contentDocument : null;
    const section = this.navigation && this.publication.sections[this.navigation.section];
    const want = Boolean(doc && this.settings?.mode === 'pages' && !section?.fixed);
    if (this.wheelDoc && (!want || this.wheelDoc !== doc)) {
      this.wheelDoc.removeEventListener('wheel', this.onWheel, { passive: false });
      this.wheelDoc = null;
    }
    if (want && this.wheelDoc !== doc) {
      doc.addEventListener('wheel', this.onWheel, { passive: false });
      this.wheelDoc = doc;
    }
  }

  loadedFrame() {
    if (this.disposed || !this.navigation) return;
    const win = this.frame.contentWindow;
    if (!win || !win.FolioreReader) {
      // A blank frame before the first chapter, or one whose script could not run.
      if (this.frame.src) this.events.onError(new Error('The reader script did not start'));
      return;
    }
    win.FolioreBridge = { message: (value) => this.receive(value) };
    const doc = this.frame.contentDocument;
    // The keys the reader script did not use go to the page around the frame (Esc, F, /).
    doc.addEventListener('keydown', (event) => {
      if (!event.defaultPrevented) this.events.onKey(event);
    });
    doc.addEventListener('pointerup', (event) => {
      if (event.pointerType !== 'mouse') this.events.onGesture?.();
    }, true);
    // A passage selected, once the selection settles: a touch shows its handles as it goes.
    doc.addEventListener('selectionchange', () => {
      clearTimeout(this.selecting);
      this.selecting = setTimeout(() => this.selected(), 220);
    });
    this.loaded = true;
    this.appliedHighlight = '';
    this.fit();
    this.configure();
    if (document.activeElement === document.body || document.activeElement === this.frame) win.focus();
  }

  /** Fixed-layout pages are scaled to fit, centred; reflowable chapters fill the frame. */
  fit() {
    const frame = this.frame;
    const section = this.navigation && this.publication.sections[this.navigation.section];
    const size = section?.fixed && this.loaded ? fixedSize(this.frame.contentDocument) : null;
    if (!size) {
      frame.style.width = '';
      frame.style.height = '';
      frame.style.transform = '';
      frame.classList.remove('fixed');
      return;
    }
    const width = this.host.clientWidth;
    const height = this.host.clientHeight;
    const scale = Math.min(width / size.width, height / size.height);
    frame.classList.add('fixed');
    frame.style.width = `${size.width}px`;
    frame.style.height = `${size.height}px`;
    frame.style.transform = `translate(${(width - size.width * scale) / 2}px, ${(height - size.height * scale) / 2}px) scale(${scale})`;
  }

  configure() {
    const win = this.window;
    const navigation = this.navigation;
    if (!win || !navigation) return;
    this.syncWheel();
    // The darker dark background chosen in Settings, for the page as well as the frame around it.
    const darker = document.documentElement.dataset.dark === 'darker';
    const settings = { ...this.settings, rtl: this.publication.rtl, imageOpenLabel: this.imageOpenLabel, darker };
    win.FolioreReader.configure(settings, navigation.locator, navigation.fragment || '', Boolean(navigation.user));
    if (this.highlightQuery || this.appliedHighlight) {
      win.FolioreReader.highlight(this.highlightQuery);
      this.appliedHighlight = this.highlightQuery;
    }
    this.target = navigation;
    this.navigation = { ...navigation, fragment: null, user: false };
  }

  receive(value) {
    if (typeof value !== 'string' || value.length > 8192 || !this.loaded || !this.navigation) return;
    let data;
    try {
      data = JSON.parse(value);
    } catch {
      return;
    }
    const number = (input, fallback = 0) => (Number.isFinite(Number(input)) ? Number(input) : fallback);
    const section = (href) => (typeof href === 'string' && href && this.publication.sectionIndex(href) >= 0 ? href : null);
    switch (data.event) {
      case 'position': {
        const href = section(data.href) || this.document || this.navigation.locator.href;
        this.chapters = new Set(Array.isArray(data.chapters) ? data.chapters.slice(0, 64).map(section).filter(Boolean) : [href]);
        this.events.onPosition({
          href,
          progression: Math.min(1, Math.max(0, number(data.progression))),
          textOffset: Math.max(0, Math.floor(number(data.textOffset))),
          quote: String(data.quote ?? '').slice(0, 200),
        }, Math.max(1, Math.floor(number(data.page, 1))), Math.max(1, Math.floor(number(data.pages, 1))), Boolean(data.user), this.navigation.token);
        break;
      }
      case 'need':
        this.need(Math.max(-1, Math.min(1, Math.trunc(number(data.direction)))), String(data.href ?? ''));
        break;
      case 'missing':
        if (this.target) this.load(this.target);
        break;
      case 'chapter':
        this.events.onChapter(Math.max(-1, Math.min(1, Math.trunc(number(data.direction)))));
        break;
      case 'chrome':
        this.events.onToggleChrome();
        break;
      case 'link':
        this.events.onLink(String(data.href ?? '').slice(0, 4096));
        break;
      case 'image': {
        const doc = this.frame.contentDocument;
        const block = [...doc.querySelectorAll('.foliore-chapter')].find((element) => element.dataset.href === data.chapter) || doc;
        const image = block.querySelectorAll('img,svg image')[number(data.index, -1)];
        const src = image && (image.currentSrc || image.getAttribute('src') || image.getAttribute('href') || image.getAttribute('xlink:href'));
        if (src) this.events.onImage?.(src, image.getAttribute('alt') || '');
        break;
      }
      default:
    }
  }

  /** The chapter before or after from, for FolioreReader.attach; null ends the scroll there. */
  async need(direction, from) {
    const index = this.publication.sectionIndex(from);
    if (index < 0 || !direction) return;
    const requested = this.document;
    const next = this.publication.sections[index + direction];
    let fragment = null;
    if (next && !next.fixed) {
      // A chapter that cannot be read leaves an empty place, and the scroll goes on past it.
      fragment = await this.publication.chapterFragment(index + direction).catch(() => ({ href: next.href, html: '' }));
    }
    if (this.document === requested) this.window?.FolioreReader.attach(direction, from, fragment);
  }

  wheel(event) {
    if (!this.settings || this.settings.mode !== 'pages' || event.ctrlKey) return;
    const section = this.publication.sections[this.navigation?.section];
    if (section?.fixed) return;
    const horizontal = Math.abs(event.deltaX) > Math.abs(event.deltaY);
    const delta = horizontal ? event.deltaX : event.deltaY;
    event.preventDefault();
    if (Math.abs(delta) < 4 || Date.now() - this.lastWheel < WHEEL_PAUSE_MS) return;
    this.lastWheel = Date.now();
    const flip = horizontal && this.publication.rtl ? -1 : 1;
    this.step((delta > 0 ? 1 : -1) * flip);
  }

  step(direction) {
    this.window?.FolioreReader.step(direction);
  }

  seek(value) {
    this.window?.FolioreReader.seek(Math.min(1, Math.max(0, value)));
  }

  /** The passage selected in the page, with its lines in the host's coordinates; null when nothing is. */
  selected() {
    if (this.disposed || !this.events.onSelection) return;
    const found = this.window?.FolioreReader.selection?.();
    if (!found || this.publication.sectionIndex(found.href) < 0) {
      this.events.onSelection(null);
      return;
    }
    // A fixed-layout page is scaled into the host; a reflowable one fills it.
    const frame = this.frame.getBoundingClientRect();
    const host = this.host.getBoundingClientRect();
    const scale = this.frame.offsetWidth ? frame.width / this.frame.offsetWidth : 1;
    const x = (value) => frame.left - host.left + value * scale;
    const y = (value) => frame.top - host.top + value * scale;
    this.events.onSelection({
      href: found.href,
      offset: Math.max(0, Math.floor(Number(found.offset) || 0)),
      text: String(found.text || '').slice(0, 2000),
      left: x(found.first.left),
      right: x(found.first.right),
      top: y(found.first.top),
      bottom: y(found.last.bottom),
    });
  }

  clearSelection() {
    this.window?.FolioreReader.clearSelection?.();
  }

  /** Reports a position the reader was about to save. */
  flush() {
    this.window?.FolioreReader.flush();
  }

  highlight(query) {
    this.highlightQuery = query;
    this.appliedHighlight = query;
    this.window?.FolioreReader.highlight(query);
  }

  focus() {
    this.window?.focus();
  }

  dispose() {
    this.disposed = true;
    clearTimeout(this.selecting);
    if (this.wheelDoc) {
      this.wheelDoc.removeEventListener('wheel', this.onWheel, { passive: false });
      this.wheelDoc = null;
    }
    this.resize.disconnect();
    this.frame.remove();
  }
}

/** The page size a fixed-layout chapter asks for, from its viewport or its single image. */
function fixedSize(doc) {
  const content = doc?.querySelector('meta[name=viewport]')?.getAttribute('content') || '';
  const value = (name) => Number((content.match(new RegExp(`${name}\\s*=\\s*([0-9.]+)`)) || [])[1]);
  const width = value('width');
  const height = value('height');
  if (width > 0 && height > 0) return { width, height };
  const image = doc?.querySelector('img, svg');
  const box = image?.getBoundingClientRect();
  return box && box.width > 0 && box.height > 0 ? { width: box.width, height: box.height } : null;
}

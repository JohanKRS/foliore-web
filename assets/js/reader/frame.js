// The reading frame, after ReaderWebController.kt in the app: one chapter at
// a time in a sandboxed frame, laid out by the app's own reader script
// (assets/reader/runtime.js), so pages, positions and bookmarks match the
// app's. The script talks back through window.FolioreBridge.

const WHEEL_PAUSE_MS = 350;

export class ReaderFrame {
  /**
   * @param {HTMLElement} host where the frame goes
   * @param {object} events onPosition(locator, page, pages, user), onChapter(direction), onToggleChrome(),
   *   onLink(href), onImage(src, alt), onEscape(), onError(error)
   */
  constructor(host, publication, scriptUrls, events, { title = '', imageOpenLabel = '' } = {}) {
    this.host = host;
    this.publication = publication;
    this.scriptUrls = scriptUrls;
    this.events = events;
    this.imageOpenLabel = imageOpenLabel;
    this.navigation = null;
    this.settings = null;
    this.highlightQuery = '';
    this.loaded = false;
    this.disposed = false;
    this.lastWheel = 0;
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
    const sameDocument = this.navigation?.section === navigation.section && this.navigation?.locator.href === navigation.locator.href;
    this.navigation = navigation;
    this.settings = settings;
    this.highlightQuery = search;
    if (!changed) return;
    if (sameDocument && this.loaded) {
      this.configure();
      return;
    }
    this.loaded = false;
    try {
      const url = await this.publication.chapterUrl(navigation.section, this.scriptUrls);
      if (this.disposed || this.navigation.token !== navigation.token) return;
      this.frame.src = url;
      // The chapters on either side, so turning into them does not wait.
      for (const next of [navigation.section + 1, navigation.section - 1]) {
        if (next >= 0 && next < this.publication.sections.length) this.publication.chapterUrl(next, this.scriptUrls).catch(() => {});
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
    doc.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') this.events.onEscape();
    });
    doc.addEventListener('wheel', (event) => this.wheel(event), { passive: false });
    this.loaded = true;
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
    const settings = { ...this.settings, rtl: this.publication.rtl, imageOpenLabel: this.imageOpenLabel };
    win.FolioreReader.configure(settings, navigation.locator, navigation.fragment || '', Boolean(navigation.user));
    win.FolioreReader.highlight(this.highlightQuery);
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
    switch (data.event) {
      case 'position':
        this.events.onPosition({
          href: this.navigation.locator.href,
          progression: Math.min(1, Math.max(0, number(data.progression))),
          textOffset: Math.max(0, Math.floor(number(data.textOffset))),
          quote: String(data.quote ?? '').slice(0, 200),
        }, Math.max(1, Math.floor(number(data.page, 1))), Math.max(1, Math.floor(number(data.pages, 1))), Boolean(data.user));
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
        const image = this.frame.contentDocument.querySelectorAll('img,svg image')[number(data.index, -1)];
        const src = image && (image.currentSrc || image.getAttribute('src') || image.getAttribute('href') || image.getAttribute('xlink:href'));
        if (src) this.events.onImage(src, image.getAttribute('alt') || '');
        break;
      }
      default:
    }
  }

  wheel(event) {
    if (!this.settings || this.settings.mode !== 'pages' || event.ctrlKey) return;
    const section = this.publication.sections[this.navigation?.section];
    if (section?.fixed) return;
    const delta = Math.abs(event.deltaX) > Math.abs(event.deltaY) ? event.deltaX : event.deltaY;
    event.preventDefault();
    if (Math.abs(delta) < 4 || Date.now() - this.lastWheel < WHEEL_PAUSE_MS) return;
    this.lastWheel = Date.now();
    this.step(delta > 0 ? 1 : -1);
  }

  step(direction) {
    this.window?.FolioreReader.step(direction);
  }

  seek(value) {
    this.window?.FolioreReader.seek(Math.min(1, Math.max(0, value)));
  }

  /** Reports a position the reader was about to save. */
  flush() {
    this.window?.FolioreReader.flush();
  }

  highlight(query) {
    this.highlightQuery = query;
    this.window?.FolioreReader.highlight(query);
  }

  focus() {
    this.window?.focus();
  }

  dispose() {
    this.disposed = true;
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

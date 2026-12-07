// Counts the pages of every chapter, for Progress › Book: each one laid out
// in a hidden frame of the reading frame's size, by the reader's own script
// and with the same options, one at a time while the browser is idle. A book
// of a few hundred pages takes a few seconds; the counts are kept in this
// browser for each book and layout (page-model.js names them), so the book
// opens with them the next time.

import { bookKey, layoutKey } from './page-model.js';

const STORE_KEY = 'foliore.reader.pages';
const KEPT = 40;
const LOAD_TIMEOUT_MS = 15000;
const FONT_TIMEOUT_MS = 3000;
const RESIZE_PAUSE_MS = 400;

export class PageCounter {
  /**
   * @param {HTMLElement} host the reading frame's host, whose size the pages take
   * @param {object} publication the open book
   * @param {Array} scripts the reader's scripts, as the reading frame has them
   * @param {{ book: string, onCounts: (counts: Array<number|null>) => void }} options
   */
  constructor(host, publication, scripts, { book, onCounts }) {
    this.host = host;
    this.publication = publication;
    this.scripts = scripts;
    this.onCounts = onCounts;
    this.book = bookKey(book, publication.sections, publication.weights.sizes);
    this.settings = null;
    this.key = null;
    this.run = 0;
    this.frame = null;
    this.disposed = false;
    this.resize = new ResizeObserver(() => {
      clearTimeout(this.resizeTimer);
      this.resizeTimer = setTimeout(() => this.restart(), RESIZE_PAUSE_MS);
    });
    this.resize.observe(host);
  }

  /** Counts with these options, or stops counting (null): only paged reading has pages. */
  count(settings) {
    this.settings = settings;
    this.restart();
  }

  restart() {
    if (this.disposed) return;
    const width = this.host.clientWidth;
    const height = this.host.clientHeight;
    const key = this.settings && width > 0 && height > 0 ? layoutKey(this.settings, width, height, window.devicePixelRatio) : null;
    if (key === this.key) return;
    this.key = key;
    this.run += 1;
    if (!key) {
      this.blank();
      return;
    }
    const sections = this.publication.sections;
    const kept = readCounts(this.book, key);
    const counts = kept && kept.length === sections.length ? kept : sections.map((section) => (section.fixed ? 1 : null));
    this.onCounts(counts.slice());
    if (counts.every((count) => count !== null)) {
      this.blank();
      return;
    }
    this.counting(this.run, counts, this.settings);
  }

  async counting(run, counts, settings) {
    const live = () => !this.disposed && this.run === run;
    for (let index = 0; index < counts.length; index += 1) {
      if (counts[index] !== null) continue;
      await idle();
      if (!live()) return;
      counts[index] = await this.chapterPages(index, settings, live);
      if (!live()) return;
      this.onCounts(counts.slice());
    }
    keepCounts(this.book, this.key, counts);
    this.blank();
  }

  /** One chapter's pages, as the reading frame lays it out; 1 for one that cannot be laid out. */
  async chapterPages(index, settings, live) {
    let url = null;
    try {
      url = await this.publication.buildChapter(index, this.scripts);
      if (!live()) return 1;
      const frame = this.ensureFrame();
      const loaded = new Promise((resolve) => {
        const timer = setTimeout(resolve, LOAD_TIMEOUT_MS);
        frame.addEventListener('load', () => { clearTimeout(timer); resolve(); }, { once: true });
      });
      frame.src = url;
      await loaded;
      if (!live()) return 1;
      const win = frame.contentWindow;
      const reader = win?.FolioreReader;
      if (!reader) return 1;
      const darker = document.documentElement.dataset.dark === 'darker';
      reader.configure({ ...settings, rtl: this.publication.rtl, imageOpenLabel: '', darker }, null, '', false);
      let pages = reader.position().pages;
      // The book's own fonts load once the text asks for them; the pages are counted again with them.
      const fonts = win.document.fonts;
      if (fonts && fonts.status !== 'loaded') {
        await Promise.race([fonts.ready, wait(FONT_TIMEOUT_MS)]);
        if (!live()) return 1;
        pages = reader.position().pages;
      }
      return Number.isInteger(pages) && pages >= 1 ? pages : 1;
    } catch {
      return 1;
    } finally {
      if (url) URL.revokeObjectURL(url);
    }
  }

  ensureFrame() {
    if (this.frame) return this.frame;
    const frame = document.createElement('iframe');
    frame.className = 'reader-frame reader-counter';
    frame.setAttribute('aria-hidden', 'true');
    frame.setAttribute('tabindex', '-1');
    frame.inert = true;
    frame.setAttribute('sandbox', 'allow-same-origin allow-scripts');
    this.host.append(frame);
    this.frame = frame;
    return frame;
  }

  /** The hidden frame goes when it has nothing to count, with the chapter it held. */
  blank() {
    this.frame?.remove();
    this.frame = null;
  }

  dispose() {
    this.disposed = true;
    this.run += 1;
    clearTimeout(this.resizeTimer);
    this.resize.disconnect();
    this.blank();
  }
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** A moment the browser has nothing else to do, so the reading frame turns its pages first. */
function idle() {
  return new Promise((resolve) => {
    if (typeof requestIdleCallback === 'function') requestIdleCallback(() => resolve(), { timeout: 300 });
    else setTimeout(resolve, 16);
  });
}

function readStore() {
  try {
    const value = JSON.parse(localStorage.getItem(STORE_KEY) || '[]');
    return Array.isArray(value) ? value : [];
  } catch {
    return [];
  }
}

function readCounts(book, key) {
  const found = readStore().find((entry) => entry && entry.book === book && entry.key === key);
  return Array.isArray(found?.counts) && found.counts.every((count) => Number.isInteger(count) && count >= 1) ? found.counts : null;
}

/** The newest counts first; the oldest go past KEPT. */
function keepCounts(book, key, counts) {
  const entries = readStore().filter((entry) => entry && !(entry.book === book && entry.key === key));
  entries.unshift({ book, key, counts });
  try {
    localStorage.setItem(STORE_KEY, JSON.stringify(entries.slice(0, KEPT)));
  } catch {
    // A private window may refuse storage: the pages are counted again next time.
  }
}

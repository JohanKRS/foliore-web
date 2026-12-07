// The book's pages, as the reader's footer counts them under Progress › Book:
// every chapter laid out with the reader's own options in a hidden frame
// (page-count.js), its pages added up, the way the Kindle's KOReader counts
// the pages of the whole book. Until every chapter is counted, the ones not
// counted yet are guessed from their size, at the pages per byte of the ones
// that are; the chapter being read always has the frame's own numbers.
// Kept without imports, so the tests load it as it is.

/**
 * The page among all the book's pages, and how many there are.
 * @param {Array<number|null>} counts each section's pages, null where not counted yet
 * @param {number[]} sizes each section's size, the weight it has in the book's percent
 * @param {number} section the section being read
 * @param {{page: number, pages: number}|null} here its page and pages, as the frame laid it out; null when not known yet
 * @param {number} progression how far into the section, for when its page is not known yet
 * @returns {{page: number, pages: number, exact: boolean}|null}
 */
export function bookPages(counts, sizes, section, here, progression = 0) {
  if (!Array.isArray(counts) || !Number.isInteger(section) || section < 0 || section >= counts.length) return null;
  let known = 0;
  let knownSize = 0;
  counts.forEach((count, index) => {
    if (index === section || !valid(count)) return;
    known += count;
    knownSize += size(sizes, index);
  });
  const shown = here && valid(here.pages) ? here : null;
  const ownPages = shown ? shown.pages : valid(counts[section]) ? counts[section] : null;
  if (ownPages !== null) {
    known += ownPages;
    knownSize += size(sizes, section);
  }
  const perByte = knownSize > 0 ? known / knownSize : 0;
  const guess = (index) => Math.max(1, Math.round(size(sizes, index) * perByte));
  const pagesOf = (index) => (index === section && ownPages !== null ? ownPages : valid(counts[index]) ? counts[index] : guess(index));
  let before = 0;
  let total = 0;
  let exact = true;
  for (let index = 0; index < counts.length; index += 1) {
    const pages = pagesOf(index);
    if (!(index === section && ownPages !== null) && !valid(counts[index])) exact = false;
    if (index < section) before += pages;
    total += pages;
  }
  const own = pagesOf(section);
  const page = shown ? clamp(Math.round(shown.page), 1, own) : clamp(Math.round(progression * (own - 1)) + 1, 1, own);
  return { page: before + page, pages: Math.max(total, before + page), exact };
}

/** Everything that changes how many pages a chapter takes: the frame's size and the reading options that set the text. */
export function layoutKey(prefs, width, height, ratio = 1) {
  const p = prefs || {};
  return [Math.round(width), Math.round(height), Math.round((ratio || 1) * 100), p.font, p.fontSize, p.lineHeight, p.margin,
    p.publisherStyles ? 1 : 0, p.justify ? 1 : 0].join('|');
}

/** A short name for a book's text, from its sections' paths and sizes: a replaced file gets other counts. */
export function bookKey(id, sections, sizes) {
  let hash = 2166136261;
  const text = sections.map((section, index) => `${section.href}:${sizes[index] || 0}`).join('\n');
  for (let index = 0; index < text.length; index += 1) {
    hash ^= text.charCodeAt(index);
    hash = Math.imul(hash, 16777619) >>> 0;
  }
  return `${id}:${hash.toString(36)}`;
}

function valid(value) {
  return Number.isInteger(value) && value >= 1;
}

function size(sizes, index) {
  const value = Array.isArray(sizes) ? sizes[index] : 0;
  return Number.isFinite(value) && value > 0 ? value : 0;
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value));
}

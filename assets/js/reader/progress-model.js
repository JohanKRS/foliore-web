// How far through a book a place is, for the reader's percent and the
// library's progress. Plain functions with no imports, so that the tests run
// them in Node.
//
// Each section of the reading order weighs as much as its file in the EPUB
// (its bytes, unpacked), as Readium counts its positions. Counting sections
// instead made a cover, a copyright page or a dedication weigh as much as a
// chapter: a book of 38 sections with seven before its prologue showed 24%
// a few pages into its second chapter. The Kindle's app counts the same
// (foliore-kindle, reader/locator.lua), so that both show the same percent.

/** Where each section starts and how much it weighs, from the sizes of their files. */
export function sectionWeights(sizes) {
  const starts = [];
  const weights = [];
  let total = 0;
  for (const size of sizes) {
    const weight = Number.isFinite(size) && size > 0 ? size : 0;
    starts.push(total);
    weights.push(weight);
    total += weight;
  }
  return { starts, sizes: weights, total };
}

/**
 * How far through the book (0 to 1) a place progression (0 to 1) into a
 * section (from 0) is; null for a section not in the book. Without sizes
 * (none could be read), each section weighs the same.
 */
export function bookFraction(weights, section, progression) {
  const count = weights.sizes.length;
  if (!Number.isInteger(section) || section < 0 || section >= count) return null;
  const part = Math.min(1, Math.max(0, Number(progression) || 0));
  const fraction = weights.total > 0 ? (weights.starts[section] + weights.sizes[section] * part) / weights.total : (section + part) / count;
  return Math.min(1, Math.max(0, fraction));
}

/**
 * The place a fraction of the book (0 to 1) falls on: its section and how far into it, the reverse of
 * bookFraction. A section of no size is never landed in; null for a book with no sections.
 */
export function placeAt(weights, fraction) {
  const count = weights.sizes.length;
  if (!count) return null;
  const value = Math.min(1, Math.max(0, Number(fraction) || 0));
  if (!(weights.total > 0)) {
    const section = Math.min(count - 1, Math.floor(value * count));
    return { section, progression: Math.min(1, value * count - section) };
  }
  const at = value * weights.total;
  let last = 0;
  for (let section = 0; section < count; section += 1) {
    const size = weights.sizes[section];
    if (!size) continue;
    last = section;
    if (at < weights.starts[section] + size) return { section, progression: Math.min(1, Math.max(0, (at - weights.starts[section]) / size)) };
  }
  return { section: last, progression: 1 };
}

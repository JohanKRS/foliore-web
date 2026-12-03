// What the AI can look at in the book during a conversation in the reader
// (ai/book-chat): it asks for a search, a section or the table of contents,
// and this page answers from the book it has open, never past the reading
// limit when there is one. The book itself never goes to the server.

const READ_CHARS = 8000;
const SEARCH_SHOWN = 20;
const AROUND = 110;
// What the reader can see past the top of the page: roughly a page of text.
const PAGE_CHARS = 1500;
// Under BookChat::MAX_OUTPUT (20,000 UTF-8 bytes), so non-Latin books never fail validation.
const MAX_OUTPUT_BYTES = 18_000;

const UTF8 = new TextEncoder();
const utf8Bytes = (text) => UTF8.encode(text).length;
const collapse = (text) => text.replace(/[ \t \r]+/g, ' ').replace(/ ?\n[\s]*/g, '\n').trim();
const oneLine = (text) => text.replace(/\s+/g, ' ').trim();
const COMBINING = /\p{M}/u;

/** Advance a match end offset past any trailing low surrogate or combining marks so quotes stay intact. */
function completeEnd(text, end) {
  let cursor = end;
  if (cursor > 0 && cursor < text.length) {
    const prev = text.charCodeAt(cursor - 1);
    const next = text.charCodeAt(cursor);
    if (prev >= 0xd800 && prev <= 0xdbff && next >= 0xdc00 && next <= 0xdfff) cursor += 1;
  }
  while (cursor < text.length && COMBINING.test(text[cursor])) cursor += 1;
  return cursor;
}

/**
 * The text folded for searching (lower case, without accents, each run of
 * spaces one space) and, for each of its characters, where it is in the text.
 */
export function fold(text) {
  const length = text.length;
  const chars = [];
  let at = new Uint32Array(Math.max(16, length));
  let count = 0;
  let space = false;
  const push = (piece, pos) => {
    if (count >= at.length) {
      const bigger = new Uint32Array(at.length * 2);
      bigger.set(at);
      at = bigger;
    }
    chars.push(piece);
    at[count] = pos;
    count += 1;
  };
  for (let index = 0; index < length; index += 1) {
    const code = text.charCodeAt(index);
    if (code < 128) {
      if (code === 32 || (code >= 9 && code <= 13)) {
        if (!space) push(' ', index);
        space = true;
        continue;
      }
      space = false;
      push(code >= 65 && code <= 90 ? String.fromCharCode(code + 32) : text[index], index);
      continue;
    }
    const isSurrogate = code >= 0xd800 && code <= 0xdbff && index + 1 < length;
    const char = isSurrogate ? text.slice(index, index + 2) : text[index];
    if (code === 0xa0 || /\s/.test(char)) {
      if (!space) push(' ', index);
      space = true;
      if (isSurrogate) index += 1;
      continue;
    }
    space = false;
    const plain = char.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    for (let j = 0; j < plain.length; j += 1) push(plain[j], index);
    if (isSurrogate) index += 1;
  }
  return { folded: chars.join(''), at: at.subarray(0, count) };
}

/** A query folded the same way, without spaces at its ends. */
export const foldQuery = (query) => fold(String(query || '').trim()).folded.trim();

export class BookTools {
  constructor(publication) {
    this.publication = publication;
    this.texts = new Map();
    this.folds = new Map();
  }

  get count() {
    return this.publication.sections.length;
  }

  title(index) {
    return this.publication.sections[index]?.title || String(index + 1);
  }

  async text(index) {
    if (!this.texts.has(index)) this.texts.set(index, this.publication.text(index).catch(() => ''));
    return this.texts.get(index);
  }

  async folded(index) {
    if (!this.folds.has(index)) this.folds.set(index, this.text(index).then(fold));
    return this.folds.get(index);
  }

  /**
   * How much of a section the AI may see: all of it without a limit, none
   * past the section being read, and in that section up to about the end of
   * the page (or of the passage asked about).
   */
  async visible(index, limit) {
    const text = await this.text(index);
    if (!limit || index < limit.section) return text.length;
    if (index > limit.section) return 0;
    return Math.min(text.length, Math.max(limit.offset + PAGE_CHARS, Math.round(limit.fraction * text.length), limit.through || 0));
  }

  /** Where a passage is: the quote found in its section, as far as the limit lets it be seen; null when it is not there. */
  async find(index, quote, limit) {
    if (!(index >= 0 && index < this.count)) return null;
    const needle = foldQuery(quote);
    if (needle.length < 3) return null;
    const { folded, at } = await this.folded(index);
    const found = folded.indexOf(needle);
    if (found < 0) return null;
    const text = await this.text(index);
    const start = at[found];
    const end = completeEnd(text, at[found + needle.length - 1] + 1);
    if (end > await this.visible(index, limit)) return null;
    return { section: index, offset: start, quote: text.slice(start, end) };
  }

  /**
   * Runs one call of the model's: its answer (JSON, for the model) and the
   * step the conversation shows for it.
   */
  async run(name, args, limit) {
    const scope = limit ? 'read' : 'all';
    if (name === 'search_book') {
      const query = oneLine(String(args.query || '')).slice(0, 200);
      const step = { kind: 'search', query, scope, count: 0 };
      const needle = foldQuery(query);
      if (needle.length < 2) return { output: JSON.stringify({ error: 'The query is too short.' }), step };
      const only = Number.isInteger(args.section) ? args.section - 1 : null;
      if (only !== null && !(only >= 0 && only < this.count)) return { output: JSON.stringify({ error: `There is no section ${args.section}.` }), step };
      const matches = [];
      let total = 0;
      const lastIndex = only ?? this.count - 1;
      for (let index = only ?? 0; index <= lastIndex; index += 1) {
        if (only === null && (index & 7) === 7) await new Promise((resolve) => setTimeout(resolve, 0));
        const visible = await this.visible(index, limit);
        if (!visible) {
          if (limit && index > limit.section) break;
          continue;
        }
        const { folded, at } = await this.folded(index);
        const text = await this.text(index);
        for (let found = folded.indexOf(needle); found >= 0; found = folded.indexOf(needle, found + needle.length)) {
          const start = at[found];
          const end = completeEnd(text, at[found + needle.length - 1] + 1);
          if (end > visible) break;
          total += 1;
          if (matches.length < SEARCH_SHOWN) {
            const from = Math.max(0, start - AROUND);
            const to = Math.min(visible, end + AROUND);
            matches.push({ section: index + 1, chapter: this.title(index), at: start,
              text: `${from > 0 ? '…' : ''}${oneLine(text.slice(from, to))}${to < visible ? '…' : ''}` });
          }
        }
      }
      step.count = total;
      const limitNote = limit ? { limit: `Only up to where the reader is, in section ${limit.section + 1}.` } : {};
      let output = JSON.stringify({ query, matches: total, shown: matches, ...limitNote });
      while (matches.length > 1 && utf8Bytes(output) > MAX_OUTPUT_BYTES) {
        matches.pop();
        output = JSON.stringify({ query, matches: total, shown: matches, ...limitNote });
      }
      return { output, step };
    }
    if (name === 'read_section') {
      const index = Number(args.section) - 1;
      if (!Number.isInteger(index) || index < 0 || index >= this.count) {
        return { output: JSON.stringify({ error: `There is no section ${args.section}; the book has ${this.count}.` }), step: { kind: 'read', title: String(args.section), scope } };
      }
      const step = { kind: 'read', title: this.title(index), scope };
      const visible = await this.visible(index, limit);
      if (!visible) {
        return { output: JSON.stringify({ error: `The reader has not got to section ${index + 1} yet: it is past the reading limit.` }), step };
      }
      const text = await this.text(index);
      const start = Math.max(0, Math.min(visible, Math.floor(Number(args.start) || 0)));
      let end = Math.min(visible, start + READ_CHARS);
      const build = (to) => JSON.stringify({
        section: index + 1,
        chapter: this.title(index),
        start,
        end: to,
        length: visible,
        text: collapse(text.slice(start, to)),
        ...(to < visible ? { more: `Read on with start ${to}.` } : {}),
        ...(visible < text.length ? { limit: 'The reader is here: the rest of the section is past the reading limit.' } : {}),
      });
      let output = build(end);
      while (end > start + 256 && utf8Bytes(output) > MAX_OUTPUT_BYTES) {
        end = start + Math.max(256, Math.floor((end - start) * 0.7));
        output = build(end);
      }
      return { output, step };
    }
    if (name === 'table_of_contents') {
      const last = limit ? limit.section : this.count - 1;
      const sections = this.publication.sections.slice(0, last + 1).map((section, index) => ({ section: index + 1, title: this.title(index) }));
      const limitNote = limit ? { limit: `The reader is in section ${limit.section + 1}; later sections are past the reading limit.` } : {};
      let output = JSON.stringify({ sections, total: this.count, ...limitNote });
      if (utf8Bytes(output) > MAX_OUTPUT_BYTES) {
        let count = sections.length;
        while (count > 1 && utf8Bytes(output) > MAX_OUTPUT_BYTES) {
          count = Math.max(1, Math.floor(count * 0.7));
          output = JSON.stringify({ sections: sections.slice(0, count), total: this.count, truncated: true, ...limitNote });
        }
      }
      return { output, step: { kind: 'contents', scope } };
    }
    return { output: JSON.stringify({ error: `No tool called ${name}.` }), step: null };
  }
}

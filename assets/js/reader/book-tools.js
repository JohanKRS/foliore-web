// What the AI can look at in the book during a conversation in the reader
// (ai/book-chat): it asks for a search, a section or the table of contents,
// and this page answers from the book it has open, never past the reading
// limit when there is one. The book itself never goes to the server.

const READ_CHARS = 8000;
const SEARCH_SHOWN = 20;
const AROUND = 110;
// What the reader can see past the top of the page: roughly a page of text.
const PAGE_CHARS = 1500;

const ASCII = /^[\x00-\x7f]$/;
const collapse = (text) => text.replace(/[ \t \r]+/g, ' ').replace(/ ?\n[\s]*/g, '\n').trim();
const oneLine = (text) => text.replace(/\s+/g, ' ').trim();

/**
 * The text folded for searching (lower case, without accents, each run of
 * spaces one space) and, for each of its characters, where it is in the text.
 */
export function fold(text) {
  let folded = '';
  const at = [];
  let space = false;
  for (let index = 0; index < text.length; index += 1) {
    const char = text[index];
    if (/\s/.test(char)) {
      if (!space) {
        folded += ' ';
        at.push(index);
      }
      space = true;
      continue;
    }
    space = false;
    const plain = ASCII.test(char) ? char.toLowerCase() : char.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    for (const piece of plain) {
      folded += piece;
      at.push(index);
    }
  }
  return { folded, at };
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
    const start = at[found];
    const end = at[found + needle.length - 1] + 1;
    if (end > await this.visible(index, limit)) return null;
    return { section: index, offset: start, quote: (await this.text(index)).slice(start, end) };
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
      for (let index = only ?? 0; index <= (only ?? this.count - 1); index += 1) {
        const visible = await this.visible(index, limit);
        if (!visible) {
          if (limit && index > limit.section) break;
          continue;
        }
        const { folded, at } = await this.folded(index);
        const text = await this.text(index);
        for (let found = folded.indexOf(needle); found >= 0; found = folded.indexOf(needle, found + needle.length)) {
          const start = at[found];
          const end = at[found + needle.length - 1] + 1;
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
      return {
        output: JSON.stringify({ query, matches: total, shown: matches, ...(limit && { limit: `Only up to where the reader is, in section ${limit.section + 1}.` }) }),
        step,
      };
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
      const end = Math.min(visible, start + READ_CHARS);
      return {
        output: JSON.stringify({
          section: index + 1,
          chapter: this.title(index),
          start,
          end,
          length: visible,
          text: collapse(text.slice(start, end)),
          ...(end < visible ? { more: `Read on with start ${end}.` } : {}),
          ...(visible < text.length ? { limit: 'The reader is here: the rest of the section is past the reading limit.' } : {}),
        }),
        step,
      };
    }
    if (name === 'table_of_contents') {
      const last = limit ? limit.section : this.count - 1;
      const sections = this.publication.sections.slice(0, last + 1).map((section, index) => ({ section: index + 1, title: this.title(index) }));
      return {
        output: JSON.stringify({ sections, total: this.count, ...(limit && { limit: `The reader is in section ${limit.section + 1}; later sections are past the reading limit.` }) }),
        step: { kind: 'contents', scope },
      };
    }
    return { output: JSON.stringify({ error: `No tool called ${name}.` }), step: null };
  }
}

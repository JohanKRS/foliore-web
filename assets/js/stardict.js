// A StarDict dictionary read in the browser, the way the server reads one
// (app/src/Dictionary/StarDict.php and Dictionaries.php), for the
// dictionaries kept for offline use (offline-dictionaries.js): the headwords
// by halves in .idx, the forms in .syn, the definitions from their dictzip
// chunk. Where each entry of .idx and .syn starts is worked out once
// (entryStarts) and given back to each StarDict.
//
// No imports: tests/reader/stardict.test.mjs loads it as it is.

export const MAX_WORD = 100;
// Definitions longer than this are cut (a few pages of text at most).
const MAX_DEFINITION = 262144;
const ALIASES = { sr: ['sh'], hr: ['sh'], bs: ['sh'], cnr: ['sh'], nb: ['no'], nn: ['no'], no: ['nb'], fil: ['tl'], tl: ['fil'], iw: ['he'],
  in: ['id'], zh: ['cmn'], cmn: ['zh'], yue: ['zh'], ckb: ['ku'], kmr: ['ku'] };

const UTF8 = new TextDecoder('utf-8');
const ENCODE = new TextEncoder();

export function concat(...arrays) {
  const out = new Uint8Array(arrays.reduce((sum, each) => sum + each.length, 0));
  let at = 0;
  for (const each of arrays) {
    out.set(each, at);
    at += each.length;
  }
  return out;
}

/** The lines of a .ifo, by name. */
export function parseInfo(text) {
  const found = {};
  for (const line of String(text).replace(/^﻿/, '').split(/\r?\n/)) {
    const at = line.indexOf('=');
    if (at > 0) found[line.slice(0, at).trim()] = line.slice(at + 1).trim();
  }
  return found;
}

/**
 * Where each entry of a .idx or .syn starts, from its bytes given in pieces
 * one after the other: after its word and a zero byte, an entry has tail
 * bytes (8 or 12 in .idx, 4 in .syn).
 */
export function entryStarts(tail) {
  const starts = [];
  let carry = new Uint8Array(0);
  // Where carry[0] lies in the file.
  let base = 0;
  return {
    push(piece) {
      const bytes = carry.length ? concat(carry, piece) : piece;
      let at = 0;
      for (;;) {
        const end = bytes.indexOf(0, at);
        if (end < 0 || end + 1 + tail > bytes.length) break;
        starts.push(base + at);
        at = end + 1 + tail;
      }
      carry = bytes.slice(at);
      base += at;
    },
    done: () => new Uint32Array(starts),
  };
}

/** StarDict's order: bytes, with ASCII letters as lower case (g_ascii_strcasecmp). */
export function compareFolded(a, b) {
  const length = Math.min(a.length, b.length);
  for (let i = 0; i < length; i += 1) {
    let x = a[i];
    let y = b[i];
    if (x >= 65 && x <= 90) x += 32;
    if (y >= 65 && y <= 90) y += 32;
    if (x !== y) return x - y;
  }
  return a.length - b.length;
}

/** A dictzip chunk inflated: it ends with a flush, not with the stream's last block, unless it is the last. */
async function inflate(bytes, last) {
  const run = async (data) => new Uint8Array(await new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).arrayBuffer());
  // An empty last block closes a chunk that ends with a flush.
  const closed = concat(bytes, new Uint8Array([0x03, 0x00]));
  try {
    return await run(last ? bytes : closed);
  } catch {
    return run(last ? closed : bytes);
  }
}

/**
 * A dictionary: names gives its files (ifo, idx, syn, dz or dict), read(name,
 * offset, length) their bytes (fewer at the end of a file), and starts(name)
 * where the entries of .idx or .syn start (entryStarts).
 */
export class StarDict {
  constructor({ names, read, starts }) {
    this.names = names;
    this.read = read;
    this.loadStarts = starts;
    this.chunks = new Map();
  }

  async open() {
    if (this.ready) return this.ready;
    this.ready = (async () => {
      const { ifo, idx, syn, dz, dict } = this.names;
      if (!ifo || !idx || (!dz && !dict)) throw new Error('The dictionary is incomplete');
      this.info = parseInfo(UTF8.decode(await this.read(ifo, 0, 65536)));
      this.wide = this.info.idxoffsetbits === '64';
      this.idxAt = await this.loadStarts(idx);
      if (syn) this.synAt = await this.loadStarts(syn);
      if (dz) await this.openZip();
    })();
    this.ready.catch(() => {
      this.ready = null;
    });
    return this.ready;
  }

  /** The dictzip header: how long each chunk is before and after compression. */
  async openZip() {
    const name = this.names.dz;
    const head = await this.read(name, 0, 12);
    if (head.length < 12 || head[0] !== 0x1f || head[1] !== 0x8b || head[2] !== 8 || !(head[3] & 4)) throw new Error(`${name} has no dictzip chunks`);
    const flags = head[3];
    const extraLength = head[10] | (head[11] << 8);
    const extra = await this.read(name, 12, extraLength);
    let sizes = null;
    for (let at = 0; at + 4 <= extra.length;) {
      const length = extra[at + 2] | (extra[at + 3] << 8);
      if (extra[at] === 0x52 && extra[at + 1] === 0x41) {
        const field = extra.subarray(at + 4, at + 4 + length);
        this.chunkLength = field[2] | (field[3] << 8);
        const count = field[4] | (field[5] << 8);
        sizes = [];
        for (let i = 0; i < count; i += 1) sizes.push(field[6 + 2 * i] | (field[7 + 2 * i] << 8));
      }
      at += 4 + length;
    }
    if (!sizes || !this.chunkLength) throw new Error(`${name} has no dictzip chunks`);
    let at = 12 + extraLength;
    const skipString = async () => {
      for (;;) {
        const bytes = await this.read(name, at, 256);
        if (!bytes.length) throw new Error(`${name} is damaged`);
        const end = bytes.indexOf(0);
        if (end >= 0) {
          at += end + 1;
          return;
        }
        at += bytes.length;
      }
    };
    if (flags & 8) await skipString();
    if (flags & 16) await skipString();
    if (flags & 2) at += 2;
    this.starts = [];
    for (const size of sizes) {
      this.starts.push(at);
      at += size;
    }
    this.starts.push(at);
  }

  async chunk(index) {
    if (this.chunks.has(index)) return this.chunks.get(index);
    const start = this.starts[index];
    const compressed = await this.read(this.names.dz, start, this.starts[index + 1] - start);
    const plain = await inflate(compressed, index === this.starts.length - 2);
    if (this.chunks.size >= 8) this.chunks.clear();
    this.chunks.set(index, plain);
    return plain;
  }

  async definition(offset, size) {
    size = Math.min(size, MAX_DEFINITION);
    let data;
    if (this.names.dz) {
      const first = Math.floor(offset / this.chunkLength);
      const last = Math.floor((offset + size - 1) / this.chunkLength);
      if (first < 0 || last >= this.starts.length - 1) throw new Error('A definition lies outside the dictionary');
      const parts = [];
      for (let i = first; i <= last; i += 1) parts.push(await this.chunk(i));
      const joined = parts.length === 1 ? parts[0] : concat(...parts);
      const from = offset - first * this.chunkLength;
      data = joined.subarray(from, from + size);
    } else {
      data = await this.read(this.names.dict, offset, size);
    }
    // Without sametypesequence, each definition starts with its type letter.
    if (!this.info.sametypesequence && data.length) data = data.subarray(1);
    let end = data.length;
    while (end > 0 && data[end - 1] === 0) end -= 1;
    return UTF8.decode(data.subarray(0, end));
  }

  async wordAt(name, starts, position) {
    const bytes = await this.read(name, starts[position], 300);
    const end = bytes.indexOf(0);
    return end < 0 ? bytes : bytes.subarray(0, end);
  }

  /** The entries whose word equals word as StarDict sorts them, each as [position, word]. */
  async equal(part, word) {
    const name = this.names[part];
    const starts = part === 'idx' ? this.idxAt : this.synAt;
    const key = ENCODE.encode(word);
    let low = 0;
    let high = starts.length;
    while (low < high) {
      const middle = (low + high) >>> 1;
      if (compareFolded(await this.wordAt(name, starts, middle), key) < 0) low = middle + 1;
      else high = middle;
    }
    const found = [];
    for (let i = low; i < starts.length && found.length < 32; i += 1) {
      const text = await this.wordAt(name, starts, i);
      if (compareFolded(text, key) !== 0) break;
      found.push([i, UTF8.decode(text)]);
    }
    return found;
  }

  async entry(position) {
    const bytes = await this.read(this.names.idx, this.idxAt[position], 300 + 12);
    const end = bytes.indexOf(0);
    const view = new DataView(bytes.buffer, bytes.byteOffset + end + 1);
    const word = UTF8.decode(bytes.subarray(0, end));
    if (this.wide) return [word, view.getUint32(0) * 2 ** 32 + view.getUint32(4), view.getUint32(8)];
    return [word, view.getUint32(0), view.getUint32(4)];
  }

  async synTarget(position) {
    const bytes = await this.read(this.names.syn, this.synAt[position], 300 + 4);
    const end = bytes.indexOf(0);
    return new DataView(bytes.buffer, bytes.byteOffset + end + 1).getUint32(0);
  }

  /**
   * The entries for a word: the headwords written like it (letter case
   * aside, the same writing first), then those of which it is a form.
   */
  async lookup(word, limit = 6) {
    word = word.trim();
    if (!word || ENCODE.encode(word).length > 256) return [];
    await this.open();
    const found = [];
    const seen = new Set();
    const add = (entry) => {
      if (!seen.has(entry)) {
        seen.add(entry);
        found.push(entry);
      }
    };
    const folded = word.toLowerCase();
    const matches = await this.equal('idx', word);
    for (const [entry, text] of matches) if (text === word) add(entry);
    for (const [entry, text] of matches) if (text.toLowerCase() === folded) add(entry);
    if (folded !== word) {
      for (const [entry, text] of await this.equal('idx', folded)) if (text.toLowerCase() === folded) add(entry);
    }
    if (this.synAt) {
      for (const form of new Set([word, folded])) {
        for (const [position, text] of await this.equal('syn', form)) if (text.toLowerCase() === folded) add(await this.synTarget(position));
      }
    }
    const answer = [];
    for (const entry of found.slice(0, limit)) {
      const [headword, offset, size] = await this.entry(entry);
      answer.push({ word: headword, definition: await this.definition(offset, size), type: this.info.sametypesequence ?? 'h' });
    }
    return answer;
  }
}

/** The word as the page sends it, without the punctuation around it (Dictionaries::clean). */
export function cleanWord(word) {
  const cleaned = String(word || '').replace(/\s+/gu, ' ').trim().replace(/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/gu, '');
  return [...cleaned].length > MAX_WORD ? '' : cleaned;
}

/** The languages of the words that may hold a word of a book in language, among available (Dictionaries::wordsFor). */
export function wordsFor(language, available) {
  const base = String(language || '').trim().replace(/_/g, '-').split('-')[0].toLowerCase();
  if (!base) return [];
  return [...new Set([base, ...(ALIASES[base] || [])])].filter((code) => available.includes(code));
}

/** The word, then what it may be without what is glued to it: l'homme, Dickens's, disse-me (Dictionaries::variants). */
export function variants(word) {
  const straight = word.replace(/[’ʼ‘]/g, "'");
  const found = [word, straight];
  let match = straight.match(/^\p{L}{1,6}'(\p{L}.*)$/u);
  if (match) found.push(match[1]);
  match = straight.match(/^(.+?)'s?$/u);
  if (match) found.push(match[1]);
  match = straight.match(/^(\p{L}+)-\p{L}/u);
  if (match) found.push(match[1]);
  return [...new Set(found)];
}

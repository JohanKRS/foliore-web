// The dictionaries kept in the browser for offline use (assets/js/stardict.js): a word is found as the server
// finds it (tests/DictionaryTest.php), in either case and through its forms, with definitions across dictzip chunks.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { constants, deflateRawSync } from 'node:zlib';

const source = readFileSync(new URL('../../assets/js/stardict.js', import.meta.url), 'utf8');
const { StarDict, cleanWord, entryStarts, variants, wordsFor } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

const encode = (text) => new TextEncoder().encode(text);
const fold = (text) => text.replace(/[A-Z]/g, (letter) => letter.toLowerCase());
const order = (a, b) => Buffer.compare(Buffer.from(fold(a)), Buffer.from(fold(b))) || Buffer.compare(Buffer.from(a), Buffer.from(b));

/** A dictzip file: gzip whose chunks are deflated apart, with their sizes in the RA field. */
function dictzip(plain, chunk) {
  const parts = [];
  for (let at = 0; at < plain.length; at += chunk) {
    const last = at + chunk >= plain.length;
    parts.push(deflateRawSync(plain.subarray(at, at + chunk), { finishFlush: last ? constants.Z_FINISH : constants.Z_FULL_FLUSH }));
  }
  const field = Buffer.alloc(6 + 2 * parts.length);
  field.writeUInt16LE(1, 0);
  field.writeUInt16LE(chunk, 2);
  field.writeUInt16LE(parts.length, 4);
  parts.forEach((part, i) => field.writeUInt16LE(part.length, 6 + 2 * i));
  const extra = Buffer.concat([Buffer.from('RA'), Buffer.from([field.length & 0xff, field.length >> 8]), field]);
  const head = Buffer.from([0x1f, 0x8b, 8, 4 | 8, 0, 0, 0, 0, 2, 3, extra.length & 0xff, extra.length >> 8]);
  return Buffer.concat([head, extra, Buffer.from('test.dict\0'), ...parts, Buffer.alloc(8)]);
}

/** A StarDict dictionary the way StarDict sorts it, read from memory, in pieces as the browser keeps it. */
function dictionary(words, forms = {}, chunk = 58315) {
  const headwords = Object.keys(words).sort(order);
  const position = new Map(headwords.map((word, i) => [word, i]));
  const definitions = [];
  const idx = [];
  let at = 0;
  for (const word of headwords) {
    const bytes = encode(words[word]);
    const entry = Buffer.alloc(8);
    entry.writeUInt32BE(at, 0);
    entry.writeUInt32BE(bytes.length, 4);
    idx.push(Buffer.from(`${word}\0`), entry);
    definitions.push(bytes);
    at += bytes.length;
  }
  const syn = [];
  for (const form of Object.keys(forms).sort(order)) {
    const target = Buffer.alloc(4);
    target.writeUInt32BE(position.get(forms[form]), 0);
    syn.push(Buffer.from(`${form}\0`), target);
  }
  const files = {
    'test.ifo': Buffer.from("StarDict's dict ifo file\nversion=3.0.0\nbookname=Test\nsametypesequence=h\n"),
    'test.idx': Buffer.concat(idx),
    'test.syn': Buffer.concat(syn),
    'test.dict.dz': dictzip(Buffer.concat(definitions), chunk),
  };
  const starts = (name, tail) => {
    // In pieces of 7 bytes, so that entries straddle them.
    const scan = entryStarts(tail);
    for (let i = 0; i < files[name].length; i += 7) scan.push(new Uint8Array(files[name].subarray(i, i + 7)));
    return scan.done();
  };
  return new StarDict({
    names: { ifo: 'test.ifo', idx: 'test.idx', syn: 'test.syn', dz: 'test.dict.dz' },
    read: async (name, offset, length) => new Uint8Array(files[name].subarray(offset, offset + length)),
    starts: async (name) => starts(name, name.endsWith('.idx') ? 8 : 4),
  });
}

const headwords = (found) => found.map((entry) => entry.word);

test('a word is found in either case and through its forms', async () => {
  const pt = dictionary({
    Pitanga: '<p>município do Paraná</p>',
    casa: '<p>construção onde se mora</p>',
    correr: '<p>mover-se com rapidez</p>',
    monotonia: '<p>qualidade do que é monótono</p>',
    pitanga: '<p>fruto da pitangueira</p>',
    água: '<p>líquido</p>',
  }, { correndo: 'correr', casas: 'casa', corremos: 'correr' });
  assert.deepEqual(headwords(await pt.lookup('correndo')), ['correr']);
  assert.deepEqual(headwords(await pt.lookup('Casas')), ['casa']);
  assert.deepEqual(headwords(await pt.lookup('MONOTONIA')), ['monotonia']);
  // The same writing comes first.
  assert.deepEqual(headwords(await pt.lookup('pitanga')), ['pitanga', 'Pitanga']);
  assert.deepEqual(headwords(await pt.lookup('Pitanga')), ['Pitanga', 'pitanga']);
  assert.deepEqual(headwords(await pt.lookup('Água')), ['água']);
  assert.deepEqual(await pt.lookup('saudade'), []);
  assert.deepEqual(await pt.lookup(''), []);
  assert.equal((await pt.lookup('correr'))[0].definition, '<p>mover-se com rapidez</p>');
  assert.equal((await pt.lookup('correr'))[0].type, 'h');
});

test('definitions across chunks are whole', async () => {
  const words = {};
  for (let i = 0; i < 400; i += 1) words[`word${String(i).padStart(3, '0')}`] = `<p>${`definition ${i} `.repeat(20)}</p>`;
  // Small chunks: most definitions start in one chunk and end in the next.
  const en = dictionary(words, {}, 1000);
  for (const i of [0, 1, 199, 200, 398, 399]) {
    const word = `word${String(i).padStart(3, '0')}`;
    assert.equal((await en.lookup(word))[0]?.definition, words[word], word);
  }
});

test('where entries start, across pieces', () => {
  const scan = entryStarts(4);
  scan.push(encode('ab\0'));
  scan.push(new Uint8Array([0, 0, 0, 1, 99]));
  scan.push(new Uint8Array([0, 0, 0, 0, 2]));
  assert.deepEqual([...scan.done()], [0, 7]);
});

test('the word as the page sends it, and what it may be', () => {
  assert.equal(cleanWord('  «Monotonia,»  '), 'Monotonia');
  assert.equal(cleanWord('x'.repeat(101)), '');
  assert.deepEqual(variants('l’homme'), ['l’homme', "l'homme", 'homme']);
  assert.deepEqual(variants("Dickens's"), ["Dickens's", 'Dickens']);
  assert.deepEqual(variants('disse-me'), ['disse-me', 'disse']);
  assert.deepEqual(wordsFor('pt-BR', ['en', 'pt']), ['pt']);
  assert.deepEqual(wordsFor('nb', ['no', 'en']), ['no']);
  assert.deepEqual(wordsFor('', ['pt']), []);
});

// The picker uses the same catalogue for one book and a whole series.
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { test } from 'node:test';

const root = new URL('../../', import.meta.url);
const read = (path) => readFileSync(new URL(path, root), 'utf8');
const source = read('assets/js/cover-styles.js');
const { LETTERING, TAG_GROUPS, STYLE_COMBOS, styleIndex, searchStyles } = await import(`data:text/javascript,${encodeURIComponent(source)}`);
const translations = readdirSync(new URL('assets/i18n/', root)).filter((file) => file.endsWith('.json'))
  .map((file) => JSON.parse(read('assets/i18n/' + file)));
const index = styleIndex(translations);
const starters = STYLE_COMBOS.map((combo) => ({ ...combo, builtinKey: combo.key }));
const find = (phrase) => searchStyles(index, phrase, starters).map((result) => result.key ?? result);

test('each server tag has one place in the picker and each starter can be hidden and restored', () => {
  const tags = TAG_GROUPS.flatMap(({ tags }) => tags);
  const phpKeys = (file, name) => read('app/src/Ai/' + file).split('public const ' + name + ' = [')[1].split('];')[0];
  const serverTags = [...phpKeys('CoverDesign.php', 'TAGS').matchAll(/^\s*'(\w+)' =>/gm)].map((m) => m[1]);
  const serverStarters = [...phpKeys('CoverPresets.php', 'BUILTINS').matchAll(/'(\w+)'/g)].map((m) => m[1]);
  assert.deepEqual(tags.slice().sort(), serverTags.sort());
  assert.equal(tags.length, new Set(tags).size);
  assert.deepEqual(starters.map(({ key }) => key), serverStarters);
  assert.equal(starters.length, new Set(starters.map(({ tags }) => tags.slice().sort().join(' '))).size);
  for (const combo of starters) assert.ok(combo.tags.every((tag) => tags.includes(tag)), combo.key);
  for (const strings of translations) {
    for (const key of Object.keys(LETTERING)) assert.ok(strings['ai.lettering.' + key]);
    for (const tag of tags) assert.ok(strings['ai.tag.' + tag] && strings['ai.tagHint.' + tag], tag);
    for (const combo of starters) assert.ok(strings['ai.combo.' + combo.key], combo.key);
  }
});

test('finds visual descriptions, typos and phrases across languages regardless of the interface', () => {
  for (const [phrase, key] of [
    ['letras de pedra', 'incised'], ['letras entrelaçadas', 'interlock'], ['aquarella', 'watercolour'],
    ['art déco', 'artdeco'], ['space poster', 'pulpSciFi'], ['algo sombrio e elegante', 'velvetNight'],
    ['fantasia medieval', 'uncial'], ['coisa escura', 'gothic'], ['uma capa de sci-fi', 'retrofuturist'],
    ['letras que fazem parte da imagem', 'interleave'], ['space opera', 'orbit'], ['letras de gelo', 'frosted'],
    ['letras orgânicas', 'vine'], ['assinatura', 'copperplate'], ['sketch', 'charcoal'],
    ['ficcao cientifica', 'retrofuturist'], ['der Weltraum', 'retrofuturist'], ['宇宙の本', 'orbit'],
    ['红色漫画', 'manga'], ['космос', 'celestial'], ['손글씨', 'handlettered'], ['キラキラ', 'neon'],
  ]) assert.ok(find(phrase).slice(0, 6).includes(key), phrase);
  assert.equal(find('letras de pedra')[0], 'incised');
  assert.ok(find('letras de pedra').length < 10);
  assert.deepEqual(find('  '), []);
  assert.deepEqual(find('abcxyz'), []);
});

test('saved names, notes and tags are searched only when supplied and hidden starters stay hidden', () => {
  const saved = { name: 'Maré Alta', tags: ['incised'], notes: 'Gravuras na falésia' };
  for (const text of ['mare alta', 'falésia', 'letras de pedra']) {
    assert.ok(searchStyles(index, text, [saved]).includes(saved));
    assert.ok(!searchStyles(index, text).includes(saved));
  }
  assert.ok(!searchStyles(index, 'letras de pedra', [saved]).some((item) => item.builtinKey === 'stoneArchive'));
  assert.equal(searchStyles(styleIndex([translations[0]]), 'retro')[0], 'retro');
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../assets/js/edit-activity.js', import.meta.url), 'utf8');
const { editPart, activityKind } = await import(`data:text/javascript,${encodeURIComponent(source)}`);

for (const bookIds of [['a'], ['a', 'b']]) {
  const row = { kind: 'edit', bookIds };
  const metadata = bookIds.length === 1 ? 'metadata' : 'batch';
  const count = bookIds.length === 1 ? { drawn: 3 } : { sets: 1, v: 2 };

  test(`the active task wins over earlier rounds for ${bookIds.length} book(s)`, () => {
    for (const what of ['research', 'themes', 'planning', 'drawing', 'chat']) {
      const live = { ...row, progress: { part: 'covers', what }, summary: { part: 'data', filled: 1 } };
      assert.equal(editPart(live), 'covers');
      assert.equal(activityKind(live), 'covers');
    }
    const filling = { ...row, progress: { part: 'data', what: 'filling' }, summary: count };
    assert.equal(editPart(filling), 'data');
    assert.equal(activityKind(filling), metadata);
    assert.equal(activityKind({ ...row, progress: { what: 'themes' }, summary: { filled: 1 } }), 'covers');
    assert.equal(activityKind({ ...row, progress: { what: 'drawing' }, summary: { part: 'data' } }), 'covers');
    assert.equal(activityKind({ ...row, progress: { what: 'filling' }, summary: count }), metadata);
  });

  test(`completed work opens on its own tab for ${bookIds.length} book(s)`, () => {
    assert.equal(activityKind({ ...row, progress: [], summary: count }), 'covers');
    assert.equal(activityKind({ ...row, summary: { part: 'covers', text: 'Done.' } }), 'covers');
    assert.equal(activityKind({ ...row, summary: { filled: 1, covers: ['old'] } }), metadata);
    assert.equal(activityKind({ ...row, summary: { part: 'data', text: 'Done.', covers: ['old'] } }), metadata);
    assert.equal(editPart({ ...row, view: { part: 'covers' }, summary: { filled: 1 } }), 'covers');
    assert.equal(editPart({ ...row, summary: { covers: ['old'] } }), null);
  });
}

test('other conversation types keep their own labels', () => {
  for (const kind of ['library', 'reader', 'covers', 'series-covers', 'batch', 'metadata']) {
    assert.equal(activityKind({ kind, summary: { drawn: 3 } }), kind);
  }
});

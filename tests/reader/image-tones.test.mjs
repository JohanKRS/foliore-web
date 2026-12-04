// The reader's picture tones (assets/reader/image-tones.js): which pictures count as drawings in
// one ink, and the colour matrices that print them on each theme's page.
//   node --test tests/reader/*.test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../assets/reader/image-tones.js', import.meta.url), 'utf8');
function sample(pixel, width = 64, height = 64) {
  const data = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y++) for (let x = 0; x < width; x++) data.set(pixel(x, y), (y * width + x) * 4);
  return { data, width, height };
}
const inside = (x, y) => x > 5 && x < 58 && y > 5 && y < 58;
const lines = (ink, paper = [255, 255, 255, 255]) => sample((x, y) => (inside(x, y) && (x % 7 === 0 || y % 11 === 0) ? ink : paper));
const drawing = lines([25, 25, 25, 255]);

// Just enough of a document for the svg that holds the filters.
function fakeDocument() {
  const element = (name) => {
    const node = {
      name, attributes: {}, children: [], style: {}, isConnected: false,
      setAttribute(key, value) { this.attributes[key] = String(value); },
      getAttribute(key) { return this.attributes[key] ?? null; },
      append(...nodes) { for (const child of nodes) { child.isConnected = true; this.children.push(child); } },
      replaceChildren(...nodes) { this.children = []; this.append(...nodes); },
      querySelector(selector) { return this.children.find((child) => `#${child.id}` === selector) || null; },
    };
    return node;
  };
  const body = element('body');
  body.isConnected = true;
  return { body, createElementNS: (ns, name) => element(name), createElement: element, addEventListener() {} };
}
const document = fakeDocument();
const context = { document };
context.window = context;
runInNewContext(source, context);
const { inkPaper, isInkDrawing, css, steps } = context.FolioreImageTone;

test('finds drawings in one ink on white or transparent paper', () => {
  assert.deepEqual([...inkPaper(drawing)], [255, 255, 255]);
  assert.equal(isInkDrawing(sample((x, y) => (inside(x, y) && x % 7 === 0 ? [30, 30, 30, 255] : [0, 0, 0, 0]))), true);
});

test('reads a scanned page against its own cream paper', () => {
  const paper = inkPaper(lines([40, 34, 30, 255], [243, 237, 224, 255]));
  assert.deepEqual([...paper], [244, 236, 224]);
});

test('keeps a drawing in one coloured ink, not a picture in several colours', () => {
  assert.equal(isInkDrawing(lines([92, 58, 30, 255])), true);
  assert.equal(isInkDrawing(lines([30, 50, 140, 255])), true);
  const several = sample((x, y) => (inside(x, y) && x % 7 === 0 ? (y < 32 ? [180, 35, 20, 255] : [30, 60, 170, 255]) : [255, 255, 255, 255]));
  assert.equal(isInkDrawing(several), false);
});

test('finds a dense decorated initial, as long as its strokes are sharp', () => {
  const initial = sample((x, y) => (inside(x, y) && (x + y) % 4 < 2 ? [10, 10, 10, 255] : [255, 255, 255, 255]));
  assert.equal(isInkDrawing(initial), true);
  const softened = sample((x, y) => (inside(x, y) && (x + y) % 6 === 0 ? [10, 10, 10, 255] : inside(x, y) ? [150, 150, 150, 255] : [255, 255, 255, 255]));
  assert.equal(isInkDrawing(softened), false);
});

test('keeps colourful illustrations, photographs, dark or coloured paper and blank images as they are', () => {
  const color = sample((x, y) => (inside(x, y) && x % 7 === 0 ? [180, 35, 20, 255] : [255, 255, 255, 255]));
  color.data.set([30, 160, 40, 255], (20 * 64 + 21) * 4);
  for (let y = 6; y < 58; y++) for (let x = 6; x < 58; x++) if (x % 9 === 0) color.data.set([30, 140, 40, 255], (y * 64 + x) * 4);
  const photograph = sample((x, y) => { const v = inside(x, y) ? 110 + ((x * 3 + y) % 110) : 255; return [v, v, v, 255]; });
  const sepiaPhotograph = sample((x, y) => { const v = 60 + ((x * 3 + y) % 150); return [v + 20, v, v * .7, 255]; });
  const bluePaper = lines([25, 25, 25, 255], [200, 220, 250, 255]);
  for (const input of [color, photograph, sepiaPhotograph, bluePaper, sample(() => [30, 30, 30, 255]), sample(() => [255, 255, 255, 255]), sample(() => [0, 0, 0, 0])]) {
    assert.equal(isInkDrawing(input), false);
  }
});

test('rejects tiny or incomplete samples', () => {
  assert.equal(isInkDrawing(sample(() => [0, 0, 0, 255], 2, 2)), false);
  assert.equal(isInkDrawing({ width: 64, height: 64, data: [] }), false);
});

test('prints every picture but the cover on sepia, and only drawings on the white and dark pages', () => {
  const sepia = css('paper', true, '#f7f2e8');
  assert.match(sepia, /:is\(img,image\):not\(\[data-foliore-cover\],\[data-foliore-cover\] \*\)\{filter:url\(#foliore-page\)!important\}/);
  assert.match(sepia, /\.foliore-ink\{filter:var\(--foliore-ink\)!important\}/);
  for (const theme of ['light', 'dark']) {
    const rules = css(theme, true, theme === 'dark' ? '#191c1b' : '#ffffff');
    assert.doesNotMatch(rules, /foliore-page/);
    assert.match(rules, /\.foliore-ink\{filter:var\(--foliore-ink\)!important\}/);
  }
  assert.equal(css('dark', false, '#191c1b'), '');
  assert.equal(css('paper', false, '#f7f2e8'), '');
  // No blend modes: they need a backdrop that a page turned by a transform does not give.
  assert.doesNotMatch(sepia + css('dark', true, '#191c1b'), /mix-blend-mode/);
});

test('keeps the filters in one svg in the body, rebuilt for each theme', () => {
  css('dark', true, '#191c1b');
  const svg = document.body.children.find((child) => child.id === 'foliore-tones');
  assert.ok(svg);
  const filter = svg.querySelector('#foliore-ink-255-255-255');
  assert.equal(filter.getAttribute('color-interpolation-filters'), 'sRGB');
  assert.deepEqual(filter.children.map((step) => step.getAttribute('type')), ['matrix', 'matrix', 'hueRotate', 'matrix']);
  css('paper', true, '#f7f2e8');
  assert.equal(document.body.children.filter((child) => child.id === 'foliore-tones').length, 1);
  assert.deepEqual(filter.children.map((step) => step.getAttribute('type')), ['matrix', 'matrix']);
  assert.equal(svg.querySelector('#foliore-page').children[0].getAttribute('values').split(' ').slice(0, 1)[0], '0.9686');
});

// What the browser does with the filter's colour matrices, for one colour (0–255).
function run(list, color) {
  let value = color.map((c) => c / 255);
  for (const step of list) {
    const m = step === 'hue'
      ? [-.574, 1.43, .144, 0, 0, .426, .43, .144, 0, 0, .426, 1.43, -.856, 0, 0]
      : step.split(' ').map(Number);
    value = [0, 1, 2].map((row) => Math.min(1, Math.max(0, m[row * 5] * value[0] + m[row * 5 + 1] * value[1] + m[row * 5 + 2] * value[2] + m[row * 5 + 4])));
  }
  return value.map((c) => Math.round(c * 255));
}
const near = (actual, expected, margin = 2) => actual.every((value, i) => Math.abs(value - expected[i]) <= margin);

test('on sepia, white disappears into the page and black stays black', () => {
  css('paper', true, '#f7f2e8');
  assert.deepEqual(run(steps(null), [255, 255, 255]), [247, 242, 232]);
  assert.deepEqual(run(steps(null), [0, 0, 0]), [0, 0, 0]);
  assert.deepEqual(run(steps([244, 236, 224]), [243, 237, 224]), [247, 242, 232]);
});

test('on the dark page, the paper becomes the page and the strokes turn light in their own hue', () => {
  for (const page of ['#191c1b', '#0f1110']) {
    css('dark', true, page);
    const background = [1, 3, 5].map((i) => parseInt(page.slice(i, i + 2), 16));
    assert.ok(near(run(steps([255, 255, 255]), [255, 255, 255]), background));
    assert.ok(near(run(steps([244, 236, 224]), [242, 236, 222]), background));
    const stroke = run(steps([255, 255, 255]), [0, 0, 0]);
    assert.ok(stroke.every((value) => value > 220), `light strokes: ${stroke}`);
    const brown = run(steps([255, 255, 255]), [92, 58, 30]);
    assert.ok(brown[0] > brown[1] && brown[1] > brown[2] && brown[2] > 90, `a light brown: ${brown}`);
  }
  // Any other picture keeps its colours away from the sepia page.
  assert.deepEqual(run(steps(null), [12, 130, 240]), [12, 130, 240]);
});

test('on the white page, only the paper of a scan is cleaned', () => {
  css('light', true, '#ffffff');
  assert.deepEqual(run(steps([244, 236, 224]), [243, 237, 224]), [255, 255, 255]);
  assert.ok(near(run(steps([244, 236, 224]), [40, 34, 30]), [42, 37, 34], 3));
});

function observerFixture() {
  const tasks = [], events = {}, images = [];
  let reads = 0, selected;
  const widths = [];
  const canvas = {
    set width(n) { widths.push(n); },
    set height(n) {},
    getContext: () => ({ drawImage(image) { selected = image; }, getImageData() { reads++; if (selected.fail) throw Error('Unsupported image'); return drawing; } }),
  };
  const ctx = {
    setTimeout: (task) => tasks.push(task),
    document: { createElement: () => canvas, addEventListener: (name, callback) => { events[name] = callback; } },
    getComputedStyle: (image) => ({ filter: image.filter || 'none', mixBlendMode: 'normal' }),
  };
  ctx.window = ctx;
  runInNewContext(source, ctx);
  function image(src, extra = {}) {
    const classes = new Set(), properties = {};
    const value = {
      tagName: 'IMG', src, currentSrc: src, complete: true, naturalWidth: 4000, naturalHeight: 3000, isConnected: true,
      closest() { return this.cover ? this : null; },
      classList: { toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); }, remove: (name) => classes.delete(name), contains: (name) => classes.has(name) },
      style: { setProperty: (name, v) => { properties[name] = v; } },
      classes, properties, ...extra,
    };
    images.push(value);
    return value;
  }
  return {
    image, events, reads: () => reads, widths: () => widths,
    flush() { while (tasks.length) tasks.shift()(); },
    observe: () => ctx.FolioreImageTone.observe({ querySelectorAll: () => images }),
  };
}

test('analyzes a repeated picture once, in small samples, outside the first call', () => {
  const f = observerFixture(), a = f.image('drawing.png'), b = f.image('drawing.png');
  f.observe();
  assert.equal(f.reads(), 0);
  f.flush();
  assert.equal(f.reads(), 1);
  assert.deepEqual(f.widths(), [96]);
  for (const image of [a, b]) {
    assert.ok(image.classes.has('foliore-ink'));
    assert.equal(image.properties['--foliore-ink'], 'url(#foliore-ink-255-255-255)');
  }
});

test('never samples covers, animated GIFs, or pictures the book already filters', () => {
  const f = observerFixture();
  f.image('cover.png', { cover: true });
  f.image('animation.gif');
  f.image('data:image/gif;base64,R0lGODlh');
  f.image('styled.png', { filter: 'sepia(1)' });
  f.observe();
  f.flush();
  assert.equal(f.reads(), 0);
});

test('samples a picture already carrying the sepia page filter', () => {
  const f = observerFixture(), image = f.image('drawing.png', { filter: 'url("#foliore-page")' });
  f.observe();
  f.flush();
  assert.ok(image.classes.has('foliore-ink'));
});

test('waits for loading and leaves a failed analysis harmless', () => {
  const f = observerFixture(), loading = f.image('late.png', { complete: false }), failed = f.image('failed.png', { fail: true });
  f.observe();
  f.flush();
  assert.equal(failed.classes.size, 0);
  assert.equal(loading.classes.size, 0);
  loading.complete = true;
  loading.closest = (selector) => (selector === '.foliore-chapter' ? {} : null);
  f.events.load({ target: loading });
  f.flush();
  assert.ok(loading.classes.has('foliore-ink'));
});

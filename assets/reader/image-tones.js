(() => {
  'use strict';
  // The book's pictures take on the reading theme. On the sepia page every picture is printed on
  // the paper (multiply), so a white background disappears and colours keep their look. On the
  // dark page, drawings in one ink (line art, engravings, ornaments, decorated initials, in black
  // or in one colour, on white or on the cream of a scanned page) turn light on the dark paper and
  // keep their hue; photographs and coloured pictures keep their colours. On the white page only
  // the paper of those drawings is cleaned to white. Covers are left alone, ambiguous pictures
  // count as photographs, and the book's files are never changed.
  //
  // The effects are SVG colour matrices, not mix-blend-mode: in pages mode the chapter moves with
  // a transform, which isolates it from the page's background, so a blend had nothing to blend
  // with (white boxes on sepia, black ones on the dark page). On a plain page colour, multiply and
  // invert + screen are the same per-channel maps, and a filter works wherever the picture is.

  const NS = 'http://www.w3.org/2000/svg';
  // How much of the inverted drawing shows over the dark page, as in the app (opacity .88).
  const DARK_INK = .88;
  // A picture this light on the edges, and this close to grey, can be paper.
  const PAPER_LIGHT = 190, PAPER_TINT = 40;

  /**
   * The paper [r, g, b] of a drawing in one ink, or null for anything else.
   * Deliberately conservative: an ambiguous picture keeps its colours on the dark page.
   */
  function inkPaper({data, width, height}) {
    const count = width * height;
    if (width < 12 || height < 12 || data.length !== count * 4) return null;
    // Transparent margins are equivalent to white paper for classification only.
    const rgb = new Float32Array(count * 3);
    for (let p = 0; p < count; p++) {
      const alpha = data[p * 4 + 3] / 255;
      for (let c = 0; c < 3; c++) rgb[p * 3 + c] = data[p * 4 + c] * alpha + 255 * (1 - alpha);
    }
    const edge = [];
    for (let x = 0; x < width; x++) edge.push(x, (height - 1) * width + x);
    for (let y = 1; y < height - 1; y++) edge.push(y * width, y * width + width - 1);
    // The paper is what most of the edge shows: white, or the cream or grey of a scanned page.
    const paper = [0, 1, 2].map(c => {
      const values = edge.map(p => rgb[p * 3 + c]).sort((a, b) => a - b);
      return values[values.length >> 1];
    });
    const lightest = Math.max(...paper), darkest = Math.min(...paper);
    if (darkest < PAPER_LIGHT || lightest - darkest > PAPER_TINT) return null;
    // Each colour is read against the paper, so a cream page counts as white, as it was printed.
    const gain = paper.map(value => 255 / value);
    // On white paper the app's tested tolerance; a scan's tint and grain need a little more.
    const tolerance = darkest >= 240 ? 16 : 28;
    let blank = 0, blankEdge = 0, ink = 0, midtones = 0, colored = 0, hueX = 0, hueY = 0;
    const isBlank = new Uint8Array(count);
    for (let p = 0; p < count; p++) {
      const r = Math.min(255, rgb[p * 3] * gain[0]), g = Math.min(255, rgb[p * 3 + 1] * gain[1]), b = Math.min(255, rgb[p * 3 + 2] * gain[2]);
      const low = Math.min(r, g, b), high = Math.max(r, g, b), light = (r + g + b) / 3;
      if (low >= 240) { blank++; isBlank[p] = 1; }
      // Dark strokes, in black or in a deep colour.
      if (high < 100 || light < 90) ink++;
      if (light >= 100 && light < 230) midtones++;
      if (high - low > tolerance) {
        colored++;
        // The direction of its hue, to tell one coloured ink from several colours.
        const x = r - (g + b) / 2, y = .866 * (g - b), length = Math.hypot(x, y) || 1;
        hueX += x / length; hueY += y / length;
      }
    }
    for (const p of edge) blankEdge += isBlank[p];
    // Grey ink, or one ink colour (its hues within about 25° of each other).
    const oneInk = colored / count <= .005 || Math.hypot(hueX, hueY) / colored >= .9;
    // Line art and engravings are mostly paper; a decorated initial or a woodcut can be dense,
    // but its strokes stay sharp where a photograph is mostly midtones.
    const sparse = blank / count >= .55 && midtones <= ink * 5;
    const dense = blank / count >= .3 && midtones <= ink * 1.5;
    if (!(oneInk && (sparse || dense) && blankEdge / edge.length >= .9 && ink / count >= .005)) return null;
    // Rounded, so the pictures of one book share a few filters.
    return paper.map(value => Math.min(255, Math.round(value / 4) * 4));
  }
  const isInkDrawing = sample => inkPaper(sample) !== null;

  // The page and the filters that print the pictures on it, in an svg of their own in the body.
  const state = {theme:'paper', page:[247, 242, 232], enabled:true};
  let defs = null;
  const papers = new Set(['255,255,255']);
  const unit = value => Math.round(value * 10000) / 10000;
  const diagonal = (scale, offset = [0, 0, 0]) => [
    scale[0], 0, 0, 0, offset[0], 0, scale[1], 0, 0, offset[1], 0, 0, scale[2], 0, offset[2], 0, 0, 0, 1, 0,
  ].map(unit).join(' ');
  function hexColor(value) {
    const match = /^#?([0-9a-f]{6})$/i.exec(String(value || '').trim());
    if (!match) return null;
    const number = parseInt(match[1], 16);
    return [(number >> 16) & 255, (number >> 8) & 255, number & 255];
  }
  /** The colour matrices, in order, for a drawing on this paper, or for any other picture (paper null). */
  function steps(paper) {
    const page = state.page.map(value => value / 255);
    // Any other picture is printed on the sepia page only (an empty filter would hide it).
    if (!paper) return [diagonal(state.theme === 'paper' ? page : [1, 1, 1])];
    // The paper, and a little of its grain, becomes white; the strokes stay as they are.
    const result = [diagonal(paper.map(value => 255 / Math.max(1, value - 6)))];
    if (state.theme === 'paper') result.push(diagonal(page));
    if (state.theme === 'dark') {
      // Invert, turn the hue back, then screen over the dark page: the paper becomes the page and
      // the strokes light, in their own colour.
      result.push(diagonal([-1, -1, -1], [1, 1, 1]), 'hue', diagonal(page.map(value => DARK_INK * (1 - value)), page));
    }
    return result;
  }
  function fill(filter, paper) {
    filter.replaceChildren(...steps(paper).map(values => {
      const matrix = document.createElementNS(NS, 'feColorMatrix');
      matrix.setAttribute('type', values === 'hue' ? 'hueRotate' : 'matrix');
      matrix.setAttribute('values', values === 'hue' ? '180' : values);
      return matrix;
    }));
  }
  function filterFor(id, paper) {
    let filter = defs.querySelector('#' + id);
    if (!filter) {
      filter = document.createElementNS(NS, 'filter');
      filter.id = id;
      // The blend modes it stands for work on sRGB values; the picture's own box is enough.
      filter.setAttribute('color-interpolation-filters', 'sRGB');
      for (const [name, value] of [['x', '0'], ['y', '0'], ['width', '1'], ['height', '1']]) filter.setAttribute(name, value);
      defs.append(filter);
    }
    fill(filter, paper);
  }
  const inkId = paper => 'foliore-ink-' + paper.join('-');
  function refresh() {
    if (!document.body) return;
    if (!defs || !defs.isConnected) {
      defs = document.createElementNS(NS, 'svg');
      defs.id = 'foliore-tones';
      defs.setAttribute('aria-hidden', 'true');
      defs.setAttribute('focusable', 'false');
      // Not display:none: some browsers then ignore the filters inside.
      defs.setAttribute('style', 'position:absolute!important;width:0!important;height:0!important;overflow:hidden!important;pointer-events:none!important');
      document.body.append(defs);
    }
    filterFor('foliore-page', null);
    for (const key of papers) filterFor(inkId(key.split(',').map(Number)), key.split(',').map(Number));
  }
  function usePaper(image, paper) {
    const key = paper.join(',');
    if (!papers.has(key)) {
      papers.add(key);
      if (defs) filterFor(inkId(paper), paper);
    }
    image.style.setProperty('--foliore-ink', `url(#${inkId(paper)})`);
  }

  // Looking at the pictures: a small sample of each, one at a time while the page is idle.
  const results = new Map(), seen = new WeakMap(), queue = [];
  let pending = false, canvas, observer = null, loadBound = false;
  const schedule = () => {
    if (pending || !queue.length) return;
    pending = true;
    if (window.requestIdleCallback) window.requestIdleCallback(analyze, {timeout:200});
    else setTimeout(analyze, 0);
  };
  const sourceOf = image => image.tagName === 'IMG' ? image.currentSrc || image.src
    : image.href?.baseVal || image.getAttribute('href') || image.getAttribute('xlink:href') || '';
  function analyze() {
    pending = false;
    while (queue.length) {
      const {image, source, pixels} = queue.shift();
      if (!image.isConnected || sourceOf(image) !== source) continue;
      let paper = results.get(source);
      if (paper === undefined) {
        paper = null;
        try {
          canvas ??= document.createElement('canvas');
          const scale = Math.min(1, 96 / Math.max(pixels.naturalWidth, pixels.naturalHeight));
          // Reset also clears a tainted canvas after an unsupported resource.
          canvas.width = Math.max(1, Math.round(pixels.naturalWidth * scale));
          canvas.height = Math.max(1, Math.round(pixels.naturalHeight * scale));
          const context = canvas.getContext('2d', {willReadFrequently:true});
          // Sampling without interpolation preserves the ink/paper distribution of fine lines.
          context.imageSmoothingEnabled = false;
          context.drawImage(pixels, 0, 0, canvas.width, canvas.height);
          paper = inkPaper(context.getImageData(0, 0, canvas.width, canvas.height));
        } catch (_) { /* Failed analysis must never interfere with reading. */ }
        if (results.size >= 128) results.delete(results.keys().next().value);
        results.set(source, paper);
      }
      if (paper) usePaper(image, paper);
      image.classList.toggle('foliore-ink', !!paper);
      break;
    }
    schedule();
  }
  // Styles of the book's own that already change a picture; ours are left out.
  const styled = css => (css.filter !== 'none' && !css.filter.includes('#foliore-')) || css.mixBlendMode !== 'normal';
  function enqueueBatch(images) {
    const candidates = [];
    for (const image of images) {
      const isImg = image.tagName === 'IMG';
      if (isImg ? !image.complete || !image.naturalWidth : image.tagName !== 'image') continue;
      const source = sourceOf(image);
      if (!source || seen.get(image) === source) continue;
      seen.set(image, source);
      if (image.classList.contains('foliore-ink')) image.classList.remove('foliore-ink');
      if (image.closest('[data-foliore-cover]') || /(?:^data:image\/gif[;,]|\.gif(?:[?#]|$))/i.test(source)) continue;
      candidates.push({image, source, isImg});
    }
    if (!candidates.length) return;
    // Batch style reads after any class removals to avoid read/write layout thrashing.
    for (const item of candidates) {
      if (styled(getComputedStyle(item.image))) continue;
      if (item.isImg) { queue.push({image:item.image, source:item.source, pixels:item.image}); continue; }
      // A picture drawn by an svg is read from its file.
      const pixels = new Image();
      pixels.onload = () => {
        if (!pixels.naturalWidth) return;
        queue.push({image:item.image, source:item.source, pixels}); schedule();
      };
      pixels.src = item.source;
    }
    schedule();
  }
  const inChapter = target => (target?.tagName === 'IMG' || target?.tagName === 'image') && target.closest?.('.foliore-chapter');
  function ensureShared() {
    if (typeof IntersectionObserver !== 'undefined') {
      if (!observer) {
        // Analyze nearby pages, not every illustration in a long chapter at once.
        observer = new IntersectionObserver(entries => {
          const visible = [];
          for (const entry of entries) if (entry.isIntersecting) visible.push(entry.target);
          if (visible.length) enqueueBatch(visible);
        }, {rootMargin:'100% 100%'});
      }
      if (!loadBound) {
        loadBound = true;
        document.addEventListener('load', event => {
          const target = event.target;
          if (inChapter(target)) { observer.unobserve(target); observer.observe(target); }
        }, true);
      }
    } else if (!loadBound) {
      loadBound = true;
      document.addEventListener('load', event => { if (inChapter(event.target)) enqueueBatch([event.target]); }, true);
    }
  }
  function observe(root) {
    ensureShared();
    const images = [...root.querySelectorAll('img, svg image')];
    if (observer) {
      images.forEach(image => observer.observe(image));
      return () => { images.forEach(image => observer.unobserve(image)); };
    }
    enqueueBatch(images);
    return () => {};
  }

  /**
   * The style for the theme, with its page colour (#rrggbb); the filters follow it. Nothing when
   * the adaptation is off.
   */
  function css(theme, enabled, background) {
    state.theme = ['paper', 'light', 'dark'].includes(theme) ? theme : 'paper';
    state.enabled = enabled !== false;
    state.page = hexColor(background) || {paper:[247, 242, 232], light:[255, 255, 255], dark:[25, 28, 27]}[state.theme];
    if (!state.enabled) return '';
    refresh();
    const pictures = '#foliore-content :is(img,image):not([data-foliore-cover],[data-foliore-cover] *)';
    const drawings = `${pictures}.foliore-ink{filter:var(--foliore-ink)!important}`;
    return state.theme === 'paper' ? `${pictures}{filter:url(#foliore-page)!important}${drawings}` : drawings;
  }
  window.FolioreImageTone = {inkPaper, isInkDrawing, observe, css, steps};
})();

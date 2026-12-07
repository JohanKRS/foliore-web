(() => {
  'use strict';
  let lastLocator = null, resizeAnchor = null, layoutVersion = 0;
  let pageWidth = 1, columnGap = 0;
  let options = {}, page = 0, pages = 1, ready = false, suppress = true, timer = 0, touch = null, revealTimer = 0, query = '';
  const fixed = document.body.dataset.folioreFixed === 'true';
  const textDirection = getComputedStyle(document.body).direction;
  const content = document.createElement('main'); content.id = 'foliore-content';
  const viewport = document.createElement('div'); viewport.id = 'foliore-viewport';
  // Every chapter in the document is a block of #foliore-content, starting with the document's own.
  // When scrolling, the chapters around it join the same document as the reader nears them, so the
  // whole book reads as one scroll: the runtime asks the host for them (need) and the host answers
  // with attach(). In pages mode and in fixed layout the document holds one chapter.
  let primary = document.createElement('div');
  [...document.body.childNodes].filter(n => n.nodeName !== 'SCRIPT').forEach(n => primary.appendChild(n));
  // The cover page's mark goes with its chapter, not with the document the scroll adds others to.
  if (document.body.hasAttribute('data-foliore-cover')) { primary.dataset.folioreCover = 'true'; document.body.removeAttribute('data-foliore-cover'); }
  content.append(primary);
  viewport.append(content); document.body.prepend(viewport);
  // Measure a fixed viewport, not the document's transient overflow width while images load.
  if (!fixed) { viewport.style.setProperty('position', 'fixed', 'important'); viewport.style.setProperty('inset', '0', 'important'); }
  const scroller = () => fixed ? (document.scrollingElement || document.documentElement) : viewport;
  const paginated = () => options.mode === 'pages' && !fixed;
  const flowing = () => options.mode !== 'pages' && !fixed;
  const style = document.getElementById('foliore-style');
  const chapters = new WeakMap();
  const blocks = () => [...content.children];
  const blockFor = href => href ? blocks().find(block => block.dataset.href === href) || null : null;
  // ends: no chapter can join in that direction; pending: the chapter asked for and not answered yet.
  const ends = {'-1': false, '1': false}, pending = {'-1': null, '1': null};
  let pendingTimer = 0, owed = 0, owedAt = 0, stepTimer = 0, fillFrame = 0, liveFrame = 0;
  // The cover opens no viewer: it is the book's first page, where a tap turns the page.
  const isCover = image => !!image.closest?.('[data-foliore-cover]');
  // Images open in a viewer only when the host names one (imageOpenLabel); otherwise a tap on one is a tap on the page.
  const viewer = () => !!options.imageOpenLabel;
  function mark(image) {
    if (isCover(image) || !viewer()) return;
    image.setAttribute('role', 'button'); image.setAttribute('tabindex', '0');
    image.setAttribute('aria-label', [options.imageOpenLabel, image.getAttribute('alt')].filter(Boolean).join(': '));
  }
  function prepareBlock(block, href) {
    block.classList.add('foliore-chapter'); block.dataset.href = href || '';
    if (!fixed) block.querySelectorAll('table').forEach(table => {
      const frame = document.createElement('div'); frame.className = 'foliore-table'; table.replaceWith(frame); frame.append(table);
    });
    const images = [...block.querySelectorAll('img,svg image')];
    images.forEach(mark);
    chapters.set(block, {images, text:null, nodes:null, dispose:null});
  }
  function activateBlock(block) {
    if (!fixed) {
      // Batch getComputedStyle reads before adding classes to avoid layout thrashing.
      const raised = [];
      block.querySelectorAll('img').forEach(image => {
        for (let node = image; node && node !== block && /^[\s"'“”‘’«»‹›„‚]*$/.test(node.textContent); node = node.parentElement) {
          const css = getComputedStyle(node);
          if (css.float === 'none') continue;
          // A raised floating initial can start in the previous column even with break-inside:avoid.
          if (parseFloat(css.marginTop) < 0) raised.push(node);
          break;
        }
      });
      raised.forEach(node => node.classList.add('foliore-raised-image'));
    }
    const data = chapters.get(block);
    if (data) data.dispose = FolioreImageTone.observe(block);
  }
  function disposeBlock(block) {
    const data = chapters.get(block);
    if (data?.dispose) { data.dispose(); data.dispose = null; }
    block.remove();
  }
  prepareBlock(primary, document.body.dataset.folioreHref);
  activateBlock(primary);
  function resetOuterScroll() {
    if (fixed) return;
    for (const node of [document.documentElement, document.body]) {
      if (node.scrollLeft) node.scrollLeft = 0;
      if (node.scrollTop) node.scrollTop = 0;
    }
    if (viewport.scrollLeft) viewport.scrollLeft = 0;
    if (paginated() && viewport.scrollTop) viewport.scrollTop = 0;
  }
  function showPage() {
    // Translation has no scroll range to clamp the last page or pan during text selection.
    content.style.setProperty('transform', `translateX(${-page * pageWidth}px)`, 'important');
    resetOuterScroll();
  }
  const scrollTo = (x, y, smooth = false) => scroller().scrollTo({left:x, top:y, behavior:smooth ? 'smooth' : 'instant'});
  function openImage(target) {
    if (!viewer()) return false;
    const image = target.closest?.('img,image'), block = image?.closest?.('.foliore-chapter');
    const index = block ? chapters.get(block)?.images.indexOf(image) ?? -1 : -1;
    if (index < 0 || isCover(image)) return false;
    const source = image.currentSrc || image.src || '';
    // Data images are recovered from the bounded publication document on the native side.
    send({event:'image', index, href:source.startsWith('https://') && source.length <= 4096 ? source : '', chapter:block.dataset.href});
    return true;
  }
  function send(value) { if (window.FolioreBridge) window.FolioreBridge.message(JSON.stringify(value)); }
  function nodes(block) {
    const data = chapters.get(block);
    if (data?.nodes) return data.nodes;
    const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT, {acceptNode(n) {
      return n.parentElement && !n.parentElement.closest('script,style,nav,noscript,iframe,object,mark[data-foliore-hidden]') ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
    }});
    const result = []; let n; while ((n = walker.nextNode())) result.push(n);
    if (data) data.nodes = result;
    return result;
  }
  function allText(block) { const data = chapters.get(block); return data ? data.text ??= nodes(block).map(n => n.textContent).join('') : ''; }
  // The chapter being read: the one at the reading line, near the top of the screen.
  function current() {
    const list = blocks();
    if (!flowing() || list.length < 2) return list[0];
    const line = viewport.scrollTop + (options.margin || 0) + 8;
    let found = list[0];
    for (const block of list) { if (block.offsetTop <= line) found = block; else break; }
    return found;
  }
  function caretAtPoint(x, y) {
    if (document.caretRangeFromPoint) {
      const range = document.caretRangeFromPoint(x, y);
      return range ? {node:range.startContainer, offset:range.startOffset} : null;
    }
    if (document.caretPositionFromPoint) {
      const pos = document.caretPositionFromPoint(x, y);
      return pos ? {node:pos.offsetNode, offset:pos.offset} : null;
    }
    return null;
  }
  function currentOffset(block) {
    const inset = Math.max(options.margin, (innerWidth - 720) / 2) + 8;
    const x = Math.max(8, Math.min(innerWidth - 8, textDirection === 'rtl' ? innerWidth - inset : inset)), y = Math.min(innerHeight - 8, options.margin + 8);
    const list = nodes(block);
    const caret = caretAtPoint(x, y);
    if (caret && caret.node?.nodeType === Node.TEXT_NODE && block.contains(caret.node)) {
      let offset = 0; for (const n of list) { if (n === caret.node) {
        let start = caret.offset;
        while (start > 0 && !/\s/.test(n.textContent[start - 1]) && caret.offset - start < 40) start--;
        return offset + start;
      } offset += n.length; }
    }
    let offset = 0;
    const r = document.createRange();
    let lastParent = null, lastTableRect = null;
    for (const n of list) {
      if (n.textContent.trim()) {
        r.selectNodeContents(n); const rects = r.getClientRects();
        const parent = n.parentElement;
        if (parent !== lastParent) { lastParent = parent; lastTableRect = parent.closest('.foliore-table')?.getBoundingClientRect() || null; }
        const left = Math.max(0, lastTableRect?.left || 0), top = Math.max(0, lastTableRect?.top || 0);
        const right = Math.min(innerWidth, lastTableRect?.right ?? innerWidth), bottom = Math.min(innerHeight, lastTableRect?.bottom ?? innerHeight);
        if (left < right && top < bottom) {
          for (let i = 0; i < rects.length; i++) {
            const box = rects[i];
            if (box.bottom > top && box.top < bottom && box.right > left && box.left < right) return offset;
          }
        }
      }
      offset += n.length;
    }
    return 0;
  }
  function maxScroll() { return Math.max(0, scroller().scrollHeight - innerHeight); }
  // A chapter's scroll range: from its first line at the top of the screen to its last at the bottom.
  function extent(block) {
    const margin = options.margin || 0;
    if (!flowing()) return {start:0, span:maxScroll()};
    const start = Math.max(0, block.offsetTop - margin);
    const end = Math.min(maxScroll(), block.offsetTop + block.offsetHeight + margin - innerHeight);
    return {start, span:Math.max(0, end - start)};
  }
  // The first frame shows the positioned page: until then the document is hidden (EpubPublication.sanitize).
  function reveal() { document.documentElement.classList.add('foliore-ready'); }
  function measure() { pages = paginated() ? Math.max(1, Math.ceil((content.scrollWidth + columnGap - 1) / pageWidth)) : 1; }
  function locator() {
    measure(); const block = current(), offset = currentOffset(block);
    let progression;
    if (paginated()) progression = pages > 1 ? page / (pages - 1) : 1;
    else {
      const {start, span} = extent(block), top = scroller().scrollTop;
      progression = span > 0 ? (top - start) / span : top >= start ? 1 : 0;
    }
    return {event:'position', href:block.dataset.href, chapters:blocks().map(b => b.dataset.href), progression:Math.max(0, Math.min(1, progression)),
      textOffset:offset, quote:allText(block).slice(offset, offset + 100), page:page + 1, pages};
  }
  function report(user, scrolled = false) {
    if (!ready) return;
    const next = locator();
    // Scrolling on changes the passage at the reading line. A chapter joining above, or an image loading,
    // only shifts the scroll offset under the same passage: that is not the reader moving on.
    if (user && scrolled && flowing() && lastLocator && next.href === lastLocator.href && next.textOffset === lastLocator.textOffset) user = false;
    if (user) resizeAnchor = null;
    lastLocator = next; send({...next, user:!!user});
  }
  function atOffset(block, offset, quote) {
    const list = nodes(block); const text = allText(block);
    if (quote && text.slice(offset, offset + quote.length) !== quote) {
      const next = text.indexOf(quote, Math.max(0, offset - 500));
      const anywhere = next >= 0 ? next : text.indexOf(quote); if (anywhere >= 0) offset = anywhere;
    }
    let count = 0;
    for (const n of list) {
      if (count + n.length > offset) {
        const r = document.createRange(); r.setStart(n, Math.max(0, offset - count)); r.setEnd(n, Math.min(n.length, offset - count + 1));
        const table = n.parentElement.closest('.foliore-table');
        if (table) { const a = r.getBoundingClientRect(), b = table.getBoundingClientRect(); table.scrollTop += a.top - b.top; table.scrollLeft += a.left - b.left; }
        return r.getBoundingClientRect();
      }
      count += n.length;
    }
    return null;
  }
  function byId(block, id) {
    const found = document.getElementById(id);
    if (found && block.contains(found)) return found;
    return [...block.querySelectorAll('[id]')].find(element => element.id === id) || null;
  }
  function goPosition(loc, fragment, user) {
    const version = layoutVersion;
    clearTimeout(stepTimer); stepTimer = 0;
    suppress = true; measure();
    let block = loc?.href ? blockFor(loc.href) : current();
    // A document that does not name its chapter holds just the one it was opened for.
    if (!block && !primary.dataset.href) block = primary;
    // Another chapter than the ones in this document: the host opens it.
    if (!block) { send({event:'missing', href:loc.href}); block = current(); loc = null; fragment = null; }
    const target = fragment && byId(block, fragment);
    const rect = target ? target.getBoundingClientRect() : loc && (loc.textOffset > 0 || loc.quote) ? atOffset(block, loc.textOffset || 0, loc.quote || '') : null;
    if (paginated()) {
      page = Math.max(0, Math.min(pages - 1, rect ? Math.floor((rect.left + page * pageWidth) / pageWidth) : Math.round((loc?.progression || 0) * (pages - 1))));
      showPage();
    } else {
      const {start, span} = extent(block);
      scrollTo(0, rect ? Math.max(0, rect.top + scroller().scrollTop - options.margin) : start + (loc?.progression || 0) * span);
    }
    reveal(); fill();
    setTimeout(() => { if (version !== layoutVersion) return; suppress = false; report(user); }, 120);
  }
  // Pages and fixed layout show one chapter: the one being read stays, the others leave.
  function keepOne(block) {
    blocks().forEach(other => { if (other !== block) disposeBlock(other); });
    primary = block;
    for (const direction of ['-1', '1']) { ends[direction] = false; pending[direction] = null; }
  }
  function configure(settings, loc, fragment, user, resizing = false) {
    // Shown anyway if laying the chapter out fails, rather than left hidden.
    clearTimeout(revealTimer); revealTimer = setTimeout(reveal, 1500);
    clearTimeout(stepTimer); stepTimer = 0;
    if (!resizing) resizeAnchor = null;
    const previous = ready ? locator() : null;
    const version = ++layoutVersion;
    options = settings; suppress = true; ready = false;
    if (!flowing() && blocks().length > 1) keepOne(blockFor(loc?.href) || blockFor(previous?.href) || primary);
    blocks().forEach(block => chapters.get(block)?.images.forEach(mark));
    const width = fixed ? innerWidth : viewport.clientWidth, height = fixed ? innerHeight : viewport.clientHeight;
    const palette = {paper:['#f7f2e8','#302b24'], light:['#ffffff','#202020'], dark:[options.darker ? '#0f1110' : '#191c1b','#e4e3dd']}[options.theme] || ['#f7f2e8','#302b24'];
    const m = Math.max(options.margin, (width - 720) / 2), vertical = options.margin;
    pageWidth = Math.max(1, width); columnGap = 2 * m;
    const colors = `html,body{background:${palette[0]}!important;color:${palette[1]}!important;}#foliore-viewport{background:${palette[0]}!important;}`;
    // Between two chapters of the scroll: room and a small mark, nothing to tap or wait for.
    const joined = flowing() ? `.foliore-chapter{display:flow-root!important}.foliore-chapter+.foliore-chapter{position:relative!important;margin-top:${4 * vertical + 48}px!important}.foliore-chapter+.foliore-chapter::before{content:"";position:absolute;left:50%;top:${-(2 * vertical + 28)}px;width:7px;height:7px;margin-left:-4px;border:1px solid ${palette[1]};opacity:.35;transform:rotate(45deg)}` : '';
    // The book's own formatting (Reading options › Use the book's formatting): its type, spacing and colours, at the size chosen.
    const typography = fixed ? '' : options.publisherStyles ? `#foliore-content{font-size:${options.fontSize}px}` : `#foliore-content{font-family:${options.font}!important;font-size:${options.fontSize}px!important;line-height:${options.lineHeight}!important;text-align:${options.justify ? 'justify' : 'start'}!important;}#foliore-content *:not(pre):not(code){font-family:inherit!important;line-height:inherit!important;color:inherit!important;background-color:transparent!important;}#foliore-content :is(p,div,span,section,article,li,td,th,blockquote,a,em,strong){font-size:inherit!important;}#foliore-content h1{font-size:1.5em!important;line-height:1.2!important}#foliore-content h2{font-size:1.3em!important;line-height:1.3!important}#foliore-content h3{font-size:1.15em!important}#foliore-content p{orphans:2;widows:2;}`;
    const layout = fixed ? 'html{overflow:auto}body{margin:0}#foliore-content{padding:0}' : options.mode === 'pages' ?
      `html,body{overflow:hidden!important;overflow:clip!important;margin:0!important;padding:0!important;width:100%!important;height:100%!important;overscroll-behavior:none!important}#foliore-viewport{position:fixed!important;inset:0!important;overflow:hidden!important;overflow:clip!important;direction:ltr!important;}#foliore-content{box-sizing:border-box!important;margin:${vertical}px ${m}px!important;padding:0!important;width:${Math.max(80, width-2*m)}px!important;height:${Math.max(80, height-2*vertical)}px!important;column-width:${Math.max(80, width-2*m)}px!important;column-gap:${2*m}px!important;column-fill:auto!important;overflow:visible!important;direction:ltr!important;transform:none!important}#foliore-content>*{direction:${textDirection}}` :
      `html,body{overflow:hidden!important;overflow:clip!important;margin:0!important;padding:0!important;width:100%!important;height:100%!important;overscroll-behavior:none!important}#foliore-viewport{position:fixed!important;inset:0!important;overflow-x:hidden!important;overflow-y:auto!important;}#foliore-content{box-sizing:border-box!important;padding:${vertical}px!important;max-width:${720 + 2*vertical}px!important;margin:0 auto!important;column-width:auto!important;height:auto!important;transform:none!important}`;
    const mediaWidth = Math.max(80, width - 2*m), mediaHeight = Math.max(80, height - 2*vertical);
    // The cover whole on one page: its picture as large as the page lets it be, nothing around it pushing it past the page's edge.
    const cover = `#foliore-content [data-foliore-cover] :is(div,p,section,figure,span,a){margin:0!important;padding:0!important;border:0!important;text-indent:0!important;text-align:center!important}#foliore-content [data-foliore-cover] :is(img,svg),#foliore-content :is(img,svg)[data-foliore-cover]{display:block!important;margin:0 auto!important;width:auto!important;height:auto!important;max-width:100%!important;max-height:${mediaHeight}px!important;object-fit:contain!important;break-inside:avoid!important}#foliore-content [data-foliore-cover] svg,#foliore-content svg[data-foliore-cover]{width:100%!important}`;
    const media = fixed ? '' : `#foliore-content :is(div,section,article,figure,aside,blockquote){max-width:100%!important;min-width:0!important;box-sizing:border-box!important}#foliore-content img,#foliore-content svg{max-width:100%!important;max-width:min(100%,${mediaWidth}px)!important;object-fit:contain}#foliore-content img{height:auto!important;max-height:${mediaHeight}px!important}#foliore-content .foliore-table{overflow:auto!important;max-height:${mediaHeight}px!important;break-inside:avoid!important}#foliore-content table{max-width:100%}#foliore-content pre{white-space:pre-wrap;overflow-wrap:anywhere}${cover}`;
    const floats = !fixed && options.mode === 'pages' ? '#foliore-content .foliore-raised-image{margin-top:0!important;break-inside:avoid!important}' : '';
    const illustrationStyle = FolioreImageTone.css(options.theme, options.adaptIllustrations !== false, palette[0]);
    // Links in the reader's gold, or (Reading options › Links as plain text) like the words around them:
    // no colour, underline, border, background, bold or italics of their own, the book's or the browser's
    // (bold or italic words inside a link stay, and a note's number stays raised). They still open.
    const linkStyle = options.plainLinks
      ? '#foliore-content a[href],#foliore-content a[href] *{color:inherit!important;text-decoration:none!important;background:none!important;border-bottom:0!important;box-shadow:none!important;-webkit-tap-highlight-color:transparent}#foliore-content a[href]{font-weight:inherit!important;font-style:inherit!important}'
      : `#foliore-content a[href]{color:${options.theme === 'dark' ? '#d7b17a' : '#95612c'}!important}`;
    style.textContent = `${colors}${joined}${layout}${typography}${media}${floats}${illustrationStyle}${linkStyle}::selection{background:#d7b17a66}#foliore-content mark.foliore-match{background:#e7c467!important;color:#211b12!important}`;
    content.style.removeProperty('transform');
    page = 0;
    resetOuterScroll();
    requestAnimationFrame(() => requestAnimationFrame(() => {
      if (version !== layoutVersion) return;
      ready = true; goPosition(loc || previous || {}, fragment, user);
    }));
  }
  // Asks for the chapters around the scroll while fewer than two screens of text remain on that side.
  function fill() {
    if (!ready || !flowing()) return;
    const list = blocks(), top = viewport.scrollTop, room = 2 * innerHeight;
    // The next chapter first: a chapter joining above needs room below to keep the passage in place.
    if (!ends[1] && !pending[1] && maxScroll() - top < room) need(1, list[list.length - 1]);
    if (!ends[-1] && !pending[-1] && top < room) need(-1, list[0]);
  }
  function need(direction, block) {
    if (!block.dataset.href) { ends[direction] = true; return; }
    pending[direction] = block.dataset.href;
    // An answer that never comes is asked for again on the next scroll.
    clearTimeout(pendingTimer); pendingTimer = setTimeout(() => { pending[-1] = pending[1] = null; }, 10000);
    send({event:'need', direction, href:block.dataset.href});
  }
  // Remembers each stylesheet a chapter brings, once: chapters usually share them.
  const sheets = new Set([...document.querySelectorAll('link[rel~="stylesheet"],style:not(#foliore-style):not(#foliore-boot)')].map(sheetKey));
  function sheetKey(element) {
    if (element.nodeName !== 'LINK') return 'style ' + element.textContent;
    try { return 'link ' + new URL(element.getAttribute('href'), document.baseURI).href; } catch (_) { return 'link ' + element.getAttribute('href'); }
  }
  function addStyles(markup) {
    for (const value of markup || []) {
      const holder = document.createElement('template'); holder.innerHTML = String(value);
      const element = holder.content.firstElementChild;
      if (!element || !/^(LINK|STYLE)$/.test(element.nodeName) || element.id === 'foliore-style' || element.id === 'foliore-boot') continue;
      const key = sheetKey(element);
      if (sheets.has(key)) continue;
      sheets.add(key);
      // Before the reader's own style, which has to win.
      style.before(element);
    }
  }
  // Moves the scroll by the height that changed above the passage being read, which stays where it is.
  // The browser's own scroll anchoring keeps it there afterwards, while images load above it.
  function keepPlace(anchor, change) {
    const before = anchor.offsetTop, top = viewport.scrollTop;
    viewport.style.setProperty('overflow-anchor', 'none', 'important');
    change();
    scrollOwed(top + (owed && top === owedAt ? owed : 0) + anchor.offsetTop - before);
    viewport.style.removeProperty('overflow-anchor');
  }
  // Near the end of a short chapter the scroll cannot go that far yet; the rest follows once a chapter joins below.
  function scrollOwed(target) {
    if (viewport.scrollTop !== target) viewport.scrollTop = target;
    owed = target - viewport.scrollTop; owedAt = viewport.scrollTop;
  }
  function attach(direction, from, fragment) {
    direction = direction < 0 ? -1 : 1;
    if (pending[direction] === from) pending[direction] = null;
    if (!ready || !flowing()) return;
    const list = blocks(), edge = direction < 0 ? list[0] : list[list.length - 1];
    // The document changed since the request: ask again from its present edges.
    if (!edge || edge.dataset.href !== from) { fill(); return; }
    if (!fragment || !fragment.href || blockFor(fragment.href)) { ends[direction] = true; return; }
    const block = document.createElement('div');
    if (fragment.lang) block.lang = fragment.lang;
    if (fragment.dir) block.dir = fragment.dir;
    if (fragment.className) block.className = fragment.className;
    if (fragment.cover) block.dataset.folioreCover = 'true';
    block.innerHTML = fragment.html || '';
    block.querySelectorAll('script').forEach(script => script.remove());
    addStyles(fragment.styles);
    prepareBlock(block, fragment.href);
    // Laid out in the document before its floats are measured; a chapter above is measured inside keepPlace, so the page stays put.
    if (direction > 0) { content.append(block); activateBlock(block); if (owed && viewport.scrollTop === owedAt) scrollOwed(owedAt + owed); }
    else keepPlace(edge, () => { content.prepend(block); activateBlock(block); });
    if (query) mark(block, 0);
    trim();
    // The host learns which chapters the document holds now.
    if (!suppress) report(false);
    fill();
  }
  // Chapters far behind the reader leave the document again, to keep it light.
  function trim() {
    const list = blocks();
    if (list.length <= 3) return;
    const reading = current(), top = viewport.scrollTop, far = 6 * innerHeight;
    const first = list[0], last = list[list.length - 1];
    if (first !== reading && first.offsetTop + first.offsetHeight < top - far) { keepPlace(list[1], () => disposeBlock(first)); ends[-1] = false; pending[-1] = null; }
    if (last !== reading && last.offsetTop > top + innerHeight + far) { disposeBlock(last); ends[1] = false; pending[1] = null; }
  }
  function mark(block, count) {
    const needle = query.toLowerCase();
    if (!needle) return count;
    let changed = false;
    for (const initial of [...nodes(block)]) {
      let node = initial;
      while (count <= 250) {
        const text = node.textContent;
        const lower = text.toLowerCase();
        // Avoid UTF-16 offset drift if lowercasing changed length.
        if (lower.length !== text.length) break;
        const i = lower.indexOf(needle);
        if (i < 0) break;
        const match = node.splitText(i);
        const rest = match.splitText(needle.length);
        const el = document.createElement('mark'); el.className = 'foliore-match';
        match.replaceWith(el); el.append(match);
        count++; changed = true;
        node = rest;
      }
      if (count > 250) break;
    }
    if (changed) { const data = chapters.get(block); if (data) data.nodes = null; }
    return count;
  }
  function step(direction) {
    if (!ready) return;
    if (paginated()) {
      measure(); const next = page + direction;
      if (next < 0 || next >= pages) send({event:'chapter', direction});
      else {
        page = next; suppress = true; showPage();
        const version = layoutVersion;
        clearTimeout(stepTimer);
        stepTimer = setTimeout(() => { stepTimer = 0; if (version !== layoutVersion) return; suppress = false; report(true); }, 40);
      }
    } else {
      const top = scroller().scrollTop, end = maxScroll();
      if ((direction < 0 && top <= 2) || (direction > 0 && top >= end - 2)) {
        // The scroll goes on by itself; past its true edge, the host turns to a chapter it could not join.
        if (fixed || ends[direction]) send({event:'chapter', direction}); else fill();
      } else scrollTo(0, Math.max(0, Math.min(end, top + direction * innerHeight * 0.85)), true);
    }
  }
  function describe(range, detail) {
    const text = range.toString().replace(/\s+/g, ' ').trim();
    const start = range.startContainer, element = start.nodeType === Node.TEXT_NODE ? start.parentElement : start;
    const block = element?.closest?.('.foliore-chapter');
    if (!text || !block) return null;
    let offset = 0;
    for (const n of nodes(block)) { if (n === start) { offset += range.startOffset; break; } if (start.nodeType !== Node.TEXT_NODE && start.contains(n)) break; offset += n.length; }
    const lines = [...range.getClientRects()].filter(r => r.width > 1 && r.height > 1);
    const box = range.getBoundingClientRect(), first = lines[0] || box, last = lines[lines.length - 1] || box;
    const found = {href:block.dataset.href, offset, text:text.slice(0, 2000), first:{left:first.left, right:first.right, top:first.top}, last:{bottom:last.bottom}};
    if (detail) {
      found.lines = lines.slice(0, 40).map(r => ({left:r.left, top:r.top, right:r.right, bottom:r.bottom}));
      found.lang = element.closest('[lang]')?.getAttribute('lang') || element.closest('[*|lang]')?.getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang') || '';
    }
    return found;
  }
  window.FolioreReader = {configure, step, attach, report:() => report(false), position:locator,
    flush:() => {
      if (stepTimer) { clearTimeout(stepTimer); stepTimer = 0; suppress = false; report(true); }
      if (timer) { clearTimeout(timer); timer = 0; report(true, true); }
    },
    seek:(value) => goPosition({progression:value}, null, true), go:(loc, fragment) => goPosition(loc, fragment, true),
    // The passage selected, for the host's "Ask the AI": its text, its chapter, where it starts in the chapter's text, and its lines on screen.
    selection() {
      const chosen = getSelection();
      if (!ready || !chosen || chosen.isCollapsed || !chosen.rangeCount) return null;
      return describe(chosen.getRangeAt(0));
    },
    // The same for a range of the host's own (a word marked by a long touch, for the dictionary), with its lines
    // and the language of the text there.
    describe(range) { return ready && range ? describe(range, true) : null; },
    clearSelection() { getSelection()?.removeAllRanges(); },
    highlight(value) {
      const existing = document.querySelectorAll('mark.foliore-match');
      if (existing.length) {
        existing.forEach(n => n.replaceWith(document.createTextNode(n.textContent)));
        content.normalize();
        blocks().forEach(block => { const data = chapters.get(block); if (data) data.nodes = null; });
      }
      query = value || '';
      if (!query) return;
      let count = 0; for (const block of blocks()) count = mark(block, count);
    }
  };
  document.addEventListener('scroll', e => {
    resetOuterScroll();
    if (owed && e.target === viewport && viewport.scrollTop !== owedAt) owed = 0;
    if (suppress || !ready) return;
    if (flowing() && e.target === viewport && !fillFrame) {
      fillFrame = requestAnimationFrame(() => { fillFrame = 0; fill(); });
    }
    // While scrolling, how far into its chapter the reading line is, each frame: the host's progress bar follows it.
    if (flowing() && e.target === viewport && !liveFrame) {
      liveFrame = requestAnimationFrame(() => {
        liveFrame = 0;
        const block = current(), {start, span} = extent(block), top = viewport.scrollTop;
        const progression = span > 0 ? (top - start) / span : top >= start ? 1 : 0;
        send({event:'scroll', href:block.dataset.href, progression:Math.max(0, Math.min(1, progression))});
      });
    }
    if (paginated() && !e.target.closest?.('.foliore-table')) return;
    clearTimeout(timer); timer = setTimeout(() => { timer = 0; if (flowing()) trim(); report(true, true); }, 180);
  }, {passive:true,capture:true});
  document.addEventListener('selectionchange', resetOuterScroll);
  // A mouse's double click opens the dictionary on a word: its first click waits to see whether a second comes before
  // the bars come and go.
  let chromeTimer = 0;
  document.addEventListener('dblclick', () => { clearTimeout(chromeTimer); chromeTimer = 0; });
  document.addEventListener('click', e => {
    if (e.detail > 1) { clearTimeout(chromeTimer); chromeTimer = 0; }
    if (!ready || e.defaultPrevented || e.button !== 0) return;
    if (!getSelection().isCollapsed) { e.preventDefault(); return; }
    // A WebView may synthesize a click after a drag, long press or interrupted gesture.
    const recentTouch = e.detail !== 0 && touch && Date.now() - touch.endedAt < 750;
    if (recentTouch && (touch.moved || touch.long || touch.blocked)) { e.preventDefault(); return; }
    if (openImage(e.target)) { e.preventDefault(); return; }
    const a = e.target.closest?.('a[href]');
    if (a) { e.preventDefault(); send({event:'link', href:a.href}); return; }
    if (e.detail === 0 || e.target.closest?.('button,input,textarea,select,summary,[role="button"],[contenteditable="true"]')) return;
    // Use the visible viewport so the target stays centered even in a zoomed fixed-layout book.
    const visible = window.visualViewport;
    const x = (e.clientX - (visible?.offsetLeft || 0)) / (visible?.width || innerWidth);
    const y = (e.clientY - (visible?.offsetTop || 0)) / (visible?.height || innerHeight);
    if (paginated() && x < .2) step(options.rtl ? 1 : -1);
    else if (paginated() && x > .8) step(options.rtl ? -1 : 1);
    else if (x >= .25 && x <= .75 && y >= .25 && y <= .75) {
      // Flush the current passage; native chrome toggles without resizing this viewport.
      const toggle = () => { chromeTimer = 0; const user = !!timer; clearTimeout(timer); timer = 0; report(user, true); send({event:'chrome'}); };
      clearTimeout(chromeTimer);
      if (e.detail === 1 && !recentTouch) chromeTimer = setTimeout(toggle, 300); else toggle();
    }
  });
  document.addEventListener('touchstart', e => {
    if (touch && !touch.endedAt) { touch.blocked = true; return; }
    const t = e.touches[0]; if (!t) return;
    touch = {x:t.clientX, y:t.clientY, time:Date.now(), endedAt:0, moved:false, long:false, blocked:e.touches.length !== 1, table:!!e.target.closest?.('.foliore-table')};
  }, {passive:true});
  document.addEventListener('touchmove', e => {
    if (!touch) return;
    const t = e.touches[0];
    if (e.touches.length !== 1) touch.blocked = true;
    if (t && Math.hypot(t.clientX - touch.x, t.clientY - touch.y) > 12) touch.moved = true;
  }, {passive:true});
  document.addEventListener('touchend', e => {
    if (!touch) return;
    if (e.touches.length) { touch.blocked = true; return; }
    touch.endedAt = Date.now(); touch.long = touch.endedAt - touch.time > 400;
    const t = e.changedTouches[0]; if (!t) { touch.blocked = true; return; }
    const dx = t.clientX - touch.x, dy = t.clientY - touch.y;
    touch.moved ||= Math.hypot(dx, dy) > 12;
    if (paginated() && !touch.table && !touch.long && !touch.blocked && Math.abs(dx)>60 && Math.abs(dx)>Math.abs(dy)*1.5 && getSelection().isCollapsed) { step((dx<0?1:-1)*(options.rtl?-1:1)); e.preventDefault(); }
  }, {passive:false});
  document.addEventListener('touchcancel', () => { if (touch) { touch.blocked = true; touch.endedAt = Date.now(); } }, {passive:true});
  let resizeTimer;
  window.addEventListener('resize', () => {
    // Reflow can put the passage on a page that starts earlier. Keep the original anchor
    // through consecutive layout changes, until the user actually moves through the book.
    resizeAnchor ??= lastLocator;
    suppress = true;
    clearTimeout(timer); timer = 0;
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(() => { if (Object.keys(options).length) configure(options, resizeAnchor, null, false, true); }, 100);
  });
  document.addEventListener('keydown', e => {
    if ((e.key === 'Enter' || e.key === ' ') && openImage(e.target)) { e.preventDefault(); return; }
    if (e.ctrlKey || e.metaKey || e.altKey || e.target.closest?.('input,textarea,select,[contenteditable="true"]')) return;
    if (e.key==='ArrowRight' || e.key==='PageDown') {e.preventDefault();step(1)} if (e.key==='ArrowLeft' || e.key==='PageUp') {e.preventDefault();step(-1)}
    // Space turns the page, Shift+Space turns it back; a scroll moves by a screen, as the browser would.
    if (e.key === ' ') {e.preventDefault();step(e.shiftKey ? -1 : 1)}
  });
})();

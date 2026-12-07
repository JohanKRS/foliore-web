// The progress bar at the page's edge when scrolling (Reading options ›
// Progress bar): a thin line for the whole book with a small mark where each
// chapter starts and the chapter being read darker, the marker where the
// reading line is and, under it, the percent. With Progress › Chapter it
// measures the chapter instead, without marks. It shows with the bars and
// while the book scrolls, and on a computer when the mouse is over it. The
// marker is dragged to another place (on a computer the whole line is), with
// the chapter's name beside it; let go, the book goes there.

import { html, useEffect, useMemo, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';

// How long the bar stays after the book stops scrolling.
const SHOWN_MS = 1500;
// Chapters starting closer than this share of the book get one mark, so that short front matter does not pile up.
const CLOSE = 0.005;

const clamp = (value) => Math.min(1, Math.max(0, value));
const percentAt = (value) => `${(clamp(value) * 100).toFixed(3)}%`;

/**
 * @param {object} props publication; section and progression, the place the reader last reported; scope, 'book' or
 *   'chapter'; chrome, the bars are shown; feed, a ref the reader calls with (href, progression) each frame of a scroll;
 *   onGo(fraction) for a place in the book, onSeek(progression) for one in the chapter
 */
export function EdgeBar({ publication, section, progression, scope, chrome, feed, onGo, onSeek }) {
  const book = scope !== 'chapter';
  const [live, setLive] = useState(null);
  const [awake, setAwake] = useState(false);
  const [drag, setDrag] = useState(null);
  const dragging = useRef(false);
  const track = useRef(null);
  const sleep = useRef(0);

  // Where each chapter of the contents starts, as a share of the book.
  const marks = useMemo(() => {
    const { starts, total } = publication.weights;
    const count = publication.sections.length;
    const indexes = [...new Set(publication.toc.filter((entry) => !entry.depth).map((entry) => publication.sectionIndex(entry.href)))]
      .filter((index) => index > 0)
      .sort((a, b) => a - b);
    const list = [];
    for (const index of indexes) {
      const at = total > 0 ? starts[index] / total : index / count;
      if (at - (list.length ? list[list.length - 1] : 0) >= CLOSE && at < 1) list.push(at);
    }
    return list;
  }, [publication]);

  function wake() {
    setAwake(true);
    clearTimeout(sleep.current);
    sleep.current = setTimeout(() => setAwake(false), SHOWN_MS);
  }

  useEffect(() => {
    feed.current = (href, value) => {
      const index = publication.sectionIndex(href);
      if (index < 0 || dragging.current) return;
      setLive({ section: index, progression: value });
      wake();
    };
    return () => {
      feed.current = null;
      clearTimeout(sleep.current);
    };
  }, [publication]);

  // The place the reader reported takes over from the one followed while scrolling.
  useEffect(() => setLive(null), [section, progression]);

  const here = live || { section, progression };
  const fraction = book ? publication.fraction(here.section, here.progression) ?? 0 : here.progression;
  const shown = drag ?? fraction;
  const before = book ? marks.filter((mark) => mark <= shown).pop() ?? 0 : 0;
  const after = book ? marks.find((mark) => mark > shown) ?? 1 : 1;
  const landed = drag !== null && book ? publication.placeAt(drag) : null;
  const title = landed ? publication.sections[landed.section]?.title || '' : '';

  const at = (event) => {
    const box = track.current.getBoundingClientRect();
    return clamp((event.clientY - box.top) / Math.max(1, box.height));
  };

  function down(event) {
    if (event.button !== 0) return;
    event.preventDefault();
    event.currentTarget.setPointerCapture?.(event.pointerId);
    dragging.current = true;
    setDrag(at(event));
  }

  function move(event) {
    if (dragging.current) setDrag(at(event));
  }

  function up(event) {
    if (!dragging.current) return;
    dragging.current = false;
    const value = at(event);
    setDrag(null);
    wake();
    if (book) {
      const place = publication.placeAt(value);
      if (!place) return;
      setLive(place);
      onGo(place);
    } else {
      setLive({ section: here.section, progression: value });
      onSeek(value);
    }
  }

  function cancel() {
    dragging.current = false;
    setDrag(null);
  }

  return html`
    <div class=${`reader-edge ${chrome || awake || drag !== null ? 'shown' : ''} ${drag !== null ? 'dragging' : ''}`} aria-hidden="true">
      <div class="reader-edge-track" ref=${track} onPointerDown=${down} onPointerMove=${move} onPointerUp=${up} onPointerCancel=${cancel}>
        <span class="reader-edge-line"></span>
        ${book && html`<span class="reader-edge-chapter" style=${{ top: percentAt(before), height: percentAt(after - before) }}></span>`}
        ${book && marks.map((mark) => html`<span class="reader-edge-mark" style=${{ top: percentAt(mark) }}></span>`)}
        <span class="reader-edge-thumb" style=${{ top: percentAt(shown) }}></span>
        ${title && html`<span class="reader-edge-bubble" style=${{ top: percentAt(shown) }}>${title}</span>`}
      </div>
      <span class="reader-edge-percent">${t('reader.percent', { percent: Math.floor(clamp(shown) * 100 + 1e-6) })}</span>
    </div>`;
}

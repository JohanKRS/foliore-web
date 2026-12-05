// The reader's full screen, without the page: kept apart so it can be tested
// (tests/reader/fullscreen-model.test.mjs).

/**
 * Whether a page held at its size (held: the window's size when it was held)
 * stays held with the window at width × height. In the full screen it stays
 * while the window is as large or larger, as Android's bars go; out of it,
 * while the window is still larger, as they come back. Turned, or smaller,
 * it is laid out again.
 */
export function keepHeld(held, width, height, fullscreen) {
  if (!held) return false;
  if ((width > height) !== (held.windowWidth > held.windowHeight)) return false;
  const smaller = width < held.windowWidth - 1 || height < held.windowHeight - 1;
  const larger = width > held.windowWidth + 1 || height > held.windowHeight + 1;
  return fullscreen ? !smaller : larger && !smaller;
}

// Importing books from this browser. Each file goes up in parts small enough
// for any host's limits; the server encrypts every part as it arrives. A lost
// connection resumes from what the server already has. MOBI and AZW3 books
// are converted to EPUB here first, and go up with the original file.

import { useCallback, useEffect, useRef, useState } from './lib.js';
import { ApiError, api, apiBinary } from './api.js';

const RETRIES = 5;

// The Kindle files the server takes (UploadController::EXTENSIONS), as convert.js converts them.
const KINDLE_FORMATS = ['mobi', 'azw3'];

/** The file's format by its name, here so that adding EPUBs does not load convert.js. */
export function ebookFormat(name) {
  const extension = /\.([a-z0-9]+)$/i.exec(String(name || ''))?.[1]?.toLowerCase();
  return extension === 'epub' || KINDLE_FORMATS.includes(extension) ? extension : null;
}

/** Files dropped on the page, folders included (their EPUBs, at any depth). */
export async function droppedFiles(dataTransfer) {
  const entries = [...(dataTransfer.items || [])]
    .map((item) => (item.kind === 'file' && item.webkitGetAsEntry ? item.webkitGetAsEntry() : null));
  if (!entries.length || entries.some((entry) => entry === null)) return [...dataTransfer.files];
  const files = [];
  const readAll = (reader) => new Promise((resolve, reject) => {
    const all = [];
    const next = () => reader.readEntries((batch) => (batch.length ? (all.push(...batch), next()) : resolve(all)), reject);
    next();
  });
  async function walk(entry, depth) {
    if (entry.isFile) {
      const file = await new Promise((resolve, reject) => entry.file(resolve, reject));
      // Inside folders only books count; a single dropped file is always tried, to say why it failed.
      if (depth === 0 || ebookFormat(file.name) !== null) files.push(file);
    } else if (entry.isDirectory && depth < 8) {
      for (const child of await readAll(entry.createReader())) await walk(child, depth + 1);
    }
  }
  for (const entry of entries) await walk(entry, 0);
  return files;
}

function pause(ms, signal) {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('Cancelled', 'AbortError'));
      return;
    }
    const onAbort = () => {
      clearTimeout(timer);
      reject(new DOMException('Cancelled', 'AbortError'));
    };
    const timer = setTimeout(() => {
      signal?.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    signal?.addEventListener('abort', onAbort, { once: true });
  });
}

const retryable = (error) => error instanceof ApiError && (error.status === 0 || error.status >= 500 || error.status === 429);

/**
 * Uploads and imports one file. Resolves with the server's result: imported,
 * duplicate, review or failed. onConverting runs before a Kindle book is converted.
 * With replace (a book's id), the file becomes that book's file instead: the
 * result is replaced (with the book) or failed.
 */
export async function uploadBook(file, { onProgress, onConverting, signal, replace } = {}) {
  const format = ebookFormat(file.name);
  if (format === null) return { status: 'failed', reason: 'not_epub', name: file.name };
  if (file.size === 0) return { status: 'failed', reason: 'empty', name: file.name };
  let body = file;
  let converted;
  if (format !== 'epub') {
    onConverting?.();
    const { ConversionError, convertToEpub } = await import('./convert.js');
    try {
      const epub = await convertToEpub(file, signal);
      // The EPUB, then the Kindle file it came from: the server keeps both.
      body = new Blob([epub, file]);
      converted = epub.size;
    } catch (error) {
      if (error instanceof ConversionError) return { status: 'failed', reason: error.reason, name: file.name };
      throw error;
    }
    if (signal?.aborted) throw new DOMException('Cancelled', 'AbortError');
  }
  const { id, partBytes } = await api('uploads/start', { name: file.name, size: body.size, converted, ...(replace ? { replace } : {}) });
  let offset = 0;
  let failures = 0;
  try {
    while (offset < body.size) {
      if (signal?.aborted) throw new DOMException('Cancelled', 'AbortError');
      const part = body.slice(offset, Math.min(body.size, offset + partBytes));
      try {
        offset = (await apiBinary('uploads/part', { id, offset }, part, signal)).received;
        failures = 0;
        onProgress?.(offset / body.size);
      } catch (error) {
        if (error instanceof ApiError && error.code === 'upload_offset' && Number.isInteger(error.details.received)) {
          offset = error.details.received;
        } else if (retryable(error) && failures < RETRIES) {
          failures += 1;
          await pause(1000 * 2 ** failures, signal);
        } else {
          throw error;
        }
      }
    }
    onProgress?.(1);
    let lostConnection = false;
    for (;;) {
      try {
        return (await api('uploads/finish', { id })).result;
      } catch (error) {
        if (lostConnection && error instanceof ApiError && error.code === 'upload_not_found') {
          // The server finished while the answer was lost: the library shows what happened.
          const review = (await api('uploads')).reviews.find((item) => item.id === id);
          return review ? { status: 'review', review, name: file.name } : { status: 'unknown', name: file.name };
        }
        // Only a lost connection is worth a retry here: the server may still be importing.
        if (!(error instanceof ApiError && error.status === 0) || failures >= RETRIES) throw error;
        lostConnection = true;
        failures += 1;
        await pause(1000 * 2 ** failures, signal);
      }
    }
  } catch (error) {
    api('uploads/cancel', { id }).catch(() => {});
    throw error;
  }
}

/**
 * One book of a Foliore share link (on this server or another), imported
 * by the server from the link: the result is the same as an upload's.
 */
async function importFromLink({ url, position, name }) {
  return (await api('uploads/link-book', { url, position, name })).result;
}

let nextKey = 1;

/**
 * The import queue of this page: files wait their turn and go up one at a
 * time. onChanged runs after each book that changed the library.
 */
export function useUploads(onChanged) {
  const [items, setItems] = useState([]);
  const [reviews, setReviews] = useState([]);
  const running = useRef(false);
  const queue = useRef([]);
  const controller = useRef(null);
  const alive = useRef(true);
  const changed = useRef(onChanged);
  changed.current = onChanged;

  const update = (itemKey, changes) => {
    if (alive.current) setItems((list) => list.map((item) => (item.key === itemKey ? { ...item, ...changes } : item)));
  };

  async function run() {
    if (running.current) return;
    running.current = true;
    while (queue.current.length && alive.current) {
      const item = queue.current.shift();
      controller.current = new AbortController();
      // A book of a share link has nothing to send: the server fetches and imports it at once.
      update(item.key, { state: 'uploading', progress: item.link ? 1 : 0 });
      try {
        const result = item.link ? await importFromLink(item.link) : await uploadBook(item.file, {
          signal: controller.current.signal,
          onConverting: () => update(item.key, { converting: true }),
          onProgress: (progress) => update(item.key, { progress, converting: false }),
        });
        if (item.link && controller.current.signal.aborted) throw new DOMException('Cancelled', 'AbortError');
        update(item.key, { state: result.status, reason: result.reason, bookId: result.bookId, progress: 1 });
        if (alive.current && result.status === 'review' && result.review) {
          setReviews((list) => [...list.filter((review) => review.id !== result.review.id), result.review]);
        }
        if (alive.current && result.status === 'imported') changed.current?.();
      } catch (error) {
        if (error.name === 'AbortError') {
          update(item.key, { state: 'cancelled' });
        } else {
          update(item.key, { state: 'failed', error });
        }
      }
    }
    controller.current = null;
    running.current = false;
  }

  const runner = useRef(run);
  runner.current = run;

  const add = useCallback((files, link = null) => {
    // Books of a share link (link: its address), or files from this device.
    const added = link
      ? files.map((book) => ({ key: nextKey++, link: { url: link, position: book.position, name: book.fileName }, name: book.title, size: book.size, state: 'waiting', progress: 0 }))
      : [...files].map((file) => ({ key: nextKey++, file, name: file.name, size: file.size, state: 'waiting', progress: 0 }));
    if (!added.length) return;
    // Capture queue/running state before mutating so a new batch replaces the previous batch's summary.
    const keepExisting = queue.current.length > 0 || running.current;
    setItems((list) => [...(keepExisting ? list : []), ...added]);
    queue.current.push(...added);
    runner.current();
  }, []);

  const cancelAll = useCallback(() => {
    const waiting = new Set(queue.current.map((item) => item.key));
    setItems((list) => list.map((item) => (waiting.has(item.key) ? { ...item, state: 'cancelled' } : item)));
    queue.current = [];
    controller.current?.abort();
  }, []);

  const clear = useCallback(() => setItems((list) => list.filter((item) => !isFinished(item))), []);

  async function loadReviews() {
    try {
      const result = await api('uploads');
      if (alive.current) setReviews(result.reviews);
    } catch {
      // Shown again on the next import.
    }
  }

  async function resolve(choices) {
    const results = [];
    for (const [id, choice] of Object.entries(choices)) {
      try {
        results.push((await api('uploads/resolve', { id, choice })).result);
      } catch (error) {
        results.push({ status: 'failed', error });
      }
      if (alive.current) setReviews((list) => list.filter((review) => review.id !== id));
    }
    if (alive.current) changed.current?.();
    return results;
  }

  const busy = items.some((item) => item.state === 'waiting' || item.state === 'uploading');

  useEffect(() => {
    alive.current = true;
    loadReviews();
    return () => {
      alive.current = false;
      queue.current = [];
      controller.current?.abort();
    };
  }, []);

  useEffect(() => {
    if (!busy) return undefined;
    // Leaving the page would stop the import.
    const warn = (event) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [busy]);

  return { items, reviews, busy, add, cancelAll, clear, resolve };
}

export function isFinished(item) {
  return item.state !== 'waiting' && item.state !== 'uploading';
}

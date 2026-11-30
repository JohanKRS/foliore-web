// Importing books from this browser. Each file goes up in parts small enough
// for any host's limits; the server encrypts every part as it arrives. A lost
// connection resumes from what the server already has. MOBI and AZW3 books
// are converted to EPUB here first, and go up with the original file.

import { useCallback, useEffect, useRef, useState } from './lib.js';
import { ApiError, api, apiBinary } from './api.js';
import { ConversionError, convertToEpub, ebookFormat } from './convert.js';

const RETRIES = 5;

function pause(ms, signal) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(resolve, ms);
    signal?.addEventListener('abort', () => {
      clearTimeout(timer);
      reject(new DOMException('Cancelled', 'AbortError'));
    }, { once: true });
  });
}

const retryable = (error) => error instanceof ApiError && (error.status === 0 || error.status >= 500 || error.status === 429);

/**
 * Uploads and imports one file. Resolves with the server's result: imported,
 * duplicate, review or failed. onConverting runs before a Kindle book is converted.
 */
export async function uploadBook(file, { onProgress, onConverting, signal } = {}) {
  const format = ebookFormat(file.name);
  if (format === null) return { status: 'failed', reason: 'not_epub', name: file.name };
  if (file.size === 0) return { status: 'failed', reason: 'empty', name: file.name };
  let body = file;
  let converted;
  if (format !== 'epub') {
    onConverting?.();
    try {
      const epub = await convertToEpub(file);
      // The EPUB, then the Kindle file it came from: the server keeps both.
      body = new Blob([epub, file]);
      converted = epub.size;
    } catch (error) {
      if (error instanceof ConversionError) return { status: 'failed', reason: error.reason, name: file.name };
      throw error;
    }
    if (signal?.aborted) throw new DOMException('Cancelled', 'AbortError');
  }
  const { id, partBytes } = await api('uploads/start', { name: file.name, size: body.size, converted });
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
  const changed = useRef(onChanged);
  changed.current = onChanged;

  const update = (itemKey, changes) => setItems((list) => list.map((item) => (item.key === itemKey ? { ...item, ...changes } : item)));

  async function run() {
    if (running.current) return;
    running.current = true;
    while (queue.current.length) {
      const item = queue.current.shift();
      controller.current = new AbortController();
      update(item.key, { state: 'uploading', progress: 0 });
      try {
        const result = await uploadBook(item.file, {
          signal: controller.current.signal,
          onConverting: () => update(item.key, { converting: true }),
          onProgress: (progress) => update(item.key, { progress, converting: false }),
        });
        update(item.key, { state: result.status, reason: result.reason, bookId: result.bookId, progress: 1 });
        if (result.status === 'review' && result.review) {
          setReviews((list) => [...list.filter((review) => review.id !== result.review.id), result.review]);
        }
        if (result.status === 'imported') changed.current?.();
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

  const add = useCallback((files) => {
    const added = [...files].map((file) => ({ key: nextKey++, file, name: file.name, size: file.size, state: 'waiting', progress: 0 }));
    if (!added.length) return;
    // A new batch replaces the summary of the last one.
    setItems((list) => [...(queue.current.length || running.current ? list : []), ...added]);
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
      setReviews((await api('uploads')).reviews);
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
      setReviews((list) => list.filter((review) => review.id !== id));
    }
    changed.current?.();
    return results;
  }

  const busy = items.some((item) => item.state === 'waiting' || item.state === 'uploading');

  useEffect(() => {
    loadReviews();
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

// Talks to index.php?api=<route>. Every POST carries X-Foliore-Request and a
// JSON body (which a page on another site cannot send without asking first),
// plus the session's CSRF token once signed in.

import { noteServerVersion } from './version.js';

let csrfToken = null;
let signedOut = null;

export function setCsrf(token) {
  csrfToken = token || null;
}

/** Runs when the server says this browser is no longer signed in. */
export function onSignedOut(handler) {
  signedOut = handler;
}

export class ApiError extends Error {
  constructor(status, code, message, details = {}) {
    super(message || code);
    this.status = status;
    this.code = code;
    this.details = details;
  }
}

/** The address of an API route, for GET requests, images and downloads. */
export function apiUrl(route, params = {}) {
  const query = Object.entries(params)
    .filter(([, value]) => value !== undefined && value !== null)
    .map(([name, value]) => `&${encodeURIComponent(name)}=${encodeURIComponent(value)}`)
    .join('');
  return `index.php?api=${route}${query}`;
}

async function send(url, options) {
  let response;
  try {
    response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...options });
  } catch (error) {
    if (error.name === 'AbortError') throw error;
    throw new ApiError(0, 'network_error', error.message);
  }
  noteServerVersion(response);
  let data;
  try {
    data = await response.json();
  } catch {
    // No JSON: the web server, a proxy or a CDN answered instead of Foliore, which on a 5xx usually means it stopped
    // the request (a time limit) or could not reach PHP.
    const code = response.status === 413 ? 'payload_too_large' : response.status >= 500 ? 'server_cut_off' : 'bad_response';
    throw new ApiError(response.status, code, `HTTP ${response.status}`);
  }
  if (!response.ok) {
    const error = (data && data.error) || {};
    if (response.status === 401 && error.code === 'not_signed_in' && signedOut) signedOut();
    throw new ApiError(response.status, error.code || 'server_error', error.message || '', error);
  }
  return data;
}

function postHeaders(type) {
  const headers = { Accept: 'application/json', 'Content-Type': type, 'X-Foliore-Request': '1' };
  if (csrfToken) headers['X-Foliore-CSRF'] = csrfToken;
  return headers;
}

// Requests that may take minutes (the AI's) run in the background on the server, which answers at once with a job:
// hosts stop long PHP requests (LiteSpeed at 120 seconds on Hostinger) and CDNs cut silent ones. The page then asks
// for the job's answer until it is there, and gets exactly the answer the request would have had.
const BACKGROUND_HEADER = 'X-Foliore-Background';
const FOLLOW_DELAYS = [1000, 1500, 2000, 3000];
// A poll that fails on the way is asked again; an answer of the job itself never is.
const FOLLOW_RETRIES = 6;
const FOLLOW_RETRY_CODES = new Set(['network_error', 'bad_response', 'server_cut_off', 'server_busy']);

// A job the page stops is stopped on the server too, which then asks the AI nothing more.
function stopJob(job) {
  apiKeepalive('jobs/cancel', { id: job.id });
  return new DOMException('Stopped', 'AbortError');
}

async function follow(job, signal) {
  let failures = 0;
  for (let poll = 0; ; poll += 1) {
    await pause(FOLLOW_DELAYS[Math.min(poll, FOLLOW_DELAYS.length - 1)], signal);
    if (signal && signal.aborted) throw stopJob(job);
    let data;
    try {
      data = await send(apiUrl('jobs/result'), { method: 'POST', headers: postHeaders('application/json'), body: JSON.stringify({ id: job.id }) });
    } catch (error) {
      if (error instanceof ApiError && FOLLOW_RETRY_CODES.has(error.code) && failures < FOLLOW_RETRIES) {
        failures += 1;
        continue;
      }
      throw error;
    }
    failures = 0;
    if (!data || !data.background) return data;
  }
}

// A GET that fails on the way, with no answer or a host that is briefly busy
// (shared hosts answer 503 or 508 when too many requests arrive at once), is
// asked again a moment later: the person only sees an error that lasts. POSTs
// change things and are never repeated.
const RETRY_DELAYS = [400, 1200];
const RETRY_STATUSES = new Set([0, 500, 502, 503, 504, 508]);
// Answers that may cost the server real work, which a repeat would only add to.
const NO_RETRY = new Set(['books/read']);

// A wait that a signal ends early.
const pause = (ms, signal) => new Promise((resolve) => {
  const timer = setTimeout(resolve, ms);
  if (signal) signal.addEventListener('abort', () => { clearTimeout(timer); resolve(); }, { once: true });
});

/**
 * GET without a body, POST with a JSON one. With a signal (options.signal),
 * a POST can be stopped: the answer is not waited for (AbortError), and the
 * background job it started on the server is stopped too.
 */
export async function api(route, body, params = {}, { signal = null } = {}) {
  if (body === undefined) {
    const url = apiUrl(route, params);
    for (let attempt = 0; ; attempt += 1) {
      try {
        return await send(url, { method: 'GET', headers: { Accept: 'application/json' } });
      } catch (error) {
        const again = error instanceof ApiError && RETRY_STATUSES.has(error.status) && !NO_RETRY.has(route)
          && attempt < (error.status === 0 ? 1 : RETRY_DELAYS.length) && navigator.onLine !== false;
        if (!again) throw error;
        await pause(RETRY_DELAYS[attempt]);
      }
    }
  }
  const headers = { ...postHeaders('application/json'), [BACKGROUND_HEADER]: '1' };
  // Sent whole even when stopped on the way: its answer names the job to stop.
  const data = await send(apiUrl(route, params), { method: 'POST', headers, body: JSON.stringify(body) });
  const job = data && data.background && data.background.id ? data.background : null;
  if (signal && signal.aborted) throw job ? stopJob(job) : new DOMException('Stopped', 'AbortError');
  return job ? follow(job, signal) : data;
}

/**
 * Starts a background request whose answer nothing waits for (the work of a
 * conversation with the AI): done once the server took it, which goes on
 * with it when the page closes.
 */
export async function apiDetached(route, body) {
  const headers = { ...postHeaders('application/json'), [BACKGROUND_HEADER]: '1' };
  const response = await fetch(apiUrl(route), { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers, body: JSON.stringify(body) });
  return response.status;
}

/**
 * A step of the update this page started: only the update's token, which no
 * other page has, in X-Foliore-Update. The server may be between two versions
 * then, so the session is not part of it.
 */
export async function apiUpdate(route, token) {
  const headers = { ...postHeaders('application/json'), 'X-Foliore-Update': token };
  return send(apiUrl(route), { method: 'POST', headers, body: '{}' });
}

/** A POST the browser finishes even while the page closes; nothing waits for its answer. */
export function apiKeepalive(route, body) {
  try {
    fetch(apiUrl(route), {
      method: 'POST', credentials: 'same-origin', cache: 'no-store', keepalive: true,
      headers: postHeaders('application/json'), body: JSON.stringify(body),
    }).catch(() => {});
  } catch {
    // A page being torn down may refuse new requests; the next visit saves again.
  }
}

/** POST a file or part of one as the raw body. */
export async function apiBinary(route, params, blob, signal) {
  return send(apiUrl(route, params), { method: 'POST', headers: postHeaders('application/octet-stream'), body: blob, signal });
}

/**
 * Asks for a file that must not be public (the data folder's probe). Returns
 * true when the server handed it out, which means the folder is exposed.
 */
export async function isPubliclyReadable(url, expectedText) {
  try {
    const response = await fetch(url, { cache: 'no-store', credentials: 'omit', redirect: 'manual' });
    if (!response.ok) return false;
    const text = await response.text();
    return text.trim() === expectedText;
  } catch {
    return false;
  }
}

export const DATA_PROBE_TEXT = 'foliore-data-folder-is-public';

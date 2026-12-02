// Talks to index.php?api=<route>. Every POST carries X-Foliore-Request and a
// JSON body (which a page on another site cannot send without asking first),
// plus the session's CSRF token once signed in.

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
  let data;
  try {
    data = await response.json();
  } catch {
    throw new ApiError(response.status, response.status === 413 ? 'payload_too_large' : 'bad_response', `HTTP ${response.status}`);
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

// A GET that fails on the way, with no answer or a host that is briefly busy
// (shared hosts answer 503 or 508 when too many requests arrive at once), is
// asked again a moment later: the person only sees an error that lasts. POSTs
// change things and are never repeated.
const RETRY_DELAYS = [400, 1200];
const RETRY_STATUSES = new Set([0, 500, 502, 503, 504, 508]);
// Answers that may cost the server real work, which a repeat would only add to.
const NO_RETRY = new Set(['books/read']);

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

/** GET without a body, POST with a JSON one. */
export async function api(route, body, params = {}) {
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
  return send(apiUrl(route, params), { method: 'POST', headers: postHeaders('application/json'), body: JSON.stringify(body) });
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

// Talks to index.php?api=<route>. Every POST carries X-Foliore-Request and a
// JSON body (which a page on another site cannot send without asking first),
// plus the session's CSRF token once signed in.

let csrfToken = null;

export function setCsrf(token) {
  csrfToken = token || null;
}

export class ApiError extends Error {
  constructor(status, code, message, details = {}) {
    super(message || code);
    this.status = status;
    this.code = code;
    this.details = details;
  }
}

export async function api(route, body) {
  const options = {
    method: body === undefined ? 'GET' : 'POST',
    credentials: 'same-origin',
    cache: 'no-store',
    headers: { Accept: 'application/json' },
  };
  if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json';
    options.headers['X-Foliore-Request'] = '1';
    if (csrfToken) options.headers['X-Foliore-CSRF'] = csrfToken;
    options.body = JSON.stringify(body);
  }
  let response;
  try {
    response = await fetch(`index.php?api=${route}`, options);
  } catch (error) {
    throw new ApiError(0, 'network_error', error.message);
  }
  let data;
  try {
    data = await response.json();
  } catch {
    throw new ApiError(response.status, 'bad_response', `HTTP ${response.status}`);
  }
  if (!response.ok) {
    const error = (data && data.error) || {};
    throw new ApiError(response.status, error.code || 'server_error', error.message || '', error);
  }
  return data;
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

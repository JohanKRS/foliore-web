// Send to Kindle, as the app's KindleBatchSender does: each book is readied in
// turn and goes into the e-mail being filled while it fits; a full e-mail is
// sent before the next book joins. The first e-mail that fails stops the rest.
// A send whose answer never came is "unknown": it may have arrived, so it is
// never retried on its own.

import { ApiError, api } from './api.js';

/** No answer, or a broken one: the request may have reached the server. */
function uncertain(error) {
  return error.status === 0 || error.status >= 500 || error.code === 'bad_response';
}

/**
 * Sends the books and reports what became of each:
 * sent, unknown, failed, too_large, preparation_failed or not_sent.
 * onProgress gets { preparing, done, total }.
 */
export async function sendToKindle(bookIds, onProgress = () => {}) {
  const ids = [...new Set(bookIds)];
  const { kindle } = await api('kindle');
  if (!kindle.ready) throw new ApiError(409, 'kindle_not_configured');

  const outcomes = new Map();
  let pending = [];
  let emailCount = 0;
  let failure = null;

  async function flush() {
    if (pending.length === 0) return true;
    onProgress({ preparing: false, done: outcomes.size, total: ids.length });
    let result;
    try {
      result = (await api('kindle/send', { ids: pending })).result;
    } catch (error) {
      if (error.code === 'not_signed_in') throw error;
      result = uncertain(error) ? { result: 'unknown', reason: 'connect' } : { result: 'failed', reason: null, error };
    }
    const delivery = ['sent', 'unknown', 'too_large'].includes(result.result) ? result.result : 'failed';
    pending.forEach((id) => outcomes.set(id, delivery));
    pending = [];
    if (result.result === 'sent') emailCount += 1;
    else failure = result;
    return result.result === 'sent';
  }

  for (const id of ids) {
    onProgress({ preparing: true, done: outcomes.size + pending.length, total: ids.length });
    let prepared;
    try {
      prepared = await api('kindle/prepare', { id, pending });
    } catch (error) {
      if (error.code === 'not_signed_in') throw error;
      prepared = { outcome: 'preparation_failed' };
    }
    if (prepared.outcome !== 'ready') {
      outcomes.set(id, prepared.outcome === 'too_large' ? 'too_large' : 'preparation_failed');
      continue;
    }
    if (prepared.flushFirst && !(await flush())) break;
    pending.push(id);
  }
  if (!failure) await flush();

  const items = ids.map((id) => ({ id, delivery: outcomes.get(id) || 'not_sent' }));
  return {
    items,
    emailCount,
    failure,
    sentCount: items.filter((item) => item.delivery === 'sent').length,
    // An unconfirmed delivery must be checked before it is chosen again.
    retryable: items.filter((item) => item.delivery !== 'sent' && item.delivery !== 'unknown').map((item) => item.id),
  };
}

/** Amazon's Personal Document Settings for the browser's region, as the app picks by the device's. */
export function amazonDocumentsUrl() {
  const region = (navigator.languages || [navigator.language || ''])
    .map((tag) => (tag.split('-')[1] || '').toUpperCase())
    .find((part) => /^[A-Z]{2}$/.test(part));
  const domains = {
    BR: 'amazon.com.br', GB: 'amazon.co.uk', CA: 'amazon.ca', AU: 'amazon.com.au', IN: 'amazon.in', MX: 'amazon.com.mx',
    JP: 'amazon.co.jp', DE: 'amazon.de', AT: 'amazon.de', FR: 'amazon.fr', IT: 'amazon.it', ES: 'amazon.es',
  };
  return `https://www.${domains[region] || 'amazon.com'}/mycd`;
}

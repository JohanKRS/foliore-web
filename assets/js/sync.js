// The Google Drive sync of this library. The server can open the books only
// during a signed-in request, so this page drives the sync: sync/start, then
// sync/step while the server says it is running, each request a few seconds
// of work. A sync runs when the library opens, a little after each change made
// here, when the page comes back into view after a while, and from Settings.

import { useEffect, useRef, useState } from './lib.js';
import { ApiError, api } from './api.js';
import { t } from './i18n.js';

const AFTER_CHANGE_MS = 15_000;
const WHEN_BACK_AFTER_MS = 10 * 60_000;
const BUSY_WAIT_MS = 2_000;
const HELD_WAIT_MS = 5_000;
const RETRIES = 3;

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const retryable = (error) => error instanceof ApiError && (error.status === 0 || error.status >= 500 || error.status === 429);

/** A sync that waits for the person: the Drive library was removed, or Google wants a new sign-in. */
export function needsAttention(status) {
  const last = status && status.last;
  return Boolean(last && (last.outcome === 'remote_removed' || (last.outcome === 'error' && last.reason === 'authorization')));
}

/** What the sync is doing, for people. */
export function progressText(progress) {
  if (!progress) return '';
  if (progress.state === 'busy') return t('sync.phase.busy');
  const counted = { checking: true, downloading: true, uploading: true };
  if (counted[progress.phase] && progress.total > 0) {
    return t(`sync.phase.${progress.phase}`, { current: Math.min(progress.current + 1, progress.total), total: progress.total });
  }
  return t(progress.phase === 'publishing' ? 'sync.phase.publishing' : 'sync.phase.preparing');
}

/** 0 to 1 while books are counted, else undefined (an indeterminate bar). */
export function progressValue(progress) {
  return progress && progress.total > 0 ? progress.current / progress.total : undefined;
}

class SyncDriver {
  constructor(onUpdate) {
    this.status = null;
    this.statusError = null;
    this.progress = null;
    this.failure = null; // this browser could not reach the server; the server records its own errors
    this.onUpdate = onUpdate;
    this.onLibraryChanged = () => {};
    this.running = false;
    this.again = false;
    this.held = false;
    this.stopped = false;
    this.timer = null;
    this.lastRun = 0;
  }

  set(changes) {
    Object.assign(this, changes);
    if (!this.stopped) this.onUpdate();
  }

  get automatic() {
    const status = this.status;
    return Boolean(status && status.available && status.connected && !needsAttention(status));
  }

  async refresh() {
    try {
      this.set({ status: await api('sync'), statusError: null });
    } catch (error) {
      if (error.code !== 'not_signed_in') this.set({ statusError: error });
    }
    return this.status;
  }

  /** A new status from the server, after connecting or disconnecting. */
  update(status) {
    this.set({ status, statusError: null, failure: null });
  }

  async begin() {
    await this.refresh();
    if (this.automatic || (this.status && this.status.running)) this.later(1000);
  }

  /** The library changed here: sync it soon. */
  changed() {
    if (this.running) {
      this.again = true;
    } else if (this.automatic) {
      this.later(AFTER_CHANGE_MS);
    }
  }

  /** While books are being imported, automatic syncs wait. */
  hold(held) {
    this.held = held;
  }

  visible() {
    if (!this.running && this.automatic && Date.now() - this.lastRun > WHEN_BACK_AFTER_MS) this.later(500);
  }

  later(ms) {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => {
      if (this.stopped || this.running) return;
      if (this.held) {
        this.later(HELD_WAIT_MS);
      } else if (this.automatic || (this.status && this.status.running)) {
        this.run();
      }
    }, ms);
  }

  async request(route, body) {
    for (let attempt = 0; ; attempt += 1) {
      try {
        return await api(route, body);
      } catch (error) {
        // The run stays on the server: after a lost answer, the next request picks it up.
        if (!retryable(error) || attempt >= RETRIES || this.stopped) throw error;
        await pause(2000 * 2 ** attempt);
      }
    }
  }

  /** Syncs now, or after the sync under way when one is. */
  async run({ recreate = false } = {}) {
    if (this.running) {
      this.again = true;
      return null;
    }
    clearTimeout(this.timer);
    this.running = true;
    this.again = false;
    this.lastRun = Date.now();
    this.set({ progress: { state: 'running', phase: 'preparing', current: 0, total: 0 }, failure: null });
    let response = null;
    try {
      let restarted = false;
      response = await this.request('sync/start', recreate ? { recreate: true } : {});
      while (!this.stopped) {
        if (response.state === 'running' || response.state === 'busy') {
          this.set({ progress: response });
          if (response.state === 'busy') await pause(BUSY_WAIT_MS);
          response = await this.request('sync/step', {});
        } else if (response.state === 'error' && response.reason === 'changed' && !restarted) {
          // Another device published while this sync ran: start over once with its library.
          restarted = true;
          response = await this.request('sync/start', {});
        } else {
          break;
        }
      }
    } catch (error) {
      if (error.code !== 'not_signed_in') this.set({ failure: error });
    } finally {
      this.running = false;
      this.set({ progress: null });
    }
    if (this.stopped) return response;
    await this.refresh();
    this.onLibraryChanged();
    if (this.again) this.later(AFTER_CHANGE_MS);
    return response;
  }

  stop() {
    this.stopped = true;
    clearTimeout(this.timer);
  }
}

/** The sync of the signed-in library. onLibraryChanged runs after each sync. */
export function useSync(onLibraryChanged) {
  const [, setVersion] = useState(0);
  const driver = useRef(null);
  if (!driver.current) driver.current = new SyncDriver(() => setVersion((version) => version + 1));
  driver.current.onLibraryChanged = onLibraryChanged;

  useEffect(() => {
    const sync = driver.current;
    sync.begin();
    const onVisibility = () => {
      if (document.visibilityState === 'visible') sync.visible();
    };
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      document.removeEventListener('visibilitychange', onVisibility);
      sync.stop();
    };
  }, []);

  return driver.current;
}

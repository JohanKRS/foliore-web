// Settings › Updates, for administrators: the version this server runs, the
// newer ones on GitHub with what changes in each, updating in place with a
// backup taken first, the installation checked against its release and fixed,
// and the backups to go back to.
//
// The browser drives an update: one short request per step, so that no
// request comes near the host's time limit. The update's token stays in this
// tab (sessionStorage); a page closed halfway can carry on or undo later.
// Where the server can't replace its own files (a Docker image, a folder PHP
// may not write, a Git clone), the page says how to update instead.

import { html, useContext, useEffect, useMemo, useRef, useState } from '../lib.js';
import { ApiError, api, apiUpdate } from '../api.js';
import { errorText, t } from '../i18n.js';
import { ConfirmDialog, Dialog, ExternalLink, Notice, Progress } from './common.js';
import { ChromeContext, Ornament } from './chrome.js';
import { formatBytes, formatDate, formatDateTime } from '../format.js';

// How many versions older than the installed one show before "Show older versions".
const OLDER_SHOWN = 3;
const TOKEN_KEY = 'foliore.updateToken';
const REOPEN_KEY = 'foliore.reopenUpdates';
// Steps after which the new version answers: if it doesn't, the rescue script puts the old one back.
const AFTER_SWAP = ['migrate', 'check'];

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

function savedToken() {
  try {
    return sessionStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

function saveToken(token) {
  try {
    if (token) sessionStorage.setItem(TOKEN_KEY, token);
    else sessionStorage.removeItem(TOKEN_KEY);
  } catch {
    // Private windows may refuse: the update still runs, it just can't carry on after a reload.
  }
}

/** The code changed: the page comes again from the version now installed, opened at Updates. */
function reloadIntoUpdates() {
  try {
    sessionStorage.setItem(REOPEN_KEY, '1');
  } catch {
    // It opens at the first section instead.
  }
  // Settings itself, not #/settings/updates: a version put back from before its sections had their own address knows only
  // this one. The flag above opens Updates. The address is changed in place: a move to another screen would start a
  // navigation of its own, which in the installed app could cancel the reload and leave the old version's page open.
  if (window.location.hash !== '#/settings') history.replaceState(history.state, '', '#/settings');
  window.location.reload();
}

/** True once after an update or a restore reloaded the page: Settings opens at Updates. */
export function takeReopenUpdates() {
  try {
    const reopen = sessionStorage.getItem(REOPEN_KEY) === '1';
    sessionStorage.removeItem(REOPEN_KEY);
    return reopen;
  } catch {
    return false;
  }
}

export function UpdatesSection() {
  const chrome = useContext(ChromeContext);
  const [status, setStatus] = useState(null);
  const [error, setError] = useState(null);
  const [checking, setChecking] = useState(false);
  const [restoring, setRestoring] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [job, setJob] = useState(null);
  const [running, setRunning] = useState(false);
  const [rescuing, setRescuing] = useState(null);
  const [inspecting, setInspecting] = useState(false);
  const [removing, setRemoving] = useState(null);
  const [removingAll, setRemovingAll] = useState(false);
  const started = useRef(false);

  function show(next) {
    setStatus(next);
    setJob(next.job);
    const latest = next.releases.find((release) => release.newer && release.download);
    chrome.onUpdate?.(latest ? { version: latest.version } : null);
  }

  async function load(check = false) {
    setChecking(check);
    setError(null);
    try {
      const next = await api(check ? 'updates/check' : 'updates', check ? {} : undefined);
      show(next);
      return next;
    } catch (failure) {
      setError(failure);
      return null;
    } finally {
      setChecking(false);
    }
  }

  useEffect(() => {
    load().then((next) => {
      // This tab started the update and was reloaded halfway: carry on.
      if (next?.job && !next.job.error && savedToken() && !started.current) run(savedToken(), next.job);
    });
  }, []);

  /** Asks for each step in turn until the job ends, stops with an error, or the new version needs rescuing. */
  async function run(token, first) {
    started.current = true;
    setRunning(true);
    setError(null);
    let current = first;
    setJob(current);
    let failures = 0;
    try {
      for (;;) {
        let answer;
        try {
          answer = await apiUpdate('updates/step', token);
        } catch (failure) {
          if (!(failure instanceof ApiError)) throw failure;
          const retryAfter = Number(failure.details?.retryAfter) || 2;
          if (['update_stale_code', 'update_busy', 'server_busy'].includes(failure.code) && failures < 20) {
            failures += 1;
            await pause(retryAfter * 1000);
            continue;
          }
          const silent = failure.status === 0 || failure.status >= 500 || failure.code === 'bad_response';
          if (silent && current.kind !== 'restore' && AFTER_SWAP.includes(current.step) && current.rescue) {
            // The new version may be starting up; if it keeps failing, put the old one back.
            failures += 1;
            if (failures < 4) {
              await pause(2000);
              continue;
            }
            await rescue(current, token);
            return;
          }
          throw failure;
        }
        failures = 0;
        current = answer.job;
        setJob(current);
        if (current.done) {
          saveToken(null);
          reloadIntoUpdates();
          return;
        }
        if (current.error) break;
      }
    } catch (failure) {
      setError(failure);
    } finally {
      setRunning(false);
    }
  }

  /** The new version does not answer: the script the old one left puts it back. */
  async function rescue(current, token) {
    setRescuing(current.from);
    try {
      const response = await fetch(current.rescue, {
        method: 'POST', cache: 'no-store', credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Foliore-Update': token }, body: '{}',
      });
      const result = await response.json();
      if (!response.ok || !result.version) throw new Error(`HTTP ${response.status}`);
      saveToken(null);
      reloadIntoUpdates();
    } catch {
      setRescuing(null);
      setError(new ApiError(0, 'update_rescue_failed', ''));
    }
  }

  async function start(version) {
    setError(null);
    try {
      const { job: first, token } = await api('updates/start', { version });
      saveToken(token);
      await run(token, first);
    } catch (failure) {
      setError(failure);
    }
  }

  /** The page that started the job is gone: this one takes it over. */
  async function takeOver() {
    const { job: first, token } = await api('updates/resume', {});
    saveToken(token);
    return { first, token };
  }

  async function carryOn() {
    setError(null);
    try {
      let token = savedToken();
      let first = job;
      if (!token) ({ first, token } = await takeOver());
      await run(token, first);
    } catch (failure) {
      setError(failure);
    }
  }

  async function cancel() {
    setError(null);
    setRunning(true);
    try {
      let token = savedToken();
      if (!token) ({ token } = await takeOver());
      let answer;
      try {
        answer = await apiUpdate('updates/cancel', token);
      } catch (failure) {
        if (failure.code !== 'update_other_page') throw failure;
        ({ token } = await takeOver());
        answer = await apiUpdate('updates/cancel', token);
      }
      saveToken(null);
      if (answer.job?.done) {
        reloadIntoUpdates();
        return;
      }
      await load();
    } catch (failure) {
      setError(failure);
    } finally {
      setRunning(false);
    }
  }

  async function inspect() {
    setInspecting(true);
    setError(null);
    try {
      show(await api('updates/inspect', {}));
    } catch (failure) {
      setError(failure);
    } finally {
      setInspecting(false);
    }
  }

  /** Fixes what was ticked: a job like an update's, shown at the top of the page. */
  async function repair(ids) {
    setError(null);
    try {
      const { job: first, token } = await api('updates/repair', { ids });
      saveToken(token);
      document.getElementById('updates-settings')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
      await run(token, first);
    } catch (failure) {
      setError(failure);
    }
  }

  async function putBack(entry) {
    setError(null);
    try {
      show(await api('updates/quarantine-restore', { id: entry.id }));
    } catch (failure) {
      setError(failure);
    }
  }

  async function restore(backup) {
    const { job: first, token } = await api('updates/restore', { id: backup.id });
    saveToken(token);
    setRestoring(null);
    await run(token, first);
  }

  async function dismiss() {
    try {
      await api('updates/dismiss', {});
      setStatus({ ...status, last: null });
    } catch (failure) {
      setError(failure);
    }
  }

  /** The result was seen: the server forgets it, this page keeps showing it until it is left. */
  function forget() {
    api('updates/dismiss', {}).catch(() => {});
  }

  /** The result is old by the time the page comes back to it: it goes from here too. */
  function expire() {
    setStatus((current) => current && { ...current, last: null });
    forget();
  }

  async function setAutoCheck(on) {
    setStatus({ ...status, autoCheck: on });
    try {
      await api('updates/auto-check', { on });
    } catch (failure) {
      setStatus({ ...status, autoCheck: !on });
      setError(failure);
    }
  }

  if (!status) {
    return html`
      <section class="settings-section" id="updates-settings">
        <h2 class="section-title">${t('updates.title')}</h2>
        ${error ? html`<${Notice} tone="danger">${errorText(error)}<//>` : html`<p class="muted">${t('status.loading')}</p>`}
      </section>`;
  }

  const newer = status.releases.filter((release) => release.newer && release.download);
  const actions = { start, carryOn, cancel, dismiss, forget, expire, onRestore: setRestoring, reload: () => load(false) };
  return html`
    <section class="settings-section" id="updates-settings">
      <h2 class="section-title">${t('updates.title')}</h2>
      ${rescuing
        ? html`<${Rescuing} version=${rescuing} />`
        : html`<${UpdateCard} status=${status} newer=${newer} job=${job} running=${running} actions=${actions} />`}
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      ${status.mode !== 'disabled' && !job && html`
        <p class="update-checked muted">
          ${status.checkedAt ? t('updates.checkedAt', { time: formatDateTime(status.checkedAt * 1000) }) : t('updates.neverChecked')}
          <span aria-hidden="true"> · </span>
          <button type="button" class="link-button" disabled=${checking} onClick=${() => load(true)}>
            ${checking ? t('updates.checking') : t('updates.checkNow')}
          </button>
        </p>
        <label class="check-row">
          <input type="checkbox" checked=${status.autoCheck} onChange=${(event) => setAutoCheck(event.currentTarget.checked)} />
          <span>${t('updates.autoCheck')}</span>
        </label>`}
    </section>
    ${status.inspection && html`
      <${Ornament} className="section-ornament" />
      <${InstallationSection}
        status=${status} busy=${Boolean(job) || running} inspecting=${inspecting}
        onInspect=${inspect} onRepair=${repair} onPutBack=${putBack} onDelete=${setRemoving}
        onDeleteAll=${() => setRemovingAll(true)} />`}
    ${status.releases.length > 0 && html`
      <${Ornament} className="section-ornament" />
      <${VersionList} status=${status} />`}
    ${(status.backups.length > 0 || status.mode === 'files') && html`
      <${Ornament} className="section-ornament" />
      <${BackupList} backups=${status.backups} busy=${Boolean(job)} onRestore=${setRestoring} onDelete=${setDeleting} />`}
    ${restoring && html`
      <${RestoreDialog} backup=${restoring} current=${status.version} onConfirm=${restore} onClose=${() => setRestoring(null)} />`}
    ${deleting && html`
      <${ConfirmDialog}
        title=${t('updates.deleteTitle', { version: deleting.version })}
        body=${t('updates.deleteBody')}
        confirmLabel=${t('action.delete')}
        onConfirm=${async () => { show(await api('updates/backup-delete', { id: deleting.id })); setDeleting(null); }}
        onClose=${() => setDeleting(null)} />`}
    ${removing && html`
      <${ConfirmDialog}
        title=${t('installation.deleteTitle', { path: removing.path })}
        body=${t('installation.deleteBody')}
        confirmLabel=${t('action.delete')}
        onConfirm=${async () => { show(await api('updates/quarantine-delete', { id: removing.id })); setRemoving(null); }}
        onClose=${() => setRemoving(null)} />`}
    ${removingAll && html`
      <${ConfirmDialog}
        title=${t('installation.deleteAllTitle', { count: status.quarantine.length })}
        body=${t('installation.deleteAllBody')}
        confirmLabel=${t('installation.deleteAll')}
        onConfirm=${async () => { show(await api('updates/quarantine-delete-all', {})); setRemovingAll(false); }}
        onClose=${() => setRemovingAll(false)} />`}`;
}

/** The top of the page: an update under way, what the last one did, a newer version, or how to update by other means. */
function UpdateCard({ status, newer, job, running, actions }) {
  const latest = newer[0];
  if (job) return html`<${UpdateProgress} job=${job} running=${running} actions=${actions} />`;
  if (status.last) return html`<${LastResult} status=${status} last=${status.last} actions=${actions} />`;
  if (status.mode === 'disabled') {
    return html`
      <div class="update-card current">
        <p class="update-version">Foliore ${status.version}</p>
        <p class="update-lede">${t('updates.disabledBody')}</p>
      </div>`;
  }
  if (!latest) {
    return html`
      <div class="update-card current">
        <p class="update-eyebrow"><span class="icon icon-check" aria-hidden="true"></span>${t('updates.upToDate')}</p>
        <p class="update-version">Foliore ${status.version}</p>
      </div>`;
  }
  return html`
    <div class="update-card available">
      <p class="update-eyebrow">${t('updates.newVersion')}</p>
      <p class="update-version">Foliore ${latest.version}</p>
      <p class="update-lede">
        ${t('updates.releasedOn', { date: formatDate(latest.publishedAt) })}
        ${newer.length > 1 ? ` ${t('updates.versionsBehind', { count: newer.length, version: status.version })}` : ` ${t('updates.youHave', { version: status.version })}`}
      </p>
      ${status.mode === 'files' && html`
        <${ReadyChecks} ready=${status.ready} />
        <div class="actions">
          <button type="button" class="button primary" disabled=${!status.ready?.ok || running} onClick=${() => actions.start(latest.version)}>
            <span class="icon icon-update" aria-hidden="true"></span>${t('updates.install', { version: latest.version })}
          </button>
          <${ExternalLink} href=${latest.url}>${t('updates.onGitHub')}<//>
        </div>
        <p class="hint">${t('updates.installHint')}</p>`}
      ${status.mode === 'readonly' && html`<${ReadOnlyHelp} status=${status} latest=${latest} onCheck=${actions.reload} />`}
      ${status.mode === 'docker' && html`<${DockerHelp} latest=${latest} />`}
      ${status.mode === 'git' && html`
        <p class="update-body">${t('updates.gitBody')}</p>
        <pre class="update-command" translate="no">git pull</pre>
        <div class="actions"><${ExternalLink} href=${latest.url}>${t('updates.onGitHub')}<//></div>`}
    </div>`;
}

/** What is checked before the button works: that the files can be replaced, the space for the backup, PHP. */
function ReadyChecks({ ready }) {
  if (!ready) return null;
  const items = [
    { ok: ready.writable, text: t('updates.readyWritable') },
    { ok: ready.space, text: t('updates.readySpace', { free: ready.freeSpace === null ? '?' : formatBytes(ready.freeSpace), backup: formatBytes(ready.needed) }) },
    { ok: ready.php, text: t('updates.readyPhp', { version: ready.phpVersion, needs: ready.phpNeeds }) },
    ...(ready.missing.length > 0 ? [{ ok: false, text: t('updates.readyExtensions', { list: ready.missing.join(', ') }) }] : []),
    { ok: true, text: t('updates.readyAccounts', { count: ready.accounts }) },
  ];
  return html`
    <ul class="update-ready">
      ${items.map((item) => html`
        <li class=${item.ok ? 'ok' : 'fail'}>
          <span class=${`icon ${item.ok ? 'icon-check' : 'icon-close'}`} aria-hidden="true"></span>${item.text}
        </li>`)}
    </ul>`;
}

function ReadOnlyHelp({ status, latest, onCheck }) {
  return html`
    <${Notice} tone="warning" title=${t('updates.readOnlyTitle')}>
      <p>${t('updates.readOnlyBody')}</p>
      <ul class="update-paths">
        ${status.notWritable.map((path) => html`<li key=${path}><code translate="no">${path}</code></li>`)}
      </ul>
      <p>${t('updates.readOnlyFix')}</p>
    <//>
    <ol class="update-manual">
      <li>${t('updates.manualDownload', { file: `foliore-web-${latest.version}.zip` })}</li>
      <li>${t('updates.manualUpload')}</li>
      <li>${t('updates.manualOpen')}</li>
    </ol>
    <div class="actions">
      <a class="button primary" href=${latest.download}>
        <span class="icon icon-download" aria-hidden="true"></span>${t('updates.downloadZip', { version: latest.version })}
      </a>
      <button type="button" class="button" onClick=${onCheck}>${t('updates.checkAgain')}</button>
    </div>`;
}

function DockerHelp({ latest }) {
  return html`
    <p class="update-body">${t('updates.dockerBody')}</p>
    <ol class="update-manual">
      <li>${t('updates.dockerDownload', { file: `foliore-web-docker-${latest.version}.zip` })}</li>
      <li>${t('updates.dockerRun')}<pre class="update-command" translate="no">docker compose up -d --build</pre></li>
    </ol>
    <p class="hint">${t('updates.dockerHint')}</p>
    <div class="actions">
      ${latest.dockerDownload && html`
        <a class="button primary" href=${latest.dockerDownload}>
          <span class="icon icon-download" aria-hidden="true"></span>${t('updates.downloadDocker', { version: latest.version })}
        </a>`}
      <${ExternalLink} href=${latest.url}>${t('updates.onGitHub')}<//>
    </div>`;
}

function stepText(job, step) {
  const values = { version: job.to, from: job.from, size: job.size ? formatBytes(job.size) : '…', count: job.accounts ?? 1 };
  if (job.kind === 'restore') return t(step === 'backup' ? 'updates.step.restoreBackup' : 'updates.step.restoreSwap', values);
  if (job.kind === 'repair' && (step === 'download' || step === 'swap')) return t(`installation.step.${step}`, values);
  return t(`updates.step.${step}`, values);
}

/** An update or a restore under way, or stopped at a step: each step with its state. */
function UpdateProgress({ job, running, actions }) {
  const steps = job.steps;
  const index = job.done ? steps.length : steps.indexOf(job.step);
  const stopped = !running && !job.done;
  const title = job.undoing ? t(job.repair ? 'installation.undoing' : 'updates.undoing')
    : job.kind === 'restore' ? t('updates.restoring') : job.kind === 'repair' ? t('installation.repairing') : t('updates.running');
  // Before the files change, cancelling drops the download and the copy; after, it undoes the update.
  const swapped = job.kind !== 'restore' && AFTER_SWAP.includes(job.step);
  return html`
    <div class="update-card running" aria-live="polite">
      <p class="update-eyebrow">${title}</p>
      <p class="update-version">Foliore ${job.from === job.to ? job.to : `${job.from} → ${job.to}`}</p>
      ${running && html`<${Progress} value=${(index + 0.5) / steps.length} label=${title} />`}
      <ol class="update-steps">
        ${steps.map((step, position) => {
          const failed = stopped && position === index && job.error;
          const state = position < index ? 'done' : position === index ? (failed ? 'failed' : running ? 'current' : 'waiting') : 'waiting';
          return html`
            <li key=${step} class=${state}>
              <span class="update-step-mark" aria-hidden="true">
                ${state === 'done' ? html`<span class="icon icon-check"></span>`
                  : state === 'current' ? html`<span class="spinner"></span>`
                    : state === 'failed' ? html`<span class="icon icon-close"></span>` : null}
              </span>
              <span>${stepText(job, step)}</span>
            </li>`;
        })}
      </ol>
      ${running && html`<p class="hint">${t(job.kind === 'repair' ? 'installation.runningHint' : 'updates.runningHint')}</p>`}
      ${stopped && job.error && html`
        <${Notice} tone="danger" title=${t('updates.stoppedTitle')}>
          <p>${errorText(job.error)}</p>
          ${job.error.message && job.error.message !== errorText(job.error) && html`<p class="muted"><code>${job.error.message}</code></p>`}
          <p>${swapped ? t('updates.stoppedAfter') : t('updates.stoppedBefore', { from: job.from })}</p>
        <//>`}
      ${stopped && !job.error && html`
        <${Notice} tone="warning" title=${t('updates.interruptedTitle')}>${t('updates.interruptedBody')}<//>`}
      ${stopped && html`
        <div class="actions">
          <button type="button" class="button primary" onClick=${actions.carryOn}>
            ${job.error ? t('updates.tryAgain') : t('updates.carryOn')}
          </button>
          ${!job.undoing && html`
            <button type="button" class="button" onClick=${actions.cancel}>
              ${swapped ? t(job.kind === 'repair' ? 'installation.undo' : 'updates.undo') : t('updates.cancelUpdate')}
            </button>`}
        </div>`}
    </div>`;
}

function Rescuing({ version }) {
  return html`
    <div class="update-card running" aria-live="polite">
      <p class="update-eyebrow">${t('updates.undoing')}</p>
      <${Progress} label=${t('updates.undoing')} />
      <p class="update-lede">${t('updates.rescuing', { version })}</p>
    </div>`;
}

// How long a result must stay on screen before it counts as seen.
const SEEN_AFTER = 2000;

/**
 * Calls onSeen once, after the element has been on screen for a moment with
 * the page in front: not while it sits in a hidden section or tab.
 */
function useSeen(ref, onSeen) {
  useEffect(() => {
    if (!onSeen || !ref.current || typeof IntersectionObserver === 'undefined') return undefined;
    let timer = null;
    let done = false;
    const wait = () => {
      clearTimeout(timer);
      timer = setTimeout(() => {
        if (document.visibilityState !== 'visible') return;
        done = true;
        observer.disconnect();
        onSeen();
      }, SEEN_AFTER);
    };
    const observer = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) wait();
      else clearTimeout(timer);
    }, { threshold: 0.3 });
    observer.observe(ref.current);
    const onVisibility = () => {
      if (!done && document.visibilityState === 'visible' && ref.current?.getClientRects().length) wait();
    };
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      clearTimeout(timer);
      observer.disconnect();
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, [Boolean(onSeen)]);
}

// How old a result that went well may be when the page comes back to it.
const KEEP_FOR = 10 * 60 * 1000;

/**
 * Calls onOld when the page comes back to the element (shown again in
 * Settings, scrolled back to, or the tab or window in front again) once the
 * moment `until` has passed. Not while it stays in view: it doesn't go from
 * under the eyes of whoever is reading it.
 */
function useGoneWhenOld(ref, until, onOld) {
  useEffect(() => {
    if (!onOld || !ref.current) return undefined;
    let shown = false;
    const check = () => {
      if (Date.now() >= until) onOld();
    };
    const observer = typeof IntersectionObserver === 'undefined' ? null : new IntersectionObserver(([entry]) => {
      shown = entry.isIntersecting;
      if (shown) check();
    });
    observer?.observe(ref.current);
    const onBack = () => {
      if (shown && document.visibilityState === 'visible') check();
    };
    document.addEventListener('visibilitychange', onBack);
    window.addEventListener('focus', onBack);
    return () => {
      observer?.disconnect();
      document.removeEventListener('visibilitychange', onBack);
      window.removeEventListener('focus', onBack);
    };
  }, [until, Boolean(onOld)]);
}

/**
 * What the last update, fix or restore did. One that went well is forgotten
 * on the server once it has been on screen a moment, so the next visit
 * doesn't show it; on this page it closes when the page comes back to it 10
 * minutes after it ended. One that failed stays until it is closed.
 */
function LastResult({ status, last, actions }) {
  const box = useRef(null);
  const failed = last.kind === 'rescued' || (last.kind === 'undone' && last.error && last.error.code !== 'update_cancelled');
  // Its age by the server's clock when the page got it, counted on from there by this one.
  const until = useMemo(() => {
    const age = status.now && last.at ? Math.max(0, status.now - last.at) * 1000 : 0;
    return Date.now() + KEEP_FOR - age;
  }, [last]);
  useSeen(box, failed ? null : actions.forget);
  useGoneWhenOld(box, until, failed ? null : actions.expire);
  return html`<div ref=${box}><${LastResultCard} status=${status} last=${last} actions=${actions} /></div>`;
}

function LastResultCard({ status, last, actions }) {
  const close = html`<button type="button" class="button" onClick=${actions.dismiss}>${t('action.close')}</button>`;
  if (last.kind === 'update') {
    const backup = status.backups.find((item) => item.id === last.backup);
    return html`
      <div class="update-card done">
        <p class="update-eyebrow"><span class="icon icon-check" aria-hidden="true"></span>${t('updates.doneEyebrow')}</p>
        <p class="update-version">Foliore ${last.to}</p>
        <p class="update-lede">${t('updates.doneBody', { count: last.accounts, from: last.from })}</p>
        ${last.kept?.length > 0 && html`<p class="hint">${t('updates.keptFiles', { files: last.kept.join(', ') })}</p>`}
        <div class="actions">
          ${backup && html`
            <button type="button" class="button" onClick=${() => actions.onRestore(backup)}>
              <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.goBackTo', { version: last.from })}
            </button>`}
          ${close}
        </div>
        ${backup && html`<p class="hint">${t('updates.doneHint')}</p>`}
      </div>`;
  }
  if (last.kind === 'repair') {
    const lines = [
      last.reinstall && t('installation.fixedFiles', { version: last.to }),
      last.quarantined > 0 && t('installation.fixedQuarantine', { count: last.quarantined }),
      last.permissionsFixed > 0 && t('installation.fixedPermissions', { count: last.permissionsFixed }),
    ].filter(Boolean);
    return html`
      <div class="update-card done">
        <p class="update-eyebrow"><span class="icon icon-check" aria-hidden="true"></span>${t('installation.fixedEyebrow')}</p>
        <p class="update-version">Foliore ${last.to}</p>
        <p class="update-lede">${lines.join(' ')}</p>
        ${last.kept?.length > 0 && html`<p class="hint">${t('installation.keptFiles', { files: last.kept.join(', ') })}</p>`}
        <div class="actions">${close}</div>
        <p class="hint">${t('installation.fixedHint')}</p>
      </div>`;
  }
  if (last.kind === 'restore') {
    return html`
      <div class="update-card done">
        <p class="update-eyebrow"><span class="icon icon-restore" aria-hidden="true"></span>${t('updates.restoredEyebrow')}</p>
        <p class="update-version">Foliore ${last.to}</p>
        <p class="update-lede">
          ${t('updates.restoredBody', { version: last.to, from: last.from })}
          ${last.databases ? ` ${t('updates.restoredDatabases')}` : ''}
        </p>
        <div class="actions">${close}</div>
      </div>`;
  }
  // undone (by itself, or cancelled after the swap) or rescued (the new version did not start)
  const cancelled = last.kind === 'undone' && last.error?.code === 'update_cancelled';
  const repair = last.kind === 'undone' && last.repair;
  const body = last.kind === 'rescued'
    ? t(last.complete ? 'updates.rescuedBody' : 'updates.rescuedIncomplete', { version: last.from, from: last.to })
    : repair ? t(cancelled ? 'installation.undoneCancelled' : 'installation.undoneBody')
      : t(cancelled ? 'updates.undoneCancelled' : 'updates.undoneBody', { version: last.to, from: last.from });
  return html`
    <div class=${`update-card ${last.kind === 'rescued' && !last.complete ? 'failed' : 'done'}`}>
      <p class="update-eyebrow"><span class="icon icon-restore" aria-hidden="true"></span>${t(repair ? 'installation.undoneEyebrow' : 'updates.undoneEyebrow')}</p>
      <p class="update-version">Foliore ${status.version}</p>
      <p class="update-lede">${body}</p>
      ${last.kind === 'undone' && !cancelled && last.error && html`
        <p class="hint">${t('updates.undoneReason', { reason: errorText(last.error) })}</p>
        ${last.error.message && html`<p class="hint"><code>${last.error.message}</code></p>`}`}
      <div class="actions">${close}</div>
    </div>`;
}

// Findings the page puts in one line: the release's files, put back together.
const RELEASE_KINDS = ['missing', 'changed', 'extra'];
const SEVERITY = { danger: 0, warning: 1, info: 2 };

function defaultSelection(inspection) {
  return new Set((inspection?.findings || []).filter((finding) => finding.selected).map((finding) => finding.id));
}

/** Why a finding is there, in a sentence. */
function findingWhy(finding) {
  const detail = finding.detail || {};
  switch (finding.kind) {
    case 'edited': return t('installation.why.edited');
    case 'script': return t(detail.data ? 'installation.why.scriptData' : 'installation.why.script');
    case 'library': return t(detail.oldData ? 'installation.why.oldData' : 'installation.why.library');
    case 'copy': return `${t('installation.why.copy', { version: detail.version })}${detail.library ? ` ${t('installation.why.copyLibrary')}` : ''}`;
    case 'site': return t('installation.why.site', { version: detail.version });
    case 'misplaced': return detail.of ? t('installation.why.misplaced', { file: detail.of }) : t('installation.why.misplacedFolder');
    case 'foreign': return t(detail.git ? 'installation.why.git' : detail.data ? 'installation.why.foreignData' : 'installation.why.foreign');
    default: return t(`installation.why.${finding.kind}`);
  }
}

/**
 * The installation compared with its release: what is missing, changed or
 * extra, and what shouldn't be in Foliore's folders. Ticked items are fixed
 * together, with a backup first; what comes out goes to the quarantine.
 */
function InstallationSection({ status, busy, inspecting, onInspect, onRepair, onPutBack, onDelete, onDeleteAll }) {
  const inspection = status.inspection;
  const [selected, setSelected] = useState(() => defaultSelection(inspection));
  const [fixing, setFixing] = useState(false);
  useEffect(() => setSelected(defaultSelection(inspection)), [inspection.at, inspection.findings.length]);

  const findings = [...inspection.findings].sort((a, b) => SEVERITY[a.severity] - SEVERITY[b.severity]);
  const release = findings.filter((finding) => RELEASE_KINDS.includes(finding.kind));
  const others = findings.filter((finding) => !RELEASE_KINDS.includes(finding.kind));
  const canFix = status.mode === 'files';
  const releaseOn = release.length > 0 && release.every((finding) => selected.has(finding.id));
  const count = release.length + others.length;

  function toggle(ids, on) {
    const next = new Set(selected);
    ids.forEach((id) => (on ? next.add(id) : next.delete(id)));
    setSelected(next);
  }

  async function fix() {
    setFixing(true);
    try {
      await onRepair([...selected]);
    } finally {
      setFixing(false);
    }
  }

  const counts = ['missing', 'changed', 'extra']
    .map((kind) => [kind, release.filter((finding) => finding.kind === kind).length])
    .filter(([, n]) => n > 0)
    .map(([kind, n]) => t(`installation.count.${kind}`, { count: n }));
  const releaseSeverity = release.some((finding) => finding.severity === 'danger') ? 'danger' : 'warning';
  const modeHint = { readonly: 'installation.readonlyHint', docker: 'installation.dockerHint', git: 'installation.gitHint', disabled: 'installation.disabledHint' }[status.mode];

  return html`
    <section class="settings-section" id="installation">
      <h2 class="section-title">${t('installation.title')}</h2>
      <p class="update-checked muted">
        ${t('installation.checkedAt', { time: formatDateTime(inspection.at * 1000) })}
        <span aria-hidden="true"> · </span>
        <button type="button" class="link-button" disabled=${inspecting || busy} onClick=${onInspect}>
          ${inspecting ? t('installation.checking') : t('installation.checkAgain')}
        </button>
      </p>
      ${status.php && html`<${PhpChecks} php=${status.php} />`}
      ${!inspection.manifest && html`<${Notice} tone="info">${t('installation.noManifest')}<//>`}
      ${count === 0 ? html`
        <div class="update-card done">
          <p class="update-eyebrow"><span class="icon icon-check" aria-hidden="true"></span>${t('installation.allGood')}</p>
          <p class="update-lede">
            ${inspection.manifest ? t('installation.allGoodBody', { count: inspection.files, version: inspection.version }) : t('installation.allGoodNoList')}
          </p>
        </div>` : html`
        <p class="install-summary">${t('installation.found', { count: count + (inspection.hidden || 0) })}</p>
        <ul class="install-list">
          ${release.length > 0 && html`
            <li class=${`install-item ${releaseSeverity}`}>
              <label class="install-check">
                ${canFix && html`
                  <input type="checkbox" checked=${releaseOn} disabled=${busy}
                    onChange=${(event) => toggle(release.map((finding) => finding.id), event.currentTarget.checked)} />`}
                <span class="install-text">
                  <span class="install-head"><strong>${t('installation.releaseFiles', { version: inspection.version })}</strong></span>
                  <span class="install-why">${counts.join(' · ')}. ${t('installation.why.release')}</span>
                </span>
              </label>
              <details class="install-details">
                <summary>${t('installation.showFiles')}</summary>
                <ul class="install-files">
                  ${release.map((finding) => html`
                    <li key=${finding.id}>
                      <code translate="no">${finding.path}</code>
                      <span class=${`install-tag ${finding.severity}`}>${t(`installation.kind.${finding.kind}`)}</span>
                    </li>`)}
                </ul>
              </details>
            </li>`}
          ${others.map((finding) => html`
            <li key=${finding.id} class=${`install-item ${finding.severity}`}>
              <label class="install-check">
                ${canFix && finding.fix && html`
                  <input type="checkbox" checked=${selected.has(finding.id)} disabled=${busy}
                    onChange=${(event) => toggle([finding.id], event.currentTarget.checked)} />`}
                <span class="install-text">
                  ${finding.kind === 'writable' ? html`
                    <span class="install-head"><strong>${t('installation.writableTitle', { count: finding.detail.count })}</strong></span>
                    <span class="install-why">${t('installation.why.writable')}</span>` : html`
                    <span class="install-head">
                      <code translate="no">${finding.path}</code>
                      <span class=${`install-tag ${finding.severity}`}>${t(`installation.kind.${finding.kind}`)}</span>
                    </span>
                    <span class="install-why">${findingWhy(finding)}</span>`}
                  ${canFix && finding.kind === 'edited' && html`<span class="install-why">${t('installation.originalHint')}</span>`}
                </span>
              </label>
              ${finding.kind === 'writable' && html`
                <details class="install-details">
                  <summary>${t('installation.showFiles')}</summary>
                  <ul class="install-files">
                    ${finding.detail.paths.map((path) => html`<li key=${path}><code translate="no">${path}</code></li>`)}
                  </ul>
                </details>`}
            </li>`)}
        </ul>
        ${inspection.hidden > 0 && html`<p class="hint">${t('installation.hidden', { count: inspection.hidden })}</p>`}
        ${canFix ? html`
          <div class="actions">
            <button type="button" class="button primary" disabled=${selected.size === 0 || busy || fixing} onClick=${fix}>
              <span class="icon icon-check" aria-hidden="true"></span>${t('installation.fix')}
            </button>
          </div>
          <p class="hint">${t('installation.fixHint')}</p>` : modeHint && html`
          <p class="hint">${t(modeHint, { version: inspection.version })}</p>`}`}
      ${status.quarantine.length > 0 && html`
        <${QuarantineList} entries=${status.quarantine} busy=${busy} onPutBack=${onPutBack} onDelete=${onDelete} onDeleteAll=${onDeleteAll} />`}
    </section>`;
}

// A change of PHP stays in sight this long after it was noticed.
const PHP_CHANGE_SHOWN = 30 * 24 * 3600;

/**
 * The server's PHP: what the installer checked, checked again (hosts change
 * PHP's version and extensions after Foliore is installed), and the last
 * change noticed. What is fine folds away.
 */
function PhpChecks({ php }) {
  const problems = php.items.filter((item) => !item.ok);
  const change = php.change && Date.now() / 1000 - php.change.at < PHP_CHANGE_SHOWN ? php.change : null;
  const row = (item) => html`
    <li key=${item.id} class=${item.ok ? 'ok' : item.required ? 'fail' : 'warn'}>
      <span class="mark" aria-hidden="true">${item.ok ? '✓' : item.required ? '✕' : '!'}</span>
      <span class="label">${t(`requirement.${item.id}`, item)}</span>
      ${!item.ok && html`<span class="detail">${t(`requirement.${item.id}.missing`, item)}</span>`}
    </li>`;
  const changes = change && [
    change.from !== change.to && `${change.from} → ${change.to}`,
    change.off.length > 0 && t('installation.phpOff', { list: change.off.join(', '), count: change.off.length }),
    change.on.length > 0 && t('installation.phpOn', { list: change.on.join(', '), count: change.on.length }),
  ].filter(Boolean);
  const required = problems.some((item) => item.required);
  return html`
    <div class="php-checks">
      <h3 class="php-title">${t('installation.phpTitle', { version: php.version })}</h3>
      ${change && changes.length > 0 && html`
        <${Notice} tone=${change.off.length > 0 ? 'warning' : 'info'}>
          ${t('installation.phpChanged', { time: formatDateTime(change.at * 1000), changes: changes.join(' · ') })}
        <//>`}
      ${problems.length === 0 ? html`
        <p class="php-ok"><span class="icon icon-check" aria-hidden="true"></span>${t('installation.phpAllGood')}</p>` : html`
        <ul class="checks">${problems.map(row)}</ul>
        <p class="hint">${t(required ? 'installation.phpHelpRequired' : 'installation.phpHelp')}</p>`}
      <details class="install-details">
        <summary>${t('installation.phpShowAll')}</summary>
        <ul class="checks">${php.items.map(row)}</ul>
      </details>
    </div>`;
}

/** What fixes took out of Foliore's folders: each can go back where it was, or be deleted. */
function QuarantineList({ entries, busy, onPutBack, onDelete, onDeleteAll }) {
  return html`
    <div class="install-quarantine">
      <h3>${t('installation.quarantine')}</h3>
      <ul class="account-list">
        ${entries.map((entry) => html`
          <li key=${entry.id} class="account-row">
            <div class="account-name">
              <code translate="no">${entry.path}</code>
              <span class="account-tag">${t(`installation.kind.${entry.kind}`)}</span>
            </div>
            <p class="account-state">${t('installation.movedAt', { time: formatDateTime(entry.movedAt * 1000) })} · ${formatBytes(entry.size)}</p>
            <div class="actions tight">
              <button type="button" class="button small" disabled=${busy} onClick=${() => onPutBack(entry)}>
                <span class="icon icon-restore" aria-hidden="true"></span>${t('installation.putBack')}
              </button>
              <button type="button" class="button small quiet" disabled=${busy} onClick=${() => onDelete(entry)}>${t('action.delete')}</button>
            </div>
          </li>`)}
      </ul>
      ${entries.length > 1 && html`
        <div class="actions">
          <button type="button" class="button small quiet" disabled=${busy} onClick=${onDeleteAll}>
            <span class="icon icon-delete" aria-hidden="true"></span>${t('installation.deleteAll')}
          </button>
        </div>`}
      <p class="hint">${t('installation.quarantineHint')}</p>
    </div>`;
}

/**
 * Every version on GitHub, newest first. The ones newer than this server's
 * are open with their notes; the installed one and the older ones open on a tap.
 */
function VersionList({ status }) {
  const [open, setOpen] = useState(() => new Set(status.releases.filter((release) => release.newer).map((release) => release.version)));
  const [all, setAll] = useState(false);
  const installedAt = status.releases.findIndex((release) => release.version === status.version);
  const shown = all || installedAt < 0 ? status.releases : status.releases.slice(0, installedAt + 1 + OLDER_SHOWN);

  function toggle(version) {
    const next = new Set(open);
    if (next.has(version)) next.delete(version);
    else next.add(version);
    setOpen(next);
  }

  return html`
    <section class="settings-section" id="versions">
      <h2 class="section-title">${t('updates.versions')}</h2>
      <ul class="version-list">
        ${shown.map((release) => html`
          <li key=${release.version} class=${release.newer ? 'newer' : ''}>
            <button type="button" class="version-row" aria-expanded=${open.has(release.version)} onClick=${() => toggle(release.version)}>
              <span class="version-name">${release.version}</span>
              ${release.newer && html`<span class="account-tag">${t('updates.tagNew')}</span>`}
              ${release.version === status.version && html`<span class="account-tag you">${t('updates.tagInstalled')}</span>`}
              <span class="version-date muted">${release.publishedAt ? formatDate(release.publishedAt) : ''}</span>
              <span class=${`icon ${open.has(release.version) ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
            </button>
            ${open.has(release.version) && html`<div class="release-notes" lang="en">${markdown(release.notes)}</div>`}
          </li>`)}
      </ul>
      <p class="links">
        ${!all && shown.length < status.releases.length && html`
          <button type="button" class="link-button" onClick=${() => setAll(true)}>${t('updates.showOlder')}</button>`}
        <${ExternalLink} href=${status.repository}>${t('updates.allOnGitHub')}<//>
      </p>
    </section>`;
}

/** The copies taken before each update (and before going back), newest first. */
function BackupList({ backups, busy, onRestore, onDelete }) {
  return html`
    <section class="settings-section" id="backups">
      <h2 class="section-title">${t('updates.backups')}</h2>
      ${backups.length === 0 ? html`<p class="muted">${t('updates.noBackups')}</p>` : html`
        <ul class="account-list backup-list">
          ${backups.map((backup) => html`
            <li key=${backup.id} class="account-row">
              <div class="account-name">
                <strong>Foliore ${backup.version}</strong>
                ${backup.reason === 'restore' && html`<span class="account-tag">${t('updates.tagBeforeRestore')}</span>`}
              </div>
              <p class="account-state">
                ${t(`updates.backupReason.${backup.reason}`, { version: backup.target })}
                <br />${formatDateTime(backup.createdAt * 1000)} · ${formatBytes(backup.size)}
              </p>
              <div class="actions tight">
                <button type="button" class="button small" disabled=${busy} onClick=${() => onRestore(backup)}>
                  <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.restore', { version: backup.version })}
                </button>
                <button type="button" class="button small quiet" disabled=${busy} onClick=${() => onDelete(backup)}>${t('action.delete')}</button>
              </div>
            </li>`)}
        </ul>`}
      <p class="hint">${t('updates.backupsHint')}</p>
    </section>`;
}

/** Going back to a backup: what returns, what is kept, and that the present is saved first. */
function RestoreDialog({ backup, current, onConfirm, onClose }) {
  const [what, setWhat] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api('updates/backup', undefined, { id: backup.id }).then(setWhat, setError);
  }, [backup.id]);

  async function confirm() {
    setBusy(true);
    setError(null);
    try {
      await onConfirm(backup);
    } catch (failure) {
      setError(failure);
      setBusy(false);
    }
  }

  const since = what?.since || {};
  const changes = (since.books || 0) + (since.edits || 0) + (since.positions || 0) + (since.accounts || 0);
  return html`
    <${Dialog} title=${t('updates.restoreTitle', { version: backup.version })} onClose=${busy ? () => {} : onClose} className="small">
      <p>${t('updates.restoreCode', { from: current, version: backup.version })}</p>
      ${!what && !error && html`<p class="muted">${t('status.loading')}</p>`}
      ${what && (what.schemaChanged
        ? html`
          <p>${t('updates.restoreDatabases', { date: formatDateTime(backup.createdAt * 1000) })}</p>
          ${changes > 0 && html`
            <${Notice} tone="warning" title=${t('updates.restoreSinceTitle')}>
              <ul class="restore-since">
                ${since.books > 0 && html`<li>${t('updates.sinceBooks', { count: since.books })}</li>`}
                ${since.edits > 0 && html`<li>${t('updates.sinceEdits', { count: since.edits })}</li>`}
                ${since.positions > 0 && html`<li>${t('updates.sincePositions', { count: since.positions })}</li>`}
                ${since.accounts > 0 && html`<li>${t('updates.sinceAccounts', { count: since.accounts })}</li>`}
              </ul>
              <p>${t('updates.restoreSinceKept')}</p>
            <//>`}`
        : html`<${Notice} tone="success">${t('updates.restoreSameSchema')}<//>`)}
      <p class="muted">${t('updates.restoreSafety', { version: current })}</p>
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('action.cancel')}</button>
        <button type="button" class="button primary" autofocus disabled=${!what || busy} onClick=${confirm}>
          <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.restore', { version: backup.version })}
        </button>
      </div>
    <//>`;
}

/**
 * The release notes are the CHANGELOG's Markdown, in English: headings,
 * lists, bold, code and links. They become elements, never HTML, so nothing
 * in them runs.
 */
export function markdown(text) {
  const blocks = [];
  let list = null;
  for (const line of String(text || '').split('\n')) {
    const heading = /^#{2,4}\s+(.*)$/.exec(line);
    const item = /^\s*[-*]\s+(.*)$/.exec(line);
    if (item) {
      if (!list) {
        list = [];
        blocks.push({ list });
      }
      list.push(item[1]);
      continue;
    }
    if (list && /^\s{2,}\S/.test(line)) {
      // A list item that goes on in the next line.
      list[list.length - 1] += ` ${line.trim()}`;
      continue;
    }
    list = null;
    if (heading) blocks.push({ heading: heading[1] });
    else if (line.trim() !== '') blocks.push({ paragraph: line.trim() });
  }
  return blocks.map((block) => {
    if (block.heading) return html`<h3>${inline(block.heading)}</h3>`;
    if (block.list) return html`<ul>${block.list.map((item) => html`<li>${inline(item)}</li>`)}</ul>`;
    return html`<p>${inline(block.paragraph)}</p>`;
  });
}

function inline(text) {
  const parts = [];
  const pattern = /\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\((https:\/\/[^)\s]+)\)/g;
  let last = 0;
  for (const match of text.matchAll(pattern)) {
    if (match.index > last) parts.push(text.slice(last, match.index));
    if (match[1] !== undefined) parts.push(html`<strong>${match[1]}</strong>`);
    else if (match[2] !== undefined) parts.push(html`<code>${match[2]}</code>`);
    else parts.push(html`<${ExternalLink} href=${match[4]}>${match[3]}<//>`);
    last = match.index + match[0].length;
  }
  if (last < text.length) parts.push(text.slice(last));
  return parts;
}

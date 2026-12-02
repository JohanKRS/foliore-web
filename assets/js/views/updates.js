// Settings › Updates, for administrators: the version this server runs, the
// newer ones on GitHub with what changes in each, updating in place with a
// backup taken first, and the backups to go back to.
//
// Where the server can't replace its own files (a Docker image, a folder PHP
// may not write), the page says how to update by hand instead.

import { html, useEffect, useState } from '../lib.js';
import { api } from '../api.js';
import { errorText, t } from '../i18n.js';
import { Dialog, ExternalLink, Notice, Progress } from './common.js';
import { Ornament } from './chrome.js';
import { formatBytes, formatDate, formatDateTime } from '../format.js';

const RELEASES_URL = 'https://github.com/JohanKRS/foliore-web/releases';
const STEPS = ['download', 'verify', 'backup', 'swap', 'migrate', 'check'];
// How many versions older than the installed one show before "Show older versions".
const OLDER_SHOWN = 3;

export function UpdatesSection() {
  const [status, setStatus] = useState(null);
  const [error, setError] = useState(null);
  const [checking, setChecking] = useState(false);
  const [restoring, setRestoring] = useState(null);

  async function load(check = false) {
    setChecking(check);
    setError(null);
    try {
      setStatus(await api(check ? 'updates/check' : 'updates', check ? {} : undefined));
    } catch (failure) {
      setError(failure);
    } finally {
      setChecking(false);
    }
  }

  useEffect(() => {
    load();
  }, []);

  if (!status) {
    return html`
      <section class="settings-section" id="updates-settings">
        <h2 class="section-title">${t('updates.title')}</h2>
        ${error ? html`<${Notice} tone="danger">${errorText(error)}<//>` : html`<p class="muted">${t('status.loading')}</p>`}
      </section>`;
  }

  const newer = status.releases.filter((release) => release.newer);
  return html`
    <section class="settings-section" id="updates-settings">
      <h2 class="section-title">${t('updates.title')}</h2>
      <${UpdateCard} status=${status} newer=${newer} onRestore=${setRestoring} />
      ${error && html`<${Notice} tone="danger">${errorText(error)}<//>`}
      <p class="update-checked muted">
        ${status.checkedAt ? t('updates.checkedAt', { time: formatDateTime(status.checkedAt) }) : t('updates.neverChecked')}
        <span aria-hidden="true"> · </span>
        <button type="button" class="link-button" disabled=${checking} onClick=${() => load(true)}>
          ${checking ? t('updates.checking') : t('updates.checkNow')}
        </button>
      </p>
      <label class="check-row">
        <input type="checkbox" checked=${status.autoCheck} />
        <span>${t('updates.autoCheck')}</span>
      </label>
    </section>
    <${Ornament} className="section-ornament" />
    <${VersionList} status=${status} />
    ${status.mode === 'files' && html`
      <${Ornament} className="section-ornament" />
      <${BackupList} backups=${status.backups} onRestore=${setRestoring} />`}
    ${restoring && html`<${RestoreDialog} backup=${restoring} current=${status.version} onClose=${() => setRestoring(null)} />`}`;
}

/** The top of the page: up to date, a newer version and its button, an update under way, or how to update by hand. */
function UpdateCard({ status, newer, onRestore }) {
  const latest = newer[0];
  if (status.job) return html`<${UpdateProgress} job=${status.job} />`;
  if (status.lastUpdate) {
    const backup = status.backups.find((item) => item.id === status.lastUpdate.backup);
    return html`
      <div class="update-card done">
        <p class="update-eyebrow"><span class="icon icon-check" aria-hidden="true"></span>${t('updates.doneEyebrow')}</p>
        <p class="update-version">Foliore ${status.version}</p>
        <p class="update-lede">${t('updates.doneBody', { count: status.lastUpdate.accounts, from: status.lastUpdate.from })}</p>
        ${backup && html`
          <div class="actions">
            <button type="button" class="button" onClick=${() => onRestore(backup)}>
              <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.goBackTo', { version: status.lastUpdate.from })}
            </button>
          </div>
          <p class="hint">${t('updates.doneHint')}</p>`}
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
          <button type="button" class="button primary" disabled=${!status.ready.ok}>
            <span class="icon icon-update" aria-hidden="true"></span>${t('updates.install', { version: latest.version })}
          </button>
          <${ExternalLink} href=${latest.url}>${t('updates.onGitHub')}<//>
        </div>
        <p class="hint">${t('updates.installHint')}</p>`}
      ${status.mode === 'readonly' && html`<${ReadOnlyHelp} status=${status} latest=${latest} />`}
      ${status.mode === 'docker' && html`<${DockerHelp} latest=${latest} />`}
    </div>`;
}

/** What is checked before the button works: that the files can be replaced, the space for the backup, PHP. */
function ReadyChecks({ ready }) {
  const items = [
    { ok: ready.writable, text: t('updates.readyWritable') },
    { ok: ready.space, text: t('updates.readySpace', { free: formatBytes(ready.freeSpace), backup: formatBytes(ready.backupSize) }) },
    { ok: ready.php, text: t('updates.readyPhp', { version: ready.phpVersion, needs: ready.phpNeeds }) },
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

function ReadOnlyHelp({ status, latest }) {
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
      <button type="button" class="button">${t('updates.checkAgain')}</button>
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
      <a class="button primary" href=${latest.dockerDownload}>
        <span class="icon icon-download" aria-hidden="true"></span>${t('updates.downloadDocker', { version: latest.version })}
      </a>
      <${ExternalLink} href=${latest.url}>${t('updates.onGitHub')}<//>
    </div>`;
}

/** An update under way: each step with its state, the browser driving one short request per step. */
function UpdateProgress({ job }) {
  const index = STEPS.indexOf(job.step);
  return html`
    <div class="update-card running" aria-live="polite">
      <p class="update-eyebrow">${t('updates.running')}</p>
      <p class="update-version">Foliore ${job.from} → ${job.to}</p>
      <${Progress} value=${(index + 0.5) / STEPS.length} label=${t('updates.running')} />
      <ol class="update-steps">
        ${STEPS.map((step, position) => {
          const state = position < index ? 'done' : position === index ? 'current' : 'waiting';
          return html`
            <li key=${step} class=${state}>
              <span class="update-step-mark" aria-hidden="true">
                ${state === 'done' ? html`<span class="icon icon-check"></span>` : state === 'current' ? html`<span class="spinner"></span>` : null}
              </span>
              <span>${t(`updates.step.${step}`, { version: job.to, size: formatBytes(job.size), count: job.accounts })}</span>
            </li>`;
        })}
      </ol>
      <p class="hint">${t('updates.runningHint')}</p>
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
              <span class="version-date muted">${formatDate(release.publishedAt)}</span>
              <span class=${`icon ${open.has(release.version) ? 'icon-expand-less' : 'icon-expand-more'}`} aria-hidden="true"></span>
            </button>
            ${open.has(release.version) && html`<div class="release-notes">${markdown(release.notes)}</div>`}
          </li>`)}
      </ul>
      <p class="links">
        ${!all && shown.length < status.releases.length && html`
          <button type="button" class="link-button" onClick=${() => setAll(true)}>${t('updates.showOlder')}</button>`}
        <${ExternalLink} href=${RELEASES_URL}>${t('updates.allOnGitHub')}<//>
      </p>
    </section>`;
}

/** The copies taken before each update (and before going back), newest first. */
function BackupList({ backups, onRestore }) {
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
                <br />${formatDateTime(backup.createdAt)} · ${formatBytes(backup.size)}
              </p>
              <div class="actions tight">
                <button type="button" class="button small" onClick=${() => onRestore(backup)}>
                  <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.restore', { version: backup.version })}
                </button>
                <button type="button" class="button small quiet">${t('action.delete')}</button>
              </div>
            </li>`)}
        </ul>`}
      <p class="hint">${t('updates.backupsHint')}</p>
    </section>`;
}

/** Going back to a backup: what returns, what is kept, and that the present is saved first. */
function RestoreDialog({ backup, current, onClose }) {
  const since = backup.since || {};
  const changes = (since.books || 0) + (since.edits || 0) + (since.positions || 0);
  return html`
    <${Dialog} title=${t('updates.restoreTitle', { version: backup.version })} onClose=${onClose} className="small">
      <p>${t('updates.restoreCode', { from: current, version: backup.version })}</p>
      ${backup.schemaChanged
        ? html`
          <p>${t('updates.restoreDatabases', { date: formatDateTime(backup.createdAt) })}</p>
          ${changes > 0 && html`
            <${Notice} tone="warning" title=${t('updates.restoreSinceTitle')}>
              <ul class="restore-since">
                ${since.books > 0 && html`<li>${t('updates.sinceBooks', { count: since.books })}</li>`}
                ${since.edits > 0 && html`<li>${t('updates.sinceEdits', { count: since.edits })}</li>`}
                ${since.positions > 0 && html`<li>${t('updates.sincePositions', { count: since.positions })}</li>`}
              </ul>
              <p>${t('updates.restoreSinceKept')}</p>
            <//>`}`
        : html`<${Notice} tone="success">${t('updates.restoreSameSchema')}<//>`}
      <p class="muted">${t('updates.restoreSafety', { version: current })}</p>
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose}>${t('action.cancel')}</button>
        <button type="button" class="button primary" autofocus>
          <span class="icon icon-restore" aria-hidden="true"></span>${t('updates.restore', { version: backup.version })}
        </button>
      </div>
    <//>`;
}

/**
 * The release notes are the CHANGELOG's Markdown: headings, lists, bold,
 * code and links. They become elements, never HTML, so nothing in them runs.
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
    list = null;
    if (heading) blocks.push({ heading: heading[1] });
    else if (line.trim() !== '') blocks.push({ paragraph: line.trim() });
  }
  return blocks.map((block) => {
    if (block.heading) return html`<h3>${noteHeading(block.heading)}</h3>`;
    if (block.list) return html`<ul>${block.list.map((item) => html`<li>${inline(item)}</li>`)}</ul>`;
    return html`<p>${inline(block.paragraph)}</p>`;
  });
}

/** The CHANGELOG's own headings, in the interface's language. */
function noteHeading(text) {
  const key = `updates.heading.${text.trim().toLowerCase()}`;
  const translated = t(key);
  return translated === key ? text : translated;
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

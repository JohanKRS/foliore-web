import { html, useState } from '../lib.js';
import { errorText, t } from '../i18n.js';
import { languageName } from '../languages.js';
import { authorsLabel, coverUrl, formatPublished } from '../format.js';
import { isFinished } from '../uploads.js';
import { Dialog, Notice, Progress } from './common.js';
import { Cover } from './library.js';

function failureText(item) {
  if (item.state === 'unknown') return t('upload.unknown');
  if (item.reason) return t(`upload.reason.${item.reason}`);
  if (item.error) return errorText(item.error);
  return t('error.unknown');
}

/** Progress and summary of the current import, in a corner of the page. */
export function UploadPanel({ uploads, onReview }) {
  const { items, reviews, busy } = uploads;
  const [open, setOpen] = useState(false);
  if (!items.length && !reviews.length) return null;

  const count = (...states) => items.filter((item) => states.includes(item.state)).length;
  const finished = items.filter(isFinished).length;
  const current = items.find((item) => item.state === 'uploading');
  const failed = items.filter((item) => item.state === 'failed' || item.state === 'unknown');
  const overall = items.length ? (finished + (current ? current.progress : 0)) / items.length : 1;

  const summary = [
    ['upload.imported', count('imported')],
    ['upload.duplicates', count('duplicate')],
    ['upload.waiting', reviews.length],
    ['upload.failed', failed.length],
    ['upload.cancelled', count('cancelled')],
  ].filter(([, number]) => number > 0);

  return html`
    <aside class="upload-panel card" aria-live="polite">
      ${busy && html`
        <div class="upload-head">
          <strong>${t('upload.progress', { current: Math.min(finished + 1, items.length), total: items.length })}</strong>
          <button type="button" class="button small" onClick=${uploads.cancelAll}>${t('action.cancel')}</button>
        </div>
        <${Progress} value=${overall} label=${t('upload.progressLabel')} />
        ${current && html`<p class="upload-file" title=${current.name}>
          ${current.converting ? t('upload.converting', { name: current.name })
            : current.progress >= 1 ? t('upload.processing', { name: current.name }) : current.name}
        </p>`}`}
      ${!busy && html`
        <div class="upload-head">
          <strong>${items.length ? t('upload.finished') : t('upload.pendingTitle')}</strong>
          ${items.length > 0 && html`
            <button type="button" class="icon-button" aria-label=${t('action.close')} onClick=${uploads.clear}>
              <span class="icon icon-close" aria-hidden="true"></span>
            </button>`}
        </div>`}
      ${summary.length > 0 && html`
        <ul class="upload-summary">
          ${summary.map(([key, number]) => html`<li class=${key.replace('.', '-')}>${t(key, { count: number })}</li>`)}
        </ul>`}
      ${failed.length > 0 && html`
        <details class="upload-failures" open=${open} onToggle=${(event) => setOpen(event.currentTarget.open)}>
          <summary>${t('upload.showProblems')}</summary>
          <ul>
            ${failed.map((item) => html`<li><span class="name">${item.name}</span><span class="muted">${failureText(item)}</span></li>`)}
          </ul>
        </details>`}
      ${reviews.length > 0 && html`
        <div class="actions">
          <button type="button" class="button primary small" onClick=${onReview}>${t('duplicates.open', { count: reviews.length })}</button>
        </div>`}
    </aside>`;
}

function CopyDetails({ heading, copy, cover, bookId }) {
  const details = [copy.publisher, formatPublished(copy.publishedDate), copy.language ? languageName(copy.language) : null].filter(Boolean);
  return html`
    <div class="copy">
      <${Cover} title=${copy.title} authors=${copy.authors} src=${cover} toneKey=${bookId || copy.title} />
      <div class="copy-text">
        <span class="copy-heading">${heading}</span>
        <strong>${copy.title}</strong>
        <span>${authorsLabel(copy.authors)}</span>
        ${details.length > 0 && html`<span class="muted small">${details.join(' · ')}</span>`}
      </div>
    </div>`;
}

/** Same book content as a book already in the library: the person picks which copy stays. */
export function DuplicatesDialog({ reviews, onResolve, onClose }) {
  const initial = (review) => (review.existing ? 'keep_library' : 'use_imported');
  const [choices, setChoices] = useState(() => Object.fromEntries(reviews.map((review) => [review.id, initial(review)])));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const choiceFor = (review) => choices[review.id] ?? initial(review);
  const choose = (id, choice) => setChoices((current) => ({ ...current, [id]: choice }));
  const chooseAll = (choice) => setChoices(Object.fromEntries(reviews.map((review) => [review.id, review.existing ? choice : 'use_imported'])));

  async function apply() {
    setBusy(true);
    setError(null);
    const results = await onResolve(Object.fromEntries(reviews.map((review) => [review.id, choiceFor(review)])));
    const failure = results.find((result) => result.status === 'failed');
    setBusy(false);
    if (failure) {
      setError(failure.error || { code: failure.reason ? `upload.reason.${failure.reason}` : 'unknown' });
      return;
    }
    onClose();
  }

  return html`
    <${Dialog} title=${t('duplicates.title')} onClose=${busy ? () => {} : onClose} className="wide" dismissable=${false}>
      <p>${t('duplicates.description', { count: reviews.length })}</p>
      ${reviews.length > 1 && html`
        <div class="actions tight">
          <button type="button" class="button small" onClick=${() => chooseAll('keep_library')}>${t('duplicates.allLibrary')}</button>
          <button type="button" class="button small" onClick=${() => chooseAll('use_imported')}>${t('duplicates.allImported')}</button>
        </div>`}
      <div class="duplicates">
        ${reviews.map((review) => html`
          <fieldset class="duplicate" key=${review.id}>
            <legend>${review.name}</legend>
            <p class="muted small">${t('duplicates.sameContent')}</p>
            <div class="duplicate-copies">
              ${review.existing
                ? html`
                  <label class=${`copy-choice ${choiceFor(review) === 'keep_library' ? 'selected' : ''}`}>
                    <input type="radio" name=${`dup-${review.id}`} checked=${choiceFor(review) === 'keep_library'}
                      onChange=${() => choose(review.id, 'keep_library')} />
                    <${CopyDetails} heading=${t('duplicates.libraryCopy')} copy=${review.existing}
                      cover=${coverUrl(review.existing.id, review.existing.cover)} bookId=${review.existing.id} />
                    <span class="choice-label">${t('duplicates.keepLibrary')}</span>
                  </label>`
                : html`<p class="muted">${t('duplicates.libraryCopyGone')}</p>`}
              <label class=${`copy-choice ${choiceFor(review) === 'use_imported' ? 'selected' : ''}`}>
                <input type="radio" name=${`dup-${review.id}`} checked=${choiceFor(review) === 'use_imported'}
                  onChange=${() => choose(review.id, 'use_imported')} />
                <${CopyDetails} heading=${t('duplicates.importedCopy')} copy=${review.incoming} cover=${review.incoming.cover} />
                <span class="choice-label">${t('duplicates.useImported')}</span>
              </label>
            </div>
          </fieldset>`)}
      </div>
      ${error && html`<${Notice} tone="danger">${error.code && error.code.startsWith('upload.') ? t(error.code) : errorText(error)}<//>`}
      <div class="actions end">
        <button type="button" class="button" onClick=${onClose} disabled=${busy}>${t('duplicates.later')}</button>
        <button type="button" class="button primary" onClick=${apply} disabled=${busy}>
          ${busy ? t('status.saving') : t('duplicates.apply')}
        </button>
      </div>
    <//>`;
}

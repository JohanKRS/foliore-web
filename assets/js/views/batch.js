// Edit on many books chosen in the library: one dialog, with a switch at its
// top between the fields typed by hand and, with an OpenAI API key, the AI
// filling them in or drawing the covers. What each way holds stays as it was
// while another is in sight; the way used last is the one that opens next.

import { html, useMemo, useState } from '../lib.js';
import { t } from '../i18n.js';
import { authorsLabel, seriesLabel } from '../format.js';
import { SourceSwitch } from './ai.js';
import { useChatBeside } from './ai-chat.js';
import { BatchEditDialog, EMPTY_BATCH } from './edit.js';
import { AiBatchFillDialog, AiSeriesCoversDialog, BookThumb } from './ai-batch.js';

const WAYS = ['fields', 'fill', 'covers'];
const KEPT = 'foliore.batchWay';

function keptWay() {
  try {
    const way = localStorage.getItem(KEPT);
    return WAYS.includes(way) ? way : 'fields';
  } catch {
    return 'fields';
  }
}

function keepWay(way) {
  try {
    localStorage.setItem(KEPT, way);
  } catch {
    // Private windows may refuse: the next Edit opens on the fields.
  }
}

/** The switch between the three ways; still while one of them is saving. */
function WaySwitch({ value, onChange, disabled }) {
  const label = (icon, text) => html`${icon && html`<span class="icon icon-auto-awesome" aria-hidden="true"></span>`}${text}`;
  return html`
    <div class="batch-ways">
      <${SourceSwitch} value=${value} onChange=${onChange} disabled=${disabled} options=${[
        { value: 'fields', label: label(false, t('batch.wayFields')) },
        { value: 'fill', label: label(true, t('batch.wayFill')) },
        { value: 'covers', label: label(true, t('batch.wayCovers')) },
      ]} />
    </div>`;
}

/**
 * Beside the fields on a computer, where the AI's conversation is in the
 * other two ways: the books chosen, each with the series and number it gets
 * from what is typed.
 */
function BooksAside({ books, draft, onClose, closing }) {
  const series = draft.seriesName.trim();
  const start = Number(draft.seriesIndexStart.trim().replace(',', '.'));
  const numbered = draft.seriesIndexStart.trim() !== '' && Number.isFinite(start);
  const authors = draft.authors.trim();
  return html`
    <aside class="ai-chat batch-aside" aria-label=${t('aiBatch.books')}>
      <header class="ai-chat-head">
        <h3>${t('aiBatch.books')}</h3>
        <button type="button" class="icon-button" aria-label=${t('action.close')} onClick=${closing ? () => {} : onClose}>
          <span class="icon icon-close" aria-hidden="true"></span>
        </button>
      </header>
      <ul class="batch-aside-books">
        ${books.map((book, index) => {
          const next = {
            seriesName: series || book.seriesName,
            seriesIndex: numbered ? start + index : book.seriesIndex,
          };
          const line = [authors || authorsLabel(book.authors), seriesLabel(next)].filter(Boolean).join(' · ');
          return html`
            <li key=${book.id} class="batch-book listed">
              <${BookThumb} book=${book} />
              <div class="batch-book-text">
                <p class="batch-book-title">${book.title}</p>
                <p class="small muted">${line}</p>
              </div>
            </li>`;
        })}
      </ul>
    </aside>`;
}

/**
 * Edit, on the books chosen (two or more). onDone(message)(count) closes it
 * once something was saved, with the line to show.
 */
export function BatchDialog({ books, aiReady, onDone, onClose }) {
  const chosen = useMemo(() => books, []);
  const ids = useMemo(() => chosen.map((book) => book.id), [chosen]);
  const [way, setWay] = useState(keptWay);
  // The ways opened so far stay, out of sight, so going back finds them as they were.
  const [opened, setOpened] = useState(() => new Set([way]));
  const [draft, setDraft] = useState(EMPTY_BATCH);
  const [saving, setSaving] = useState(false);
  const beside = useChatBeside();
  const shown = aiReady ? way : 'fields';
  const go = (next) => {
    setWay(next);
    setOpened((now) => (now.has(next) ? now : new Set([...now, next])));
    keepWay(next);
  };
  const switcher = aiReady ? (disabled) => html`<${WaySwitch} value=${shown} onChange=${go} disabled=${disabled} />` : null;
  const title = t('batch.dialogTitle', { count: chosen.length });
  // With the AI there, the fields take the same room as its two ways, the books in its conversation's place.
  const wide = aiReady && beside;
  return html`
    <${BatchEditDialog} ids=${ids} hidden=${shown !== 'fields'} draft=${draft} onDraft=${setDraft} switcher=${switcher}
      className=${wide ? 'wide with-chat batch-fields' : ''} onBusy=${setSaving}
      aside=${wide ? html`<${BooksAside} books=${chosen} draft=${draft} onClose=${onClose} closing=${saving} />` : null}
      onDone=${onDone('batch.done')} onClose=${onClose} />
    ${aiReady && opened.has('fill') && html`
      <${AiBatchFillDialog} books=${chosen} title=${title} switcher=${switcher} hidden=${shown !== 'fill'}
        onDone=${onDone('batch.done')} onClose=${onClose} />`}
    ${aiReady && opened.has('covers') && html`
      <${AiSeriesCoversDialog} books=${chosen} title=${title} switcher=${switcher} hidden=${shown !== 'covers'}
        onDone=${onDone('aiBatch.coversDone')} onClose=${onClose} />`}`;
}

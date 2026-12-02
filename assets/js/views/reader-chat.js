// The conversation about the book in the reader: a column at the right on a
// computer, a sheet from the bottom on a phone. The person asks about a
// passage they selected or about where they are; the AI looks in the book
// through BookTools, here in the page, only up to where they have read
// unless they open it to the whole book, and answers with links to the
// passages it means. The conversation lasts while the book is open.

import { html, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { t } from '../i18n.js';
import { AiChat, AiMessage } from './ai-chat.js';

// The conversation goes whole with every message (for OpenAI's prompt cache), under the server's limit on a request.
const MAX_SENT = 700_000;
// Rounds of tools for one message before giving up; the server makes the AI answer after 16 calls.
const MAX_ROUNDS = 12;
let keys = 0;

/** A translated line with one of its values in bold, wherever the language puts it. */
function withBold(key, params, name) {
  const marker = '\u0000';
  const [before, after = ''] = t(key, { ...params, [name]: marker }).split(marker);
  return html`${before}<strong>${params[name]}</strong>${after}`;
}

/** The grey line of a look in the book: done, or under way. */
function StepLine({ step, running = false }) {
  const icon = step.kind === 'search' ? 'search' : step.kind === 'read' ? 'read' : 'contents';
  const where = step.scope === 'read' ? 'Read' : 'All';
  const text = step.kind === 'search'
    ? html`${withBold(`reader.chat${running ? 'Searching' : 'Searched'}${where}`, { query: `“${step.query}”` }, 'query')}${!running && html` · ${t('reader.chatMatches', { count: step.count })}`}`
    : step.kind === 'read'
      ? withBold(running ? 'reader.chatReading' : 'reader.chatRead', { title: step.title }, 'title')
      : t(running ? 'reader.chatContentsRunning' : 'reader.chatContents');
  return html`
    <p class=${`chat-step ${running ? 'running' : ''}`}>
      ${running
        ? html`<span class="chat-dots" aria-hidden="true"><span></span><span></span><span></span></span>`
        : html`<span class=${`icon icon-${icon}`} aria-hidden="true"></span>`}
      <span>${text}</span>
    </p>`;
}

/** The step a call will show while it runs. */
function upcoming(tools, call, limit) {
  const scope = limit ? 'read' : 'all';
  if (call.name === 'search_book') return { kind: 'search', query: String(call.arguments.query || '').trim().slice(0, 200), scope };
  if (call.name === 'read_section') return { kind: 'read', title: tools.title(Number(call.arguments.section) - 1), scope };
  return { kind: 'contents', scope };
}

/** The conversation's oldest exchanges left out, when it grows past what one request takes. */
function trimmed(items) {
  let kept = items;
  while (kept.length && JSON.stringify(kept).length > MAX_SENT) {
    const next = kept.findIndex((item, index) => index > 0 && item.role === 'user');
    kept = next > 0 ? kept.slice(next) : [];
  }
  return kept;
}

const paragraphs = (text) => text.split(/\n\s*\n|\n/).map((part) => part.trim()).filter(Boolean);

/**
 * @param {object} props id: the book; tools: BookTools; where(): where the
 *   reader is now ({ section, title, percent, readTo, limit }); attachment: the
 *   passage asked about ({ text, section, offset, title }) or null;
 *   onGo(passage): shows a passage in the book.
 */
export function ReaderChat({ id, tools, where, attachment, onAttachment, onGo, onClose, focus, beside, open }) {
  const [entries, setEntries] = useState([]);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [running, setRunning] = useState(null);
  const [error, setError] = useState(null);
  const [wholeBook, setWholeBook] = useState(false);
  const items = useRef([]);

  async function send(text) {
    const here = where();
    const quote = attachment;
    const before = trimmed(items.current);
    const mine = { key: `m${++keys}`, who: 'me', text, quote };
    // The limit as it is now: the section being read, up to the end of the page or of the passage asked about.
    const limit = wholeBook ? null : {
      ...here.limit,
      ...(quote && quote.section >= here.limit.section && {
        section: quote.section,
        offset: quote.section === here.limit.section ? here.limit.offset : quote.offset,
        through: quote.offset + quote.text.length,
      }),
    };
    setEntries((now) => [...now, mine]);
    setDraft('');
    onAttachment(null);
    setBusy(true);
    setRunning({ steps: [], step: null });
    setError(null);
    const steps = [];
    let turn = [];
    try {
      const ask = (body) => api('ai/book-chat', { id, sections: tools.count, items: [...before, ...turn], ...body }).then((result) => result.answer);
      let answer = await ask({
        message: {
          text,
          quote: quote ? quote.text.slice(0, 1000) : null,
          quoteSection: quote ? quote.section + 1 : null,
          at: { section: here.section + 1, title: here.title, percent: here.percent, readTo: Math.max(limit?.section ?? here.readTo, here.section) + 1 },
          wholeBook,
        },
      });
      for (let round = 0; answer.calls.length; round += 1) {
        if (round >= MAX_ROUNDS) throw new Error('too many rounds');
        turn = [...turn, ...answer.items];
        const outputs = [];
        for (const call of answer.calls) {
          setRunning({ steps: [...steps], step: upcoming(tools, call, limit) });
          const { output, step } = await tools.run(call.name, call.arguments || {}, limit);
          if (step) steps.push(step);
          outputs.push({ callId: call.callId, output });
        }
        setRunning({ steps: [...steps], step: null });
        answer = await ask({ outputs });
      }
      turn = [...turn, ...answer.items];
      items.current = [...before, ...turn];
      const passages = [];
      for (const passage of answer.passages || []) {
        const found = await tools.find(passage.section - 1, passage.quote, limit);
        if (found && !passages.some((other) => other.section === found.section && other.offset === found.offset)) {
          passages.push({ ...found, label: passage.label || t('reader.chatGoTo') });
        }
      }
      setEntries((now) => [...now, { key: `a${++keys}`, who: 'ai', steps, reply: answer.reply || '', passages }]);
    } catch (failure) {
      // Nothing of this message stays: it comes back to the box, with its passage.
      setEntries((now) => now.filter((entry) => entry !== mine));
      setDraft((now) => now || text);
      if (quote) onAttachment(quote);
      setError(failure);
    } finally {
      setBusy(false);
      setRunning(null);
    }
  }

  const messages = entries.map((entry) => (entry.who === 'me'
    ? {
      key: entry.key,
      who: 'me',
      content: html`
        ${entry.quote && html`
          <blockquote class="chat-quote">
            <span class="chat-quote-text">${entry.quote.text}</span>
            <span class="chat-quote-where">${entry.quote.title}</span>
          </blockquote>`}
        ${entry.text && html`<span>${entry.text}</span>`}`,
    }
    : {
      key: entry.key,
      who: 'ai',
      content: html`
        ${entry.steps.length > 0 && html`<div class="chat-steps">${entry.steps.map((step, index) => html`<${StepLine} key=${index} step=${step} />`)}</div>`}
        ${paragraphs(entry.reply).map((part) => html`<p>${part}</p>`)}
        ${entry.passages.map((passage) => html`
          <button type="button" class="chat-link chat-passage" onClick=${() => onGo(passage)}>
            ${passage.label}<span class="icon icon-arrow-forward" aria-hidden="true"></span>
          </button>`)}`,
    }));

  const working = running && html`
    <${AiMessage}>
      <div class="chat-steps">
        ${running.steps.map((step, index) => html`<${StepLine} key=${index} step=${step} />`)}
        ${running.step
          ? html`<${StepLine} step=${running.step} running />`
          : html`<p class="chat-step running"><span class="chat-dots" aria-hidden="true"><span></span><span></span><span></span></span><span>${t('ai.chatThinking')}</span></p>`}
      </div>
    <//>`;

  const limitChoice = html`
    <label class="chat-limit">
      <span class=${`icon ${wholeBook ? 'icon-read' : 'icon-visibility-off'}`} aria-hidden="true"></span>
      <select aria-label=${t('reader.chatLimit')} value=${wholeBook ? 'all' : 'read'} disabled=${busy}
        onChange=${(event) => setWholeBook(event.currentTarget.value === 'all')}>
        <option value="read">${t('reader.chatLimitRead')}</option>
        <option value="all">${t('reader.chatLimitAll')}</option>
      </select>
      <span class="icon icon-expand-more" aria-hidden="true"></span>
    </label>`;

  const passage = attachment && html`
    <div class="chat-attachment">
      <blockquote class="chat-quote">
        <span class="chat-quote-text">${attachment.text}</span>
        <span class="chat-quote-where">${attachment.title}</span>
      </blockquote>
      <button type="button" class="icon-button" aria-label=${t('reader.chatRemovePassage')} title=${t('reader.chatRemovePassage')}
        disabled=${busy} onClick=${() => onAttachment(null)}>
        <span class="icon icon-close" aria-hidden="true"></span>
      </button>
    </div>`;

  return html`
    <div class=${`reader-chat ${beside ? 'beside' : 'sheet'} ${open ? 'open' : ''}`} inert=${!open}>
      ${!beside && html`<span class="reader-chat-grip" aria-hidden="true"></span>`}
      <${AiChat} className="reader-ai-chat" beside messages=${messages} sending=${busy} canSend=${!busy} error=${error}
        placeholder=${t(attachment ? 'reader.chatPlaceholderPassage' : 'reader.chatPlaceholder')}
        draft=${draft} onDraft=${setDraft} onSend=${send} onClose=${onClose} head=${limitChoice} attachment=${passage}
        working=${working} progress=${running ? running.steps.length * 2 + (running.step ? 1 : 0) : 0} focus=${focus}
        allowEmpty=${Boolean(attachment)} />
    </div>`;
}

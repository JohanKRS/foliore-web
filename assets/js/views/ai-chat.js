// The conversation beside what the AI made (the covers, or a book's details):
// the first request goes out from the options as before, and then the person
// sees what the AI says about it and asks for changes here. On a computer it
// is a column at the dialog's right; on a phone or an upright tablet, a tab
// beside the covers or the preview.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';
import { AiError } from './ai.js';

// Wide enough for the options and the covers beside a column of the conversation.
const SIDE_BY_SIDE = '(min-width: 1024px)';

/** True where the conversation is a column beside the rest, false where it is a tab. */
export function useChatBeside() {
  const [beside, setBeside] = useState(() => window.matchMedia(SIDE_BY_SIDE).matches);
  useEffect(() => {
    const query = window.matchMedia(SIDE_BY_SIDE);
    const change = () => setBeside(query.matches);
    query.addEventListener('change', change);
    change();
    return () => query.removeEventListener('change', change);
  }, []);
  return beside;
}

/** The two tabs on a phone: what the AI made, and the conversation, with how many answers came since it was seen. */
export function ChatTabs({ value, onChange, firstLabel, unread }) {
  const tab = (key, label, count) => html`
    <button type="button" role="tab" aria-selected=${value === key} class=${value === key ? 'on' : ''} onClick=${() => onChange(key)}>
      ${label}${count > 0 && html`<span class="chat-tabs-count">${count}</span>`}
    </button>`;
  return html`
    <div class="chat-tabs" role="tablist">
      ${tab('main', firstLabel, 0)}
      ${tab('chat', t('ai.chatTitle'), value === 'chat' ? 0 : unread)}
    </div>`;
}

/** One message of the AI's, with its mark at the side. */
export function AiMessage({ children }) {
  return html`
    <div class="chat-message ai">
      <span class="chat-who" aria-hidden="true"><span class="icon icon-auto-awesome"></span></span>
      <div class="chat-text">${children}</div>
    </div>`;
}

/**
 * The column: the messages so far (their content made by the dialog), a
 * line while the AI answers, and the box to write in. Enter sends,
 * Shift+Enter starts a new line. A message that could not be sent comes
 * back to the box.
 */
export function AiChat({ subtitle, empty, messages, sending, canSend, placeholder, hint, error, draft, onDraft, onSend, onClose, beside }) {
  const log = useRef(null);
  const box = useRef(null);
  const count = messages.length;
  // The newest message is in sight: at the end whenever something is added.
  useLayoutEffect(() => {
    if (log.current) log.current.scrollTop = log.current.scrollHeight;
  }, [count, sending, error]);
  // The box grows with what is written, up to a few lines.
  useLayoutEffect(() => {
    const area = box.current;
    if (!area) return;
    area.style.height = 'auto';
    area.style.height = `${Math.min(area.scrollHeight, 160)}px`;
  }, [draft]);
  const text = draft.trim();
  const send = () => {
    if (text && canSend && !sending) onSend(text);
  };
  return html`
    <aside class="ai-chat" aria-label=${t('ai.chatTitle')}>
      ${beside && html`
        <header class="ai-chat-head">
          <div>
            <h3>${t('ai.chatTitle')}</h3>
            ${subtitle && html`<p>${subtitle}</p>`}
          </div>
          ${onClose && html`
            <button type="button" class="icon-button" aria-label=${t('action.close')} onClick=${onClose}>
              <span class="icon icon-close" aria-hidden="true"></span>
            </button>`}
        </header>`}
      <div class="ai-chat-log" ref=${log} aria-live="polite">
        ${count === 0 && html`<p class="ai-chat-empty">${empty}</p>`}
        ${messages.map((message) => (message.who === 'me'
          ? html`<div key=${message.key} class="chat-message me">${message.content}</div>`
          : html`<${AiMessage} key=${message.key}>${message.content}<//>`))}
        ${sending && html`
          <${AiMessage}><p class="chat-working"><span class="chat-dots" aria-hidden="true"><span></span><span></span><span></span></span>${t('ai.chatThinking')}</p><//>`}
        ${error && html`<div class="chat-error"><${AiError} error=${error} /></div>`}
      </div>
      <div class="ai-chat-compose">
        <div class="chat-box">
          <textarea ref=${box} rows="1" maxlength="2000" placeholder=${placeholder} aria-label=${placeholder} value=${draft}
            onInput=${(event) => onDraft(event.currentTarget.value)}
            onKeyDown=${(event) => {
              if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                send();
              }
            }}></textarea>
          <button type="button" class="chat-send" aria-label=${t('ai.chatSend')} title=${t('ai.chatSend')} disabled=${!text || !canSend || sending} onClick=${send}>
            <span class="icon icon-arrow-up" aria-hidden="true"></span>
          </button>
        </div>
        ${hint && html`<p class="chat-hint">${hint}</p>`}
      </div>
    </aside>`;
}

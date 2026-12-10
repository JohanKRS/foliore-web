// The conversation beside what the AI made (the covers, or a book's details):
// the first request goes out from the options as before, and then the person
// sees what the AI says about it and asks for changes here. On a computer it
// is a column at the dialog's right; on a phone or an upright tablet, a tab
// beside the covers or the preview.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';
import { AiError, GoogleSuggestions } from './ai.js';
import { AddImageButton, PastedImages, pasteHandlers } from './pasted.js';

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

/**
 * Starts the conversation over: the dialog goes back to its options, and the
 * next request researches again and draws from nothing. The one before stays
 * on the Conversations page.
 */
export function NewChatButton({ onClick, disabled }) {
  return html`
    <button type="button" class="icon-button chat-new" aria-label=${t('ai.chatNew')} data-tip=${t('ai.chatNew')} disabled=${disabled} onClick=${onClick}>
      <span class="icon icon-add-comment" aria-hidden="true"></span>
    </button>`;
}

/** One message of the AI's, at the left like in a messenger; the person's own are at the right. */
export function AiMessage({ children, search = null }) {
  return html`
    <div class="chat-message ai">
      <div class="chat-text">${children}</div>
      ${search && html`<${GoogleSuggestions} search=${search} />`}
    </div>`;
}

/**
 * The column: the messages so far (their content made by the dialog), a
 * line while the AI answers, and the box to write in. Enter sends,
 * Shift+Enter starts a new line. A message that could not be sent comes
 * back to the box. With pasted (usePasted), images pasted into the box,
 * dropped on it or picked go with the message. The reader's conversation
 * adds to the header (head), above the box (attachment) and in it (extra),
 * and shows its own progress while the AI answers (working, with progress
 * changing as it goes); focus puts the cursor in the box when it changes;
 * allowEmpty sends with nothing written (a passage asked about alone);
 * compose takes the box's place (a voice conversation). Without open, the
 * box waits: it comes in once the AI has answered for the first time, so
 * the options' own button is the only one to press until then. With
 * onStop, while the AI works (busy) the send button stops it when nothing
 * is written, and a message can still be sent: the dialog stops what is
 * going on and answers the message, to steer it.
 */
export function AiChat({ empty, messages, sending, canSend, placeholder, error, draft, onDraft, onSend, onClose, beside, pasted = null,
  head = null, attachment = null, extra = null, working = null, progress = 0, focus = 0, className = '', allowEmpty = false, compose = null, open = true,
  busy = false, onStop = null, title = null }) {
  const log = useRef(null);
  const box = useRef(null);
  const pinned = useRef(true);
  // A box that was waiting comes in moving; one there from the start just is.
  const waited = useRef(!open);
  const count = messages.length;
  // The newest message is in sight unless the user scrolled up to read earlier ones.
  useLayoutEffect(() => {
    if (log.current && pinned.current) log.current.scrollTop = log.current.scrollHeight;
  }, [count, sending, error, progress, open]);
  useEffect(() => {
    if (focus) box.current?.focus({ preventScroll: true });
  }, [focus]);
  // The box grows with what is written (or the hint, on a narrow column), up to a few lines; again when its width changes.
  const fit = () => {
    const area = box.current;
    if (!area) return;
    area.style.height = 'auto';
    area.style.height = `${Math.min(area.scrollHeight, 160)}px`;
  };
  useLayoutEffect(fit, [draft]);
  // Watched again when the box comes back after something took its place (compose).
  useEffect(() => {
    if (!box.current || typeof ResizeObserver === 'undefined') return undefined;
    let width = box.current.clientWidth;
    const watch = new ResizeObserver(() => {
      if (!box.current || box.current.clientWidth === width) return;
      width = box.current.clientWidth;
      fit();
    });
    watch.observe(box.current);
    fit();
    return () => watch.disconnect();
  }, [Boolean(compose), open]);
  const text = draft.trim();
  const ready = (text || allowEmpty) && canSend && (!sending || onStop) && !pasted?.working;
  const stopping = Boolean(onStop) && busy && !text;
  const send = () => {
    if (ready) {
      pinned.current = true;
      onSend(text);
    }
  };
  const onLogScroll = (event) => {
    const element = event.currentTarget;
    pinned.current = element.scrollHeight - element.scrollTop - element.clientHeight < 64;
  };
  return html`
    <aside class=${`ai-chat ${className}`} aria-label=${t('ai.chatTitle')}>
      ${beside && html`
        <header class="ai-chat-head">
          <h3>${title || t('ai.chatTitle')}</h3>
          ${head}
          ${onClose && html`
            <button type="button" class="icon-button" aria-label=${t('action.close')} onClick=${onClose}>
              <span class="icon icon-close" aria-hidden="true"></span>
            </button>`}
        </header>`}
      <div class="ai-chat-log" ref=${log} aria-live="polite" onScroll=${onLogScroll}>
        ${count === 0 && empty && (typeof empty === 'string' ? html`<p class="ai-chat-empty">${empty}</p>` : empty)}
        ${messages.map((message) => (message.who === 'me'
          ? html`<div key=${message.key} class="chat-message me">${message.content}</div>`
          : html`<${AiMessage} key=${message.key} search=${message.search}>${message.content}<//>`))}
        ${sending && (working || html`
          <${AiMessage}><p class="chat-working"><span class="chat-dots" aria-hidden="true"><span></span><span></span><span></span></span>${t('ai.chatThinking')}</p><//>`)}
        ${error && html`<div class="chat-error"><${AiError} error=${error} /></div>`}
      </div>
      ${open && html`<div class=${`ai-chat-compose ${waited.current ? 'arriving' : ''}`} ...${pasted ? pasteHandlers(pasted, !canSend) : {}}>
        ${pasted && html`<${PastedImages} images=${pasted.images} onRemove=${pasted.remove} />`}
        ${attachment}
        ${compose || html`<div class="chat-box">
          <textarea ref=${box} rows="1" maxlength="2000" placeholder=${placeholder} aria-label=${placeholder} value=${draft}
            onInput=${(event) => onDraft(event.currentTarget.value)}
            onKeyDown=${(event) => {
              if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                event.preventDefault();
                send();
              }
            }}></textarea>
          ${pasted && html`<${AddImageButton} pasted=${pasted} disabled=${!canSend} />`}
          ${extra}
          ${stopping ? html`
            <button type="button" class="chat-send stop" aria-label=${t('ai.chatStop')} data-tip=${t('ai.chatStop')} onClick=${onStop}>
              <span class="icon icon-stop" aria-hidden="true"></span>
            </button>` : html`
            <button type="button" class="chat-send" aria-label=${t('ai.chatSend')} data-tip=${t('ai.chatSend')} disabled=${!ready} onClick=${send}>
              <span class="icon icon-arrow-up" aria-hidden="true"></span>
            </button>`}
        </div>`}
      </div>`}
    </aside>`;
}

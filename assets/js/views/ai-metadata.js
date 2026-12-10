// The AI tab of the metadata dialog: a preview of the book's details, filled
// and checked on the web from what is in the editor, and a conversation
// beside it to ask about it or change it. Applying the preview puts every
// field into the editor; saving keeps them, and the conversation then keeps
// that it was applied, so the same preview is not offered again.

import { html, useEffect, useRef, useState } from '../lib.js';
import { t } from '../i18n.js';
import { Dialog } from './common.js';
import { AiDataNotice, AiError, AiWorking, GoogleSuggestions, MetadataNotes, PreviewRows, StylePicks, changedFields, useLibraryPicks, useMetadataNotes } from './ai.js';
import { AiChat, ChatTabs, useChatBeside } from './ai-chat.js';
import { asError, markApplied, useConversation } from '../conversations.js';

/** The fields an answer changed, from the preview before it. */
const fieldsOf = (entry) => (entry.preview && entry.before ? changedFields(entry.before, entry.preview) : []);

export function AiMetadataDialog({ title, header, bookId, draft, conversationId = null, onApply, onClose }) {
  const [notes, setNotes] = useMetadataNotes();
  const styles = useLibraryPicks('books', [bookId], draft.seriesName, draft.authors);
  const [error, setError] = useState(null);
  const [message, setMessage] = useState('');
  const [sendError, setSendError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const beside = useChatBeside();
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  // The preview and the conversation are kept on the server, which fills and answers while the dialog is closed.
  const { conversation: kept, view, act, loading } = useConversation('metadata', [bookId], { id: conversationId });
  const preview = view ? view.preview : null;
  const chat = view ? view.chat : null;
  const running = Boolean(view && view.busy === 'preview');
  const asking = Boolean(view && view.busy === 'chat');
  // The fields the last answer changed, marked in the preview until the next one.
  const last = chat ? [...chat.log].reverse().find((entry) => entry.kind === 'preview' || (entry.kind === 'assistant' && entry.preview)) : null;
  const changed = last && last.kind === 'assistant' ? new Set(changedFields(last.before, last.preview)) : null;
  // The preview shown was saved with the book already: it is not offered again until the AI brings another.
  const applied = Boolean(view && view.applied);

  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  // An answer that came while the preview was in sight is counted on the conversation's tab.
  const said = useRef(null);
  useEffect(() => {
    // A conversation opened again starts counting once it is here: what it already holds is not new.
    if (loading) return;
    const count = chat ? chat.log.filter((entry) => entry.kind !== 'user').length : 0;
    if (said.current !== null && count > said.current && !beside && tab !== 'chat') setUnread((now) => now + count - said.current);
    said.current = count;
  }, [chat]);

  // A message the AI could not answer goes back to the box.
  const returned = view ? view.returned : null;
  const putBack = useRef(null);
  useEffect(() => {
    if (!returned || putBack.current === returned.key) return;
    putBack.current = returned.key;
    setMessage((now) => now || returned.text);
  }, [returned && returned.key]);

  async function generate() {
    setError(null);
    try {
      await act('generate', { metadata: draft, prompt: t('ai.metadataDefaultPrompt'), notes, references: styles.chosen });
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /** Stops what the AI is doing: its answer, when it comes, is left. */
  async function stop() {
    try {
      await act('stop');
    } catch (failure) {
      if (alive.current) setError(failure);
    }
  }

  /** A message to the AI; an answer that changes something brings the whole preview again, with the changes marked. Sent while the AI works, it steers it. */
  async function ask(text) {
    setMessage('');
    setSendError(null);
    try {
      await act('ask', { text, metadata: draft, prompt: t('ai.metadataDefaultPrompt') });
    } catch (failure) {
      if (!alive.current) return;
      setMessage(text);
      setSendError(failure);
    }
  }

  const working = running || asking;
  const ready = preview && !working;
  const withChat = beside || chat !== null;
  const onChatTab = withChat && !beside && tab === 'chat';
  let previews = 0;
  const messages = (chat ? chat.log : []).map((entry) => {
    if (entry.kind === 'user') return { who: 'me', key: entry.key, content: entry.text };
    if (entry.kind === 'preview') {
      previews += 1;
      return { who: 'ai', key: entry.key, search: entry.search, content: [
        html`<p>${previews > 1 ? t('ai.chatMetaAgain') : t('ai.chatMetaFirst')}</p>`, entry.note && html`<p>${entry.note}</p>`] };
    }
    return { who: 'ai', key: entry.key, search: entry.search, content: [
      entry.text && html`<p>${entry.text}</p>`,
      fieldsOf(entry).length > 0 && html`<p>${t('ai.chatChanged', { count: fieldsOf(entry).length })}</p>`,
      fieldsOf(entry).length > 0 && html`<p class="chat-fields">${fieldsOf(entry).map((field) => html`<span key=${field}>${t(`edit.field.${field}`)}</span>`)}</p>`] };
  });
  const conversation = withChat && html`
    <${AiChat} beside=${beside} empty=${t('ai.chatMetaEmpty')} messages=${messages} sending=${asking}
      canSend=${chat !== null} placeholder=${t('ai.chatMetaPlaceholder')} error=${sendError || asError(view && view.chatError)}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${onClose} open=${chat !== null} busy=${working} onStop=${stop} />`;

  return html`
    <${Dialog} title=${title} onClose=${onClose}
      className=${`lookup-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabPreview')} unread=${unread} />`}
      ${onChatTab ? conversation : html`
        ${header}
        <h3 class="lookup-label">${t('ai.previewLabel')}</h3>
        ${running && html`<${AiWorking} label=${t('ai.progressMetadata')} />`}
        ${!running && (error || (view && view.error)) && html`<${AiError} error=${error || asError(view.error)} />`}
        ${!running && html`<${PreviewRows} preview=${preview} changed=${changed} />`}
        ${!running && !beside && last?.search && html`<${GoogleSuggestions} search=${last.search} />`}
        <${StylePicks} picks=${styles} disabled=${working} />
        <${MetadataNotes} id=${`${bookId}-ai-notes`} value=${notes} onChange=${setNotes} disabled=${working} />
        <${AiDataNotice} />
        <div class="actions">
          ${ready && html`
            <button type="button" class="button" onClick=${generate}>
              <span class="icon icon-auto-awesome" aria-hidden="true"></span>${t('ai.regeneratePreview')}
            </button>`}
          ${ready
            ? html`
              <button type="button" class="button primary" disabled=${applied}
                onClick=${() => onApply(preview, kept && last ? () => markApplied(kept.id, { key: last.key }).catch(() => {}) : null)}>
                <span class="icon icon-check" aria-hidden="true"></span>${applied ? t('ai.previewApplied') : t('ai.applyPreview')}
              </button>`
            : html`
              <button type="button" class="button primary" disabled=${working || loading} onClick=${generate}>
                <span class="icon icon-auto-awesome" aria-hidden="true"></span>${running ? t('ai.generating') : t('ai.generatePreview')}
              </button>`}
        </div>`}
    <//>`;
}

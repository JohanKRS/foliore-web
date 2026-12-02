// The AI tab of the metadata dialog: a preview of the book's details, filled
// and checked on the web from what is in the editor, and a conversation
// beside it to ask about it or change it. Applying the preview puts every
// field into the editor; saving keeps them.

import { html, useEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { language, t } from '../i18n.js';
import { Dialog } from './common.js';
import { AiDataNotice, AiError, AiWorking, MetadataNotes, PreviewRows, StylePicks, changedFields, useLibraryPicks, useMetadataNotes } from './ai.js';
import { AiChat, ChatTabs, useChatBeside } from './ai-chat.js';

/** What the conversation sends of each entry: the same each time, so OpenAI reads what was said before from its cache. */
const sent = (entry) => (entry.kind === 'user' ? { kind: 'user', text: entry.text }
  : entry.kind === 'assistant' ? { kind: 'assistant', text: entry.text, preview: entry.preview || undefined }
    : { kind: 'preview', preview: entry.preview, note: entry.note || undefined });

export function AiMetadataDialog({ title, header, bookId, draft, onApply, onClose }) {
  const [notes, setNotes] = useMetadataNotes();
  const styles = useLibraryPicks('books', [bookId], draft.seriesName, draft.authors);
  const [preview, setPreview] = useState(null);
  const [changed, setChanged] = useState(null);
  const [running, setRunning] = useState(false);
  const [error, setError] = useState(null);
  // The conversation: the previews, the person's messages and the AI's answers, in order.
  const [chat, setChat] = useState(null);
  const [message, setMessage] = useState('');
  const [asking, setAsking] = useState(false);
  const [chatError, setChatError] = useState(null);
  const [tab, setTab] = useState('main');
  const [unread, setUnread] = useState(0);
  const beside = useChatBeside();
  const alive = useRef(true);
  const counter = useRef(0);
  const latest = useRef({});
  latest.current = { chat, preview, tab, beside };
  useEffect(() => () => { alive.current = false; }, []);

  const tell = () => {
    if (!latest.current.beside && latest.current.tab !== 'chat') setUnread((count) => count + 1);
  };
  const showTab = (key) => {
    setTab(key);
    if (key === 'chat') setUnread(0);
  };

  async function generate() {
    setRunning(true);
    setError(null);
    const context = { notes, references: styles.chosen };
    try {
      const result = await api('ai/metadata', {
        id: bookId, metadata: draft, prompt: t('ai.metadataDefaultPrompt'), notes, uiLanguage: language(),
        references: styles.chosen.length ? styles.chosen : undefined,
      });
      if (!alive.current) return;
      setPreview(result.preview);
      setChanged(null);
      const entry = { kind: 'preview', key: `m${++counter.current}`, preview: result.preview, note: result.note || '' };
      setChat((current) => (current ? { ...current, log: [...current.log, entry] } : { context, log: [entry] }));
      tell();
    } catch (failure) {
      if (alive.current) setError(failure);
    } finally {
      if (alive.current) setRunning(false);
    }
  }

  /** A message to the AI; an answer that changes something brings the whole preview again, with the changes marked. */
  async function ask(text) {
    const current = latest.current.chat;
    if (!current) return;
    const mine = { kind: 'user', key: `m${++counter.current}`, text };
    const log = [...current.log, mine];
    setChat({ ...current, log });
    setMessage('');
    setChatError(null);
    setAsking(true);
    try {
      const { answer } = await api('ai/metadata-chat', {
        id: bookId, metadata: draft, prompt: t('ai.metadataDefaultPrompt'), notes: current.context.notes, uiLanguage: language(),
        references: current.context.references.length ? current.context.references : undefined, log: log.map(sent),
      });
      if (!alive.current) return;
      const fields = answer.preview ? changedFields(latest.current.preview, answer.preview) : [];
      if (answer.preview) {
        setPreview(answer.preview);
        setChanged(new Set(fields));
      }
      setChat((now) => ({ ...now, log: [...now.log, { kind: 'assistant', key: `m${++counter.current}`, text: answer.reply, preview: answer.preview, fields }] }));
      tell();
    } catch (failure) {
      if (!alive.current) return;
      // The message goes back to the box, to send again.
      setChat((now) => ({ ...now, log: now.log.filter((entry) => entry !== mine) }));
      setMessage(text);
      setChatError(failure);
    } finally {
      if (alive.current) setAsking(false);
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
      return { who: 'ai', key: entry.key, content: [
        html`<p>${previews > 1 ? t('ai.chatMetaAgain') : t('ai.chatMetaFirst')}</p>`, entry.note && html`<p>${entry.note}</p>`] };
    }
    return { who: 'ai', key: entry.key, content: [
      entry.text && html`<p>${entry.text}</p>`,
      entry.fields.length > 0 && html`<p>${t('ai.chatChanged', { count: entry.fields.length })}</p>`,
      entry.fields.length > 0 && html`<p class="chat-fields">${entry.fields.map((field) => html`<span key=${field}>${t(`edit.field.${field}`)}</span>`)}</p>`] };
  });
  const conversation = withChat && html`
    <${AiChat} beside=${beside} subtitle=${t('ai.chatMetaSubtitle')} empty=${t('ai.chatMetaEmpty')} messages=${messages} sending=${asking}
      canSend=${chat !== null && !working} placeholder=${t('ai.chatMetaPlaceholder')} hint=${t('ai.chatMetaHint')} error=${chatError}
      draft=${message} onDraft=${setMessage} onSend=${ask} onClose=${onClose} />`;

  return html`
    <${Dialog} title=${title} onClose=${onClose}
      className=${`lookup-dialog ${withChat && beside ? 'with-chat' : ''} ${onChatTab ? 'chat-open' : ''}`}
      aside=${withChat && beside ? conversation : null}>
      ${withChat && !beside && html`<${ChatTabs} value=${tab} onChange=${showTab} firstLabel=${t('ai.chatTabPreview')} unread=${unread} />`}
      ${onChatTab ? conversation : html`
        ${header}
        <h3 class="lookup-label">${t('ai.previewLabel')}</h3>
        ${running && html`<${AiWorking} label=${t('ai.progressMetadata')} hint=${t('ai.metadataHint')} />`}
        ${!running && error && html`<${AiError} error=${error} />`}
        ${!running && html`<${PreviewRows} preview=${preview} changed=${changed} />`}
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
              <button type="button" class="button primary" onClick=${() => onApply(preview)}>
                <span class="icon icon-check" aria-hidden="true"></span>${t('ai.applyPreview')}
              </button>`
            : html`
              <button type="button" class="button primary" disabled=${working} onClick=${generate}>
                <span class="icon icon-auto-awesome" aria-hidden="true"></span>${running ? t('ai.generating') : t('ai.generatePreview')}
              </button>`}
        </div>`}
    <//>`;
}

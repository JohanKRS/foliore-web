// The conversation about the book in the reader: a column at the right on a
// computer, a sheet from the bottom on a phone. The person asks about a
// passage they selected or about where they are; the AI looks in the book
// through BookTools, here in the page, only up to where they have read
// unless they open it to the whole book, and answers with links to the
// passages it means. They can also talk to it (VoiceCall): what both say
// comes into the same conversation. The server keeps it (ReaderWork), to go
// on with it the next time the book is open, until a new one starts.

import { html, useEffect, useLayoutEffect, useRef, useState } from '../lib.js';
import { api } from '../api.js';
import { language, t } from '../i18n.js';
import { canTalk, VoiceCall } from '../reader/voice-call.js';
import { canTalk as canTalkWithGemini, GeminiVoice } from '../reader/gemini-voice.js';
import { AiChat, AiMessage } from './ai-chat.js';
import { useConversation } from '../conversations.js';

// The conversation goes whole with every message (for OpenAI's prompt cache), under the server's limit on a request.
const MAX_SENT = 700_000;
const MAX_ITEMS = 600;
// Rounds of tools for one message before giving up; the server makes the AI answer after 16 calls.
const MAX_ROUNDS = 12;
// What is kept on the server, at most, in bytes (under its limit on a request, both together).
const MAX_KEPT_ENTRIES = 360_000;
const MAX_KEPT_ITEMS = 560_000;
const UTF8 = new TextEncoder();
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

const bytes = (value) => UTF8.encode(JSON.stringify(value)).length;

/** A list without its oldest exchanges past max bytes or maxCount: it then starts where the reader spoke (starts). */
function fitted(list, max, starts, maxCount = Infinity) {
  let kept = list;
  while (kept.length && (kept.length > maxCount || bytes(kept) > max)) {
    const next = kept.findIndex((one, index) => index > 0 && starts(one));
    kept = next > 0 ? kept.slice(next) : [];
  }
  return kept;
}

/** The conversation's oldest exchanges left out, when it grows past what one request takes. */
function trimmed(items) {
  return fitted(items, MAX_SENT, (item) => item.role === 'user', MAX_ITEMS);
}

/** The conversation as the server keeps it: what was said, without what only the page needs while it goes on. */
function kept(entries, items) {
  const said = entries.filter((entry) => !entry.pending).map(({ key, call, pending, running, ...entry }) => entry);
  return {
    entries: fitted(said, MAX_KEPT_ENTRIES, (entry) => entry.who === 'me'),
    items: fitted(items, MAX_KEPT_ITEMS, (item) => item.role === 'user', MAX_ITEMS),
  };
}

const paragraphs = (text) => text.split(/\n\s*\n|\n/).map((part) => part.trim()).filter(Boolean);

/**
 * How far the AI may look: in the section being read, up to the end of the
 * page or of the passage asked about; null for the whole book.
 */
function limitFor(here, quote, wholeBook) {
  if (wholeBook) return null;
  return {
    ...here.limit,
    ...(quote && quote.section >= here.limit.section && {
      section: quote.section,
      offset: quote.section === here.limit.section ? here.limit.offset : quote.offset,
      through: quote.offset + quote.text.length,
    }),
  };
}

/** Where the reader is, as the server takes it (sections from 1). */
const atFor = (here, limit) => ({
  section: here.section + 1, title: here.title, percent: here.percent, readTo: Math.max(limit?.section ?? here.readTo, here.section) + 1,
});

const VOICE_STATES = {
  connecting: 'reader.voiceConnecting', listening: 'reader.voiceListening', thinking: 'reader.voiceThinking', speaking: 'reader.voiceSpeaking',
};

/**
 * The line that moves with the voice: the reader's, in grey, while it
 * listens; the AI's, in brass, while it speaks; nearly still in between.
 */
function VoiceLine({ call, state, visible = true }) {
  const canvas = useRef(null);
  const now = useRef(state);
  now.current = state;
  useEffect(() => {
    if (!visible) return undefined;
    const element = canvas.current;
    if (!element) return undefined;
    const context = element.getContext('2d');
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const start = performance.now();
    let frame = 0;
    let level = 0;
    let color = '';
    let shown = '';
    let lastDraw = 0;
    const draw = (time) => {
      if (document.visibilityState === 'hidden') {
        frame = 0;
        return;
      }
      frame = requestAnimationFrame(draw);
      if (still && time - lastDraw < 100) return;
      lastDraw = time;
      const ratio = window.devicePixelRatio || 1;
      const width = Math.round(element.clientWidth * ratio);
      const height = Math.round(element.clientHeight * ratio);
      if (!width || !height) return;
      if (element.width !== width || element.height !== height) {
        element.width = width;
        element.height = height;
      }
      const phase = now.current;
      if (phase !== shown || !color) {
        shown = phase;
        color = getComputedStyle(element).color;
      }
      const elapsed = still ? 0 : time - start;
      const target = phase === 'speaking' ? call.level('voice')
        : phase === 'listening' ? call.level('mic')
          : phase === 'thinking' ? 0.05 + 0.04 * Math.sin(elapsed / 260) : 0.015;
      level += (target - level) * 0.3;
      context.clearRect(0, 0, width, height);
      context.strokeStyle = color;
      context.lineCap = 'round';
      // Two waves on top of each other, the second fainter and slower, as one line that breathes.
      for (const layer of phase === 'speaking' ? [0, 1] : [0]) {
        context.beginPath();
        context.lineWidth = (layer ? 1 : 1.5) * ratio;
        context.globalAlpha = layer ? 0.45 : 1;
        const wave = (19 + layer * 7) * ratio;
        const speed = 170 - layer * 40;
        const amplitude = (0.035 + level * 0.43) * height * (layer ? 0.7 : 1);
        for (let x = 0; x <= width; x += 2 * ratio) {
          const edge = Math.sin((x / width) * Math.PI);
          const y = height / 2 + Math.sin(x / wave - elapsed / speed) * edge * amplitude;
          if (x === 0) context.moveTo(x, y);
          else context.lineTo(x, y);
        }
        context.stroke();
      }
      context.globalAlpha = 1;
    };
    const resume = () => {
      if (document.visibilityState !== 'hidden' && !frame) frame = requestAnimationFrame(draw);
    };
    const themeWatch = typeof MutationObserver !== 'undefined' ? new MutationObserver(() => { color = ''; }) : null;
    themeWatch?.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme', 'data-dark'] });
    document.addEventListener('visibilitychange', resume);
    resume();
    return () => {
      cancelAnimationFrame(frame);
      themeWatch?.disconnect();
      document.removeEventListener('visibilitychange', resume);
    };
  }, [call, visible]);
  return html`<canvas ref=${canvas} class=${`chat-voice-line ${state}`} aria-hidden="true"></canvas>`;
}

/** The voice conversation in place of the box: the line, what is happening, and the buttons to write, mute and hang up. */
function VoicePanel({ call, voice, placeholder, visible, onTyping, onMute, onEnd, onSay }) {
  const [draft, setDraft] = useState('');
  const box = useRef(null);
  useLayoutEffect(() => {
    if (voice.typing) box.current?.focus({ preventScroll: true });
  }, [voice.typing]);
  const text = draft.trim();
  const say = () => {
    if (!text || voice.state === 'connecting') return;
    onSay(text);
    setDraft('');
  };
  const quiet = voice.muted && voice.state === 'listening';
  const button = (label, icon, onClick, on = null, className = '') => html`
    <button type="button" class=${`chat-voice-button ${className} ${on ? 'on' : ''}`} aria-label=${label} title=${label}
      aria-pressed=${on === null ? undefined : on} onClick=${onClick}>
      <span class=${`icon ${icon}`} aria-hidden="true"></span>
    </button>`;
  return html`
    <div class="chat-voice">
      ${voice.typing
        ? html`
          <div class="chat-box">
            <textarea ref=${box} rows="1" maxlength="2000" placeholder=${placeholder} aria-label=${placeholder} value=${draft}
              onInput=${(event) => setDraft(event.currentTarget.value)}
              onKeyDown=${(event) => {
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                  event.preventDefault();
                  say();
                }
              }}></textarea>
            <button type="button" class="chat-send" aria-label=${t('ai.chatSend')} title=${t('ai.chatSend')}
              disabled=${!text || voice.state === 'connecting'} onClick=${say}>
              <span class="icon icon-arrow-up" aria-hidden="true"></span>
            </button>
          </div>`
        : html`<${VoiceLine} call=${call} state=${quiet ? 'muted' : voice.state} visible=${visible} />`}
      <div class="chat-voice-bar">
        <span class="chat-voice-state" role="status">${quiet ? t('reader.voiceMuted') : t(VOICE_STATES[voice.state] || VOICE_STATES.connecting)}</span>
        ${button(t('reader.voiceType'), 'icon-keyboard', onTyping, voice.typing)}
        ${button(t(voice.muted ? 'reader.voiceUnmute' : 'reader.voiceMute'), 'icon-mic-off', onMute, voice.muted)}
        ${button(t('reader.voiceEnd'), 'icon-call-end', onEnd, null, 'end')}
      </div>
    </div>`;
}

/**
 * @param {object} props id: the book; tools: BookTools; where(): where the
 *   reader is now ({ section, title, percent, readTo, limit }); attachment: the
 *   passage asked about ({ text, section, offset, title }) or null;
 *   onGo(passage): shows a passage in the book; open: shown now; active:
 *   not closed (it is hidden, but stays, while the bars are); voice: the
 *   voice model in use, when there is one.
 */
export function ReaderChat({ id, tools, where, attachment, onAttachment, onGo, onClose, focus, beside, open, active, voice: voiceModel, voiceProvider = 'openai' }) {
  const [entries, setEntries] = useState([]);
  const entriesRef = useRef([]);
  const updateEntries = (updater) => {
    const next = typeof updater === 'function' ? updater(entriesRef.current) : updater;
    entriesRef.current = next;
    setEntries(next);
  };
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [running, setRunning] = useState(null);
  const [error, setError] = useState(null);
  const [wholeBook, setWholeBook] = useState(false);
  const [voice, setVoice] = useState(null);
  const items = useRef([]);
  // The conversation kept on the server: taken up once as the chat opens, saved after each answer and call.
  const { view, act, restart, loading } = useConversation('reader', [id]);
  const restored = useRef(false);
  const saved = useRef('');
  // What the voice conversation needs between events: the call, the AI's entry for what was said last, whose words are whose.
  const call = useRef(null);
  const talk = useRef(null);
  const latest = useRef({});
  latest.current = { entries, where, wholeBook };

  useEffect(() => {
    if (loading || restored.current) return;
    restored.current = true;
    const before = view ? view.entries || [] : [];
    if (!before.length) return;
    const hydrated = before.map((entry) => (entry.who === 'ai'
      ? { steps: [], passages: [], ...entry, key: `a${++keys}` }
      : { ...entry, key: `m${++keys}` }));
    items.current = [...(view.items || []), ...items.current];
    updateEntries((now) => {
      const merged = [...hydrated, ...now];
      if (!now.length) saved.current = JSON.stringify(kept(merged, items.current));
      return merged;
    });
  }, [loading]);

  useEffect(() => {
    if (loading || busy || voice || !entries.length) return;
    const body = kept(entries, items.current);
    const text = JSON.stringify(body);
    if (text === saved.current) return;
    saved.current = text;
    act('save', body).catch(() => {
      saved.current = '';
    });
  }, [entries, busy, voice, loading]);

  /** A new conversation: the one before stays on the Conversations page. */
  function startOver() {
    restart();
    items.current = [];
    saved.current = '';
    updateEntries([]);
    setError(null);
  }

  async function send(text) {
    const here = where();
    const quote = attachment;
    const before = trimmed(items.current);
    const mine = { key: `m${++keys}`, who: 'me', text, quote };
    // The limit as it is now: the section being read, up to the end of the page or of the passage asked about.
    const limit = limitFor(here, quote, wholeBook);
    updateEntries((now) => [...now, mine]);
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
          at: atFor(here, limit),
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
      updateEntries((now) => [...now, { key: `a${++keys}`, who: 'ai', steps, reply: answer.reply || '', passages }]);
    } catch (failure) {
      // Nothing of this message stays: it comes back to the box, with its passage.
      updateEntries((now) => now.filter((entry) => entry !== mine));
      setDraft((now) => now || text);
      if (quote) onAttachment(quote);
      setError(failure);
    } finally {
      setBusy(false);
      setRunning(null);
    }
  }

  const patch = (key, change) => updateEntries((now) => now.map((entry) => (entry.key === key ? { ...entry, ...change } : entry)));

  /** The AI's entry for what the reader said last, made when it first looks in the book or speaks. */
  function aiTurn() {
    const state = talk.current;
    if (!state.turn) {
      state.turn = { key: `a${++keys}`, parts: new Map(), steps: [] };
      const key = state.turn.key;
      updateEntries((now) => [...now, { key, who: 'ai', steps: [], reply: '', passages: [], call: true }]);
    }
    return state.turn;
  }

  /** Tells the AI, before the reader's next words, that they moved on or changed how far it may look. */
  function noteWhere() {
    const state = talk.current;
    const { where: now, wholeBook: whole } = latest.current;
    const here = now();
    if (here.section === state.section && whole === state.wholeBook) return;
    const limit = limitFor(here, null, whole);
    const readTo = atFor(here, limit).readTo;
    const changed = whole !== state.wholeBook
      ? (whole ? ' They now want to talk about the whole book: you may look at all of it.'
        : ` They now want no spoilers: look only up to section ${readTo}.`)
      : (whole ? '' : ` They have read up to section ${readTo}.`);
    call.current?.note(`[The reader is now in section ${here.section + 1}${here.title ? `, "${here.title}"` : ''}, ${here.percent}% into the book.${changed}]`);
    state.section = here.section;
    state.wholeBook = whole;
  }

  async function startVoice() {
    if (call.current || busy) return;
    const { where: now } = latest.current;
    const shown = entriesRef.current;
    const here = now();
    const quote = attachment;
    const limit = limitFor(here, quote, wholeBook);
    talk.current = { turn: null, owners: new Map(), heard: new Set(), quote, keepQuote: quote, section: here.section, wholeBook };
    const Call = voiceProvider === 'gemini' ? GeminiVoice : VoiceCall;
    const current = new Call({
      runTool: async (name, args) => {
        if (call.current !== current) return JSON.stringify({ error: 'The call ended.' });
        const turn = aiTurn();
        const state = talk.current;
        const reach = limitFor(latest.current.where(), state.keepQuote, latest.current.wholeBook);
        patch(turn.key, { running: upcoming(tools, { name, arguments: args }, reach) });
        const { output, step } = await tools.run(name, args, reach);
        if (call.current !== current) return output;
        if (step) turn.steps.push(step);
        patch(turn.key, { running: null, steps: [...turn.steps] });
        return output;
      },
      on: {
        state: (name) => setVoice((now) => now && { ...now, state: name }),
        started: noteWhere,
        heard: (item, text, done) => {
          const state = talk.current;
          const key = `v${item}`;
          if (!state.heard.has(key)) {
            state.heard.add(key);
            state.turn = null;
            const passage = state.quote;
            state.quote = null;
            updateEntries((now) => [...now, { key, who: 'me', text, quote: passage, spoken: true, pending: !done, call: true }]);
          } else if (done && !text) {
            updateEntries((now) => now.flatMap((entry) => (entry.key !== key ? [entry] : entry.quote ? [{ ...entry, pending: false }] : [])));
          } else {
            patch(key, { text, pending: !done });
          }
        },
        said: (item, text) => {
          const state = talk.current;
          const turn = state.owners.get(item) || aiTurn();
          state.owners.set(item, turn);
          turn.parts.set(item, text);
          patch(turn.key, { reply: [...turn.parts.values()].filter(Boolean).join('\n\n') });
        },
        failed: (failure) => {
          endVoice();
          setError(failure);
        },
        warning: setError,
      },
    });
    call.current = current;
    onAttachment(null);
    setError(null);
    setVoice({ state: 'connecting', muted: false, typing: false });
    // What was said before, so the AI's voice goes on from the written conversation.
    const recent = shown.slice(-8)
      .map((entry) => (entry.who === 'me' ? { who: 'me', text: entry.text || entry.quote?.text || '' } : { who: 'ai', text: entry.reply }))
      .filter((line) => line.text);
    try {
      await current.start({
        id, sections: tools.count, at: atFor(here, limit), quote: quote ? quote.text.slice(0, 1000) : null, wholeBook, recent, uiLanguage: language(),
      });
    } catch (failure) {
      if (call.current !== current) return;
      call.current = null;
      current.hangUp();
      setVoice(null);
      if (quote && !talk.current.heard.size) onAttachment(quote);
      setError(failure);
    }
  }

  /** The call ends; what was said in it stays in the conversation, for the written one to go on from. */
  function endVoice() {
    const current = call.current;
    if (!current) return;
    call.current = null;
    current.hangUp();
    setVoice(null);
    const said = entriesRef.current.filter((entry) => entry.call && (entry.who === 'me' ? entry.text || entry.quote : entry.reply));
    const spoken = said.map((entry) => (entry.who === 'me'
      ? { role: 'user', content: `${entry.quote ? `[The passage I selected: "${entry.quote.text.slice(0, 1000)}"]\n` : ''}${entry.text}`.slice(0, 4000) }
      : { role: 'assistant', content: entry.reply.slice(0, 4000) }));
    items.current = [...items.current, ...spoken];
    // Words still on their way when it ended are left out.
    updateEntries((now) => now
      .filter((entry) => !entry.call || (entry.who === 'me' ? entry.text || entry.quote : entry.reply || entry.steps.length))
      .map((entry) => (entry.call ? { ...entry, call: false, pending: false, running: null } : entry)));
  }

  function sayInCall(text) {
    const current = call.current;
    if (!current) return;
    noteWhere();
    talk.current.turn = null;
    talk.current.quote = null;
    updateEntries((now) => [...now, { key: `m${++keys}`, who: 'me', text, call: true }]);
    current.say(text);
  }

  // A passage asked about during a call goes to the AI at once, and shows on what the reader says next.
  useEffect(() => {
    if (!call.current || !attachment) return;
    talk.current.quote = attachment;
    talk.current.keepQuote = attachment;
    call.current.note(`[The reader selected this passage, in section ${attachment.section + 1}, to ask about: "${attachment.text.slice(0, 1000)}"]`);
    onAttachment(null);
  }, [attachment]);
  // How far the AI may look changed during a call: it hears it right away.
  useEffect(() => {
    if (call.current) noteWhere();
  }, [wholeBook]);
  // Closing the conversation, or the book, hangs up; hiding the bars to read does not.
  useEffect(() => {
    if (!active) endVoice();
  }, [active]);
  useEffect(() => () => call.current?.hangUp(), []);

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
        ${entry.pending && !entry.text
          ? html`<span class="chat-heard"><span class="icon icon-mic" aria-hidden="true"></span><span class="chat-dots" aria-hidden="true"><span></span><span></span><span></span></span></span>`
          : entry.text && (entry.spoken
            ? html`<span class="chat-heard"><span class="icon icon-mic" aria-hidden="true"></span><span>${entry.text}</span></span>`
            : html`<span>${entry.text}</span>`)}`,
    }
    : {
      key: entry.key,
      who: 'ai',
      content: html`
        ${(entry.steps.length > 0 || entry.running) && html`
          <div class="chat-steps">
            ${entry.steps.map((step, index) => html`<${StepLine} key=${index} step=${step} />`)}
            ${entry.running && html`<${StepLine} step=${entry.running} running />`}
          </div>`}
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

  const fresh = entries.length > 0 && html`
    <button type="button" class="icon-button chat-new" aria-label=${t('reader.chatNew')} title=${t('reader.chatNew')}
      disabled=${busy || Boolean(voice)} onClick=${startOver}>
      <span class="icon icon-add-comment" aria-hidden="true"></span>
    </button>`;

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

  const passage = attachment && !voice && html`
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

  // While they talk, the words come in a little at a time: the conversation follows them.
  const grown = voice ? entries.reduce((sum, entry) => sum + 1 + (entry.reply || entry.text || '').length + (entry.steps?.length || 0) + (entry.running ? 1 : 0), 0) : 0;

  const talkButton = voiceModel && (voiceProvider === 'gemini' ? canTalkWithGemini() : canTalk()) && html`
    <button type="button" class="icon-button chat-talk" aria-label=${t('reader.voiceStart')} title=${t('reader.voiceStart')} disabled=${busy || loading} onClick=${startVoice}>
      <span class="icon icon-graphic-eq" aria-hidden="true"></span>
    </button>`;

  const panel = voice && html`
    <${VoicePanel} call=${call.current} voice=${voice} placeholder=${t('reader.chatPlaceholder')} visible=${open}
      onTyping=${() => setVoice((now) => now && { ...now, typing: !now.typing })}
      onMute=${() => setVoice((now) => {
        if (!now) return now;
        call.current?.mute(!now.muted);
        return { ...now, muted: !now.muted };
      })}
      onEnd=${endVoice} onSay=${sayInCall} />`;

  return html`
    <div class=${`reader-chat ${beside ? 'beside' : 'sheet'} ${open ? 'open' : ''}`} inert=${!open}>
      ${!beside && html`<span class="reader-chat-grip" aria-hidden="true"></span>`}
      <${AiChat} className="reader-ai-chat" beside messages=${messages} sending=${busy} canSend=${!busy && !loading} error=${error}
        placeholder=${t(attachment ? 'reader.chatPlaceholderPassage' : 'reader.chatPlaceholder')}
        draft=${draft} onDraft=${setDraft} onSend=${send} onClose=${onClose} head=${html`<span class="chat-head-tools">${limitChoice}${fresh}</span>`} attachment=${passage}
        working=${working} progress=${running ? running.steps.length * 2 + (running.step ? 1 : 0) : grown} focus=${focus}
        allowEmpty=${Boolean(attachment)} extra=${talkButton} compose=${panel} />
    </div>`;
}

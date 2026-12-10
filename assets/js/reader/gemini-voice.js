// A voice conversation about the book in the reader, with Gemini Live. The
// server only starts it (ai/voice-call): with the Google key it keeps, it
// asks for a token good for one conversation, locked to the setup it made
// (the model, the voice, the book and the tools). The microphone, the AI's
// voice and the events then go straight between this page and Google over a
// WebSocket. The AI looks in the book through the same tools as the written
// conversation, run here, and both sides' words come as text as well. It
// answers as VoiceCall (voice-call.js) does, so the reader's conversation
// holds either one the same way.

import { api } from '../api.js';

// Looks in the book for one question before the AI must answer with what it found.
const MAX_CALLS = 16;
// The microphone goes as 16 kHz PCM; the AI's voice comes as 24 kHz PCM.
const INPUT_RATE = 16000;
const OUTPUT_RATE = 24000;
// What is said before, in writing and aloud, that a conversation started again (Google closes one after a while) goes on from.
const RECENT_LINES = 8;
// How long Google may take to answer the setup before the call is given up.
const SETUP_MS = 20000;

const voiceError = (code) => Object.assign(new Error(code), { code });
const failedWith = (detail) => ({ code: 'ai_request_failed', details: { detail: String(detail || '') } });

/** Whether this browser can hold a voice conversation with Gemini at all. */
export const canTalk = () => typeof WebSocket !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia)
  && typeof (window.AudioContext || window.webkitAudioContext) !== 'undefined' && typeof AudioWorkletNode !== 'undefined';

/** The socket's address with the token for one conversation. */
const socketUrl = (answer) => `${answer.socket}?access_token=${encodeURIComponent(answer.token)}`;

/** A message from the socket, which Google sends as text or as bytes of JSON. */
function parse(data) {
  try {
    return JSON.parse(typeof data === 'string' ? data : new TextDecoder().decode(data));
  } catch {
    return null;
  }
}

function base64(bytes) {
  let text = '';
  for (let index = 0; index < bytes.length; index += 0x8000) {
    text += String.fromCharCode.apply(null, bytes.subarray(index, index + 0x8000));
  }
  return btoa(text);
}

/** 16-bit little-endian PCM, as base64, to samples from -1 to 1. */
function samplesOf(data) {
  const raw = atob(data);
  const count = raw.length >> 1;
  const samples = new Float32Array(count);
  for (let index = 0; index < count; index += 1) {
    const value = raw.charCodeAt(index * 2) | (raw.charCodeAt(index * 2 + 1) << 8);
    samples[index] = (value >= 0x8000 ? value - 0x10000 : value) / 0x8000;
  }
  return samples;
}

/** The rate of PCM audio from its MIME type ("audio/pcm;rate=24000"). */
const rateOf = (mimeType) => Number(/rate=(\d+)/.exec(mimeType || '')?.[1]) || OUTPUT_RATE;

/**
 * The AI's voice: the pieces of PCM it sends, played one after the other
 * as they come, and stopped at once when the reader speaks over it.
 */
class Speaker {
  constructor(context, onPlaying) {
    this.context = context;
    this.onPlaying = onPlaying;
    this.output = context.createGain();
    this.analyser = context.createAnalyser();
    this.analyser.fftSize = 512;
    this.output.connect(this.analyser);
    this.analyser.connect(context.destination);
    this.sources = new Set();
    this.next = 0;
  }

  play(samples, rate) {
    if (!samples.length) return;
    const buffer = this.context.createBuffer(1, samples.length, rate);
    buffer.copyToChannel(samples, 0);
    const source = this.context.createBufferSource();
    source.buffer = buffer;
    source.connect(this.output);
    // A little ahead, so that the next piece joins this one without a gap.
    const at = Math.max(this.context.currentTime + 0.04, this.next);
    source.start(at);
    this.next = at + buffer.duration;
    this.sources.add(source);
    source.onended = () => {
      this.sources.delete(source);
      if (!this.sources.size) this.onPlaying(false);
    };
    this.onPlaying(true);
  }

  stop() {
    for (const source of this.sources) {
      source.onended = null;
      try {
        source.stop();
      } catch {
        // Not started yet, or over.
      }
    }
    this.sources.clear();
    this.next = 0;
    this.onPlaying(false);
  }
}

export class GeminiVoice {
  /**
   * @param {object} options runTool(name, args): the tool's answer, as text;
   *   on: { state(name): connecting, listening, thinking, speaking or ended;
   *   heard(id, text, done): what the reader said, '' while it is written out;
   *   said(id, text): the AI's words so far; started(): the reader begins to speak;
   *   failed(error): the call is over; warning(error) }
   */
  constructor({ runTool, on }) {
    this.runTool = runTool;
    this.on = on;
    this.state = 'connecting';
    this.ready = false;
    this.closed = false;
    this.responding = false;
    this.playing = false;
    this.working = false;
    this.calls = 0;
    this.turnId = 0;
    this.items = 0;
    this.heardItem = null;
    this.saidItem = null;
    this.lines = [];
    this.queuedNotes = [];
    this.lastNote = null;
    this.cancelled = new Set();
    // Made while the click that starts the call is still running, so that the sound may play.
    const Context = window.AudioContext || window.webkitAudioContext;
    this.context = new Context();
    this.speaker = new Speaker(this.context, (playing) => {
      if (this.playing === playing) return;
      this.playing = playing;
      this.update();
    });
  }

  /** Asks for the microphone and connects; body: what ai/voice-call takes. */
  async start(body) {
    let stream;
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
    } catch (error) {
      throw voiceError(error?.name === 'NotAllowedError' || error?.name === 'SecurityError' ? 'voice_microphone' : 'voice_no_microphone');
    }
    if (this.closed) {
      stream.getTracks().forEach((track) => track.stop());
      return;
    }
    this.stream = stream;
    this.track = stream.getAudioTracks()[0];
    this.body = body;
    this.lines = (body.recent || []).slice(-RECENT_LINES);
    this.context.resume?.().catch(() => {});
    // With this module's stamp, as the import map gives the others (a worklet is not loaded through it).
    await this.context.audioWorklet.addModule(new URL(`./pcm-capture.js${new URL(import.meta.url).search}`, import.meta.url));
    if (this.closed) return;
    const source = this.context.createMediaStreamSource(stream);
    this.mic = { node: this.context.createAnalyser(), data: null };
    this.mic.node.fftSize = 512;
    this.mic.data = new Uint8Array(this.mic.node.fftSize);
    source.connect(this.mic.node);
    this.capture = new AudioWorkletNode(this.context, 'pcm-capture', { processorOptions: { rate: INPUT_RATE } });
    this.capture.port.onmessage = (event) => this.sendAudio(event.data);
    source.connect(this.capture);
    // The worklet runs only while it leads somewhere: a silent way to the speakers.
    const silent = this.context.createGain();
    silent.gain.value = 0;
    this.capture.connect(silent);
    silent.connect(this.context.destination);
    const answer = await api('ai/voice-call', body);
    if (this.closed) return;
    await this.connect(answer);
  }

  /** Opens the socket and sends the setup; done once Google has it. */
  connect(answer) {
    return new Promise((resolve, reject) => {
      const socket = new WebSocket(socketUrl(answer));
      socket.binaryType = 'arraybuffer';
      this.socket = socket;
      this.ready = false;
      let settled = false;
      const settle = (error = null) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        if (!error) {
          resolve();
          return;
        }
        // A socket refused or silent before the setup: this one is done with.
        if (this.socket === socket) this.socket = null;
        try {
          socket.close();
        } catch {
          // Already closed.
        }
        reject(error);
      };
      const timer = setTimeout(() => settle(voiceError('voice_dropped')), SETUP_MS);
      socket.onopen = () => {
        // The token holds the setup; the first message still names the model.
        socket.send(JSON.stringify({ setup: { model: `models/${answer.model}` } }));
      };
      socket.onmessage = (event) => {
        if (socket !== this.socket) return;
        const message = parse(event.data);
        if (!message) return;
        if (message.setupComplete) {
          this.ready = true;
          for (const pending of this.queuedNotes.splice(0)) this.send(pending);
          this.update();
          settle();
          return;
        }
        this.receive(message);
      };
      // A refused socket (a blocked address, no network) may never close: only its error comes.
      socket.onerror = () => {
        if (!settled) settle(voiceError('voice_dropped'));
      };
      socket.onclose = (event) => {
        if (socket !== this.socket) return;
        this.ready = false;
        if (!settled) {
          settle(event.reason ? failedWith(event.reason) : voiceError('voice_dropped'));
          return;
        }
        if (this.closed || this.moving) return;
        // Google ends a conversation after a while (it says so first, with goAway): it goes on in a new one.
        if (event.code === 1000 || event.code === 1001 || this.going) {
          this.moveOn();
        } else {
          this.fail(event.reason ? failedWith(event.reason) : voiceError('voice_dropped'));
        }
      };
    });
  }

  /** A new conversation in place of the one Google is ending, with what was said so far. */
  async moveOn() {
    if (this.moving || this.closed) return;
    this.moving = true;
    this.going = false;
    const old = this.socket;
    this.update();
    try {
      const answer = await api('ai/voice-call', { ...this.body, quote: null, recent: this.lines.slice(-RECENT_LINES) });
      if (this.closed) return;
      try {
        old?.close();
      } catch {
        // Already closed.
      }
      this.closeItems();
      this.responding = false;
      await this.connect(answer);
    } catch (error) {
      this.fail(error?.code ? error : voiceError('voice_dropped'));
    } finally {
      this.moving = false;
      this.update();
    }
  }

  /** How loud the reader ('mic') or the AI ('voice') is now, from 0 to 1. */
  level(which) {
    const node = which === 'voice' ? this.speaker.analyser : this.mic?.node;
    if (!node || this.closed) return 0;
    const data = which === 'voice' ? (this.voiceData ??= new Uint8Array(node.fftSize)) : this.mic.data;
    node.getByteTimeDomainData(data);
    let sum = 0;
    for (const value of data) {
      const sample = (value - 128) / 128;
      sum += sample * sample;
    }
    // Quiet speech still moves the line; the hum of a quiet room does not.
    const loud = Math.max(0, Math.sqrt(sum / data.length) - 0.008);
    return Math.min(1, Math.sqrt(loud) * 1.7);
  }

  mute(muted) {
    if (this.track) this.track.enabled = !muted;
  }

  /** A message written during the call: the AI stops, and answers it aloud. */
  say(text) {
    this.turnId += 1;
    this.calls = 0;
    this.speaker.stop();
    this.closeItems();
    this.lines.push({ who: 'me', text });
    this.responding = true;
    this.send({ clientContent: { turns: [{ role: 'user', parts: [{ text }] }], turnComplete: true } });
    this.update();
  }

  /** A note the AI reads without answering it: where the reader is now, or how far it may look. */
  note(text) {
    if (text === this.lastNote) return;
    this.lastNote = text;
    const message = { clientContent: { turns: [{ role: 'user', parts: [{ text }] }], turnComplete: false } };
    if (this.ready && this.socket?.readyState === WebSocket.OPEN) {
      this.send(message);
    } else if (!this.closed) {
      if (this.queuedNotes.length >= 8) this.queuedNotes.shift();
      this.queuedNotes.push(message);
    }
  }

  hangUp() {
    if (this.closed) return;
    this.closed = true;
    this.queuedNotes.length = 0;
    try {
      this.socket?.close(1000);
    } catch {
      // Already closed.
    }
    this.speaker.stop();
    this.capture?.port.close();
    this.stream?.getTracks().forEach((track) => track.stop());
    this.context.close?.().catch(() => {});
    this.update();
  }

  fail(error) {
    if (this.closed) return;
    this.hangUp();
    this.on.failed(error);
  }

  send(message) {
    if (this.socket?.readyState === WebSocket.OPEN) this.socket.send(JSON.stringify(message));
  }

  sendAudio(chunk) {
    if (!this.ready || this.closed || this.moving) return;
    this.send({ realtimeInput: { audio: { data: base64(new Uint8Array(chunk)), mimeType: `audio/pcm;rate=${INPUT_RATE}` } } });
  }

  receive(message) {
    if (message.goAway) {
      // The conversation ends soon: the next one starts when this one is closed, or now if nothing is being said.
      this.going = true;
      if (!this.responding && !this.playing && !this.working) this.moveOn();
      return;
    }
    if (message.toolCall) {
      this.closeHeard();
      this.responding = true;
      this.answerTools(message.toolCall.functionCalls || []);
      this.update();
      return;
    }
    if (message.toolCallCancellation) {
      for (const id of message.toolCallCancellation.ids || []) this.cancelled.add(id);
      return;
    }
    const content = message.serverContent;
    if (!content) return;
    const heard = content.inputTranscription?.text;
    if (heard) {
      if (!this.heardItem) {
        this.speaker.stop();
        this.closeSaid();
        this.turnId += 1;
        this.calls = 0;
        this.items += 1;
        this.heardItem = { id: `gh${this.items}`, text: '' };
        this.on.started();
        this.on.heard(this.heardItem.id, '', false);
      }
      this.heardItem.text += heard;
      this.on.heard(this.heardItem.id, this.heardItem.text.trim(), false);
    }
    if (content.interrupted) {
      this.speaker.stop();
      this.closeSaid();
      this.responding = false;
    }
    const parts = content.modelTurn?.parts || [];
    const said = content.outputTranscription?.text;
    if (parts.length || said) {
      this.closeHeard();
      this.responding = true;
    }
    for (const part of parts) {
      if (part.inlineData?.data && String(part.inlineData.mimeType || '').startsWith('audio/')) {
        this.speaker.play(samplesOf(part.inlineData.data), rateOf(part.inlineData.mimeType));
      }
    }
    if (said) {
      if (!this.saidItem) {
        this.items += 1;
        this.saidItem = { id: `gs${this.items}`, text: '' };
      }
      this.saidItem.text += said;
      this.on.said(this.saidItem.id, this.saidItem.text.trim());
    }
    if (content.turnComplete) {
      this.closeHeard();
      this.closeSaid();
      if (content.interactionStatus !== 'IN_PROGRESS') this.responding = false;
      if (this.going && !this.playing && !this.working) this.moveOn();
    }
    this.update();
  }

  /** The reader's words are all in: they stay as they are. */
  closeHeard() {
    const item = this.heardItem;
    if (!item) return;
    this.heardItem = null;
    const text = item.text.trim();
    this.on.heard(item.id, text, true);
    if (text) this.lines.push({ who: 'me', text });
  }

  /** The AI's turn is over, or was cut short: its next words start a new one. */
  closeSaid() {
    const item = this.saidItem;
    if (!item) return;
    this.saidItem = null;
    const text = item.text.trim();
    if (text) this.lines.push({ who: 'ai', text });
    if (this.lines.length > RECENT_LINES * 2) this.lines.splice(0, this.lines.length - RECENT_LINES);
  }

  closeItems() {
    this.closeHeard();
    this.closeSaid();
  }

  /** The looks in the book the AI asked for, run here; it goes on with what they found. */
  async answerTools(calls) {
    const turn = this.turnId;
    this.working = true;
    this.update();
    const responses = [];
    try {
      for (const call of calls) {
        this.calls += 1;
        let output;
        if (this.calls > MAX_CALLS) {
          output = JSON.stringify({ error: 'That is enough looking for this question: answer with what you found.' });
        } else {
          try {
            output = await this.runTool(call.name, call.args || {});
          } catch {
            output = JSON.stringify({ error: 'Could not read that part of the book.' });
          }
        }
        if (this.closed) return;
        let response;
        try {
          response = JSON.parse(output);
        } catch {
          response = null;
        }
        if (!response || typeof response !== 'object' || Array.isArray(response)) response = { result: output };
        if (!this.cancelled.has(call.id)) responses.push({ id: call.id, name: call.name, response });
      }
      if (!this.closed && responses.length && this.turnId === turn) this.send({ toolResponse: { functionResponses: responses } });
    } finally {
      this.working = false;
      this.update();
      if (this.going && !this.playing && !this.responding) this.moveOn();
    }
  }

  update() {
    const state = this.closed ? 'ended'
      : !this.ready || this.moving ? (this.state === 'connecting' ? 'connecting' : 'thinking')
        : this.playing ? 'speaking'
          : this.responding || this.working ? 'thinking' : 'listening';
    if (state !== this.state) {
      this.state = state;
      this.on.state(state);
    }
  }
}

// The samples heard while the page is open, by voice and language: playing one again costs nothing.
const MAX_SAMPLES = 16;
const samples = new Map();

/** A WAV file of 16-bit mono PCM, to keep a sample heard. */
function wav(pieces, rate) {
  const length = pieces.reduce((sum, piece) => sum + piece.length, 0);
  const view = new DataView(new ArrayBuffer(44 + length * 2));
  const text = (at, value) => [...value].forEach((char, index) => view.setUint8(at + index, char.charCodeAt(0)));
  text(0, 'RIFF');
  view.setUint32(4, 36 + length * 2, true);
  text(8, 'WAVE');
  text(12, 'fmt ');
  view.setUint32(16, 16, true);
  view.setUint16(20, 1, true);
  view.setUint16(22, 1, true);
  view.setUint32(24, rate, true);
  view.setUint32(28, rate * 2, true);
  view.setUint16(32, 2, true);
  view.setUint16(34, 16, true);
  text(36, 'data');
  view.setUint32(40, length * 2, true);
  let at = 44;
  for (const piece of pieces) {
    for (const sample of piece) {
      view.setInt16(at, Math.max(-1, Math.min(1, sample)) * 0x7fff, true);
      at += 2;
    }
  }
  return new Blob([view], { type: 'audio/wav' });
}

/**
 * A Gemini voice's sample in Settings › AI, said by the voice
 * conversation's own model, so it sounds as it will in the reader: a short
 * conversation (ai/voice-sample starts it with the key) in which the model
 * says one sentence in the language chosen. What it said is kept for the
 * next time. Answers stop() and done, which ends when the sample has been
 * heard or stopped, or fails.
 */
export function playSample(voice, language) {
  const key = `gemini/${voice}/${language}`;
  let finish;
  let over = false;
  const done = new Promise((resolve, reject) => {
    finish = (error = null) => {
      if (over) return;
      over = true;
      if (error) reject(error);
      else resolve();
    };
  });
  const kept = samples.get(key);
  if (kept) {
    const audio = new Audio(kept);
    audio.onended = () => finish();
    audio.onerror = () => finish(voiceError('voice_dropped'));
    audio.play().catch((error) => finish(error));
    return { done, stop: () => { audio.pause(); finish(); } };
  }
  const Context = window.AudioContext || window.webkitAudioContext;
  const context = new Context();
  const pieces = [];
  let rate = OUTPUT_RATE;
  let socket = null;
  let heard = false;
  let endTimer = 0;
  const speaker = new Speaker(context, (playing) => {
    if (!playing && heard) {
      clearTimeout(endTimer);
      endTimer = setTimeout(() => end(), 200);
    }
  });
  const close = () => {
    clearTimeout(timer);
    clearTimeout(endTimer);
    try {
      socket?.close(1000);
    } catch {
      // Already closed.
    }
    speaker.stop();
    context.close?.().catch(() => {});
  };
  const end = (error = null) => {
    if (over) return;
    close();
    if (!error && heard && pieces.length) {
      if (samples.size >= MAX_SAMPLES) {
        const oldest = samples.keys().next().value;
        URL.revokeObjectURL(samples.get(oldest));
        samples.delete(oldest);
      }
      samples.set(key, URL.createObjectURL(wav(pieces, rate)));
    }
    finish(error);
  };
  // A sample is a sentence: one that never ends is over anyway.
  const timer = setTimeout(() => end(heard ? null : voiceError('voice_dropped')), 30000);
  (async () => {
    context.resume?.().catch(() => {});
    const answer = await api('ai/voice-sample', { voice, language, provider: 'gemini' });
    if (over) return;
    socket = new WebSocket(socketUrl(answer));
    socket.binaryType = 'arraybuffer';
    socket.onopen = () => socket.send(JSON.stringify({ setup: { model: `models/${answer.model}` } }));
    socket.onclose = (event) => {
      if (!heard && !over) end(event.reason ? failedWith(event.reason) : voiceError('voice_dropped'));
    };
    socket.onerror = () => {
      if (!heard && !over) end(voiceError('voice_dropped'));
    };
    socket.onmessage = (event) => {
      const message = parse(event.data);
      if (!message) return;
      if (message.setupComplete) {
        socket.send(JSON.stringify({ realtimeInput: { text: 'Respond now.' } }));
        return;
      }
      const content = message.serverContent;
      for (const part of content?.modelTurn?.parts || []) {
        if (part.inlineData?.data && String(part.inlineData.mimeType || '').startsWith('audio/')) {
          rate = rateOf(part.inlineData.mimeType);
          const piece = samplesOf(part.inlineData.data);
          pieces.push(piece);
          speaker.play(piece, rate);
        }
      }
      if (content?.turnComplete || content?.generationComplete) {
        heard = pieces.length > 0;
        if (!heard) end(voiceError('voice_dropped'));
        // What is still on its way to the speaker plays out first.
        else if (!speaker.sources.size) end();
      }
    };
  })().catch((error) => end(error));
  return { done, stop: () => end() };
}

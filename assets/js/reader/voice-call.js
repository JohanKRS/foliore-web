// A voice conversation about the book in the reader. The server only starts
// it (ai/voice-call), with the OpenAI key it keeps; the microphone, the AI's
// voice and the events then go straight between this page and OpenAI
// (WebRTC). The AI looks in the book through the same tools as the written
// conversation, run here, and both sides' words come as text as well.

import { api } from '../api.js';

// Looks in the book for one question before the AI must answer with what it found.
const MAX_CALLS = 16;
// Errors that only say a response was already under way, or already over.
const HARMLESS = new Set(['response_cancel_not_active', 'conversation_already_has_active_response']);

const voiceError = (code) => Object.assign(new Error(code), { code });

/** Whether this browser can hold a voice conversation at all. */
export const canTalk = () => typeof RTCPeerConnection !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia)
  && typeof (window.AudioContext || window.webkitAudioContext) !== 'undefined';

export class VoiceCall {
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
    this.open = false;
    this.closed = false;
    this.responding = false;
    this.playing = false;
    this.working = false;
    this.wanted = null;
    this.calls = 0;
    this.turnId = 0;
    this.queuedNotes = [];
    this.heardText = new Map();
    this.saidText = new Map();
    // Made while the click that starts the call is still running, so that the sound may play.
    const Context = window.AudioContext || window.webkitAudioContext;
    this.context = new Context();
  }

  /** Asks for the microphone and connects; body: what ai/voice-call takes besides the offer. */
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
    this.mic = this.listen(stream);
    const peer = new RTCPeerConnection();
    this.peer = peer;
    this.audio = new Audio();
    this.audio.autoplay = true;
    peer.ontrack = (event) => {
      this.audio.srcObject = event.streams[0];
      this.audio.play?.()?.catch?.(() => {});
      this.voice = this.listen(event.streams[0]);
    };
    peer.addTrack(this.track, stream);
    peer.onconnectionstatechange = () => {
      if (peer.connectionState === 'failed') this.fail(voiceError('voice_dropped'));
    };
    const channel = peer.createDataChannel('oai-events');
    this.channel = channel;
    channel.onopen = () => {
      this.open = true;
      for (const pending of this.queuedNotes.splice(0)) this.send(pending);
      this.update();
    };
    channel.onclose = () => this.fail(voiceError('voice_dropped'));
    channel.onmessage = (event) => this.receive(event.data);
    const offer = await peer.createOffer();
    await peer.setLocalDescription(offer);
    const answer = await api('ai/voice-call', { ...body, sdp: offer.sdp });
    if (this.closed) return;
    await peer.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
    this.context.resume?.().catch(() => {});
  }

  /** How loud the reader ('mic') or the AI ('voice') is now, from 0 to 1. */
  level(which) {
    const source = which === 'voice' ? this.voice : this.mic;
    if (!source || this.closed) return 0;
    source.node.getByteTimeDomainData(source.data);
    let sum = 0;
    for (const value of source.data) {
      const sample = (value - 128) / 128;
      sum += sample * sample;
    }
    // Quiet speech still moves the line; the hum of a quiet room does not.
    const loud = Math.max(0, Math.sqrt(sum / source.data.length) - 0.008);
    return Math.min(1, Math.sqrt(loud) * 1.7);
  }

  mute(muted) {
    if (this.track) this.track.enabled = !muted;
  }

  /** A message written during the call: the AI stops, and answers it aloud. */
  say(text) {
    this.turnId += 1;
    if (this.playing) this.send({ type: 'output_audio_buffer.clear' });
    if (this.responding) this.send({ type: 'response.cancel' });
    this.calls = 0;
    this.send({ type: 'conversation.item.create', item: { type: 'message', role: 'user', content: [{ type: 'input_text', text }] } });
    this.respond();
  }

  /** A note the AI reads without answering it: where the reader is now, or how far it may look. */
  note(text) {
    const event = { type: 'conversation.item.create', item: { type: 'message', role: 'system', content: [{ type: 'input_text', text }] } };
    if (this.channel?.readyState === 'open') {
      this.send(event);
    } else if (!this.closed) {
      if (this.queuedNotes.length >= 8) this.queuedNotes.shift();
      this.queuedNotes.push(event);
    }
  }

  hangUp() {
    if (this.closed) return;
    this.closed = true;
    this.queuedNotes.length = 0;
    try {
      this.channel?.close();
      this.peer?.close();
    } catch {
      // Already closed.
    }
    this.stream?.getTracks().forEach((track) => track.stop());
    if (this.audio) this.audio.srcObject = null;
    this.context.close?.().catch(() => {});
    this.update();
  }

  fail(error) {
    if (this.closed) return;
    this.hangUp();
    this.on.failed(error);
  }

  listen(stream) {
    const node = this.context.createAnalyser();
    node.fftSize = 512;
    this.context.createMediaStreamSource(stream).connect(node);
    return { node, data: new Uint8Array(node.fftSize) };
  }

  send(event) {
    if (this.channel?.readyState === 'open') this.channel.send(JSON.stringify(event));
  }

  respond(options = null) {
    if (this.responding) {
      this.wanted = options || {};
      return;
    }
    this.wanted = null;
    this.responding = true;
    this.send({ type: 'response.create', ...(options && { response: options }) });
  }

  receive(data) {
    let event;
    try {
      event = JSON.parse(data);
    } catch {
      return;
    }
    switch (event.type) {
      case 'input_audio_buffer.speech_started':
        this.on.started();
        break;
      case 'input_audio_buffer.committed':
        this.turnId += 1;
        this.calls = 0;
        this.on.heard(event.item_id, '', false);
        break;
      case 'conversation.item.input_audio_transcription.delta': {
        const text = (this.heardText.get(event.item_id) || '') + (event.delta || '');
        this.heardText.set(event.item_id, text);
        this.on.heard(event.item_id, text, false);
        break;
      }
      case 'conversation.item.input_audio_transcription.completed':
        this.on.heard(event.item_id, String(event.transcript || '').trim(), true);
        break;
      case 'conversation.item.input_audio_transcription.failed':
        this.on.heard(event.item_id, '', true);
        break;
      case 'response.created':
        this.responding = true;
        break;
      case 'response.output_audio_transcript.delta':
      case 'response.audio_transcript.delta': {
        const text = (this.saidText.get(event.item_id) || '') + (event.delta || '');
        this.saidText.set(event.item_id, text);
        this.on.said(event.item_id, text);
        break;
      }
      case 'response.output_audio_transcript.done':
      case 'response.audio_transcript.done':
        if (typeof event.transcript === 'string') this.on.said(event.item_id, event.transcript);
        break;
      case 'output_audio_buffer.started':
        this.playing = true;
        break;
      case 'output_audio_buffer.stopped':
      case 'output_audio_buffer.cleared':
        this.playing = false;
        break;
      case 'response.done':
        this.responding = false;
        this.answered(event.response || {});
        break;
      case 'error':
        if (!HARMLESS.has(event.error?.code)) {
          this.on.warning({ code: 'ai_request_failed', details: { detail: String(event.error?.message || '') } });
        }
        break;
      default:
        return;
    }
    this.update();
  }

  /** A response is over: the looks in the book it asked for are run here, and it goes on with what they found. */
  async answered(response) {
    const calls = response.status === 'completed' ? (response.output || []).filter((item) => item.type === 'function_call') : [];
    if (!calls.length) {
      if (this.wanted) this.respond(this.wanted);
      return;
    }
    const turn = this.turnId;
    this.working = true;
    this.update();
    try {
      for (const call of calls) {
        this.calls += 1;
        let args = {};
        try {
          args = JSON.parse(call.arguments || '{}') || {};
        } catch {
          // Arguments that do not read as JSON: the tool says what is missing.
        }
        let output;
        if (this.calls > MAX_CALLS) {
          output = JSON.stringify({ error: 'That is enough looking for this question: answer with what you found.' });
        } else {
          try {
            output = await this.runTool(call.name, args);
          } catch {
            output = JSON.stringify({ error: 'Could not read that part of the book.' });
          }
        }
        if (this.closed) return;
        this.send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: call.call_id, output } });
      }
      if (!this.closed && this.turnId === turn) {
        this.respond(this.calls >= MAX_CALLS ? { tool_choice: 'none' } : null);
      }
    } finally {
      this.working = false;
      this.update();
    }
  }

  update() {
    const state = this.closed ? 'ended'
      : !this.open ? 'connecting'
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

/**
 * A voice's sample in Settings › AI, said by the voice conversation's own
 * model, so it sounds as it will in the reader: a short conversation that
 * only listens (ai/voice-sample starts it with the key), in which the model
 * says one sentence in the language chosen. What it said is recorded, where
 * the browser can, for the next time. Answers stop() and done, which ends
 * when the sample has been heard or stopped, or fails.
 */
export function playSample(voice, language) {
  const key = `${voice}/${language}`;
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
  const peer = new RTCPeerConnection();
  // Nothing is sent: the offer only needs a way for the voice to come back.
  peer.addTransceiver('audio', { direction: 'sendrecv' });
  const channel = peer.createDataChannel('oai-events');
  const audio = new Audio();
  audio.autoplay = true;
  const chunks = [];
  let recorder = null;
  let heard = false;
  let stopTimer = 0;
  const close = () => {
    clearTimeout(timer);
    clearTimeout(stopTimer);
    if (recorder?.state === 'recording') recorder.stop();
    try {
      channel.close();
      peer.close();
    } catch {
      // Already closed.
    }
    audio.srcObject = null;
  };
  const end = (error = null) => {
    close();
    finish(error);
  };
  // A sample is a sentence: one that never ends is over anyway.
  const timer = setTimeout(() => end(heard ? null : voiceError('voice_dropped')), 30000);
  peer.ontrack = (event) => {
    audio.srcObject = event.streams[0];
    audio.play?.()?.catch?.(() => {});
    try {
      recorder = new MediaRecorder(event.streams[0]);
      recorder.ondataavailable = (data) => { if (data.data.size) chunks.push(data.data); };
      recorder.onstop = () => {
        if (!heard || !chunks.length) return;
        if (samples.size >= MAX_SAMPLES) {
          const oldest = samples.keys().next().value;
          URL.revokeObjectURL(samples.get(oldest));
          samples.delete(oldest);
        }
        samples.set(key, URL.createObjectURL(new Blob(chunks, { type: recorder.mimeType || 'audio/webm' })));
      };
      recorder.start();
    } catch {
      recorder = null;
    }
  };
  peer.onconnectionstatechange = () => {
    if (peer.connectionState === 'failed') end(voiceError('voice_dropped'));
  };
  channel.onopen = () => channel.send(JSON.stringify({ type: 'response.create' }));
  channel.onclose = () => {
    if (!heard && !over) end(voiceError('voice_dropped'));
  };
  channel.onmessage = (message) => {
    let event;
    try {
      event = JSON.parse(message.data);
    } catch {
      return;
    }
    if (event.type === 'output_audio_buffer.stopped') {
      heard = true;
      // What is still on its way to the speaker plays out first.
      stopTimer = setTimeout(() => end(), 600);
    } else if (event.type === 'response.done' && event.response?.status === 'failed') {
      end({ code: 'ai_request_failed', details: { detail: String(event.response?.status_details?.error?.message || '') } });
    } else if (event.type === 'error' && !HARMLESS.has(event.error?.code)) {
      end({ code: 'ai_request_failed', details: { detail: String(event.error?.message || '') } });
    }
  };
  (async () => {
    const offer = await peer.createOffer();
    await peer.setLocalDescription(offer);
    const answer = await api('ai/voice-sample', { voice, language, sdp: offer.sdp });
    if (over) return;
    await peer.setRemoteDescription({ type: 'answer', sdp: answer.sdp });
  })().catch((error) => end(error));
  return { done, stop: () => end() };
}

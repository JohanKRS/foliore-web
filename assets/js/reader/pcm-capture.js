// The microphone for a voice conversation with Gemini Live (gemini-voice.js),
// in the audio thread: what it hears, made mono, brought down to the rate
// Gemini takes (16 kHz) and turned into 16-bit little-endian PCM, sent to the
// page about ten times a second.

class PcmCapture extends AudioWorkletProcessor {
  constructor(options) {
    super();
    this.rate = options?.processorOptions?.rate || 16000;
    // How many of the context's samples make one of ours, and where the next one falls.
    this.step = sampleRate / this.rate;
    this.position = 0;
    this.sum = 0;
    this.count = 0;
    this.chunk = new Int16Array(Math.round(this.rate / 10));
    this.filled = 0;
  }

  process(inputs) {
    const channels = inputs[0];
    if (!channels || !channels.length) return true;
    const length = channels[0].length;
    for (let index = 0; index < length; index += 1) {
      let value = 0;
      for (const channel of channels) value += channel[index];
      // Each sample sent is the mean of those it stands for: a simple low-pass before the rate goes down.
      this.sum += value / channels.length;
      this.count += 1;
      this.position += 1;
      if (this.position >= this.step) {
        this.position -= this.step;
        const mean = this.sum / this.count;
        this.sum = 0;
        this.count = 0;
        this.chunk[this.filled] = Math.max(-1, Math.min(1, mean)) * 0x7fff;
        this.filled += 1;
        if (this.filled === this.chunk.length) {
          const bytes = new Uint8Array(this.chunk.length * 2);
          const view = new DataView(bytes.buffer);
          this.chunk.forEach((sample, at) => view.setInt16(at * 2, sample, true));
          this.port.postMessage(bytes.buffer, [bytes.buffer]);
          this.filled = 0;
        }
      }
    }
    return true;
  }
}

registerProcessor('pcm-capture', PcmCapture);

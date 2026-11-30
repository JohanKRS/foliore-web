// Reads an EPUB (a ZIP archive) in the browser, one entry at a time: the
// central directory first, then each entry when the reader asks for it,
// inflated with the browser's own DecompressionStream.

const END_OF_DIRECTORY = 0x06054b50;
const DIRECTORY_ENTRY = 0x02014b50;
const LOCAL_HEADER = 0x04034b50;
export const MAX_ENTRIES = 10_000;
export const ENTRY_BYTES = 64 * 1024 * 1024;

export class ZipError extends Error {}

export class ZipArchive {
  constructor(bytes, entries) {
    this.bytes = bytes;
    this.entries = entries;
  }

  static open(buffer) {
    const bytes = new Uint8Array(buffer);
    const view = new DataView(buffer);
    let end = -1;
    for (let i = bytes.length - 22; i >= Math.max(0, bytes.length - 22 - 65_535); i -= 1) {
      if (view.getUint32(i, true) === END_OF_DIRECTORY) {
        end = i;
        break;
      }
    }
    if (end < 0) throw new ZipError('Not a ZIP archive');
    const count = view.getUint16(end + 10, true);
    const offset = view.getUint32(end + 16, true);
    if (count > MAX_ENTRIES || offset >= bytes.length) throw new ZipError('Unsupported ZIP archive');
    const names = new TextDecoder('utf-8');
    const entries = new Map();
    let at = offset;
    for (let i = 0; i < count; i += 1) {
      if (at + 46 > bytes.length || view.getUint32(at, true) !== DIRECTORY_ENTRY) throw new ZipError('Damaged ZIP directory');
      const method = view.getUint16(at + 10, true);
      const compressedSize = view.getUint32(at + 20, true);
      const size = view.getUint32(at + 24, true);
      const nameLength = view.getUint16(at + 28, true);
      const extraLength = view.getUint16(at + 30, true);
      const commentLength = view.getUint16(at + 32, true);
      const local = view.getUint32(at + 42, true);
      const name = names.decode(bytes.subarray(at + 46, at + 46 + nameLength));
      if (!name.endsWith('/')) entries.set(name, { method, compressedSize, size, local });
      at += 46 + nameLength + extraLength + commentLength;
    }
    return new ZipArchive(bytes, entries);
  }

  has(name) {
    return this.entries.has(name);
  }

  /** An entry's bytes, or null when the archive does not have it. */
  async read(name, limit = ENTRY_BYTES) {
    const entry = this.entries.get(name);
    if (!entry) return null;
    if (entry.size > limit || entry.compressedSize > limit) throw new ZipError(`${name} is too large`);
    const view = new DataView(this.bytes.buffer, this.bytes.byteOffset);
    if (view.getUint32(entry.local, true) !== LOCAL_HEADER) throw new ZipError(`Damaged ZIP entry ${name}`);
    const start = entry.local + 30 + view.getUint16(entry.local + 26, true) + view.getUint16(entry.local + 28, true);
    const data = this.bytes.subarray(start, start + entry.compressedSize);
    if (entry.method === 0) return data.slice();
    if (entry.method !== 8) throw new ZipError(`Unsupported compression in ${name}`);
    const stream = new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
    const inflated = new Uint8Array(await new Response(stream).arrayBuffer());
    if (inflated.length > limit) throw new ZipError(`${name} is too large`);
    return inflated;
  }

  async text(name, limit) {
    const bytes = await this.read(name, limit);
    return bytes === null ? null : new TextDecoder('utf-8').decode(bytes);
  }
}

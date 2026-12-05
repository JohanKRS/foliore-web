<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

/**
 * A StarDict .dict.dz: gzip made of chunks that each inflate on their own
 * (dictzip). The "RA" field of its gzip header gives the size of a chunk
 * before compression and of each chunk after, so a definition is read by
 * inflating only the chunks that hold it.
 */
final class DictZip
{
    /** @var resource */
    private $file;
    private int $chunkLength;
    /** @var list<int> where each chunk starts in the file */
    private array $starts = [];
    /** @var array<int, string> the chunks read last, inflated */
    private array $cache = [];

    public function __construct(string $path)
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new DictionaryError('Cannot open ' . basename($path) . '.');
        }
        $this->file = $file;
        $head = (string) fread($file, 10);
        if (strlen($head) < 10 || $head[0] !== "\x1f" || $head[1] !== "\x8b" || ord($head[2]) !== 8) {
            throw new DictionaryError(basename($path) . ' is not gzip.');
        }
        $flags = ord($head[3]);
        if (($flags & 4) === 0) {
            throw new DictionaryError(basename($path) . ' has no dictzip chunks.');
        }
        $extraLength = self::u16le((string) fread($file, 2));
        $extra = (string) fread($file, $extraLength);
        $chunks = null;
        for ($at = 0; $at + 4 <= strlen($extra);) {
            $length = self::u16le(substr($extra, $at + 2, 2));
            if (substr($extra, $at, 2) === 'RA') {
                $field = substr($extra, $at + 4, $length);
                $this->chunkLength = self::u16le(substr($field, 2, 2));
                $count = self::u16le(substr($field, 4, 2));
                $chunks = [];
                for ($i = 0; $i < $count; $i++) {
                    $chunks[] = self::u16le(substr($field, 6 + 2 * $i, 2));
                }
            }
            $at += 4 + $length;
        }
        if ($chunks === null || $this->chunkLength <= 0) {
            throw new DictionaryError(basename($path) . ' has no dictzip chunks.');
        }
        if (($flags & 8) !== 0) {
            self::skipString($file);
        }
        if (($flags & 16) !== 0) {
            self::skipString($file);
        }
        if (($flags & 2) !== 0) {
            fread($file, 2);
        }
        $at = (int) ftell($file);
        foreach ($chunks as $size) {
            $this->starts[] = $at;
            $at += $size;
        }
        $this->starts[] = $at;
    }

    public function __destruct()
    {
        fclose($this->file);
    }

    /** The bytes from $offset, $size long, of the dictionary before compression. */
    public function read(int $offset, int $size): string
    {
        if ($size <= 0) {
            return '';
        }
        $first = intdiv($offset, $this->chunkLength);
        $last = intdiv($offset + $size - 1, $this->chunkLength);
        if ($first < 0 || $last >= count($this->starts) - 1) {
            throw new DictionaryError('A definition lies outside the dictionary.');
        }
        $data = '';
        for ($i = $first; $i <= $last; $i++) {
            $data .= $this->chunk($i);
        }
        return substr($data, $offset - $first * $this->chunkLength, $size);
    }

    private function chunk(int $index): string
    {
        if (isset($this->cache[$index])) {
            return $this->cache[$index];
        }
        fseek($this->file, $this->starts[$index]);
        $length = $this->starts[$index + 1] - $this->starts[$index];
        $compressed = $length > 0 ? (string) fread($this->file, $length) : '';
        $inflate = inflate_init(ZLIB_ENCODING_RAW);
        $plain = $inflate === false ? false : @inflate_add($inflate, $compressed, ZLIB_SYNC_FLUSH);
        if ($plain === false) {
            throw new DictionaryError('A part of the dictionary is damaged.');
        }
        if (count($this->cache) >= 8) {
            $this->cache = [];
        }
        return $this->cache[$index] = $plain;
    }

    private static function u16le(string $bytes): int
    {
        return strlen($bytes) === 2 ? (unpack('v', $bytes)[1] ?? 0) : 0;
    }

    /** @param resource $file */
    private static function skipString($file): void
    {
        while (!feof($file) && fgetc($file) !== "\0") {
        }
    }

    /**
     * Writes $plain as a .dict.dz, in chunks of $chunkLength bytes (tests, and
     * dictionaries that came uncompressed).
     */
    public static function write(string $path, string $plain, int $chunkLength = 58315): void
    {
        $sizes = [];
        $body = '';
        foreach (str_split($plain === '' ? ' ' : $plain, $chunkLength) as $part) {
            $deflate = deflate_init(ZLIB_ENCODING_RAW, ['level' => 9]);
            $compressed = (string) deflate_add($deflate, $part, ZLIB_FULL_FLUSH);
            $sizes[] = strlen($compressed);
            $body .= $compressed;
        }
        // A last, empty block that ends the deflate stream, so gzip readers accept it too.
        $end = (string) deflate_add(deflate_init(ZLIB_ENCODING_RAW), '', ZLIB_FINISH);
        $field = pack('vvv', 1, $chunkLength, count($sizes)) . implode('', array_map(static fn (int $s): string => pack('v', $s), $sizes));
        $extra = 'RA' . pack('v', strlen($field)) . $field;
        $header = "\x1f\x8b\x08\x04" . pack('V', 0) . "\x02\x03" . pack('v', strlen($extra)) . $extra;
        $trailer = pack('VV', crc32($plain) & 0xffffffff, strlen($plain) & 0xffffffff);
        if (file_put_contents($path, $header . $body . $end . $trailer) === false) {
            throw new DictionaryError('Cannot write ' . basename($path) . '.');
        }
    }
}

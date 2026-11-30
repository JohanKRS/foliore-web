<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Read-only access to an EPUB's ZIP entries with the app's safety limits
 * (StorageLimits.kt): a hostile file cannot exhaust memory or disk.
 */
final class EpubArchive
{
    public const EPUB_BYTES = 256 * 1024 * 1024;
    public const ENTRY_BYTES = 32 * 1024 * 1024;
    public const XML_BYTES = 8 * 1024 * 1024;
    public const EXPANDED_BYTES = 512 * 1024 * 1024;
    public const ENTRIES = 10000;
    public const IMAGE_PIXELS = 80_000_000;

    private \ZipArchive $zip;
    /** @var array<string, int> name => uncompressed size */
    private array $entries = [];

    private function __construct(public readonly string $path)
    {
    }

    /** Opens and inspects the file. Throws EpubError when it is not a usable ZIP. */
    public static function open(string $path): self
    {
        $archive = new self($path);
        $size = @filesize($path);
        if ($size === false || $size <= 0) {
            throw new EpubError('empty');
        }
        if ($size > self::EPUB_BYTES) {
            throw new EpubError('too_large');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new EpubError('not_zip');
        }
        $archive->zip = $zip;
        if ($zip->numFiles > self::ENTRIES) {
            $zip->close();
            throw new EpubError('too_many_entries');
        }
        $expanded = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                $zip->close();
                throw new EpubError('not_zip');
            }
            $name = (string) $stat['name'];
            if (isset($archive->entries[$name])) {
                $zip->close();
                throw new EpubError('duplicate_entry');
            }
            $entrySize = (int) $stat['size'];
            if ($entrySize < 0 || $entrySize > self::ENTRY_BYTES) {
                $zip->close();
                throw new EpubError('entry_too_large');
            }
            $expanded += $entrySize;
            if ($expanded > self::EXPANDED_BYTES) {
                $zip->close();
                throw new EpubError('too_large');
            }
            $archive->entries[$name] = $entrySize;
        }
        return $archive;
    }

    public function close(): void
    {
        if (isset($this->zip)) {
            @$this->zip->close();
            unset($this->zip);
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return list<string> entry names in archive order */
    public function listEntries(): array
    {
        return array_map('strval', array_keys($this->entries));
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    public function size(string $name): ?int
    {
        return $this->entries[$name] ?? null;
    }

    public function readText(string $name): ?string
    {
        $bytes = $this->read($name, self::XML_BYTES);
        if ($bytes === null) {
            return null;
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        } elseif (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($bytes, 2), 'UTF-8', str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $bytes = is_string($converted) ? $converted : $bytes;
        }
        return $bytes;
    }

    public function readBytes(string $name): ?string
    {
        return $this->read($name, self::ENTRY_BYTES);
    }

    /**
     * Streams an entry to $out without loading it whole; returns false when it is missing.
     *
     * @param callable(string): void $out
     */
    public function stream(string $name, callable $out, ?ReadBudget $budget = null): bool
    {
        if (!isset($this->entries[$name])) {
            return false;
        }
        $stream = $this->zip->getStream($name);
        if ($stream === false) {
            return false;
        }
        $total = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new EpubError('damaged_entry');
                }
                if ($chunk === '') {
                    continue;
                }
                $total += strlen($chunk);
                if ($total > self::ENTRY_BYTES) {
                    throw new EpubError('entry_too_large');
                }
                $budget?->consume(strlen($chunk));
                $out($chunk);
            }
        } finally {
            fclose($stream);
        }
        return true;
    }

    private function read(string $name, int $limit): ?string
    {
        if (!isset($this->entries[$name])) {
            return null;
        }
        $data = '';
        $this->stream($name, static function (string $chunk) use (&$data, $limit): void {
            if (strlen($data) + strlen($chunk) > $limit) {
                throw new EpubError('entry_too_large');
            }
            $data .= $chunk;
        });
        return $data;
    }
}

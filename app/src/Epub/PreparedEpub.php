<?php

declare(strict_types=1);

namespace Foliore\Epub;

use Foliore\Install\Installer;
use Foliore\Storage\TempFiles;

/**
 * Writes the "prepared" EPUB: a copy of the original with the library's
 * metadata in its package document and the library's cover, ready for
 * e-readers (AndroidPreparedEpubService.kt). The original stays untouched.
 *
 * When the original already starts with an uncompressed mimetype entry, which
 * is nearly always, the copy is changed in place: libzip copies untouched
 * entries without recompressing them, so large books need little memory.
 */
final class PreparedEpub
{
    private const COVER_ITEM_ID = 'foliore-cover-image';
    private const TEXT_EXTENSIONS = ['opf', 'xhtml', 'html', 'htm', 'svg', 'xml', 'ncx', 'css'];

    /**
     * @param array{title: string, authors: list<string>, language: ?string, publisher: ?string, publishedDate: ?string, description: ?string} $metadata
     */
    public static function write(string $source, string $destination, array $metadata, ?string $coverJpeg, int $now, TempFiles $temp): void
    {
        $archive = EpubArchive::open($source);
        try {
            $parsed = (new EpubParser())->parse($archive);
            if (!$parsed['isReadable']) {
                throw new EpubError('unreadable');
            }
            $opfEntry = $parsed['technical']['opfPath'];
            $opfXml = $archive->readText($opfEntry);
            if ($opfXml === null) {
                throw new EpubError('unreadable');
            }
            $previousCover = $parsed['coverPath'];
            $coverEntry = $coverJpeg !== null
                ? substr(self::defaultCoverPath($opfEntry), 0, -4) . '-' . Installer::uuid() . '.jpg'
                : ($previousCover ?? self::defaultCoverPath($opfEntry));
            $updatedOpf = MetadataEditor::update(
                $opfXml,
                $metadata,
                self::COVER_ITEM_ID,
                CoverReferences::relative($opfEntry, $coverEntry),
                $parsed['coverPath'] === null && $coverJpeg !== null,
                gmdate('Y-m-d\TH:i:s\Z', $now),
            );

            $changes = [$opfEntry => $updatedOpf];
            if ($coverJpeg !== null && $previousCover !== null) {
                $coverBase = basename($previousCover);
                $coverBaseEncoded = rawurlencode($coverBase);
                foreach ($archive->listEntries() as $name) {
                    if (str_ends_with($name, '/') || $name === $previousCover || !in_array(self::extension($name), self::TEXT_EXTENSIONS, true)) {
                        continue;
                    }
                    $original = $name === $opfEntry ? $updatedOpf : $archive->readText($name);
                    if ($original === null) {
                        continue;
                    }
                    if ($name !== $opfEntry && stripos($original, $coverBase) === false && stripos($original, $coverBaseEncoded) === false) {
                        continue;
                    }
                    $rewritten = CoverReferences::rewrite($original, $name, $previousCover, $coverEntry);
                    if ($rewritten !== $original || $name === $opfEntry) {
                        $changes[$name] = $rewritten;
                    }
                }
            }
            $inPlace = self::startsWithStoredMimetype($source);
            $archive->close();

            if ($inPlace) {
                self::writeInPlace($source, $destination, $changes, $coverJpeg !== null ? $previousCover : null, $coverJpeg, $coverEntry);
            } else {
                self::rebuild($source, $destination, $changes, $coverJpeg !== null ? $previousCover : null, $coverJpeg, $coverEntry, $temp);
            }
        } finally {
            $archive->close();
        }
        // The result must open the way the original did.
        $check = EpubArchive::open($destination);
        $readable = (new EpubParser())->parse($check)['isReadable'];
        $check->close();
        if (!$readable) {
            throw new EpubError('unreadable');
        }
    }

    /** "Author - Title.epub", safe on every file system (exportFileName in the app). */
    public static function exportFileName(string $title, array $authors): string
    {
        $author = isset($authors[0]) ? self::sanitizeFilePart((string) $authors[0]) : '';
        $cleanTitle = self::sanitizeFilePart($title);
        if ($cleanTitle === '') {
            $cleanTitle = 'Foliore EPUB';
        }
        return ($author === '' ? $cleanTitle : $author . ' - ' . $cleanTitle) . '.epub';
    }

    private static function sanitizeFilePart(string $value): string
    {
        $clean = (string) preg_replace('/[\\\\\/:*?"<>|]/u', ' ', trim($value));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        return trim(mb_substr($clean, 0, 96));
    }

    /** @param array<string, string> $changes */
    private static function writeInPlace(string $source, string $destination, array $changes, ?string $removeEntry, ?string $coverJpeg, string $coverEntry): void
    {
        if (!@copy($source, $destination)) {
            throw new \RuntimeException('Cannot write the prepared EPUB');
        }
        $zip = new \ZipArchive();
        if ($zip->open($destination) !== true) {
            throw new EpubError('not_zip');
        }
        if ($removeEntry !== null) {
            $zip->deleteName($removeEntry);
        }
        foreach ($changes as $name => $contents) {
            $zip->addFromString($name, $contents, \ZipArchive::FL_OVERWRITE);
            $zip->setCompressionName($name, \ZipArchive::CM_DEFLATE);
        }
        if ($coverJpeg !== null) {
            $zip->addFromString($coverEntry, $coverJpeg, \ZipArchive::FL_OVERWRITE);
            $zip->setCompressionName($coverEntry, \ZipArchive::CM_DEFLATE);
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot write the prepared EPUB');
        }
    }

    /**
     * Writes a new archive with mimetype first and uncompressed, as the EPUB
     * specification asks. Unchanged entries go through temporary files, which
     * libzip reads when the archive closes, to keep memory low.
     *
     * @param array<string, string> $changes
     */
    private static function rebuild(string $source, string $destination, array $changes, ?string $removeEntry, ?string $coverJpeg, string $coverEntry, TempFiles $temp): void
    {
        $archive = EpubArchive::open($source);
        $output = new \ZipArchive();
        if ($output->open($destination, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot write the prepared EPUB');
        }
        try {
            $mimetype = $archive->readBytes('mimetype');
            $output->addFromString('mimetype', $mimetype !== null && strlen($mimetype) <= 128 ? $mimetype : EpubParser::EPUB_MIME_TYPE);
            $output->setCompressionName('mimetype', \ZipArchive::CM_STORE);
            $budget = new ReadBudget(EpubArchive::EXPANDED_BYTES);
            foreach ($archive->listEntries() as $name) {
                if ($name === 'mimetype' || str_ends_with($name, '/') || $name === $removeEntry) {
                    continue;
                }
                if (array_key_exists($name, $changes)) {
                    $output->addFromString($name, $changes[$name]);
                } else {
                    $path = $temp->create('.part');
                    $handle = fopen($path, 'wb');
                    $archive->stream($name, static function (string $chunk) use ($handle): void {
                        fwrite($handle, $chunk);
                    }, $budget);
                    fclose($handle);
                    $output->addFile($path, $name);
                }
                $output->setCompressionName($name, \ZipArchive::CM_DEFLATE);
            }
            if ($coverJpeg !== null) {
                $output->addFromString($coverEntry, $coverJpeg);
                $output->setCompressionName($coverEntry, \ZipArchive::CM_DEFLATE);
            }
        } finally {
            $archive->close();
        }
        if (!$output->close()) {
            throw new \RuntimeException('Cannot write the prepared EPUB');
        }
    }

    private static function startsWithStoredMimetype(string $path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        $first = $zip->statIndex(0);
        $zip->close();
        return $first !== false && $first['name'] === 'mimetype' && (int) $first['comp_method'] === \ZipArchive::CM_STORE;
    }

    private static function defaultCoverPath(string $opfPath): string
    {
        $slash = strrpos($opfPath, '/');
        $base = $slash === false ? '' : substr($opfPath, 0, $slash);
        return trim($base) === '' ? 'foliore-cover.jpg' : $base . '/foliore-cover.jpg';
    }

    private static function extension(string $name): string
    {
        $dot = strrpos($name, '.');
        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }
}

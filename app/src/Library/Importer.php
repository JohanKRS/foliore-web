<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Epub\ContentFingerprint;
use Foliore\Epub\CoverImage;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubError;
use Foliore\Epub\EpubParser;
use Foliore\Install\Installer;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use PDO;

/**
 * Imports one EPUB the way the app's AndroidEpubImporter does: an identical
 * file (same SHA-256) is skipped; the same book with other metadata or cover
 * (same content fingerprint) waits for the person to choose; anything else is
 * stored, encrypted, with its metadata, technical details and cover.
 *
 * A MOBI or AZW3 book arrives already converted by the browser, with its
 * source file: like the app, the EPUB must open without errors, and the
 * source is what the book's original files keep.
 */
final class Importer
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly BlobStore $blobs,
        private readonly Books $books,
        private readonly string $deviceId,
        private readonly int $now,
    ) {
    }

    /**
     * @return array{status: string, bookId?: string, reason?: string, fingerprint?: string, existing?: array, incoming?: array}
     *   status is imported, duplicate, review or failed
     */
    public function import(string $path, string $displayName, string $publicKey, bool $skipContentCheck = false, ?string $sourcePath = null): array
    {
        $size = (int) @filesize($path);
        if ($size <= 0) {
            return ['status' => 'failed', 'reason' => 'empty'];
        }
        if ($size > EpubArchive::EPUB_BYTES) {
            return ['status' => 'failed', 'reason' => 'too_large'];
        }
        $sourceFormat = null;
        if ($sourcePath !== null) {
            $sourceFormat = self::kindleFormat($displayName);
            $sourceSize = (int) @filesize($sourcePath);
            if ($sourceFormat === null || $sourceSize <= 0) {
                return ['status' => 'failed', 'reason' => 'conversion_failed'];
            }
            if ($sourceSize > EpubArchive::EPUB_BYTES) {
                return ['status' => 'failed', 'reason' => 'too_large'];
            }
        }
        $sha256 = (string) hash_file('sha256', $path);
        $duplicate = $this->books->findIdByHash($sha256);
        if ($duplicate !== null) {
            return ['status' => 'duplicate', 'bookId' => $duplicate];
        }

        try {
            $archive = EpubArchive::open($path);
        } catch (EpubError $error) {
            return ['status' => 'failed', 'reason' => $error->getMessage() === 'too_large' ? 'too_large' : ($sourceFormat === null ? 'cannot_open' : 'conversion_failed')];
        }
        try {
            $parsed = (new EpubParser())->parse($archive);
            $technical = $parsed['technical'];
            // KindleEpubConverter hands over only an EPUB that opens cleanly.
            if ($sourceFormat !== null && (!$parsed['isReadable'] || $technical['errors'] !== [] || $technical['spineItemCount'] <= 0)) {
                return ['status' => 'failed', 'reason' => 'conversion_failed'];
            }
            $fingerprint = $parsed['isReadable']
                ? ContentFingerprint::calculate($archive, $technical['opfPath'], $parsed['coverPath'], $technical['navPath'], $technical['ncxPath'])
                : null;
            $incomingTitle = self::nonBlank($parsed['metadata']['title']) ?? self::titleFromFileName($displayName, '');
            $incomingAuthors = array_values(array_filter($parsed['metadata']['authors'], static fn (string $author): bool => trim($author) !== ''));

            if (!$skipContentCheck && $fingerprint !== null) {
                $existingId = $this->books->findIdByFingerprint($fingerprint);
                $existing = $existingId === null ? null : $this->books->get($existingId);
                if ($existing !== null) {
                    $cover = self::cover($archive, $parsed['coverPath']);
                    return [
                        'status' => 'review',
                        'fingerprint' => $fingerprint,
                        'existing' => ['id' => $existingId, 'title' => $existing['metadata']['title'], 'authors' => $existing['metadata']['authors']],
                        'incoming' => [
                            'title' => $incomingTitle,
                            'authors' => $incomingAuthors,
                            'publisher' => $parsed['metadata']['publisher'],
                            'publishedDate' => $parsed['metadata']['publishedDate'],
                            'language' => $parsed['metadata']['language'],
                        ],
                        // Raw JPEG bytes: the caller encrypts them before storing anything.
                        'incomingThumb' => $cover['thumb'] ?? null,
                    ];
                }
            }

            $cover = self::cover($archive, $parsed['coverPath']);
        } finally {
            $archive->close();
        }

        $created = [];
        try {
            $original = $this->blobs->putFile($path, $publicKey, $this->now);
            $created[] = $original['id'];
            // The file as it was chosen: the EPUB itself, or the Kindle book it came from.
            $kept = $original;
            if ($sourcePath !== null) {
                $kept = $this->blobs->putFile($sourcePath, $publicKey, $this->now);
                $created[] = $kept['id'];
            }
            $coverBlob = $thumbBlob = null;
            if ($cover !== null) {
                $coverBlob = $this->blobs->putString($cover['cover'], $publicKey, $this->now)['id'];
                $created[] = $coverBlob;
                $thumbBlob = $this->blobs->putString($cover['thumb'], $publicKey, $this->now)['id'];
                $created[] = $thumbBlob;
            }
            $bookId = Installer::uuid();
            $at = self::timestamp($this->now);
            $metadata = $parsed['metadata'];
            $authors = $incomingAuthors;
            $coverSize = $cover === null ? [0, 0] : CoverHistory::size($cover['cover']);
            $result = Database::transaction($this->pdo, function () use ($sha256, $bookId, $at, $original, $kept, $sourceFormat, $coverBlob, $thumbBlob, $coverSize, $technical, $metadata, $authors, $displayName, $fingerprint): array {
                // Checked again inside the write lock: two uploads of the same file can overlap.
                $existing = $this->books->findIdByHash($sha256);
                if ($existing !== null) {
                    return ['status' => 'duplicate', 'bookId' => $existing];
                }
                $book = [
                    'id' => $bookId,
                    'originalFilePath' => $original['id'],
                    'preparedFilePath' => null,
                    'coverImagePath' => $coverBlob,
                    'coverThumbPath' => $thumbBlob,
                    'originalHashSha256' => $sha256,
                    'fileSizeBytes' => $original['size'],
                    'importedAt' => $at,
                    'updatedAt' => $at,
                    'lastPreparedAt' => null,
                    'lastExportedAt' => null,
                    'lastSyncedAt' => null,
                    'status' => $technical['errors'] !== [] ? 'ERROR' : ($coverBlob === null ? 'NEEDS_REVIEW' : 'IMPORTED'),
                    'syncStatus' => 'LOCAL_ONLY',
                    'revision' => 1,
                    'updatedByDeviceId' => $this->deviceId,
                    'technicalStatus' => $technical['errors'] === [] ? null : implode('; ', $technical['errors']),
                    'contentFingerprint' => $fingerprint,
                ];
                $identifiers = $metadata['identifiers'];
                if ($identifiers === [] && $metadata['identifier'] !== null) {
                    $identifiers = ['package' => $metadata['identifier']];
                }
                $this->books->insert($book, [
                    'title' => self::nonBlank($metadata['title']) ?? self::titleFromFileName($displayName, $bookId),
                    'subtitle' => null,
                    'authors' => $authors,
                    'sortAuthor' => $authors[0] ?? null,
                    'language' => $metadata['language'],
                    'publisher' => $metadata['publisher'],
                    'publishedDate' => $metadata['publishedDate'],
                    'description' => $metadata['description'],
                    'tags' => [],
                    'isbn' => $metadata['isbn'],
                    'identifiers' => $identifiers,
                    'seriesName' => null,
                    'seriesIndex' => null,
                    'source' => 'EPUB',
                ], $technical);
                $format = $sourceFormat ?? 'EPUB';
                $this->books->addOriginal($bookId, Installer::uuid() . '.' . strtolower($format), self::originalName($displayName, $format), $format, $kept['id'], $kept['size'], $at);
                $this->books->addChange($bookId, 'imported', $at);
                if ($coverBlob !== null && $thumbBlob !== null) {
                    // The EPUB's own cover starts the book's cover history.
                    (new CoverHistory($this->pdo, $this->blobs))->add($bookId, 'original', $coverBlob, $thumbBlob, $coverSize[0], $coverSize[1], $at);
                }
                return ['status' => 'imported', 'bookId' => $bookId];
            });
            if ($result['status'] !== 'imported') {
                $this->blobs->deleteUnused($created);
            }
            return $result;
        } catch (\Throwable $error) {
            $this->blobs->deleteUnused($created);
            throw $error;
        }
    }

    /** @return array{cover: string, thumb: string, width: int, height: int}|null */
    public static function cover(EpubArchive $archive, ?string $path): ?array
    {
        if ($path === null) {
            return null;
        }
        try {
            $bytes = $archive->readBytes($path);
            return $bytes === null ? null : CoverImage::render($bytes);
        } catch (EpubError) {
            return null;
        }
    }

    /** The app's timestamp format: kotlinx Instant.toString(), whole seconds. */
    public static function timestamp(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    public static function titleFromFileName(string $displayName, string $fallback): string
    {
        $name = basename(str_replace('\\', '/', $displayName));
        $dot = strrpos($name, '.');
        $stem = $dot === false ? $name : substr($name, 0, $dot);
        return trim($stem) === '' ? $fallback : $stem;
    }

    /** MOBI or AZW3 for a Kindle book's name (the app's EbookFormat), null otherwise. */
    public static function kindleFormat(string $displayName): ?string
    {
        $extension = strtoupper(pathinfo($displayName, PATHINFO_EXTENSION));
        return in_array($extension, ['MOBI', 'AZW3'], true) ? $extension : null;
    }

    private static function originalName(string $displayName, string $format): string
    {
        $name = mb_substr(basename(str_replace('\\', '/', $displayName)), 0, 240);
        return trim($name) === '' ? 'original.' . strtolower($format) : $name;
    }

    private static function nonBlank(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Epub\ContentFingerprint;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubError;
use Foliore\Epub\EpubParser;
use Foliore\Epub\TextPlaces;
use Foliore\Http\HttpError;
use Foliore\Install\Installer;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\TempFiles;
use PDO;

/**
 * Replaces a book's file with another edition of it (Replace EPUB on the
 * book's page, replace_file in the MCP): a badly made EPUB of an old book,
 * say, for a well made one. What was done in Foliore stays: the details, the
 * cover, the rating, the conversations, and where the book was read; only
 * its text is the new file's.
 *
 * - The new file is stored, encrypted, and kept in the book's original files
 *   with the old one, which can be downloaded or deleted there.
 * - The prepared EPUB goes: the next one is written from the new file, with
 *   the book's details and cover. Its file version changes, so a device that
 *   keeps the book (Foliore for Kindle) downloads it again.
 * - A book without a cover takes the new file's. Otherwise the new file's
 *   cover joins the cover history, as the EPUB's own.
 * - The place read and the bookmarks are found again in the new text
 *   (Epub\TextPlaces) and saved as newer places; the progress and the marks
 *   (read, abandoned, when) stay.
 *
 * A MOBI or AZW3 file arrives converted by the browser, as an import does.
 */
final class FileReplacer
{
    /** @param \Closure(): int $nowMillis */
    public function __construct(
        private readonly PDO $pdo,
        private readonly BlobStore $blobs,
        private readonly Books $books,
        private readonly TempFiles $temp,
        private readonly string $deviceId,
        private readonly int $now,
        private readonly \Closure $nowMillis,
    ) {
    }

    /**
     * $keepFile false: the file is made from the book's own (Clean EPUB),
     * not one to keep among its original files.
     *
     * @return array{status: string, bookId?: string, reason?: string, title?: string}
     *   status is replaced or failed; a file that is another book's names it (title)
     */
    public function replace(string $bookId, string $path, string $displayName, LibraryKey $key, ?string $sourcePath = null, bool $keepFile = true): array
    {
        $current = $this->require($bookId);
        $size = (int) @filesize($path);
        if ($size <= 0) {
            return ['status' => 'failed', 'reason' => 'empty'];
        }
        if ($size > EpubArchive::EPUB_BYTES) {
            return ['status' => 'failed', 'reason' => 'too_large'];
        }
        $sourceFormat = null;
        if ($sourcePath !== null) {
            $sourceFormat = Importer::kindleFormat($displayName);
            $sourceSize = (int) @filesize($sourcePath);
            if ($sourceFormat === null || $sourceSize <= 0) {
                return ['status' => 'failed', 'reason' => 'conversion_failed'];
            }
            if ($sourceSize > EpubArchive::EPUB_BYTES) {
                return ['status' => 'failed', 'reason' => 'too_large'];
            }
        }
        $sha256 = (string) hash_file('sha256', $path);
        $oldHash = $current['book']['originalHashSha256'];
        if ($sha256 === $oldHash) {
            return ['status' => 'failed', 'reason' => 'same_file'];
        }
        $other = $this->books->findIdByHash($sha256);
        if ($other !== null) {
            return ['status' => 'failed', 'reason' => 'other_book', 'title' => (string) ($this->books->get($other)['metadata']['title'] ?? '')];
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        try {
            $archive = EpubArchive::open($path);
        } catch (EpubError $error) {
            return ['status' => 'failed', 'reason' => $error->getMessage() === 'too_large' ? 'too_large' : ($sourceFormat === null ? 'cannot_open' : 'conversion_failed')];
        }
        $oldPath = $this->temp->create('.epub');
        $old = null;
        $created = [];
        try {
            $parsed = (new EpubParser())->parse($archive);
            $technical = $parsed['technical'];
            $places = new TextPlaces($archive);
            // Only a file the reader can open takes a book's place.
            if (!$parsed['isReadable'] || $technical['spineItemCount'] <= 0 || $places->count() === 0
                || ($sourceFormat !== null && $technical['errors'] !== [])) {
                return ['status' => 'failed', 'reason' => $sourceFormat === null ? 'cannot_open' : 'conversion_failed'];
            }
            $fingerprint = ContentFingerprint::calculate($archive, $technical['opfPath'], $parsed['coverPath'], $technical['navPath'], $technical['ncxPath']);
            $cover = Importer::cover($archive, $parsed['coverPath']);

            // The old file, to tell where each place read was in it.
            try {
                $this->blobs->readToFile($current['book']['originalFilePath'], $key, $oldPath);
                $old = EpubArchive::open($oldPath);
            } catch (BlobError | EpubError) {
                $old = null;
            }
            $oldPlaces = $old === null ? $places : new TextPlaces($old);
            $found = [];
            $place = static function (array $locator) use ($places, $oldPlaces, &$found): ?array {
                $id = json_encode($locator);
                if (!array_key_exists($id, $found)) {
                    $at = $places->find($oldPlaces, $locator);
                    $found[$id] = $at === null ? null : array_diff_key($at, ['found' => true]);
                }
                return $found[$id];
            };

            // A file the book had before (going back to it) is in its original files already.
            $had = $this->original($bookId, $sourcePath === null ? $sha256 : (string) hash_file('sha256', $sourcePath));
            if ($had !== null && $sourcePath === null) {
                $stored = $had;
            } else {
                $stored = $this->blobs->putFile($path, $key->publicKey, $this->now);
                $created[] = $stored['id'];
            }
            $kept = $had ?? $stored;
            if ($sourcePath !== null && $had === null) {
                $kept = $this->blobs->putFile($sourcePath, $key->publicKey, $this->now);
                $created[] = $kept['id'];
            }
            $history = new CoverHistory($this->pdo, $this->blobs);
            $newCover = null;
            // The new file's cover may be one of the book's EPUB covers already (the same edition's).
            $known = $cover === null ? null : $this->knownOriginal($bookId, $cover['cover'], $key);
            if ($cover !== null && ($current['book']['coverImagePath'] === null || $known === null)) {
                $newCover = [
                    'cover' => $this->blobs->putString($cover['cover'], $key->publicKey, $this->now)['id'],
                    'thumb' => $this->blobs->putString($cover['thumb'], $key->publicKey, $this->now)['id'],
                    'size' => CoverHistory::size($cover['cover']),
                ];
                array_push($created, $newCover['cover'], $newCover['thumb']);
            }
            $reading = new Reading($this->pdo, $this->deviceId, $this->nowMillis);
            $previous = [];
            $result = Database::transaction($this->pdo, function () use ($bookId, $oldHash, $sha256, $stored, $kept, $had, $keepFile, $sourceFormat, $displayName, $technical, $fingerprint, $newCover, $known, $history, $reading, $place, &$previous): ?array {
                $fresh = $this->books->get($bookId);
                if ($fresh === null || $fresh['book']['trashedAt'] !== null) {
                    return null;
                }
                if ($fresh['book']['originalHashSha256'] !== $oldHash) {
                    throw new HttpError(409, 'book_changed', 'The book\'s file changed meanwhile.');
                }
                $at = Importer::timestamp($this->now);
                $takesCover = $newCover !== null && $fresh['book']['coverImagePath'] === null;
                $book = array_replace($fresh['book'], [
                    'originalFilePath' => $stored['id'],
                    'originalHashSha256' => $sha256,
                    'fileSizeBytes' => $stored['size'],
                    'contentFingerprint' => $fingerprint,
                    // Written again from the new file when it is next needed.
                    'preparedFilePath' => null,
                    'status' => $technical['errors'] !== [] ? 'ERROR' : (!$takesCover && $fresh['book']['coverImagePath'] === null ? 'NEEDS_REVIEW' : 'EDITED'),
                    'syncStatus' => 'LOCAL_ONLY',
                    'revision' => $fresh['book']['revision'] + 1,
                    'updatedAt' => $at,
                    'updatedByDeviceId' => $this->deviceId,
                    'technicalStatus' => $technical['errors'] === [] ? null : implode('; ', $technical['errors']),
                ]);
                if ($takesCover) {
                    $book['coverImagePath'] = $newCover['cover'];
                    $book['coverThumbPath'] = $newCover['thumb'];
                }
                $previous = [$fresh['book']['originalFilePath'], $fresh['book']['preparedFilePath']];
                $this->books->saveBook($book);
                $this->books->saveTechnical($bookId, $technical);
                $format = $sourceFormat ?? 'EPUB';
                if ($had === null && $keepFile) {
                    $this->books->addOriginal($bookId, Installer::uuid() . '.' . strtolower($format), self::originalName($displayName, $format), $format, $kept['id'], $kept['size'], $at);
                }
                $this->books->addChange($bookId, 'file_replaced', $at, $book['revision']);
                if ($newCover !== null) {
                    $history->add($bookId, 'original', $newCover['cover'], $newCover['thumb'], $newCover['size'][0], $newCover['size'][1], $at);
                } elseif ($known !== null) {
                    // Dated now: the cover of the book's EPUB as it is (Editor::isEpubCover).
                    $history->redate($known, $at);
                }
                if ($takesCover) {
                    // The book's cover is its file's own again: the reader may open the file as it is.
                    $this->books->addChange($bookId, 'cover_recovered', $at, $book['revision']);
                }
                $reading->moveToText($bookId, $oldHash, $sha256, $place);
                return ['status' => 'replaced', 'bookId' => $bookId];
            });
            if ($result === null) {
                throw new HttpError(404, 'book_not_found');
            }
            $created = [];
            $this->blobs->deleteUnused($previous);
            return $result;
        } finally {
            $archive->close();
            $old?->close();
            @unlink($oldPath);
            $this->temp->cleanUp();
            if ($created !== []) {
                $this->blobs->deleteUnused($created);
            }
        }
    }

    /** The entry of the book's history that is this picture already, as one of its EPUB covers, or null. */
    private function knownOriginal(string $bookId, string $cover, LibraryKey $key): ?string
    {
        foreach ((new CoverHistory($this->pdo, $this->blobs))->entries($bookId) as $entry) {
            if ($entry['source'] !== 'original') {
                continue;
            }
            try {
                if (hash_equals(hash('sha256', $this->blobs->readString($entry['cover'], $key, EpubArchive::ENTRY_BYTES)), hash('sha256', $cover))) {
                    return $entry['id'];
                }
            } catch (BlobError) {
                continue;
            }
        }
        return null;
    }

    /**
     * The book's original file with these bytes, as stored, or null.
     *
     * @return array{id: string, size: int}|null
     */
    private function original(string $bookId, string $sha256): ?array
    {
        foreach ($this->books->originals($bookId) as $original) {
            $info = $this->blobs->info($original['blobId']);
            if ($info !== null && hash_equals($info['sha256'], $sha256)) {
                return ['id' => $original['blobId'], 'size' => $info['size']];
            }
        }
        return null;
    }

    /** A book that can be changed: in the library, not in the Trash. */
    private function require(string $bookId): array
    {
        $book = $this->books->get($bookId);
        if ($book === null) {
            throw new HttpError(404, 'book_not_found');
        }
        if ($book['book']['trashedAt'] !== null) {
            throw new HttpError(409, 'book_in_trash');
        }
        return $book;
    }

    private static function originalName(string $displayName, string $format): string
    {
        $name = mb_substr(basename(str_replace('\\', '/', $displayName)), 0, 240);
        return trim($name) === '' ? 'replacement.' . strtolower($format) : $name;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Epub\CoverImage;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubError;
use Foliore\Epub\EpubParser;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;
use Foliore\Storage\TempFiles;
use Foliore\Sync\SyncDeletions;
use Foliore\Sync\Trash;
use PDO;

/**
 * Changes to books, with the app's revision and status rules
 * (LibraryRepository.kt, AndroidBookEditor.kt, AndroidPreparedEpubService.kt,
 * AndroidBookDeleter.kt): every edit raises the revision, marks the book for
 * upload, and turns a prepared EPUB into an outdated one.
 */
final class Editor
{
    public const MAX_TEXT = 1000;
    public const MAX_DESCRIPTION = 50000;
    public const MAX_LIST = 50;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BlobStore $blobs,
        private readonly Books $books,
        private readonly TempFiles $temp,
        private readonly string $deviceId,
        private readonly int $now,
    ) {
    }

    /** @param array<string, mixed> $draft */
    public function updateMetadata(string $bookId, array $draft): array
    {
        $title = self::clean($draft['title'] ?? null, self::MAX_TEXT, 'title');
        if ($title === null) {
            throw new HttpError(400, 'title_required');
        }
        return Database::transaction($this->pdo, function () use ($bookId, $draft, $title): array {
            $current = $this->require($bookId);
            $book = $this->edited($current['book']);
            $metadata = [
                'title' => $title,
                'subtitle' => self::clean($draft['subtitle'] ?? null, self::MAX_TEXT, 'subtitle'),
                'authors' => self::cleanList($draft['authors'] ?? [], 'authors'),
                'sortAuthor' => self::clean($draft['sortAuthor'] ?? null, self::MAX_TEXT, 'sortAuthor'),
                'language' => self::clean($draft['language'] ?? null, 64, 'language'),
                'publisher' => self::clean($draft['publisher'] ?? null, self::MAX_TEXT, 'publisher'),
                'publishedDate' => EpubParser::publicationDateOrNull(self::clean($draft['publishedDate'] ?? null, 64, 'publishedDate')),
                'description' => self::clean($draft['description'] ?? null, self::MAX_DESCRIPTION, 'description'),
                'tags' => self::cleanList($draft['tags'] ?? [], 'tags'),
                'isbn' => self::clean($draft['isbn'] ?? null, 64, 'isbn'),
                'identifiers' => array_key_exists('identifiers', $draft) ? self::cleanMap($draft['identifiers']) : $current['metadata']['identifiers'],
                'seriesName' => self::clean($draft['seriesName'] ?? null, self::MAX_TEXT, 'seriesName'),
                'seriesIndex' => self::number($draft['seriesIndex'] ?? null, 'seriesIndex'),
                'source' => 'MANUAL',
            ];
            $this->books->saveBook($book);
            $this->books->saveMetadata($bookId, $metadata);
            $this->books->addChange($bookId, 'metadata_updated', $book['updatedAt'], $book['revision']);
            return $this->require($bookId);
        });
    }

    /**
     * Applies the filled-in fields to every book; series numbers count up from
     * the start number in the order given.
     *
     * @param list<string> $bookIds
     * @param array<string, mixed> $patch
     */
    public function updateBatch(array $bookIds, array $patch): int
    {
        $authors = array_key_exists('authors', $patch) && $patch['authors'] !== null ? self::cleanList($patch['authors'], 'authors') : null;
        $tags = array_key_exists('tags', $patch) && $patch['tags'] !== null ? self::cleanList($patch['tags'], 'tags') : null;
        $sortAuthor = self::clean($patch['sortAuthor'] ?? null, self::MAX_TEXT, 'sortAuthor');
        $language = self::clean($patch['language'] ?? null, 64, 'language');
        $publisher = self::clean($patch['publisher'] ?? null, self::MAX_TEXT, 'publisher');
        $seriesName = self::clean($patch['seriesName'] ?? null, self::MAX_TEXT, 'seriesName');
        $seriesStart = self::number($patch['seriesIndexStart'] ?? null, 'seriesIndexStart');
        if ($authors === null && $tags === null && $sortAuthor === null && $language === null && $publisher === null && $seriesName === null && $seriesStart === null) {
            throw new HttpError(400, 'batch_no_changes');
        }
        return Database::transaction($this->pdo, function () use ($bookIds, $authors, $tags, $sortAuthor, $language, $publisher, $seriesName, $seriesStart): int {
            $updated = 0;
            foreach (array_values(array_unique($bookIds)) as $index => $bookId) {
                $current = $this->books->get($bookId);
                if ($current === null) {
                    continue;
                }
                $book = $this->edited($current['book']);
                $metadata = $current['metadata'];
                $metadata['authors'] = $authors ?? $metadata['authors'];
                $metadata['sortAuthor'] = $sortAuthor ?? $metadata['sortAuthor'];
                $metadata['language'] = $language ?? $metadata['language'];
                $metadata['publisher'] = $publisher ?? $metadata['publisher'];
                $metadata['tags'] = $tags ?? $metadata['tags'];
                $metadata['seriesName'] = $seriesName ?? $metadata['seriesName'];
                $metadata['seriesIndex'] = $seriesStart === null ? $metadata['seriesIndex'] : $seriesStart + $index;
                $metadata['source'] = 'MANUAL';
                $this->books->saveBook($book);
                $this->books->saveMetadata($bookId, $metadata);
                $this->books->addChange($bookId, 'metadata_batch_updated', $book['updatedAt'], $book['revision']);
                $updated++;
            }
            return $updated;
        });
    }

    /** Sets a new cover from an image file's bytes. */
    public function replaceCover(string $bookId, string $imageBytes, LibraryKey $key): array
    {
        $this->require($bookId);
        $rendered = CoverImage::render($imageBytes);
        if ($rendered === null) {
            throw new HttpError(422, 'unreadable_image');
        }
        return $this->storeCover($bookId, $rendered, $key, 'cover_updated');
    }

    /** Reads the cover again from the book's EPUB, for books imported without one. */
    public function recoverCover(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        $path = $this->temp->create('.epub');
        try {
            $this->blobs->readToFile($current['book']['originalFilePath'], $key, $path);
            $archive = EpubArchive::open($path);
            try {
                $parsed = (new EpubParser())->parse($archive);
                $bytes = $parsed['coverPath'] === null ? null : $archive->readBytes($parsed['coverPath']);
            } finally {
                $archive->close();
            }
        } catch (EpubError) {
            $bytes = null;
        } finally {
            @unlink($path);
        }
        $rendered = $bytes === null ? null : CoverImage::render($bytes);
        if ($rendered === null) {
            throw new HttpError(422, 'no_cover_in_epub');
        }
        return $this->storeCover($bookId, $rendered, $key, 'cover_recovered');
    }

    /** Writes the prepared EPUB with the library's metadata and cover. */
    public function prepare(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        $source = $this->temp->create('.epub');
        $destination = $this->temp->create('.epub');
        try {
            $this->blobs->readToFile($current['book']['originalFilePath'], $key, $source);
            $cover = $current['book']['coverImagePath'] === null ? null : $this->blobs->readString($current['book']['coverImagePath'], $key, EpubArchive::ENTRY_BYTES);
            try {
                PreparedEpub::write($source, $destination, $current['metadata'], $cover, $this->now, $this->temp);
            } catch (EpubError) {
                throw new HttpError(422, 'prepare_failed');
            }
            @unlink($source);
            $prepared = $this->blobs->putFile($destination, $key->publicKey, $this->now);
        } finally {
            @unlink($source);
            @unlink($destination);
            $this->temp->cleanUp();
        }
        $previous = null;
        $result = Database::transaction($this->pdo, function () use ($bookId, $prepared, &$previous): ?array {
            $current = $this->books->get($bookId);
            if ($current === null) {
                return null;
            }
            $previous = $current['book']['preparedFilePath'];
            $at = Importer::timestamp($this->now);
            $book = array_replace($current['book'], [
                'preparedFilePath' => $prepared['id'],
                'status' => 'PREPARED',
                'syncStatus' => 'PENDING_UPLOAD',
                'revision' => $current['book']['revision'] + 1,
                'updatedAt' => $at,
                'lastPreparedAt' => $at,
                'updatedByDeviceId' => $this->deviceId,
                'technicalStatus' => null,
            ]);
            $this->books->saveBook($book);
            $this->books->addChange($bookId, 'prepared_epub', $at, $book['revision']);
            return $this->books->get($bookId);
        });
        $this->blobs->deleteUnused([$previous, $result === null ? $prepared['id'] : null]);
        if ($result === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return $result;
    }

    /** Prepares the EPUB when it is missing or outdated, and records the export. */
    public function export(string $bookId, LibraryKey $key): array
    {
        $this->ensurePrepared($bookId, $key);
        return Database::transaction($this->pdo, function () use ($bookId): array {
            $current = $this->require($bookId);
            $this->books->saveBook(array_replace($current['book'], ['lastExportedAt' => Importer::timestamp($this->now)]));
            return $this->require($bookId);
        });
    }

    /** The book with a current prepared EPUB, preparing it first when needed (the reader opens it). */
    public function ensurePrepared(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        $prepared = $current['book']['preparedFilePath'];
        if ($prepared === null || $current['book']['status'] === 'OUTDATED_PREPARED' || $this->blobs->info($prepared) === null) {
            $current = $this->prepare($bookId, $key);
        }
        return $current;
    }

    /**
     * Deletes books for good: the synced library deletes them too, on every
     * device, even ones edited elsewhere (AndroidBookDeleter.kt).
     *
     * @param list<string> $bookIds
     * @return int books deleted
     */
    public function delete(array $bookIds): int
    {
        $blobs = [];
        $deleted = Database::transaction($this->pdo, function () use ($bookIds, &$blobs): int {
            $count = 0;
            $removedIds = [];
            foreach (array_unique($bookIds) as $bookId) {
                $removed = $this->books->delete($bookId);
                if ($removed !== []) {
                    $blobs = array_merge($blobs, $removed);
                    $removedIds[] = $bookId;
                    $count++;
                }
            }
            $scope = (new Settings($this->pdo))->get(SyncDeletions::SCOPE_SETTING);
            if ($scope !== null && $removedIds !== []) {
                (new SyncDeletions($this->pdo))->record($scope, $removedIds);
            }
            return $count;
        });
        $this->blobs->deleteUnused($blobs);
        return $deleted;
    }

    /** Moves books to the Trash (docs/trash.md). @param list<string> $bookIds @return int how many moved */
    public function trash(array $bookIds): int
    {
        $at = Importer::timestamp($this->now);
        return Database::transaction($this->pdo, function () use ($bookIds, $at): int {
            $count = 0;
            foreach (array_unique($bookIds) as $bookId) {
                $count += $this->books->moveToTrash($bookId, $at) ? 1 : 0;
            }
            return $count;
        });
    }

    /** Brings books back from the Trash. @param list<string> $bookIds @return int how many */
    public function restore(array $bookIds): int
    {
        return Database::transaction($this->pdo, function () use ($bookIds): int {
            $count = 0;
            foreach (array_unique($bookIds) as $bookId) {
                $count += $this->books->restore($bookId) ? 1 : 0;
            }
            return $count;
        });
    }

    /** Deletes every book in the Trash permanently. */
    public function emptyTrash(): int
    {
        return $this->delete(array_map(static fn (array $item): string => $item['book']['id'], $this->books->shelf(false)));
    }

    /**
     * Deletes permanently the books 30 days in the Trash. Only for a library
     * that does not sync: a synced one does it during the sync, after hearing
     * from the other devices (docs/trash.md).
     */
    public function deleteExpiredTrash(): int
    {
        $expired = [];
        foreach ($this->books->shelf(false) as $item) {
            if (Trash::expired($item['book']['trashedAt'], $this->now)) {
                $expired[] = $item['book']['id'];
            }
        }
        return $expired === [] ? 0 : $this->delete($expired);
    }

    public function deleteOriginal(string $bookId, string $originalId): void
    {
        $this->require($bookId);
        $blob = Database::transaction($this->pdo, fn (): ?string => $this->books->deleteOriginal($bookId, $originalId));
        if ($blob === null) {
            throw new HttpError(404, 'not_found');
        }
        $this->blobs->deleteUnused([$blob]);
    }

    /** @param array{cover: string, thumb: string} $rendered */
    private function storeCover(string $bookId, array $rendered, LibraryKey $key, string $change): array
    {
        $cover = $this->blobs->putString($rendered['cover'], $key->publicKey, $this->now)['id'];
        $thumb = $this->blobs->putString($rendered['thumb'], $key->publicKey, $this->now)['id'];
        $previous = [];
        $result = Database::transaction($this->pdo, function () use ($bookId, $cover, $thumb, $change, &$previous): ?array {
            $current = $this->books->get($bookId);
            if ($current === null) {
                return null;
            }
            $previous = [$current['book']['coverImagePath'], $current['book']['coverThumbPath']];
            $book = array_replace($this->edited($current['book']), ['coverImagePath' => $cover, 'coverThumbPath' => $thumb]);
            $this->books->saveBook($book);
            $this->books->addChange($bookId, $change, $book['updatedAt'], $book['revision']);
            return $this->books->get($bookId);
        });
        if ($result === null) {
            $this->blobs->deleteUnused([$cover, $thumb]);
            throw new HttpError(404, 'book_not_found');
        }
        $this->blobs->deleteUnused($previous);
        return $result;
    }

    /** asEdited in LibraryRepository.kt */
    private function edited(array $book): array
    {
        return array_replace($book, [
            'status' => $book['preparedFilePath'] !== null ? 'OUTDATED_PREPARED' : 'EDITED',
            'syncStatus' => 'PENDING_UPLOAD',
            'revision' => $book['revision'] + 1,
            'updatedAt' => Importer::timestamp($this->now),
            'updatedByDeviceId' => $this->deviceId,
        ]);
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

    private static function clean(mixed $value, int $max, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new HttpError(400, 'invalid_field', "Field $field must be text.", ['field' => $field]);
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new HttpError(400, 'field_too_long', "Field $field is too long.", ['field' => $field]);
        }
        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    private static function cleanList(mixed $value, string $field): array
    {
        if (!is_array($value) || count($value) > self::MAX_LIST) {
            throw new HttpError(400, 'invalid_field', "Field $field must be a list.", ['field' => $field]);
        }
        $items = [];
        foreach ($value as $item) {
            $clean = self::clean($item, self::MAX_TEXT, $field);
            if ($clean !== null) {
                $items[] = $clean;
            }
        }
        return $items;
    }

    /** @return array<string, string> */
    private static function cleanMap(mixed $value): array
    {
        if (!is_array($value) || count($value) > self::MAX_LIST) {
            throw new HttpError(400, 'invalid_field', 'Field identifiers must be a map.', ['field' => 'identifiers']);
        }
        $map = [];
        foreach ($value as $key => $item) {
            $clean = self::clean($item, self::MAX_TEXT, 'identifiers');
            if ($clean !== null && is_string($key) && trim($key) !== '') {
                $map[mb_substr(trim($key), 0, 64)] = $clean;
            }
        }
        return $map;
    }

    private static function number(mixed $value, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > 1_000_000) {
            throw new HttpError(400, 'invalid_number', "Field $field must be a number.", ['field' => $field]);
        }
        return (float) $value;
    }
}

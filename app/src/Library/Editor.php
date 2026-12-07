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
use Foliore\Storage\TempFiles;
use PDO;

/**
 * Changes to books, with the app's revision and status rules
 * (LibraryRepository.kt, AndroidBookEditor.kt, AndroidPreparedEpubService.kt,
 * AndroidBookDeleter.kt): every edit raises the revision and turns a prepared
 * EPUB into an outdated one.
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
        /** Called with the ids of the books about to be deleted for good: what lives outside the library (share links) lets go of them. */
        private readonly ?\Closure $beforeDelete = null,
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
            foreach (array_values(array_unique($bookIds)) as $bookId) {
                $current = $this->books->get($bookId);
                if ($current === null || $current['book']['trashedAt'] !== null) {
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
                $metadata['seriesIndex'] = $seriesStart === null ? $metadata['seriesIndex'] : $seriesStart + $updated;
                $metadata['source'] = 'MANUAL';
                $this->books->saveBook($book);
                $this->books->saveMetadata($bookId, $metadata);
                $this->books->addChange($bookId, 'metadata_batch_updated', $book['updatedAt'], $book['revision']);
                $updated++;
            }
            return $updated;
        });
    }

    /**
     * Sets a new cover from an image file's bytes, and keeps it in the
     * book's cover history as coming from $source (CoverHistory::SOURCES).
     */
    public function replaceCover(string $bookId, string $imageBytes, LibraryKey $key, string $source = 'uploaded', array $details = []): array
    {
        $this->require($bookId);
        $rendered = CoverImage::render($imageBytes);
        if ($rendered === null) {
            throw new HttpError(422, 'unreadable_image');
        }
        return $this->storeCover($bookId, $rendered, $key, 'cover_updated', $source, $details);
    }

    /**
     * Makes a cover of the book's history its cover, sharing its blobs: the
     * EPUB's own counts as read again from the EPUB.
     */
    public function useHistoryCover(string $bookId, string $entryId): array
    {
        $this->require($bookId);
        $history = new CoverHistory($this->pdo, $this->blobs);
        $entry = $history->get($entryId);
        if ($entry === null || $entry['bookId'] !== $bookId) {
            throw new HttpError(404, 'not_found');
        }
        $previous = [];
        $result = Database::transaction($this->pdo, function () use ($bookId, $entry, &$previous): ?array {
            $current = $this->books->get($bookId);
            if ($current === null) {
                return null;
            }
            $previous = [$current['book']['coverImagePath'], $current['book']['coverThumbPath']];
            $book = array_replace($this->edited($current['book']), ['coverImagePath' => $entry['cover'], 'coverThumbPath' => $entry['thumb']]);
            $this->books->saveBook($book);
            $this->books->addChange($bookId, $this->isEpubCover($bookId, $entry) ? 'cover_recovered' : 'cover_updated', $book['updatedAt'], $book['revision']);
            return $this->books->get($bookId);
        });
        if ($result === null) {
            throw new HttpError(404, 'book_not_found');
        }
        $this->blobs->deleteUnused($previous);
        return $result;
    }

    /** Reads the cover again from the book's EPUB, for books imported without one. */
    public function recoverCover(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        // The EPUB's own cover, when the history has it already.
        foreach ((new CoverHistory($this->pdo, $this->blobs))->entries($bookId) as $entry) {
            if ($this->isEpubCover($bookId, $entry)) {
                return $this->useHistoryCover($bookId, $entry['id']);
            }
        }
        $bytes = $this->epubCover($current, $key);
        $rendered = $bytes === null ? null : CoverImage::render($bytes);
        if ($rendered === null) {
            throw new HttpError(422, 'no_cover_in_epub');
        }
        return $this->storeCover($bookId, $rendered, $key, 'cover_recovered', 'original');
    }

    /**
     * The EPUB's own cover in the book's history, read from the EPUB when
     * the history doesn't have it yet (books whose cover changed before the
     * history began), without making it the book's cover.
     *
     * @return array{id: string, bookId: string, source: string, cover: string, thumb: string, width: int, height: int, createdAt: string, details: array}
     */
    public function keepOriginalCover(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        $history = new CoverHistory($this->pdo, $this->blobs);
        foreach ($history->entries($bookId) as $entry) {
            if ($this->isEpubCover($bookId, $entry)) {
                return $entry;
            }
        }
        $bytes = $this->epubCover($current, $key);
        $kept = $bytes === null ? null : $history->keep($bookId, 'original', $bytes, $key->publicKey, $this->now, Importer::timestamp($this->now));
        if ($kept === null) {
            throw new HttpError(422, 'no_cover_in_epub');
        }
        return (array) $history->get($kept['id']);
    }

    /**
     * Whether a cover of the book's history is the one in its EPUB now: one
     * of its EPUB's, kept since its file was last replaced (FileReplacer).
     *
     * @param array{source: string, createdAt: string} $entry
     */
    private function isEpubCover(string $bookId, array $entry): bool
    {
        if ($entry['source'] !== 'original') {
            return false;
        }
        $replaced = null;
        foreach ($this->books->changes($bookId) as $line) {
            $change = json_decode($line, true);
            if (($change['type'] ?? null) === 'file_replaced') {
                $replaced = (string) ($change['at'] ?? '');
            }
        }
        return $replaced === null || strcmp($entry['createdAt'], $replaced) >= 0;
    }

    /** The cover image inside the book's original EPUB, or null. */
    private function epubCover(array $current, LibraryKey $key): ?string
    {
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
        return $bytes;
    }

    /** Writes the prepared EPUB with the library's metadata and cover. */
    public function prepare(string $bookId, LibraryKey $key): array
    {
        return $this->oneAtATime($bookId, fn (): array => $this->write($bookId, $key));
    }

    /**
     * Decrypts the original, writes the prepared EPUB and encrypts it: the
     * heaviest work a request does, so it runs inside oneAtATime().
     */
    private function write(string $bookId, LibraryKey $key): array
    {
        // A large book on a slow host may need longer than the host's default limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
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
                'syncStatus' => 'LOCAL_ONLY',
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

    /**
     * The book with a current prepared EPUB, preparing it first when needed
     * (export, Kindle and share links send it). Requests that ask at the same
     * time wait for the one preparing and use its EPUB.
     */
    public function ensurePrepared(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        if ($this->preparedIsCurrent($current)) {
            return $current;
        }
        return $this->oneAtATime($bookId, function () use ($bookId, $key): array {
            $current = $this->require($bookId);
            return $this->preparedIsCurrent($current) ? $current : $this->write($bookId, $key);
        });
    }

    /**
     * The EPUB the reader opens, as [book, blob id]. The reader shows the
     * book's text, pictures and cover page, never the details kept in its
     * package (title, authors, description...), so editing those does not
     * make the book be prepared again, nor downloaded again by the browser:
     *
     * - the prepared EPUB, when the cover has not changed since it was written;
     * - otherwise the original, when the cover is the book's own (as imported,
     *   or read again from the EPUB);
     * - otherwise (a cover chosen in Foliore, or the cover of the file the
     *   book had before its file was replaced) the prepared EPUB, made current.
     *
     * @return array{0: array, 1: string}
     */
    public function readingCopy(string $bookId, LibraryKey $key): array
    {
        $current = $this->require($bookId);
        $book = $current['book'];
        $covers = $this->coverChanges($bookId);
        $prepared = $book['preparedFilePath'];
        if ($prepared !== null && !$covers['sincePrepared'] && $this->blobs->info($prepared) !== null) {
            return [$current, $prepared];
        }
        if (($covers['last'] === null || $covers['last'] === 'cover_recovered') && $this->blobs->info($book['originalFilePath']) !== null) {
            return [$current, $book['originalFilePath']];
        }
        $current = $this->ensurePrepared($bookId, $key);
        return [$current, (string) $current['book']['preparedFilePath']];
    }

    /**
     * From the book's changes: the last change of its cover (cover_updated for
     * a cover chosen in Foliore, cover_recovered for the EPUB's own,
     * file_replaced when the cover stayed but the EPUB is another, or null)
     * and whether the cover changed after the prepared EPUB was written.
     *
     * @return array{last: ?string, sincePrepared: bool}
     */
    private function coverChanges(string $bookId): array
    {
        $last = null;
        $sincePrepared = false;
        foreach ($this->books->changes($bookId) as $line) {
            $type = json_decode($line, true)['type'] ?? null;
            if ($type === 'prepared_epub') {
                $sincePrepared = false;
            } elseif ($type === 'cover_updated' || $type === 'cover_recovered' || $type === 'file_replaced') {
                $last = $type;
                $sincePrepared = true;
            }
        }
        return ['last' => $last, 'sincePrepared' => $sincePrepared];
    }

    private function preparedIsCurrent(array $book): bool
    {
        $prepared = $book['book']['preparedFilePath'];
        return $prepared !== null && $book['book']['status'] !== 'OUTDATED_PREPARED' && $this->blobs->info($prepared) !== null;
    }

    /**
     * Runs $work while holding the book's lock, so one request at a time
     * prepares a book: opening it again and again, or from two devices, does
     * not decrypt and encrypt it again in parallel. Without a lock (a folder
     * that cannot be written), the work runs as it did before.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function oneAtATime(string $bookId, callable $work): mixed
    {
        $dir = $this->temp->directory();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $path = $dir . '/prepare-' . hash('sha256', $bookId) . '.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return $work();
        }
        try {
            // A fresh time, so the clean-up of old temporary files leaves it alone.
            @touch($path);
            @flock($handle, LOCK_EX);
            return $work();
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Deletes books for good, with their files (AndroidBookDeleter.kt).
     *
     * @param list<string> $bookIds
     * @return int books deleted
     */
    public function delete(array $bookIds): int
    {
        $bookIds = array_values(array_unique($bookIds));
        // First, and outside the transaction: a book is never gone while a link still hands out its copy.
        if ($this->beforeDelete !== null && $bookIds !== []) {
            ($this->beforeDelete)($bookIds);
        }
        $blobs = [];
        $deleted = Database::transaction($this->pdo, function () use ($bookIds, &$blobs): int {
            $count = 0;
            foreach ($bookIds as $bookId) {
                $removed = $this->books->delete($bookId);
                if ($removed !== []) {
                    $blobs = array_merge($blobs, $removed);
                    $count++;
                }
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
        return $this->delete(array_keys($this->books->trashedAt()));
    }

    /** Deletes permanently the books 30 days in the Trash (docs/trash.md). */
    public function deleteExpiredTrash(): int
    {
        $expired = [];
        foreach ($this->books->trashedAt() as $bookId => $trashedAt) {
            if (Trash::expired($trashedAt, $this->now)) {
                $expired[] = $bookId;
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

    /**
     * The book's new cover, kept in its cover history too (the same blobs).
     *
     * @param array{cover: string, thumb: string} $rendered
     */
    private function storeCover(string $bookId, array $rendered, LibraryKey $key, string $change, string $source, array $details = []): array
    {
        $cover = $this->blobs->putString($rendered['cover'], $key->publicKey, $this->now)['id'];
        $thumb = $this->blobs->putString($rendered['thumb'], $key->publicKey, $this->now)['id'];
        $size = CoverHistory::size($rendered['cover']);
        $previous = [];
        $result = Database::transaction($this->pdo, function () use ($bookId, $cover, $thumb, $size, $change, $source, $details, &$previous): ?array {
            $current = $this->books->get($bookId);
            if ($current === null) {
                return null;
            }
            $previous = [$current['book']['coverImagePath'], $current['book']['coverThumbPath']];
            $book = array_replace($this->edited($current['book']), ['coverImagePath' => $cover, 'coverThumbPath' => $thumb]);
            $this->books->saveBook($book);
            $this->books->addChange($bookId, $change, $book['updatedAt'], $book['revision']);
            (new CoverHistory($this->pdo, $this->blobs))->add($bookId, $source, $cover, $thumb, $size[0], $size[1], $book['updatedAt'], $details);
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
            'syncStatus' => 'LOCAL_ONLY',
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

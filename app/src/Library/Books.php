<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Epub\EpubParser;
use PDO;

/**
 * The library tables, read and written as the app's Book, BookMetadata and
 * EpubTechnicalInfo (LibraryRepository.kt). Values keep the app's names and
 * enum strings so a synced book maps one to one.
 *
 * @phpstan-type Book array{id: string, originalFilePath: string, preparedFilePath: ?string, coverImagePath: ?string, coverThumbPath: ?string, originalHashSha256: string, fileSizeBytes: int, importedAt: string, updatedAt: string, lastPreparedAt: ?string, lastExportedAt: ?string, lastSyncedAt: ?string, status: string, syncStatus: string, revision: int, updatedByDeviceId: string, technicalStatus: ?string, contentFingerprint: ?string, trashedAt: ?string}
 * @phpstan-type Metadata array{title: string, subtitle: ?string, authors: list<string>, sortAuthor: ?string, language: ?string, publisher: ?string, publishedDate: ?string, description: ?string, tags: list<string>, isbn: ?string, identifiers: array<string, string>, seriesName: ?string, seriesIndex: ?float, source: string}
 */
final class Books
{
    public const STATUSES = ['IMPORTED', 'NEEDS_REVIEW', 'EDITED', 'PREPARED', 'OUTDATED_PREPARED', 'ERROR'];
    public const SYNC_STATUSES = ['LOCAL_ONLY', 'SYNCED', 'PENDING_UPLOAD', 'PENDING_DOWNLOAD', 'CONFLICT', 'SYNC_ERROR'];

    private const SELECT = 'SELECT b.*, m.title, m.subtitle, m.authors_json, m.sort_author, m.language, m.publisher, m.published_date,
        m.description, m.tags_json, m.isbn, m.identifiers_json, m.series_name, m.series_index, m.source,
        t.epub_version, t.opf_path, t.nav_path, t.ncx_path, t.cover_href, t.package_identifier, t.has_nav, t.has_ncx,
        t.manifest_item_count, t.spine_item_count, t.warnings_json, t.errors_json
        FROM book b JOIN book_metadata m ON m.book_id = b.id LEFT JOIN epub_technical_info t ON t.book_id = b.id';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{book: array, metadata: array, technical: ?array}> */
    public function all(): array
    {
        $rows = $this->pdo->query(self::SELECT . ' ORDER BY b.imported_at DESC, m.title')->fetchAll();
        return array_map([self::class, 'fromRow'], $rows);
    }

    /** @return array{book: array, metadata: array, technical: ?array}|null */
    public function get(string $id): ?array
    {
        $statement = $this->pdo->prepare(self::SELECT . ' WHERE b.id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : self::fromRow($row);
    }

    /** The books in the library (true) or in the Trash (false). @return list<array{book: array, metadata: array, technical: ?array}> */
    public function shelf(bool $library): array
    {
        $rows = $this->pdo->query(self::SELECT . ' WHERE b.trashed_at IS ' . ($library ? 'NULL' : 'NOT NULL') . ' ORDER BY b.imported_at DESC, m.title')->fetchAll();
        return array_map([self::class, 'fromRow'], $rows);
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM book')->fetchColumn();
    }

    public function trashCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM book WHERE trashed_at IS NOT NULL')->fetchColumn();
    }

    /**
     * Moves a book to the Trash (a timestamp) or back to the library (null).
     * Only the state changes: not the revision, the sync status or the files.
     * With $expected, only while the book still has that state.
     */
    public function setTrashed(string $id, ?string $trashedAt, ?string $expected = null, bool $checkExpected = false): bool
    {
        $statement = $checkExpected
            ? $this->pdo->prepare('UPDATE book SET trashed_at = ? WHERE id = ? AND trashed_at IS ?')
            : $this->pdo->prepare('UPDATE book SET trashed_at = ? WHERE id = ?');
        $statement->execute($checkExpected ? [$trashedAt, $id, $expected] : [$trashedAt, $id]);
        return $statement->rowCount() > 0;
    }

    /** Moves a book from the library to the Trash. */
    public function moveToTrash(string $id, string $at): bool
    {
        $statement = $this->pdo->prepare('UPDATE book SET trashed_at = ? WHERE id = ? AND trashed_at IS NULL');
        $statement->execute([$at, $id]);
        return $statement->rowCount() > 0;
    }

    /** Brings a book back from the Trash. */
    public function restore(string $id): bool
    {
        $statement = $this->pdo->prepare('UPDATE book SET trashed_at = NULL WHERE id = ? AND trashed_at IS NOT NULL');
        $statement->execute([$id]);
        return $statement->rowCount() > 0;
    }

    /** Duplicate checks skip the Trash (docs/trash.md). */
    public function findIdByHash(string $sha256): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM book WHERE original_hash_sha256 = ? AND trashed_at IS NULL LIMIT 1');
        $statement->execute([$sha256]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function findIdByFingerprint(string $fingerprint): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM book WHERE content_fingerprint = ? AND trashed_at IS NULL ORDER BY imported_at LIMIT 1');
        $statement->execute([$fingerprint]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function insert(array $book, array $metadata, array $technical): void
    {
        $this->saveBook($book, true);
        $this->saveMetadata($book['id'], $metadata, true);
        $this->saveTechnical($book['id'], $technical);
    }

    /** Inserts or replaces a book's rows, the way the app stores a downloaded book (insertImportedBook). */
    public function store(array $book, array $metadata, array $technical): void
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM book WHERE id = ?');
        $exists->execute([$book['id']]);
        if ($exists->fetchColumn() === false) {
            $this->insert($book, $metadata, $technical);
            return;
        }
        $this->saveBook($book);
        $this->saveMetadata($book['id'], $metadata);
        $this->saveTechnical($book['id'], $technical);
    }

    public function saveTechnical(string $bookId, array $technical): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO epub_technical_info (book_id, epub_version, opf_path, nav_path, ncx_path, cover_href, package_identifier,
            has_nav, has_ncx, manifest_item_count, spine_item_count, warnings_json, errors_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $bookId, $technical['epubVersion'], $technical['opfPath'], $technical['navPath'], $technical['ncxPath'],
                $technical['coverHref'], $technical['packageIdentifier'], $technical['hasNav'] ? 1 : 0, $technical['hasNcx'] ? 1 : 0,
                $technical['manifestItemCount'], $technical['spineItemCount'], self::json($technical['warnings']), self::json($technical['errors']),
            ]);
    }

    /** LibraryRepository.markSynced: only when the book is still the version that was synced. */
    public function markSynced(string $bookId, string $syncedAt, ?int $expectedRevision, ?string $expectedUpdatedAt): void
    {
        $this->pdo->prepare('UPDATE book SET sync_status = \'SYNCED\', last_synced_at = ? WHERE id = ?
            AND (? IS NULL OR revision = ?) AND (? IS NULL OR updated_at = ?)')
            ->execute([$syncedAt, $bookId, $expectedRevision, $expectedRevision, $expectedUpdatedAt, $expectedUpdatedAt]);
    }

    public function markConflict(string $bookId): void
    {
        $this->pdo->prepare('UPDATE book SET sync_status = \'CONFLICT\' WHERE id = ?')->execute([$bookId]);
    }

    public function saveBook(array $book, bool $insert = false): void
    {
        $values = [
            $book['originalFilePath'], $book['preparedFilePath'], $book['coverImagePath'], $book['coverThumbPath'],
            $book['originalHashSha256'], $book['fileSizeBytes'], $book['importedAt'], $book['updatedAt'], $book['lastPreparedAt'],
            $book['lastExportedAt'], $book['lastSyncedAt'], $book['status'], $book['syncStatus'], $book['revision'],
            $book['updatedByDeviceId'], $book['technicalStatus'], $book['contentFingerprint'] ?? null, $book['id'],
        ];
        if ($insert) {
            $this->pdo->prepare('INSERT INTO book (original_file_path, prepared_file_path, cover_image_path, cover_thumb_path, original_hash_sha256,
                file_size_bytes, imported_at, updated_at, last_prepared_at, last_exported_at, last_synced_at, status, sync_status, revision,
                updated_by_device_id, technical_status, content_fingerprint, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute($values);
            return;
        }
        $this->pdo->prepare('UPDATE book SET original_file_path = ?, prepared_file_path = ?, cover_image_path = ?, cover_thumb_path = ?,
            original_hash_sha256 = ?, file_size_bytes = ?, imported_at = ?, updated_at = ?, last_prepared_at = ?, last_exported_at = ?,
            last_synced_at = ?, status = ?, sync_status = ?, revision = ?, updated_by_device_id = ?, technical_status = ?,
            content_fingerprint = ? WHERE id = ?')->execute($values);
    }

    public function saveMetadata(string $bookId, array $metadata, bool $insert = false): void
    {
        $values = [
            $metadata['title'], $metadata['subtitle'], self::json($metadata['authors']), $metadata['sortAuthor'], $metadata['language'],
            $metadata['publisher'], EpubParser::publicationDateOrNull($metadata['publishedDate']), $metadata['description'],
            self::json($metadata['tags']), $metadata['isbn'], self::json((object) $metadata['identifiers']), $metadata['seriesName'],
            $metadata['seriesIndex'], $metadata['source'], $bookId,
        ];
        if ($insert) {
            $this->pdo->prepare('INSERT INTO book_metadata (title, subtitle, authors_json, sort_author, language, publisher, published_date,
                description, tags_json, isbn, identifiers_json, series_name, series_index, source, book_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute($values);
            return;
        }
        $this->pdo->prepare('UPDATE book_metadata SET title = ?, subtitle = ?, authors_json = ?, sort_author = ?, language = ?, publisher = ?,
            published_date = ?, description = ?, tags_json = ?, isbn = ?, identifiers_json = ?, series_name = ?, series_index = ?, source = ?
            WHERE book_id = ?')->execute($values);
    }

    /** Deletes a book's rows and returns the blobs it used, for the caller to remove. @return list<string> */
    public function delete(string $id): array
    {
        $current = $this->get($id);
        if ($current === null) {
            return [];
        }
        $blobs = array_values(array_filter([
            $current['book']['originalFilePath'], $current['book']['preparedFilePath'],
            $current['book']['coverImagePath'], $current['book']['coverThumbPath'],
        ]));
        foreach ($this->originals($id) as $original) {
            $blobs[] = $original['blobId'];
        }
        $this->pdo->prepare('DELETE FROM book_original WHERE book_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM book_change WHERE book_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM epub_technical_info WHERE book_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM book_metadata WHERE book_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM book WHERE id = ?')->execute([$id]);
        // Its positions and bookmarks go too: the synced index drops the records of deleted books.
        $this->pdo->prepare('DELETE FROM reading_record WHERE book_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM reading_progress WHERE book_id = ?')->execute([$id]);
        return $blobs;
    }

    /** Appends a line to the book's changes.jsonl, in the app's exact shape. */
    public function addChange(string $bookId, string $type, string $at, ?int $revision = null): void
    {
        $line = '{"type":' . self::json($type) . ',"at":' . self::json($at) . ',"bookId":' . self::json($bookId)
            . ($revision === null ? '' : ',"revision":' . $revision) . '}';
        $this->pdo->prepare('INSERT INTO book_change (book_id, line) VALUES (?, ?)')->execute([$bookId, $line]);
    }

    /** Replaces the book's changes.jsonl with these lines, as they are. @param list<string> $lines */
    public function replaceChanges(string $bookId, array $lines): void
    {
        $this->pdo->prepare('DELETE FROM book_change WHERE book_id = ?')->execute([$bookId]);
        $insert = $this->pdo->prepare('INSERT INTO book_change (book_id, line) VALUES (?, ?)');
        foreach ($lines as $line) {
            $insert->execute([$bookId, $line]);
        }
    }

    /** Gives another book the same originals (OriginalFileArchive.copyBook); blobs are shared. */
    public function copyOriginals(string $fromId, string $toId, callable $newId): void
    {
        foreach ($this->originals($fromId) as $original) {
            $this->addOriginal($toId, $newId() . '.' . strtolower($original['format']), $original['name'], $original['format'], $original['blobId'], $original['size'], $original['createdAt']);
        }
    }

    /** @return list<string> */
    public function changes(string $bookId): array
    {
        $statement = $this->pdo->prepare('SELECT line FROM book_change WHERE book_id = ? ORDER BY id');
        $statement->execute([$bookId]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    public function addOriginal(string $bookId, string $id, string $name, string $format, string $blobId, int $size, string $createdAt): void
    {
        $this->pdo->prepare('INSERT INTO book_original (id, book_id, name, format, blob_id, size, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $bookId, $name, $format, $blobId, $size, $createdAt]);
    }

    /** @return list<array{id: string, name: string, format: string, blobId: string, size: int, createdAt: string}> */
    public function originals(string $bookId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM book_original WHERE book_id = ? ORDER BY created_at, rowid');
        $statement->execute([$bookId]);
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'format' => (string) $row['format'],
            'blobId' => (string) $row['blob_id'],
            'size' => (int) $row['size'],
            'createdAt' => (string) $row['created_at'],
        ], $statement->fetchAll());
    }

    public function deleteOriginal(string $bookId, string $id): ?string
    {
        foreach ($this->originals($bookId) as $original) {
            if ($original['id'] === $id) {
                $this->pdo->prepare('DELETE FROM book_original WHERE id = ? AND book_id = ?')->execute([$id, $bookId]);
                return $original['blobId'];
            }
        }
        return null;
    }

    /** @return array{book: array, metadata: array, technical: ?array} */
    private static function fromRow(array $row): array
    {
        return [
            'book' => [
                'id' => (string) $row['id'],
                'originalFilePath' => (string) $row['original_file_path'],
                'preparedFilePath' => self::nullable($row['prepared_file_path']),
                'coverImagePath' => self::nullable($row['cover_image_path']),
                'coverThumbPath' => self::nullable($row['cover_thumb_path']),
                'originalHashSha256' => (string) $row['original_hash_sha256'],
                'fileSizeBytes' => (int) $row['file_size_bytes'],
                'importedAt' => (string) $row['imported_at'],
                'updatedAt' => (string) $row['updated_at'],
                'lastPreparedAt' => self::nullable($row['last_prepared_at']),
                'lastExportedAt' => self::nullable($row['last_exported_at']),
                'lastSyncedAt' => self::nullable($row['last_synced_at']),
                'status' => in_array($row['status'], self::STATUSES, true) ? (string) $row['status'] : 'ERROR',
                'syncStatus' => in_array($row['sync_status'], self::SYNC_STATUSES, true) ? (string) $row['sync_status'] : 'LOCAL_ONLY',
                'revision' => (int) $row['revision'],
                'updatedByDeviceId' => (string) $row['updated_by_device_id'],
                'technicalStatus' => self::nullable($row['technical_status']),
                'contentFingerprint' => self::nullable($row['content_fingerprint'] ?? null),
                'trashedAt' => self::nullable($row['trashed_at'] ?? null),
            ],
            'metadata' => [
                'title' => (string) $row['title'],
                'subtitle' => self::nullable($row['subtitle']),
                'authors' => self::list($row['authors_json']),
                'sortAuthor' => self::nullable($row['sort_author']),
                'language' => self::nullable($row['language']),
                'publisher' => self::nullable($row['publisher']),
                'publishedDate' => EpubParser::publicationDateOrNull(self::nullable($row['published_date'])),
                'description' => self::nullable($row['description']),
                'tags' => self::list($row['tags_json']),
                'isbn' => self::nullable($row['isbn']),
                'identifiers' => self::map($row['identifiers_json']),
                'seriesName' => self::nullable($row['series_name']),
                'seriesIndex' => $row['series_index'] === null ? null : (float) $row['series_index'],
                'source' => in_array($row['source'], ['EPUB', 'MANUAL', 'OPEN_LIBRARY', 'MIXED'], true) ? (string) $row['source'] : 'EPUB',
            ],
            'technical' => $row['opf_path'] === null ? null : [
                'epubVersion' => self::nullable($row['epub_version']),
                'opfPath' => (string) $row['opf_path'],
                'navPath' => self::nullable($row['nav_path']),
                'ncxPath' => self::nullable($row['ncx_path']),
                'coverHref' => self::nullable($row['cover_href']),
                'packageIdentifier' => self::nullable($row['package_identifier']),
                'hasNav' => (int) $row['has_nav'] === 1,
                'hasNcx' => (int) $row['has_ncx'] === 1,
                'manifestItemCount' => (int) $row['manifest_item_count'],
                'spineItemCount' => (int) $row['spine_item_count'],
                'warnings' => self::list($row['warnings_json']),
                'errors' => self::list($row['errors_json']),
            ],
        ];
    }

    private static function nullable(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /** @return list<string> */
    private static function list(mixed $json): array
    {
        $value = json_decode((string) $json, true);
        return is_array($value) ? array_values(array_map('strval', array_filter($value, 'is_scalar'))) : [];
    }

    /** @return array<string, string> */
    private static function map(mixed $json): array
    {
        $value = json_decode((string) $json, true);
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            if (is_scalar($item)) {
                $map[(string) $key] = (string) $item;
            }
        }
        return $map;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

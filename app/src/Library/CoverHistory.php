<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Epub\CoverImage;
use Foliore\Storage\BlobStore;
use PDO;

/**
 * The covers each book has had and could have (migration 015): the one its
 * EPUB came with, the ones sent or found and used, and every cover the AI
 * drew or improved for it, used or not. Each is a cover and a thumbnail,
 * encrypted blobs like the book's own cover, which is one of them and shares
 * its blobs. Deleting an entry or the book lets its blobs go once nothing
 * else uses them.
 */
final class CoverHistory
{
    /** Where a cover came from: the EPUB, the library before the history, the computer, a catalog or the web, the AI. */
    public const SOURCES = ['original', 'library', 'uploaded', 'found', 'generated', 'enhanced'];
    /** What an entry keeps about how it was made (a version's idea, the review's note), at most. */
    private const MAX_DETAILS = 4000;

    public function __construct(private readonly PDO $pdo, private readonly BlobStore $blobs)
    {
    }

    /**
     * Keeps an image for the book, rendered as the library keeps covers.
     *
     * @return array{id: string, cover: string, thumb: string, width: int, height: int}|null null for an image gd can't read
     */
    public function keep(string $bookId, string $source, string $bytes, string $publicKey, int $now, string $at, array $details = []): ?array
    {
        $rendered = CoverImage::render($bytes);
        if ($rendered === null) {
            return null;
        }
        $cover = $this->blobs->putString($rendered['cover'], $publicKey, $now)['id'];
        $thumb = $this->blobs->putString($rendered['thumb'], $publicKey, $now)['id'];
        $size = self::size($rendered['cover']);
        $id = $this->add($bookId, $source, $cover, $thumb, $size[0], $size[1], $at, $details);
        return ['id' => $id, 'cover' => $cover, 'thumb' => $thumb, 'width' => $size[0], 'height' => $size[1]];
    }

    /** Records blobs already stored (the book's new cover) as an entry. */
    public function add(string $bookId, string $source, string $cover, string $thumb, int $width, int $height, string $at, array $details = []): string
    {
        $id = bin2hex(random_bytes(16));
        $this->pdo->prepare('INSERT INTO cover_history (id, book_id, source, cover_blob, thumb_blob, width, height, created_at, details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $bookId, in_array($source, self::SOURCES, true) ? $source : 'library', $cover, $thumb, $width, $height, $at, self::details($details)]);
        return $id;
    }

    /** @return array{id: string, bookId: string, source: string, cover: string, thumb: string, width: int, height: int, createdAt: string, details: array}|null */
    public function get(string $id): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT * FROM cover_history WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : self::fromRow($row);
    }

    /**
     * The entries of one book, or of every book in the library (not in the
     * Trash), newest first.
     *
     * @return list<array{id: string, bookId: string, source: string, cover: string, thumb: string, width: int, height: int, createdAt: string, details: array}>
     */
    public function entries(?string $bookId = null): array
    {
        if ($bookId !== null) {
            $statement = $this->pdo->prepare('SELECT * FROM cover_history WHERE book_id = ? ORDER BY created_at DESC, rowid DESC');
            $statement->execute([$bookId]);
        } else {
            $statement = $this->pdo->query('SELECT h.* FROM cover_history h JOIN book b ON b.id = h.book_id WHERE b.trashed_at IS NULL ORDER BY h.created_at DESC, h.rowid DESC');
        }
        return array_map([self::class, 'fromRow'], $statement->fetchAll());
    }

    /**
     * Entries joined with their blob byte sizes in a single query.
     *
     * @return list<array{id: string, bookId: string, source: string, cover: string, thumb: string, width: int, height: int, createdAt: string, details: array, bytes: int}>
     */
    public function entriesWithSizes(?string $bookId = null): array
    {
        $sql = 'SELECT h.*, COALESCE(c.size, 0) + COALESCE(t.size, 0) AS total_bytes
            FROM cover_history h
            LEFT JOIN blob c ON c.id = h.cover_blob
            LEFT JOIN blob t ON t.id = h.thumb_blob';
        if ($bookId !== null) {
            $statement = $this->pdo->prepare($sql . ' WHERE h.book_id = ? ORDER BY h.created_at DESC, h.rowid DESC');
            $statement->execute([$bookId]);
        } else {
            $statement = $this->pdo->query($sql . ' JOIN book b ON b.id = h.book_id WHERE b.trashed_at IS NULL ORDER BY h.created_at DESC, h.rowid DESC');
        }
        return array_map(static fn (array $row): array => self::fromRow($row) + ['bytes' => (int) $row['total_bytes']], $statement->fetchAll());
    }

    /** The entry that holds these blobs, if any: the book's cover in its history. */
    public function holding(string $bookId, ?string $cover): ?string
    {
        if ($cover === null) {
            return null;
        }
        $statement = $this->pdo->prepare('SELECT id FROM cover_history WHERE book_id = ? AND cover_blob = ? LIMIT 1');
        $statement->execute([$bookId, $cover]);
        $id = $statement->fetchColumn();
        return is_string($id) ? $id : null;
    }

    /**
     * Which of these entries are still in the history (a cover the person
     * deleted is not).
     *
     * @param list<string> $ids
     * @return array<string, true>
     */
    public static function kept(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (mixed $id): bool => is_string($id) && preg_match('/^[0-9a-f]{32}$/', $id) === 1)));
        $kept = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $statement = $pdo->prepare('SELECT id FROM cover_history WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $statement->execute($chunk);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $kept[(string) $id] = true;
            }
        }
        return $kept;
    }

    /** Moves an entry to the time given, such as an EPUB cover that is a new file's too. */
    public function redate(string $id, string $at): void
    {
        $this->pdo->prepare('UPDATE cover_history SET created_at = ? WHERE id = ?')->execute([$at, $id]);
    }

    /** The size of a cover kept before its size was, once read. */
    public function setSize(string $id, int $width, int $height): void
    {
        $this->pdo->prepare('UPDATE cover_history SET width = ?, height = ? WHERE id = ?')->execute([$width, $height, $id]);
    }

    /** Takes an entry out of the history. @return list<string> its blobs, to delete once nothing else uses them */
    public function remove(string $id): array
    {
        $entry = $this->get($id);
        if ($entry === null) {
            return [];
        }
        $this->pdo->prepare('DELETE FROM cover_history WHERE id = ?')->execute([$id]);
        return [$entry['cover'], $entry['thumb']];
    }

    /** Takes every entry of a book out, when the book is deleted for good. @return list<string> their blobs */
    public function removeBook(string $bookId): array
    {
        $blobs = [];
        foreach ($this->entries($bookId) as $entry) {
            array_push($blobs, $entry['cover'], $entry['thumb']);
        }
        $this->pdo->prepare('DELETE FROM cover_history WHERE book_id = ?')->execute([$bookId]);
        return $blobs;
    }

    /** @return array{0: int, 1: int} */
    public static function size(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        return $size === false ? [0, 0] : [(int) $size[0], (int) $size[1]];
    }

    private static function details(array $details): string
    {
        $json = json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return is_string($json) && strlen($json) <= self::MAX_DETAILS ? $json : '{}';
    }

    private static function fromRow(array $row): array
    {
        $details = json_decode((string) $row['details'], true);
        return [
            'id' => (string) $row['id'],
            'bookId' => (string) $row['book_id'],
            'source' => (string) $row['source'],
            'cover' => (string) $row['cover_blob'],
            'thumb' => (string) $row['thumb_blob'],
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'createdAt' => (string) $row['created_at'],
            'details' => is_array($details) && !array_is_list($details) ? $details : [],
        ];
    }
}

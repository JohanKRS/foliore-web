<?php

declare(strict_types=1);

namespace Foliore\Sharing;

use Foliore\Http\HttpError;
use Foliore\Storage\Database;
use PDO;

/**
 * Share links: index.php?share=<token> lets whoever has the address download
 * the books it was made for, without signing in, for a week.
 *
 * The token is 128 random bits that only the link carries. The server keeps
 * its fingerprint as the link's id and derives the key of the copies from the
 * token itself, so the database and the data folder alone open nothing: the
 * copies in data/shares/<id>/ are encrypted, like the library's own files.
 * A copy is the book as it was when the link was made: editing the book or
 * moving it to the Trash later does not change it. Ending the link deletes
 * it, and so does deleting the book for good (forgetBooks).
 */
final class Shares
{
    public const LIFETIME = 7 * 86400;
    /** Books one link may hold, and links an account may have at a time. */
    public const MAX_BOOKS = 50;
    public const MAX_LINKS = 100;
    /** Folders without a link are deleted once this old: a link being made has its folder first. */
    private const ORPHAN_AFTER = 3600;

    private readonly string $dir;

    public function __construct(private readonly PDO $pdo, string $dataDir)
    {
        $this->dir = $dataDir . '/shares';
    }

    /** The link's id, or null for what cannot be a token. */
    public static function id(string $token): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{22}$/', $token) !== 1) {
            return null;
        }
        return bin2hex(sodium_crypto_generichash('foliore-share-id:' . $token, '', 16));
    }

    private static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    private static function key(string $token): string
    {
        return sodium_crypto_generichash('foliore-share-key:' . $token, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    }

    /** What a file is bound to: its link, its place in it and what it is. */
    private static function place(string $id, int $position, string $kind): string
    {
        return "$id:$position:$kind";
    }

    /**
     * Makes a link for $books, copying each one's EPUB and cover.
     *
     * @param list<array{bookId: string, title: string, authors: list<string>, fileName: string, cover: ?string,
     *   content: callable(callable(string): void): void}> $books content hands the EPUB, in parts, to its argument
     * @return array{token: string, share: array<string, mixed>}
     */
    public function create(string $userId, array $books, int $now): array
    {
        if ($books === [] || count($books) > self::MAX_BOOKS) {
            throw new HttpError(400, 'invalid_field', 'A link holds from 1 to ' . self::MAX_BOOKS . ' books.', ['field' => 'ids']);
        }
        $this->purge($now);
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM share WHERE user_id = ?');
        $count->execute([$userId]);
        if ((int) $count->fetchColumn() >= self::MAX_LINKS) {
            throw new HttpError(409, 'too_many_shares', 'This account has too many links. End some of them in Settings.');
        }

        $token = self::newToken();
        $id = (string) self::id($token);
        $key = self::key($token);
        $dir = $this->dir . '/' . $id;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the folder for shared books');
        }
        try {
            $items = [];
            foreach (array_values($books) as $position => $book) {
                $size = ShareFile::write("$dir/$position.book", $key, self::place($id, $position, 'book'), $book['content']);
                $cover = $book['cover'];
                if ($cover !== null && $cover !== '') {
                    ShareFile::write("$dir/$position.cover", $key, self::place($id, $position, 'cover'), static function (callable $write) use ($cover): void {
                        $write($cover);
                    });
                }
                $items[] = [
                    $id, $position, $book['bookId'], $book['title'],
                    json_encode(array_values($book['authors']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    $book['fileName'], $size, $cover !== null && $cover !== '' ? 1 : 0,
                ];
            }
            Database::transaction($this->pdo, function () use ($id, $userId, $now, $items): void {
                $this->pdo->prepare('INSERT INTO share (id, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
                    ->execute([$id, $userId, $now, $now + self::LIFETIME]);
                $insert = $this->pdo->prepare(
                    'INSERT INTO share_item (share_id, position, book_id, title, authors, file_name, size, has_cover) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($items as $item) {
                    $insert->execute($item);
                }
            });
        } catch (\Throwable $error) {
            self::removeDir($dir);
            throw $error;
        } finally {
            sodium_memzero($key);
        }
        return ['token' => $token, 'share' => (array) $this->find($id, $now)];
    }

    /**
     * The link a token opens, or null when there is none (never made, ended or expired).
     *
     * @return array{id: string, userId: string, createdAt: int, expiresAt: int, items: list<array<string, mixed>>}|null
     */
    public function open(string $token, int $now): ?array
    {
        $id = self::id($token);
        return $id === null ? null : $this->find($id, $now);
    }

    /** @return array{id: string, userId: string, createdAt: int, expiresAt: int, items: list<array<string, mixed>>}|null */
    public function find(string $id, int $now): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, user_id, created_at, expires_at FROM share WHERE id = ? AND expires_at > ?');
        $statement->execute([$id, $now]);
        $row = $statement->fetch();
        return $row === false ? null : $this->describe($row);
    }

    /** How many active share links this account currently holds. */
    public function countForUser(string $userId, int $now): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM share WHERE user_id = ? AND expires_at > ?');
        $statement->execute([$userId, $now]);
        return (int) $statement->fetchColumn();
    }

    /** An account's links, the newest first. @return list<array<string, mixed>> */
    public function forUser(string $userId, int $now): array
    {
        $statement = $this->pdo->prepare('SELECT id, user_id, created_at, expires_at FROM share WHERE user_id = ? AND expires_at > ? ORDER BY created_at DESC, rowid DESC');
        $statement->execute([$userId, $now]);
        $rows = $statement->fetchAll();
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): string => (string) $row['id'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $itemsStmt = $this->pdo->prepare("SELECT share_id, position, book_id, title, authors, file_name, size, has_cover FROM share_item WHERE share_id IN ($marks) ORDER BY share_id, position");
        $itemsStmt->execute($ids);
        $byShare = [];
        foreach ($itemsStmt->fetchAll() as $item) {
            $authors = json_decode((string) $item['authors'], true);
            $byShare[(string) $item['share_id']][] = [
                'position' => (int) $item['position'],
                'bookId' => (string) $item['book_id'],
                'title' => (string) $item['title'],
                'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
                'fileName' => (string) $item['file_name'],
                'size' => (int) $item['size'],
                'hasCover' => (int) $item['has_cover'] === 1,
            ];
        }
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'userId' => (string) $row['user_id'],
            'createdAt' => (int) $row['created_at'],
            'expiresAt' => (int) $row['expires_at'],
            'items' => $byShare[(string) $row['id']] ?? [],
        ], $rows);
    }

    /** Ends one of an account's links, deleting its copies. */
    public function delete(string $id, string $userId): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM share WHERE id = ? AND user_id = ?');
        $statement->execute([$id, $userId]);
        if ($statement->rowCount() === 0) {
            return false;
        }
        self::removeDir($this->dir . '/' . $id);
        return true;
    }

    /**
     * Takes books that are being deleted for good out of an account's links and
     * deletes their copies; a link left with no book ends. The books that stay
     * keep their places, which their files are bound to.
     *
     * @param list<string> $bookIds
     */
    public function forgetBooks(string $userId, array $bookIds): void
    {
        $bookIds = array_values(array_unique($bookIds));
        if ($bookIds === []) {
            return;
        }
        $copies = [];
        $ended = [];
        Database::transaction($this->pdo, function () use ($userId, $bookIds, &$copies, &$ended): void {
            foreach (array_chunk($bookIds, 500) as $chunk) {
                $marks = implode(', ', array_fill(0, count($chunk), '?'));
                $statement = $this->pdo->prepare(
                    "SELECT share_id, position FROM share_item WHERE book_id IN ($marks) AND share_id IN (SELECT id FROM share WHERE user_id = ?)"
                );
                $statement->execute([...$chunk, $userId]);
                foreach ($statement->fetchAll() as $row) {
                    $copies[(string) $row['share_id']][] = (int) $row['position'];
                }
            }
            $forget = $this->pdo->prepare('DELETE FROM share_item WHERE share_id = ? AND position = ?');
            $left = $this->pdo->prepare('SELECT COUNT(*) FROM share_item WHERE share_id = ?');
            $end = $this->pdo->prepare('DELETE FROM share WHERE id = ?');
            foreach ($copies as $id => $positions) {
                foreach ($positions as $position) {
                    $forget->execute([$id, $position]);
                }
                $left->execute([$id]);
                if ((int) $left->fetchColumn() === 0) {
                    $end->execute([$id]);
                    $ended[] = $id;
                }
            }
        });
        foreach ($copies as $id => $positions) {
            foreach ($positions as $position) {
                @unlink($this->dir . "/$id/$position.book");
                @unlink($this->dir . "/$id/$position.cover");
            }
        }
        foreach ($ended as $id) {
            self::removeDir($this->dir . '/' . $id);
        }
    }

    /** A book replaced by another file of itself: its place in the account's links passes to the book that stays. */
    public function moveBook(string $userId, string $from, string $to): void
    {
        $this->pdo->prepare('UPDATE share_item SET book_id = ? WHERE book_id = ? AND share_id IN (SELECT id FROM share WHERE user_id = ?)')
            ->execute([$to, $from, $userId]);
    }

    /** Deletes the links that expired, and the copies left by a link that was never finished. */
    public function purge(int $now): void
    {
        $this->pdo->prepare('DELETE FROM share WHERE expires_at <= ?')->execute([$now]);
        $kept = array_flip($this->pdo->query('SELECT id FROM share')->fetchAll(PDO::FETCH_COLUMN));
        foreach (glob($this->dir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (isset($kept[$id])) {
                continue;
            }
            // By the real clock, like file times: a link being made has its folder before its row.
            if (preg_match('/^[0-9a-f]{32}$/', $id) === 1 && time() - (int) @filemtime($dir) > self::ORPHAN_AFTER) {
                self::removeDir($dir);
            }
        }
    }

    /** Ends every link of an account, before the account itself is deleted. */
    public function deleteForUser(string $userId): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM share WHERE user_id = ?');
        $statement->execute([$userId]);
        $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        $this->pdo->prepare('DELETE FROM share WHERE user_id = ?')->execute([$userId]);
        foreach ($ids as $id) {
            self::removeDir($this->dir . '/' . $id);
        }
    }

    /**
     * Decrypts a book of the link, handing each part to $out.
     *
     * @param array{id: string} $share
     * @param callable(string): void $out
     */
    public function readBook(string $token, array $share, int $position, callable $out): void
    {
        $key = self::key($token);
        try {
            ShareFile::read($this->dir . '/' . $share['id'] . "/$position.book", $key, self::place($share['id'], $position, 'book'), $out);
        } finally {
            sodium_memzero($key);
        }
    }

    /** @param array{id: string} $share */
    public function cover(string $token, array $share, int $position): string
    {
        $key = self::key($token);
        try {
            return ShareFile::readString($this->dir . '/' . $share['id'] . "/$position.cover", $key, self::place($share['id'], $position, 'cover'));
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, userId: string, createdAt: int, expiresAt: int, items: list<array<string, mixed>>}
     */
    private function describe(array $row): array
    {
        $statement = $this->pdo->prepare('SELECT position, book_id, title, authors, file_name, size, has_cover FROM share_item WHERE share_id = ? ORDER BY position');
        $statement->execute([$row['id']]);
        $items = [];
        foreach ($statement->fetchAll() as $item) {
            $authors = json_decode((string) $item['authors'], true);
            $items[] = [
                'position' => (int) $item['position'],
                'bookId' => (string) $item['book_id'],
                'title' => (string) $item['title'],
                'authors' => is_array($authors) ? array_values(array_filter($authors, 'is_string')) : [],
                'fileName' => (string) $item['file_name'],
                'size' => (int) $item['size'],
                'hasCover' => (int) $item['has_cover'] === 1,
            ];
        }
        return [
            'id' => (string) $row['id'],
            'userId' => (string) $row['user_id'],
            'createdAt' => (int) $row['created_at'],
            'expiresAt' => (int) $row['expires_at'],
            'items' => $items,
        ];
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}

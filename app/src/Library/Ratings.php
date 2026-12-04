<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Storage\Database;
use PDO;

/**
 * The person's rating of each book, 1 to 5 stars (book_rating). The library's
 * lists carry it with each book (Books joins it in); this writes it.
 */
final class Ratings
{
    public const LOWEST = 1;
    public const HIGHEST = 5;

    /** @param \Closure(): int $nowMillis */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $nowMillis,
    ) {
    }

    /**
     * Gives the books this rating, or takes their rating away (null).
     *
     * @param list<string> $bookIds
     */
    public function set(array $bookIds, ?int $rating): void
    {
        if ($rating !== null && ($rating < self::LOWEST || $rating > self::HIGHEST)) {
            throw new \InvalidArgumentException('A rating is 1 to 5 stars.');
        }
        $now = ($this->nowMillis)();
        Database::transaction($this->pdo, function () use ($bookIds, $rating, $now): void {
            $statement = $rating === null
                ? $this->pdo->prepare('DELETE FROM book_rating WHERE book_id = ?')
                : $this->pdo->prepare('INSERT INTO book_rating (book_id, rating, rated_at) VALUES (?, ?, ?)
                    ON CONFLICT (book_id) DO UPDATE SET rating = excluded.rating, rated_at = excluded.rated_at');
            foreach (array_unique($bookIds) as $id) {
                $statement->execute($rating === null ? [$id] : [$id, $rating, $now]);
            }
        });
    }

    /**
     * Each book's rating, by id (null for a book without one).
     *
     * @param list<string> $bookIds
     * @return array<string, ?int>
     */
    public function of(array $bookIds): array
    {
        $ratings = array_fill_keys($bookIds, null);
        foreach (array_chunk(array_values(array_unique($bookIds)), 400) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->pdo->prepare("SELECT book_id, rating FROM book_rating WHERE book_id IN ($marks)");
            $statement->execute($chunk);
            foreach ($statement->fetchAll() as $row) {
                $ratings[(string) $row['book_id']] = (int) $row['rating'];
            }
        }
        return $ratings;
    }
}

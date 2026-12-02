<?php

declare(strict_types=1);

namespace Foliore\Ai;

use PDO;

/**
 * The AI's research on each book for its covers (migration 014), kept so
 * that more covers, another set or a cover drawn again start from it without
 * searching the web again. It belongs to the book as the title, authors and
 * series describe it: when they change, it is asked again.
 */
final class CoverBriefs
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** The research kept for the book as the draft describes it, if any. */
    public function get(string $bookId, array $draft): ?string
    {
        $statement = $this->pdo->prepare('SELECT brief FROM ai_brief WHERE book_id = ? AND fingerprint = ?');
        $statement->execute([$bookId, self::fingerprint($draft)]);
        $brief = $statement->fetchColumn();
        return is_string($brief) && $brief !== '' ? $brief : null;
    }

    /** Keeps the research for the book as the draft describes it, in place of any earlier one. */
    public function put(string $bookId, array $draft, string $brief, string $at): void
    {
        $this->pdo->prepare('INSERT INTO ai_brief (book_id, fingerprint, brief, created_at) VALUES (?, ?, ?, ?)
            ON CONFLICT (book_id) DO UPDATE SET fingerprint = excluded.fingerprint, brief = excluded.brief, created_at = excluded.created_at')
            ->execute([$bookId, self::fingerprint($draft), $brief, $at]);
    }

    /** What the research depends on: the title, the authors and the series, without case or extra spaces. */
    public static function fingerprint(array $draft): string
    {
        $clean = static fn (mixed $text): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $text)));
        $index = $draft['seriesIndex'] ?? null;
        return hash('sha256', json_encode([
            $clean($draft['title'] ?? ''),
            array_map($clean, is_array($draft['authors'] ?? null) ? $draft['authors'] : []),
            $clean($draft['seriesName'] ?? ''),
            $index === null || $index === '' ? null : (float) $index,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}

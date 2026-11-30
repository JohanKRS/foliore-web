<?php

declare(strict_types=1);

namespace Foliore\Sync;

use PDO;

/** Journal records already downloaded, keyed by Drive file id, version and checksum (DriveJournalCache.kt). */
final class RecordCache
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $key): ?string
    {
        $statement = $this->pdo->prepare('SELECT text FROM sync_record_cache WHERE key = ?');
        $statement->execute([$key]);
        $text = $statement->fetchColumn();
        return $text === false ? null : (string) $text;
    }

    public function put(string $key, string $text): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO sync_record_cache (key, text) VALUES (?, ?)')->execute([$key, $text]);
    }

    /** Forgets records that are no longer in the listing. @param list<string> $keys */
    public function retain(array $keys): void
    {
        $keep = array_flip($keys);
        $stale = [];
        foreach ($this->pdo->query('SELECT key FROM sync_record_cache')->fetchAll(PDO::FETCH_COLUMN) as $key) {
            if (!isset($keep[$key])) {
                $stale[] = $key;
            }
        }
        foreach (array_chunk($stale, 500) as $chunk) {
            $this->pdo->prepare('DELETE FROM sync_record_cache WHERE key IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')->execute($chunk);
        }
    }
}

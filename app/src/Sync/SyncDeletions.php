<?php

declare(strict_types=1);

namespace Foliore\Sync;

use PDO;

/**
 * Books deleted here that the synced library still has to delete, per
 * library: the app's PendingRemoteDeletionStore. Only ids are kept, because a
 * deletion is final whatever version the synced library holds by the time this
 * server syncs (SyncDeletionPlan.kt).
 */
final class SyncDeletions
{
    /** The library deletions are recorded for: the connected one, or the last one. */
    public const SCOPE_SETTING = 'sync.scope';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param list<string> $bookIds */
    public function record(string $scope, array $bookIds): void
    {
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO sync_deletion (scope, book_id) VALUES (?, ?)');
        foreach (array_unique($bookIds) as $bookId) {
            $insert->execute([$scope, $bookId]);
        }
    }

    /** @return list<string> */
    public function pending(string $scope): array
    {
        $statement = $this->pdo->prepare('SELECT book_id FROM sync_deletion WHERE scope = ? ORDER BY book_id');
        $statement->execute([$scope]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<string> $bookIds */
    public function clear(string $scope, array $bookIds): void
    {
        $delete = $this->pdo->prepare('DELETE FROM sync_deletion WHERE scope = ? AND book_id = ?');
        foreach ($bookIds as $bookId) {
            $delete->execute([$scope, $bookId]);
        }
    }

    /**
     * planSyncDeletions(): a book still in the library was not deleted after
     * all, so its intent waits; the rest are settled by this sync, and the
     * ones the synced library still has are published as deleted.
     *
     * @param list<string> $pending
     * @param array<string, mixed> $localIds
     * @param array<string, mixed> $remoteLiveIds
     * @return array{remoteToDelete: array<string, true>, settled: list<string>}
     */
    public static function plan(array $pending, array $localIds, array $remoteLiveIds): array
    {
        $settled = array_values(array_filter($pending, static fn (string $id): bool => !array_key_exists($id, $localIds)));
        $remoteToDelete = [];
        foreach ($settled as $id) {
            if (array_key_exists($id, $remoteLiveIds)) {
                $remoteToDelete[$id] = true;
            }
        }
        return ['remoteToDelete' => $remoteToDelete, 'settled' => $settled];
    }
}

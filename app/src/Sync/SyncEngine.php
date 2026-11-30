<?php

declare(strict_types=1);

namespace Foliore\Sync;

use Foliore\Ai\CoverPrompts;
use Foliore\Epub\ContentFingerprint;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubError;
use Foliore\Epub\EpubParser;
use Foliore\Install\Installer;
use Foliore\Library\Books;
use Foliore\Library\Reading;
use Foliore\Library\Importer;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;
use Foliore\Storage\TempFiles;
use PDO;

/**
 * Syncs the library with the app's format (v4, plus the Trash of v5,
 * docs/trash.md), following PortableLibrarySyncEngine.kt decision by
 * decision: tombstones delete local books, deletions made here delete remote
 * ones, edits made on both sides merge or keep a "(recovered conflict)" copy,
 * each book's Trash state is decided against the index, and one commit
 * publishes the result.
 *
 * A web host may stop a request after 30 seconds, so a sync runs in steps:
 * begin() reads the remote library and plans, then each step() downloads,
 * indexes, uploads or publishes for a few seconds and saves where it is in
 * the sync_run row. Nothing is published until every file is in place, so a
 * sync that stops halfway leaves the remote library as it was.
 *
 * Book files are encrypted on this server and only a signed-in session can
 * read them, which is why the browser drives the steps.
 */
final class SyncEngine
{
    public const LEASE_SECONDS = 120;
    private const EPUB_MIME = 'application/epub+zip';
    private const TRANSFER_ATTEMPTS = 3;
    private const RETRY_PAUSES = [1, 3];
    private const STATE_VERSION = 2;

    private array $state;
    /** @var array<string, JsonObject>|null live remote books by id */
    private ?array $remoteBooks = null;
    private ?JsonObject $remoteManifest = null;
    private float $deadline = INF;

    /**
     * @param \Closure(): int $clock seconds since the epoch
     * @param \Closure(string): void|null $log
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly BlobStore $blobs,
        private readonly Books $books,
        private readonly Settings $settings,
        private readonly TempFiles $temp,
        private readonly RemoteStore $store,
        private readonly LibraryKey $key,
        private readonly string $deviceId,
        private readonly \Closure $clock,
        private readonly ?\Closure $log = null,
    ) {
    }

    // ---------------------------------------------------------------- runs

    /** The sync in progress, if any. @return array{runId: string, scope: string, startedAt: int, leaseUntil: int, state: array}|null */
    public static function current(PDO $pdo): ?array
    {
        $row = $pdo->query('SELECT * FROM sync_run WHERE id = 1')->fetch();
        if ($row === false) {
            return null;
        }
        $state = json_decode((string) $row['state_json'], true);
        return [
            'runId' => (string) $row['run_id'],
            'scope' => (string) $row['scope'],
            'startedAt' => (int) $row['started_at'],
            'leaseUntil' => (int) $row['lease_until'],
            'state' => is_array($state) ? $state : [],
        ];
    }

    /** Takes the run for this request; false while another request holds it. */
    public static function claim(PDO $pdo, string $runId, int $now): bool
    {
        $statement = $pdo->prepare('UPDATE sync_run SET lease_until = ? WHERE id = 1 AND run_id = ? AND lease_until <= ?');
        $statement->execute([$now + self::LEASE_SECONDS, $runId, $now]);
        return $statement->rowCount() === 1;
    }

    public static function release(PDO $pdo, string $runId): void
    {
        $pdo->prepare('UPDATE sync_run SET lease_until = 0 WHERE id = 1 AND run_id = ?')->execute([$runId]);
    }

    public static function clear(PDO $pdo, ?string $runId = null): void
    {
        if ($runId === null) {
            $pdo->exec('DELETE FROM sync_run');
            return;
        }
        $pdo->prepare('DELETE FROM sync_run WHERE id = 1 AND run_id = ?')->execute([$runId]);
    }

    /**
     * Starts a sync from a journal that was just read, applies the remote
     * deletions and plans the downloads. The new run is leased to this request.
     */
    public function begin(Journal $journal, ?JsonObject $remote, int $startedAt): array
    {
        $runId = Installer::uuid();
        $scope = $this->store->scope();
        $now = $this->now();
        $this->state = [
            'version' => self::STATE_VERSION,
            'runId' => $runId,
            'scope' => $scope,
            'startedAt' => $startedAt,
            'syncedAt' => Importer::timestamp($now),
            'journal' => $journal->export(),
            'remote' => $remote === null ? null : Json::encode($remote),
            'phase' => 'download',
            'downloads' => [],
            'cursor' => 0,
            'failure' => null,
            'missing' => [],
            'removed' => [],
            'conflicted' => [],
            'synced' => [],
            'settled' => [],
            'counters' => ['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0],
            'index' => null,
            'indexed' => [],
            'uploads' => [],
            'fileCursor' => 0,
        ];
        Database::transaction($this->pdo, function () use ($runId, $scope, $startedAt, $now): void {
            $this->pdo->exec('DELETE FROM sync_run');
            $this->pdo->prepare('INSERT INTO sync_run (id, run_id, scope, started_at, lease_until, state_json) VALUES (1, ?, ?, ?, ?, ?)')
                ->execute([$runId, $scope, $startedAt, $now + self::LEASE_SECONDS, json_encode($this->state, JSON_THROW_ON_ERROR)]);
        });
        $this->plan();
        $this->save();
        return $this->progress();
    }

    /** Continues a run loaded with current(). The caller holds its lease. */
    public function resume(array $run): void
    {
        if (($run['state']['version'] ?? null) !== self::STATE_VERSION || $run['scope'] !== $this->store->scope()) {
            throw new SyncError('changed', 'Saved sync state does not match');
        }
        $this->state = $run['state'];
    }

    /**
     * Works for about $seconds, then saves. Returns the progress, or the
     * result once the remote library is published.
     *
     * @return array{state: string, phase?: string, current?: int, total?: int, result?: array}
     */
    public function step(float $seconds): array
    {
        $this->deadline = hrtime(true) / 1e9 + $seconds;
        if ($this->now() - (int) $this->state['startedAt'] >= Journal::MAX_TRANSACTION_SECONDS) {
            throw new SyncError('changed', 'Sync expired; retry');
        }
        do {
            $done = match ($this->state['phase']) {
                'download' => $this->downloadStep(),
                'index' => $this->indexStep(),
                'upload' => $this->uploadStep(),
                'publish' => $this->publish(),
                default => throw new SyncError('changed', 'Saved sync state is damaged'),
            };
            if ($done !== null) {
                return $done;
            }
        } while (!$this->outOfTime());
        $this->save();
        return $this->progress();
    }

    /** @return array{state: string, phase: string, current: int, total: int} */
    public function progress(): array
    {
        return match ($this->state['phase']) {
            'download' => ['state' => 'running', 'phase' => 'downloading', 'current' => $this->state['cursor'], 'total' => count($this->state['downloads'])],
            'index' => ['state' => 'running', 'phase' => 'checking', 'current' => $this->state['cursor'], 'total' => count($this->state['index'] ?? [])],
            'upload' => ['state' => 'running', 'phase' => 'uploading', 'current' => $this->state['cursor'], 'total' => count($this->state['uploads'])],
            default => ['state' => 'running', 'phase' => 'publishing', 'current' => 0, 'total' => 0],
        };
    }

    // ---------------------------------------------------------------- planning

    /** The checks syncSnapshot() makes before transferring anything. */
    private function plan(): void
    {
        $scope = $this->state['scope'];
        $remote = $this->remoteManifest();
        $remoteBooks = $this->remoteBooks();
        $tombstones = $remote === null ? [] : array_values(array_filter(Manifest::books($remote), static fn (JsonObject $b): bool => $b->get('deleted') === true));
        $base = $this->baseEntries();
        $local = [];
        foreach ($this->books->all() as $book) {
            $local[$book['book']['id']] = $book;
        }

        // Another device deleted these: the deletion wins even over edits made
        // here that never reached the remote library.
        foreach ($tombstones as $tombstone) {
            $id = (string) $tombstone->get('bookId');
            if (isset($local[$id])) {
                $this->log("Remote deletion removes local book $id");
                $this->deleteLocal($id);
                unset($local[$id]);
            }
        }

        $local = $this->settleTrash($local, $remoteBooks, $base);
        $deletions = SyncDeletions::plan((new SyncDeletions($this->pdo))->pending($scope), $local, $remoteBooks);
        $this->state['settled'] = $deletions['settled'];

        foreach ($remoteBooks as $id => $remoteBook) {
            $id = (string) $id;
            $localBook = $local[$id] ?? null;
            $hasFiles = $remoteBook->objects('files') !== [] && $remoteBook->get('stateBundleFile') !== null;
            if (isset($deletions['remoteToDelete'][$id])) {
                $this->state['removed'][] = $id;
            } elseif ($hasFiles && $localBook !== null && in_array($localBook['book']['syncStatus'], ['PENDING_UPLOAD', 'CONFLICT'], true)
                && !$this->matchesPublishedVersion($localBook, $remoteBook)
                && (!isset($base[$id]) || !Json::equals($base[$id]->get('metadataSnapshot'), $remoteBook->get('metadataSnapshot'))
                    || !Json::equals($base[$id]->get('coverHash'), $remoteBook->get('coverHash')))) {
                $this->addDownload($this->reconcileOfflineEdit($remoteBook, $localBook, $base[$id] ?? null), $localBook);
            } elseif ($hasFiles) {
                $this->planRemoteBookAction($remoteBook, $localBook);
            } elseif ($localBook === null) {
                $this->state['counters']['conflicted']++;
            } else {
                $this->state['missing'][] = $id;
            }
        }
    }

    /**
     * The Trash of format v5 (docs/trash.md): each book's state, decided from
     * its value at the last sync, here and in the index, before anything is
     * downloaded (a download keeps it). Then the books 30 days in the Trash are
     * deleted permanently, so their tombstones go out with this sync.
     *
     * @param array<string, array> $local
     * @param array<string, JsonObject> $remoteBooks
     * @param array<string, JsonObject> $base
     * @return array<string, array> the local books left
     */
    private function settleTrash(array $local, array $remoteBooks, array $base): array
    {
        foreach ($local as $id => $book) {
            $id = (string) $id;
            if (!isset($remoteBooks[$id])) {
                continue;
            }
            $current = $book['book']['trashedAt'];
            $decided = Trash::resolve(isset($base[$id]), Trash::of($base[$id] ?? null), $current, Trash::of($remoteBooks[$id]));
            if ($decided !== $current && $this->books->setTrashed($id, $decided, $current, true)) {
                $local[$id]['book']['trashedAt'] = $decided;
            }
        }
        $now = $this->now();
        $expired = [];
        foreach ($local as $id => $book) {
            if (Trash::expired($book['book']['trashedAt'], $now)) {
                $expired[] = (string) $id;
            }
        }
        foreach ($remoteBooks as $id => $remoteBook) {
            if (!isset($local[$id]) && Trash::expired(Trash::of($remoteBook), $now)) {
                $expired[] = (string) $id;
            }
        }
        if ($expired !== []) {
            // Recorded first, as a deletion made by hand: the deletion stays due if this sync stops.
            (new SyncDeletions($this->pdo))->record($this->state['scope'], $expired);
            foreach ($expired as $id) {
                if (isset($local[$id])) {
                    $this->log("Deleting book $id, 30 days in the Trash");
                    $this->deleteLocal($id);
                    unset($local[$id]);
                }
            }
        }
        return $local;
    }

    /** A commit can reach the remote library before its status update reaches this server. */
    private function matchesPublishedVersion(array $local, JsonObject $remote): bool
    {
        $book = $local['book'];
        return $remote->int('revision') === $book['revision'] && $remote->get('updatedAt') === $book['updatedAt']
            && $remote->get('updatedByDeviceId') === $book['updatedByDeviceId'] && $remote->get('originalHashSha256') === $book['originalHashSha256']
            && Json::equals($remote->get('metadataSnapshot'), StateBundle::metadataSnapshot($book, $local['metadata']))
            && $remote->get('coverHash') === $this->coverHash($book);
    }

    /** Edited here and there since the last sync: merge independent fields, or keep this server's version as a copy. */
    private function reconcileOfflineEdit(JsonObject $remote, array $local, ?JsonObject $base): JsonObject
    {
        $baseMetadata = $base?->get('metadataSnapshot');
        if ($baseMetadata instanceof JsonObject && $remote->get('metadataSnapshot') instanceof JsonObject) {
            $book = $local['book'];
            $localJson = $remote->with([
                'metadataSnapshot' => StateBundle::metadataSnapshot($book, $local['metadata']),
                'revision' => new JsonNumber((string) $book['revision']),
                'updatedAt' => $book['updatedAt'],
                'updatedByDeviceId' => $book['updatedByDeviceId'],
                'coverHash' => $this->coverHash($book),
                'mergeBase' => $baseMetadata,
            ]);
            $merged = Journal::mergeIndependentMetadata([$localJson, $remote->with(['mergeBase' => $baseMetadata])]);
            $merged = $merged === null ? null : Manifest::book($merged);
            if ($merged !== null) {
                return $merged;
            }
        }
        $this->preserveLocalConflict($local);
        $this->state['counters']['conflicted']++;
        return $remote;
    }

    /** Keeps this server's unsynced version as a separate, editable book before the remote one replaces it. */
    private function preserveLocalConflict(array $local): void
    {
        $book = $local['book'];
        $recoveryId = Journal::nameUuid($book['id'] . $book['updatedByDeviceId'] . $book['revision'] . $book['updatedAt']);
        Database::transaction($this->pdo, function () use ($local, $book, $recoveryId): void {
            if ($this->books->get($recoveryId) !== null) {
                return;
            }
            $copy = array_replace($book, [
                'id' => $recoveryId,
                'revision' => $book['revision'] + 1,
                'updatedAt' => Importer::timestamp($this->now()),
                'updatedByDeviceId' => $this->deviceId,
                'lastSyncedAt' => null,
                'syncStatus' => 'LOCAL_ONLY',
            ]);
            $metadata = array_replace($local['metadata'], ['title' => $local['metadata']['title'] . ' (recovered conflict)']);
            $this->books->insert($copy, $metadata, self::technical($local));
            $this->books->setTrashed($recoveryId, $book['trashedAt'] ?? null);
            $this->books->replaceChanges($recoveryId, [self::recoveredLine($recoveryId, null)]);
            $this->books->copyOriginals($book['id'], $recoveryId, [Installer::class, 'uuid']);
        });
        $this->log("Kept local version of {$book['id']} as $recoveryId");
    }

    private function planRemoteBookAction(JsonObject $remote, ?array $local): void
    {
        $id = (string) $remote->get('bookId');
        if ($local === null) {
            $this->addDownload($remote, null);
            return;
        }
        $book = $local['book'];
        $revision = (int) $remote->int('revision');
        if ($book['syncStatus'] === 'SYNCED') {
            // A synced version is already in the journal: apply its causal result.
            if ($revision !== $book['revision'] || $remote->get('updatedAt') !== $book['updatedAt'] || $remote->get('updatedByDeviceId') !== $book['updatedByDeviceId']) {
                $this->addDownload($remote, $local);
            }
            return;
        }
        if ($book['syncStatus'] === 'CONFLICT') {
            $this->state['counters']['conflicted']++;
        } elseif ($revision > $book['revision']) {
            if ($book['syncStatus'] === 'PENDING_UPLOAD' && $remote->get('updatedByDeviceId') !== $this->deviceId) {
                $this->state['conflicted'][] = $id;
                $this->state['counters']['conflicted']++;
            } else {
                $this->addDownload($remote, $local);
            }
        } elseif ($revision === $book['revision']) {
            if ($remote->get('updatedAt') !== $book['updatedAt'] && $remote->get('updatedByDeviceId') !== $book['updatedByDeviceId']) {
                $this->state['conflicted'][] = $id;
                $this->state['counters']['conflicted']++;
            } else {
                $this->state['synced'][] = $id;
            }
        }
    }

    private function addDownload(JsonObject $remote, ?array $local): void
    {
        $this->state['downloads'][] = [
            'book' => Json::encode($remote),
            'revision' => $local['book']['revision'] ?? null,
            'updatedAt' => $local['book']['updatedAt'] ?? null,
        ];
    }

    // ---------------------------------------------------------------- downloads

    private function downloadStep(): ?array
    {
        $downloads = $this->state['downloads'];
        if ($this->state['cursor'] < count($downloads)) {
            $action = $downloads[$this->state['cursor']];
            $remote = Manifest::book(Json::decodeObject($action['book']));
            if ($remote === null) {
                throw new SyncError('changed', 'Saved sync state is damaged');
            }
            try {
                $recovered = $this->withRetry(fn (): bool => $this->download($remote, $action['revision'], $action['updatedAt']));
                $this->state['counters']['downloaded']++;
                if ($recovered) {
                    $this->state['missing'][] = (string) $remote->get('bookId');
                }
            } catch (\Throwable $error) {
                // A transfer failure is not an editing conflict: keep the local
                // version and its merge base, and fail the sync once the others are done.
                $failure = self::syncError($error);
                $this->state['failure'] ??= ['reason' => $failure->reason, 'message' => $failure->getMessage()];
                $this->log('Skipping remote book ' . $remote->get('bookId') . ' after download failure: ' . $failure->getMessage());
            }
            $this->state['cursor']++;
            $this->save();
            return null;
        }
        if ($this->state['failure'] !== null) {
            throw new SyncError($this->state['failure']['reason'], $this->state['failure']['message']);
        }
        $this->state['phase'] = 'index';
        $this->state['cursor'] = 0;
        $this->state['index'] = array_map(static fn (array $b): string => $b['book']['id'], $this->books->all());
        $this->save();
        return null;
    }

    /** downloadRemoteBook(): returns true when the state bundle was missing and the book was read from its EPUB. */
    private function download(JsonObject $remote, ?int $expectedRevision, ?string $expectedUpdatedAt): bool
    {
        $id = (string) $remote->get('bookId');
        $syncedAt = $this->state['syncedAt'];
        $current = $this->books->get($id);
        if (($current['book']['revision'] ?? null) !== $expectedRevision || ($current['book']['updatedAt'] ?? null) !== $expectedUpdatedAt) {
            throw new SyncError('changed', 'Book changed during download; retry sync');
        }
        $created = [];
        $temp = new TempFiles(dirname($this->temp->directory()));
        try {
            $entries = null;
            $bundlePath = $remote->get('stateBundleFile');
            if (is_string($bundlePath)) {
                $file = $temp->create('.zip');
                if ($this->store->copyToLocal($bundlePath, $file)) {
                    self::verifyDownloaded($remote, $bundlePath, $file);
                    $entries = StateBundle::read($file);
                }
            }
            $original = $this->fetchEpub($remote, (string) $remote->get('originalFile'), $current['book']['originalFilePath'] ?? null, $temp, $created);
            if ($original === null) {
                throw new SyncError('failed', 'Missing remote file ' . $remote->get('originalFile') . " for $id");
            }
            $prepared = is_string($remote->get('preparedFile'))
                ? $this->fetchEpub($remote, $remote->get('preparedFile'), $current['book']['preparedFilePath'] ?? null, $temp, $created)
                : null;

            $fingerprint = $original['file'] === null ? ($current['book']['contentFingerprint'] ?? null) : null;
            if ($entries !== null) {
                $state = self::bundledState($entries);
                if ($original['file'] !== null) {
                    $fingerprint = self::fingerprint($original['file']);
                }
            } else {
                $this->log("Missing remote state bundle for $id; recovering metadata from EPUB");
                $file = $original['file'];
                if ($file === null) {
                    $file = $temp->create('.epub');
                    $this->blobs->readToFile($original['blob'], $this->key, $file);
                }
                $state = self::recoverFromEpub($file, $remote);
                $fingerprint = $state['fingerprint'];
            }

            $cover = $this->storeImage($state['cover'], $current['book']['coverImagePath'] ?? null, $created);
            $thumb = $this->storeImage($state['thumb'], $current['book']['coverThumbPath'] ?? null, $created);
            $autoMerged = $remote->get('autoMerged') === true;
            $conflictOrigin = $remote->get('conflictOriginId');
            $book = [
                'id' => $id,
                'originalFilePath' => $original['blob'],
                'preparedFilePath' => $prepared['blob'] ?? null,
                'coverImagePath' => $cover,
                'coverThumbPath' => $thumb,
                'originalHashSha256' => (string) $remote->get('originalHashSha256'),
                'fileSizeBytes' => $original['size'],
                'importedAt' => $current['book']['importedAt'] ?? $syncedAt,
                'updatedAt' => (string) $remote->get('updatedAt'),
                'lastPreparedAt' => $current['book']['lastPreparedAt'] ?? ($prepared === null ? null : (string) $remote->get('updatedAt')),
                'lastExportedAt' => $current['book']['lastExportedAt'] ?? null,
                // Merged metadata still needs its own commit; a failed upload must leave it pending.
                'lastSyncedAt' => $autoMerged ? ($current['book']['lastSyncedAt'] ?? null) : $syncedAt,
                'status' => $autoMerged ? 'OUTDATED_PREPARED' : $state['status'],
                'syncStatus' => $autoMerged ? 'PENDING_UPLOAD' : 'SYNCED',
                'revision' => (int) $remote->int('revision'),
                'updatedByDeviceId' => (string) $remote->get('updatedByDeviceId'),
                'technicalStatus' => $state['technical']['errors'] === [] ? null : implode('; ', $state['technical']['errors']),
                'contentFingerprint' => $fingerprint,
            ];
            $snapshot = $remote->object('metadataSnapshot');
            $metadata = $snapshot === null ? $state['metadata'] : StateBundle::metadataFromSnapshot($snapshot);
            if ($metadata === null) {
                throw new SyncError('failed', 'Invalid metadata snapshot');
            }
            if ($conflictOrigin !== null) {
                $metadata['title'] .= ' (recovered conflict)';
            }
            $changes = $entries === null || $autoMerged || $conflictOrigin !== null
                ? [self::recoveredLine($id, $book['lastSyncedAt'])]
                : self::lines($entries['changes.jsonl'] ?? '');

            $previous = Database::transaction($this->pdo, function () use ($id, $expectedRevision, $expectedUpdatedAt, $book, $metadata, $state, $changes, $remote): array {
                $now = $this->books->get($id);
                if (($now['book']['revision'] ?? null) !== $expectedRevision || ($now['book']['updatedAt'] ?? null) !== $expectedUpdatedAt) {
                    throw new SyncError('changed', 'Book changed during download; retry sync');
                }
                $this->books->store($book, $metadata, $state['technical']);
                if ($now === null) {
                    // A book new here arrives in the index's Trash state; one already here keeps the state decided in plan().
                    $this->books->setTrashed($id, Trash::of($remote));
                }
                $this->books->replaceChanges($id, $changes);
                return $now === null ? [] : [$now['book']['originalFilePath'], $now['book']['preparedFilePath'], $now['book']['coverImagePath'], $now['book']['coverThumbPath']];
            });
            $created = [];
            $this->blobs->deleteUnused($previous);
            return $entries === null;
        } finally {
            $this->blobs->deleteUnused($created);
            $temp->cleanUp();
        }
    }

    /**
     * An EPUB of a remote book: this server's own copy when the checksum
     * matches (an edit of the metadata never moves the EPUB again), otherwise
     * downloaded, verified and stored.
     *
     * @param list<string> $created
     * @return array{blob: string, size: int, file: ?string}|null
     */
    private function fetchEpub(JsonObject $remote, string $path, ?string $localBlob, TempFiles $temp, array &$created): ?array
    {
        $expected = Manifest::fileAt($remote, $path);
        $info = $localBlob === null ? null : $this->blobs->info($localBlob);
        if ($info !== null && $expected !== null && is_string($expected->get('sha256'))
            && $info['size'] === $expected->int('sizeBytes') && $info['sha256'] === $expected->get('sha256')) {
            return ['blob' => $localBlob, 'size' => $info['size'], 'file' => null];
        }
        $file = $temp->create('.epub');
        if (!$this->store->copyToLocal($path, $file)) {
            return null;
        }
        self::verifyDownloaded($remote, $path, $file);
        $stored = $this->blobs->putFile($file, $this->key->publicKey, $this->now());
        $created[] = $stored['id'];
        return ['blob' => $stored['id'], 'size' => $stored['size'], 'file' => $file];
    }

    /** @param list<string> $created */
    private function storeImage(?string $bytes, ?string $currentBlob, array &$created): ?string
    {
        if ($bytes === null) {
            return null;
        }
        $info = $currentBlob === null ? null : $this->blobs->info($currentBlob);
        if ($info !== null && $info['size'] === strlen($bytes) && hash_equals($info['sha256'], hash('sha256', $bytes))) {
            return $currentBlob;
        }
        $stored = $this->blobs->putString($bytes, $this->key->publicKey, $this->now());
        $created[] = $stored['id'];
        return $stored['id'];
    }

    /** applyManifestModifiedTime(): size and checksum must be what the index says. */
    private static function verifyDownloaded(JsonObject $remote, string $path, string $file): void
    {
        $expected = Manifest::fileAt($remote, $path);
        if ($expected === null) {
            return;
        }
        clearstatcache(true, $file);
        if ((int) filesize($file) !== $expected->int('sizeBytes')) {
            throw new SyncError('failed', 'Downloaded file size mismatch');
        }
        if (is_string($expected->get('sha256')) && hash_file('sha256', $file) !== $expected->get('sha256')) {
            throw new SyncError('failed', 'Downloaded file checksum mismatch');
        }
    }

    /** readBundledBookState() */
    private static function bundledState(array $entries): array
    {
        if (!isset($entries['metadata.json']) || !isset($entries['technical.json'])) {
            throw new SyncError('failed', 'Missing bundled metadata');
        }
        try {
            $snapshot = Manifest::metadataSnapshot(Json::decodeObject($entries['metadata.json']));
            $technical = StateBundle::technicalFromSnapshot(Json::decodeObject($entries['technical.json']));
        } catch (\JsonException) {
            $snapshot = $technical = null;
        }
        $metadata = $snapshot === null ? null : StateBundle::metadataFromSnapshot($snapshot);
        if ($metadata === null || $technical === null) {
            throw new SyncError('failed', 'Invalid state bundle');
        }
        return [
            'metadata' => $metadata,
            'technical' => $technical,
            'status' => in_array($metadata['status'], Books::STATUSES, true) ? $metadata['status'] : 'IMPORTED',
            'cover' => $entries['cover_original.jpg'] ?? null,
            'thumb' => $entries['cover_thumb.jpg'] ?? null,
        ];
    }

    /** recoverBookStateFromEpub(): metadata, technical info and cover read again from the EPUB. */
    private static function recoverFromEpub(string $file, JsonObject $remote): array
    {
        try {
            $archive = EpubArchive::open($file);
        } catch (EpubError) {
            throw new SyncError('failed', 'Cannot read remote EPUB');
        }
        try {
            $parsed = (new EpubParser())->parse($archive);
            $cover = Importer::cover($archive, $parsed['coverPath']);
            $technical = $parsed['technical'];
            $fingerprint = $parsed['isReadable']
                ? ContentFingerprint::calculate($archive, $technical['opfPath'], $parsed['coverPath'], $technical['navPath'], $technical['ncxPath'])
                : null;
        } finally {
            $archive->close();
        }
        $parsedMetadata = $parsed['metadata'];
        $title = $parsedMetadata['title'];
        if ($title === null || trim($title) === '') {
            $name = (string) $remote->get('originalFile');
            $name = substr($name, (int) strrpos('/' . $name, '/'));
            $dot = strrpos($name, '.epub');
            $title = $dot === false ? $name : substr($name, 0, $dot);
            $title = trim($title) === '' ? 'EPUB' : $title;
        }
        $authors = array_values(array_filter($parsedMetadata['authors'], static fn (string $a): bool => trim($a) !== ''));
        $identifiers = $parsedMetadata['identifiers'];
        if ($identifiers === [] && $parsedMetadata['identifier'] !== null) {
            $identifiers = ['package' => $parsedMetadata['identifier']];
        }
        return [
            'metadata' => [
                'title' => $title,
                'subtitle' => null,
                'authors' => $authors,
                'sortAuthor' => $authors[0] ?? null,
                'language' => $parsedMetadata['language'],
                'publisher' => $parsedMetadata['publisher'],
                'publishedDate' => $parsedMetadata['publishedDate'],
                'description' => $parsedMetadata['description'],
                'tags' => [],
                'isbn' => $parsedMetadata['isbn'],
                'identifiers' => $identifiers,
                'seriesName' => null,
                'seriesIndex' => null,
                'source' => 'EPUB',
            ],
            'technical' => $technical,
            'status' => $technical['errors'] !== [] ? 'ERROR' : ($cover === null ? 'NEEDS_REVIEW' : 'IMPORTED'),
            'cover' => $cover['cover'] ?? null,
            'thumb' => $cover['thumb'] ?? null,
            'fingerprint' => $fingerprint,
        ];
    }

    private static function fingerprint(string $file): ?string
    {
        try {
            $archive = EpubArchive::open($file);
        } catch (EpubError) {
            return null;
        }
        try {
            $parsed = (new EpubParser())->parse($archive);
            $technical = $parsed['technical'];
            return $parsed['isReadable']
                ? ContentFingerprint::calculate($archive, $technical['opfPath'], $parsed['coverPath'], $technical['navPath'], $technical['ncxPath'])
                : null;
        } finally {
            $archive->close();
        }
    }

    // ---------------------------------------------------------------- index

    /**
     * Works out each local book's entry in the new index (buildLocalManifestIndex):
     * the remote entry when this server holds exactly that version, else a
     * new entry in a new data folder, reusing EPUBs already uploaded.
     */
    private function indexStep(): ?array
    {
        $ids = $this->state['index'];
        if ($this->state['cursor'] < count($ids)) {
            $id = $ids[$this->state['cursor']];
            $local = $this->books->get($id);
            if ($local !== null) {
                $this->state['indexed'][$id] = $this->indexBook($local);
            }
            $this->state['cursor']++;
            return null;
        }
        $remoteBooks = $this->remoteBooks();
        $missing = array_flip($this->state['missing']);
        $conflicted = array_flip($this->state['conflicted']);
        $uploads = [];
        foreach ($this->state['indexed'] as $id => $entry) {
            if ($entry['syncStatus'] === 'CONFLICT' || isset($conflicted[$id])) {
                continue;
            }
            $remote = $remoteBooks[$id] ?? null;
            $expected = Json::decodeObject($entry['expected']);
            if (isset($missing[$id]) || $remote === null || Manifest::hasDifferentPaths($remote, $expected)
                || Manifest::hasDifferentSignatures($remote, $expected) || $entry['revision'] > (int) $remote->int('revision')
                || in_array($entry['syncStatus'], ['LOCAL_ONLY', 'PENDING_UPLOAD'], true)) {
                $uploads[] = (string) $id;
            }
        }
        $this->state['uploads'] = $uploads;
        $this->state['phase'] = 'upload';
        $this->state['cursor'] = 0;
        $this->state['fileCursor'] = 0;
        $this->save();
        return null;
    }

    private function indexBook(array $local): array
    {
        $book = $local['book'];
        $id = $book['id'];
        $remote = $this->remoteBooks()[$id] ?? null;
        $missing = in_array($id, $this->state['missing'], true);
        $folder = Journal::DATA_PREFIX . Installer::uuid();
        $layout = [
            'folderPath' => $folder,
            'metadataFile' => "$folder/metadata.json",
            'epubFile' => "$folder/original.epub",
            'preparedFile' => $this->blobExists($book['preparedFilePath']) ? "$folder/prepared.epub" : null,
            'coverFile' => $this->blobExists($book['coverImagePath']) ? "$folder/cover_original.jpg" : null,
            'stateBundleFile' => "$folder/" . StateBundle::FILE_NAME,
        ];
        if ($remote !== null && !$missing) {
            // reuseCommittedEpubs(): an EPUB already in the remote library is not uploaded again.
            $layout['epubFile'] = $this->committedPath($book['originalFilePath'], $remote, $remote->get('originalFile')) ?? $layout['epubFile'];
            $layout['preparedFile'] = $this->committedPath($book['preparedFilePath'], $remote, $remote->get('preparedFile')) ?? $layout['preparedFile'];
        }
        $bundle = null;
        if ($remote !== null && $remote->objects('files') !== [] && $remote->get('stateBundleFile') !== null && $book['syncStatus'] === 'SYNCED'
            && $remote->int('revision') === $book['revision'] && $remote->get('updatedAt') === $book['updatedAt']
            && $remote->get('updatedByDeviceId') === $book['updatedByDeviceId'] && $remote->get('originalHashSha256') === $book['originalHashSha256']
            && $remote->get('originalFile') === $layout['epubFile']) {
            // The same version: only the Trash state can differ, and it is this server's.
            $expected = Manifest::withFields($remote, ['trashedAt' => $book['trashedAt']]);
        } else {
            $bundle = $this->bundleInfo($local);
            $expected = $this->toManifestBook($local, $layout, $bundle);
        }
        return [
            'revision' => $book['revision'],
            'updatedAt' => $book['updatedAt'],
            'syncStatus' => $book['syncStatus'],
            'trashedAt' => $book['trashedAt'],
            'layout' => $layout,
            'bundle' => $bundle,
            'expected' => Json::encode($expected),
        ];
    }

    private function committedPath(?string $blob, JsonObject $remote, mixed $remotePath): ?string
    {
        if ($blob === null || !is_string($remotePath) || !str_starts_with($remotePath, Journal::DATA_PREFIX)) {
            return null;
        }
        $expected = Manifest::fileAt($remote, $remotePath);
        $info = $this->blobs->info($blob);
        return $expected !== null && $info !== null && is_string($expected->get('sha256'))
            && $info['size'] === $expected->int('sizeBytes') && $info['sha256'] === $expected->get('sha256') ? $remotePath : null;
    }

    /** toManifestBook() */
    private function toManifestBook(array $local, array $layout, array $bundle): JsonObject
    {
        $book = $local['book'];
        return Manifest::encodeBook([
            'bookId' => $book['id'],
            'revision' => $book['revision'],
            'updatedAt' => $book['updatedAt'],
            'updatedByDeviceId' => $book['updatedByDeviceId'],
            'originalHashSha256' => $book['originalHashSha256'],
            'metadataFile' => $layout['metadataFile'],
            'originalFile' => $layout['epubFile'],
            'preparedFile' => $layout['preparedFile'],
            'coverFile' => $layout['coverFile'],
            'deleted' => false,
            'metadataSnapshot' => StateBundle::metadataSnapshot($book, $local['metadata']),
            'coverHash' => $this->coverHash($book),
            'files' => array_map(static fn (array $f): JsonObject => $f['snapshot'], $this->syncFiles($local, $layout, $bundle)),
            'stateBundleFile' => $layout['stateBundleFile'],
            'trashedAt' => $book['trashedAt'],
        ]);
    }

    /**
     * localSyncFiles(): the EPUB, the prepared EPUB and the state bundle,
     * with what the index records about each.
     *
     * @return list<array{kind: string, blob: ?string, snapshot: JsonObject}>
     */
    private function syncFiles(array $local, array $layout, array $bundle): array
    {
        $book = $local['book'];
        $files = [['kind' => 'epub', 'blob' => $book['originalFilePath'], 'path' => $layout['epubFile']]];
        if ($layout['preparedFile'] !== null) {
            if ($book['preparedFilePath'] === null) {
                throw new SyncError('changed', 'Missing required local file');
            }
            $files[] = ['kind' => 'prepared', 'blob' => $book['preparedFilePath'], 'path' => $layout['preparedFile']];
        }
        $result = [];
        foreach ($files as $file) {
            $info = $this->blobs->info($file['blob']);
            if ($info === null) {
                throw new SyncError('changed', 'Missing required local file');
            }
            $result[] = [
                'kind' => $file['kind'],
                'blob' => $file['blob'],
                'snapshot' => Manifest::encodeFile($file['path'], RemotePath::name($file['path']), self::EPUB_MIME, $info['size'], $info['createdAt'] * 1000, $info['sha256']),
            ];
        }
        $result[] = [
            'kind' => 'bundle',
            'blob' => null,
            'snapshot' => Manifest::encodeFile($layout['stateBundleFile'], StateBundle::FILE_NAME, StateBundle::MIME_TYPE, $bundle['size'], $bundle['modified'], $bundle['sha256']),
        ];
        return $result;
    }

    /** @return array{size: int, sha256: string, modified: int} */
    private function bundleInfo(array $local): array
    {
        $bytes = $this->buildBundle($local);
        return ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'modified' => self::millis($local['book']['updatedAt'])];
    }

    /** buildStateBundle(): metadata.json, technical.json, changes.jsonl and the covers, always the same bytes for the same state. */
    private function buildBundle(array $local): string
    {
        $book = $local['book'];
        $entries = [
            'metadata.json' => Json::pretty(StateBundle::metadataSnapshot($book, $local['metadata'])),
            'technical.json' => Json::pretty(StateBundle::technicalSnapshot($book['id'], self::technical($local))),
        ];
        $changes = $this->books->changes($book['id']);
        if ($changes !== []) {
            $entries['changes.jsonl'] = implode("\n", $changes) . "\n";
        }
        try {
            if ($book['coverImagePath'] !== null && $this->blobExists($book['coverImagePath'])) {
                $entries['cover_original.jpg'] = $this->blobs->readString($book['coverImagePath'], $this->key, EpubArchive::ENTRY_BYTES);
            }
            if ($book['coverThumbPath'] !== null && $this->blobExists($book['coverThumbPath'])) {
                $entries['cover_thumb.jpg'] = $this->blobs->readString($book['coverThumbPath'], $this->key, EpubArchive::ENTRY_BYTES);
            }
        } catch (BlobError) {
            throw new SyncError('changed', 'A book changed during sync; retry');
        }
        return StateBundle::build($entries, intdiv(self::millis($book['updatedAt']), 1000));
    }

    // ---------------------------------------------------------------- uploads

    /** uploadBook(): each file whose path, size or checksum differs from the remote one, verified after upload. */
    private function uploadStep(): ?array
    {
        $uploads = $this->state['uploads'];
        if ($this->state['cursor'] >= count($uploads)) {
            $this->state['phase'] = 'publish';
            $this->save();
            return null;
        }
        $id = $uploads[$this->state['cursor']];
        $entry = $this->state['indexed'][$id];
        $local = $this->books->get($id);
        if ($local === null || $local['book']['revision'] !== $entry['revision'] || $local['book']['updatedAt'] !== $entry['updatedAt']) {
            throw new SyncError('changed', 'A book changed during sync; retry');
        }
        $layout = $entry['layout'];
        $bundle = $entry['bundle'] ?? $this->bundleInfo($local);
        $files = $this->syncFiles($local, $layout, $bundle);
        $previous = in_array($id, $this->state['missing'], true) ? null : ($this->remoteBooks()[$id] ?? null);
        if ($this->state['fileCursor'] === 0) {
            $this->store->ensureDirectory($layout['folderPath']);
        }
        if ($this->state['fileCursor'] < count($files)) {
            $file = $files[$this->state['fileCursor']];
            $path = (string) $file['snapshot']->get('path');
            if (!Manifest::sameSignature($file['snapshot'], $previous === null ? null : Manifest::fileAt($previous, $path))) {
                $this->withRetry(fn () => $this->uploadFile($local, $file));
            }
            $this->state['fileCursor']++;
            $this->save();
            return null;
        }
        $this->state['counters']['uploaded']++;
        $this->state['synced'][] = $id;
        $this->state['cursor']++;
        $this->state['fileCursor'] = 0;
        $this->save();
        return null;
    }

    private function uploadFile(array $local, array $file): void
    {
        $snapshot = $file['snapshot'];
        $path = (string) $snapshot->get('path');
        $size = (int) $snapshot->int('sizeBytes');
        $sha256 = (string) $snapshot->get('sha256');
        $temp = new TempFiles(dirname($this->temp->directory()));
        try {
            $source = $temp->create('.upload');
            if ($file['kind'] === 'bundle') {
                $bytes = $this->buildBundle($local);
                if (strlen($bytes) !== $size || hash('sha256', $bytes) !== $sha256) {
                    throw new SyncError('changed', 'A book changed during sync; retry');
                }
                file_put_contents($source, $bytes);
            } else {
                try {
                    $this->blobs->readToFile((string) $file['blob'], $this->key, $source);
                } catch (BlobError) {
                    throw new SyncError('changed', 'A book changed during sync; retry');
                }
            }
            $this->store->replaceFile($path, $source, (string) $snapshot->get('mimeType'));
            if (!$this->store->verifiesUpload($path, $size, $sha256)) {
                $check = $temp->create('.verify');
                if (!$this->store->copyToLocal($path, $check) || (int) filesize($check) !== $size || hash_file('sha256', $check) !== $sha256) {
                    throw new SyncError('unavailable', 'Remote upload verification failed');
                }
            }
        } finally {
            $temp->cleanUp();
        }
    }

    // ---------------------------------------------------------------- publish

    /** Publishes the new index, then marks what it holds as synced. */
    private function publish(): array
    {
        $remote = $this->remoteManifest();
        $remoteBooks = $this->remoteBooks();
        $indexed = $this->state['indexed'];
        $conflicted = array_flip($this->state['conflicted']);
        $uploads = array_flip($this->state['uploads']);
        $removed = array_flip($this->state['removed']);
        $settled = array_flip($this->state['settled']);
        $synced = $this->state['synced'];
        foreach ($indexed as $id => $entry) {
            if ($entry['syncStatus'] !== 'CONFLICT' && !isset($conflicted[$id]) && !isset($uploads[$id]) && $entry['syncStatus'] !== 'SYNCED') {
                $synced[] = (string) $id;
            }
        }

        $readingIds = [];
        foreach (array_merge(array_keys($indexed), array_keys($remoteBooks)) as $id) {
            if (!isset($removed[$id]) && !isset($settled[$id])) {
                $readingIds[(string) $id] = true;
            }
        }
        // Positions and bookmarks: what the reader saved here, merged with the index's.
        $remoteReading = $remote === null ? new ReadingState() : ReadingState::read($remote);
        $localReading = $this->reading();
        $reading = $localReading->state()->merge($remoteReading->forBooks($readingIds))->forBooks($readingIds);
        $readingChanged = !$reading->equals($remoteReading);

        // AI cover prompts chosen on any device (syncAiCoverPrompts in the app): the index gets new ones from here.
        $coverPrompts = new CoverPrompts(new Settings($this->pdo));
        $remotePrompts = Manifest::aiCoverPrompts($remote?->list('aiCoverPrompts') ?? []);
        $prompts = Manifest::aiCoverPrompts([...$coverPrompts->all(), ...$remotePrompts]);
        $promptsChanged = Json::encode($prompts) !== Json::encode($remotePrompts);

        $autoMerged = false;
        foreach ($remoteBooks as $book) {
            $autoMerged = $autoMerged || $book->get('autoMerged') === true;
        }
        // An index written by an older version is published again as this one (docs/trash.md).
        $rewrite = $remote === null || $remote->int('schemaVersion') !== Manifest::SCHEMA
            || $this->state['missing'] !== [] || $removed !== [] || $autoMerged;
        foreach ($indexed as $id => $entry) {
            if ($entry['syncStatus'] !== 'CONFLICT' && !isset($conflicted[$id]) && isset($remoteBooks[$id]) && $remoteBooks[$id]->objects('files') === []) {
                $rewrite = true;
            }
            // Moved to the Trash or restored here: only the index entry changes.
            if (isset($remoteBooks[$id]) && Trash::of($remoteBooks[$id]) !== ($entry['trashedAt'] ?? null)) {
                $rewrite = true;
            }
        }

        if ($this->state['counters']['uploaded'] > 0 || $rewrite || $readingChanged || $promptsChanged) {
            $books = [];
            foreach ($remoteBooks as $id => $book) {
                $books[(string) $id] = isset($removed[$id]) ? Manifest::withFields($book, ['deleted' => true]) : $book;
            }
            foreach ($remote === null ? [] : Manifest::books($remote) as $book) {
                if ($book->get('deleted') === true) {
                    $books[(string) $book->get('bookId')] = $book;
                }
            }
            foreach ($indexed as $id => $entry) {
                if ($entry['syncStatus'] === 'CONFLICT' || isset($conflicted[$id])) {
                    if (isset($remoteBooks[$id])) {
                        $books[(string) $id] = Manifest::withFields($remoteBooks[$id], ['trashedAt' => $entry['trashedAt'] ?? null]);
                    }
                    continue;
                }
                $books[(string) $id] = Json::decodeObject($entry['expected']);
            }
            $books = array_map(static fn (JsonObject $b): JsonObject => Manifest::withFields($b, ['autoMerged' => false]), array_values($books));
            $manifest = Manifest::encode(
                $this->libraryId($remote),
                $this->state['syncedAt'],
                $this->deviceId,
                $prompts,
                $reading,
                $books,
            );
            $journal = Journal::restore($this->store, (int) $this->state['startedAt'], $this->state['journal'], $this->log);
            $commitId = $journal->publish($manifest, $this->now());
            $this->log("Published commit $commitId");
        } elseif ($remote !== null) {
            $this->libraryId($remote);
        }

        $coverPrompts->replaceAll($prompts);
        $localReading->merge($reading);
        $live = [];
        foreach ($this->books->all() as $book) {
            $live[(string) $book['book']['id']] = true;
        }
        $localReading->retain($live);

        $scope = $this->state['scope'];
        Database::transaction($this->pdo, function () use ($conflicted, $synced, $indexed, $scope): void {
            foreach (array_keys($conflicted) as $id) {
                $this->books->markConflict((string) $id);
            }
            foreach (array_unique($synced) as $id) {
                if (!isset($conflicted[$id])) {
                    $entry = $indexed[$id] ?? null;
                    $this->books->markSynced($id, $this->state['syncedAt'], $entry['revision'] ?? null, $entry['updatedAt'] ?? null);
                }
            }
            (new SyncDeletions($this->pdo))->clear($scope, $this->state['settled']);
            $previous = $this->baseEntries();
            $this->pdo->prepare('DELETE FROM sync_base WHERE scope = ?')->execute([$scope]);
            $insert = $this->pdo->prepare('INSERT INTO sync_base (scope, book_id, entry_json) VALUES (?, ?, ?)');
            foreach ($indexed as $id => $entry) {
                if (isset($conflicted[$id])) {
                    if (isset($previous[$id])) {
                        $insert->execute([$scope, $id, Json::encode($previous[$id])]);
                    }
                    continue;
                }
                $insert->execute([$scope, $id, $entry['expected']]);
            }
            self::clear($this->pdo, $this->state['runId']);
        });

        // Old versions are kept for 30 days; collecting them may wait for the next sync.
        try {
            $journal ??= Journal::restore($this->store, (int) $this->state['startedAt'], $this->state['journal'], $this->log);
            $journal->collectGarbage();
        } catch (\Throwable $error) {
            $this->log('Deferred recovery history cleanup: ' . $error->getMessage());
        }

        return ['state' => 'done', 'result' => [
            'uploaded' => $this->state['counters']['uploaded'],
            'downloaded' => $this->state['counters']['downloaded'],
            'conflicted' => $this->state['counters']['conflicted'],
        ]];
    }

    private function libraryId(?JsonObject $remote): string
    {
        if ($remote !== null && is_string($remote->get('libraryId'))) {
            $this->settings->set('sync.libraryId', $remote->get('libraryId'));
            return $remote->get('libraryId');
        }
        $existing = $this->settings->get('sync.libraryId');
        if ($existing !== null) {
            return $existing;
        }
        $created = Installer::uuid();
        $this->settings->set('sync.libraryId', $created);
        return $created;
    }

    // ---------------------------------------------------------------- helpers

    private function remoteManifest(): ?JsonObject
    {
        if ($this->remoteManifest === null && $this->state['remote'] !== null) {
            $this->remoteManifest = Json::decodeObject($this->state['remote']);
        }
        return $this->remoteManifest;
    }

    /** @return array<string, JsonObject> live remote books by id, in index order */
    private function remoteBooks(): array
    {
        if ($this->remoteBooks === null) {
            $this->remoteBooks = [];
            $remote = $this->remoteManifest();
            foreach ($remote === null ? [] : Manifest::books($remote) as $book) {
                if ($book->get('deleted') !== true) {
                    $this->remoteBooks[(string) $book->get('bookId')] = $book;
                }
            }
        }
        return $this->remoteBooks;
    }

    /** @return array<string, JsonObject> */
    private function baseEntries(): array
    {
        $statement = $this->pdo->prepare('SELECT book_id, entry_json FROM sync_base WHERE scope = ?');
        $statement->execute([$this->state['scope']]);
        $entries = [];
        foreach ($statement->fetchAll() as $row) {
            try {
                $entry = Manifest::book(Json::decodeObject((string) $row['entry_json']));
            } catch (\JsonException) {
                $entry = null;
            }
            if ($entry !== null) {
                $entries[(string) $row['book_id']] = $entry;
            }
        }
        return $entries;
    }

    private function deleteLocal(string $id): void
    {
        $blobs = Database::transaction($this->pdo, fn (): array => $this->books->delete($id));
        $this->blobs->deleteUnused($blobs);
    }

    private function coverHash(array $book): ?string
    {
        return $book['coverImagePath'] === null ? null : ($this->blobs->info($book['coverImagePath'])['sha256'] ?? null);
    }

    private function blobExists(?string $id): bool
    {
        return $id !== null && $this->blobs->info($id) !== null;
    }

    private static function technical(array $local): array
    {
        return $local['technical'] ?? [
            'epubVersion' => null, 'opfPath' => '', 'navPath' => null, 'ncxPath' => null, 'coverHref' => null, 'packageIdentifier' => null,
            'hasNav' => false, 'hasNcx' => false, 'manifestItemCount' => 0, 'spineItemCount' => 0, 'warnings' => [], 'errors' => [],
        ];
    }

    /** writeRecoveredPortableSnapshots(): the app writes this line with a plain string template. */
    private static function recoveredLine(string $bookId, ?string $at): string
    {
        return '{"type":"recovered-from-remote-epub","at":"' . ($at ?? 'null') . '","bookId":"' . $bookId . '"}';
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        return $lines;
    }

    private static function millis(string $timestamp): int
    {
        try {
            return (int) floor((float) (new \DateTimeImmutable($timestamp))->format('U.u') * 1000);
        } catch (\Exception) {
            return 0;
        }
    }

    /** retryRemoteBookOperation(): transfer errors are tried again after a pause. */
    private function withRetry(callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $work();
            } catch (\Throwable $error) {
                $error = self::syncError($error);
                if ($error->reason !== 'unavailable' || $attempt >= self::TRANSFER_ATTEMPTS || $this->outOfTime()) {
                    throw $error;
                }
                $this->log("Retrying after: {$error->getMessage()}");
                sleep(self::RETRY_PAUSES[$attempt - 1] ?? 3);
            }
        }
    }

    /** What the person is told: Drive errors by kind, a vanished book file as a change during sync. */
    public static function syncError(\Throwable $error): SyncError
    {
        return match (true) {
            $error instanceof SyncError => $error,
            $error instanceof DriveError => $error->toSyncError(),
            $error instanceof BlobError => new SyncError('changed', 'A book changed during sync; retry', $error),
            default => new SyncError('failed', $error->getMessage(), $error),
        };
    }

    private function outOfTime(): bool
    {
        return hrtime(true) / 1e9 >= $this->deadline;
    }

    private function save(): void
    {
        $statement = $this->pdo->prepare('UPDATE sync_run SET state_json = ?, lease_until = ? WHERE id = 1 AND run_id = ?');
        $statement->execute([json_encode($this->state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $this->now() + self::LEASE_SECONDS, $this->state['runId']]);
        if ($statement->rowCount() !== 1) {
            throw new SyncError('changed', 'Another sync replaced this one');
        }
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function reading(): Reading
    {
        return new Reading($this->pdo, $this->deviceId, fn (): int => $this->now() * 1000);
    }

    private function log(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Sync;

use Foliore\Library\Books;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Settings;
use Foliore\Storage\TempFiles;
use PDO;

/**
 * Sync with the signed-in Google Drive, like GoogleDriveSyncService.kt: before
 * the engine runs, a Drive library that was emptied or deleted elsewhere pauses
 * the sync instead of being silently replaced, until the person chooses to
 * recreate it from this library. Records each sync's outcome for the settings
 * page.
 */
final class SyncService
{
    public const RESULT = 'sync.lastResult';
    private const KNOWN_NON_EMPTY = 'sync.knownNonEmpty';

    /**
     * @param \Closure(string): DriveClient $drive a Drive client for an access token
     * @param \Closure(): int $clock
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly Settings $settings,
        private readonly BlobStore $blobs,
        private readonly Books $books,
        private readonly TempFiles $temp,
        private readonly GoogleAuth $auth,
        private readonly LibraryKey $key,
        private readonly string $deviceId,
        private readonly \Closure $drive,
        private readonly \Closure $clock,
    ) {
    }

    public function status(): array
    {
        $run = SyncEngine::current($this->pdo);
        $pending = 0;
        foreach ($this->books->all() as $book) {
            if ($book['book']['syncStatus'] !== 'SYNCED') {
                $pending++;
            }
        }
        $last = json_decode((string) $this->settings->get(self::RESULT, 'null'), true);
        return [
            'available' => $this->auth->available(),
            'connected' => $this->auth->connected(),
            'account' => $this->auth->account(),
            'running' => $run === null || $this->expired($run) ? null : self::runProgress($run),
            'last' => is_array($last) ? $last : null,
            'unsynced' => $pending,
        ];
    }

    /**
     * Starts a sync, or picks up the one in progress, and works on it for up
     * to $seconds.
     */
    public function start(bool $recreate, float $seconds): array
    {
        $now = $this->now();
        $run = SyncEngine::current($this->pdo);
        if ($run !== null && !$this->expired($run) && $run['scope'] === $this->scope()) {
            return $this->step($seconds);
        }
        if ($run !== null) {
            SyncEngine::clear($this->pdo, $run['runId']);
        }
        try {
            $store = $this->store();
            $journal = new Journal($store, $now, $this->log(...));
            $remote = $journal->read();
            $guard = $this->guard($remote, $recreate);
            if ($guard !== null) {
                return $guard;
            }
            $engine = $this->engine($store);
            $progress = $engine->begin($journal, $remote, $now);
            $runId = SyncEngine::current($this->pdo)['runId'] ?? '';
            try {
                $progress = $engine->step($seconds);
            } finally {
                SyncEngine::release($this->pdo, $runId);
            }
            return $progress['state'] === 'done' ? $this->finished($progress['result']) : $progress;
        } catch (\Throwable $error) {
            SyncEngine::clear($this->pdo);
            return $this->failed($error);
        }
    }

    /** Continues the sync in progress. */
    public function step(float $seconds): array
    {
        $run = SyncEngine::current($this->pdo);
        if ($run === null) {
            return ['state' => 'idle'];
        }
        if ($this->expired($run) || $run['scope'] !== $this->scope()) {
            SyncEngine::clear($this->pdo, $run['runId']);
            return ['state' => 'idle'];
        }
        if (!SyncEngine::claim($this->pdo, $run['runId'], $this->now())) {
            return ['state' => 'busy'] + self::runProgress($run);
        }
        try {
            $engine = $this->engine($this->store());
            $engine->resume($run);
            $progress = $engine->step($seconds);
            SyncEngine::release($this->pdo, $run['runId']);
            return $progress['state'] === 'done' ? $this->finished($progress['result']) : $progress;
        } catch (\Throwable $error) {
            SyncEngine::clear($this->pdo, $run['runId']);
            return $this->failed($error);
        }
    }

    /** "drive:<account>", the name deletions and merge bases are kept under. */
    public function scope(): string
    {
        return 'drive:' . (string) $this->auth->account();
    }

    /**
     * The removal guard: an empty Drive library with books here, after the
     * Drive library was deleted or this server had synced before, waits for
     * the person's OK before being written again.
     */
    private function guard(?JsonObject $remote, bool $recreate): ?array
    {
        $live = 0;
        foreach ($remote === null ? [] : $remote->objects('books') as $book) {
            if (!$book->isTrue('deleted')) {
                $live++;
            }
        }
        if ($live > 0) {
            return null;
        }
        $drive = ($this->drive)($this->auth->accessToken($this->key));
        $all = $drive->listAll();
        $root = $drive->listChildren(DriveClient::APP_DATA_ROOT);
        $markerIds = [];
        foreach ($root as $child) {
            // Reading and settings files (docs/reading-channel.md, docs/settings-sync.md) never make a library on their own.
            if (($child['name'] === Journal::DELETION_MARKER || ReadingChannel::isReadingFile($child['name']) || SettingsChannel::isSettingsFile($child['name']))
                && $child['mimeType'] !== DriveClient::FOLDER_MIME_TYPE) {
                $markerIds[$child['id']] = true;
            }
        }
        $items = array_values(array_filter($all, static fn (array $f): bool => !isset($markerIds[$f['id']])));
        $files = array_values(array_filter($items, static fn (array $f): bool => $f['mimeType'] !== DriveClient::FOLDER_MIME_TYPE));
        $rootItems = count(array_filter($root, static fn (array $f): bool => !isset($markerIds[$f['id']])));
        $bytes = array_sum(array_map(static fn (array $f): int => (int) ($f['size'] ?? 0), $files));
        $markerPresent = $remote === null && array_filter($root, static fn (array $f): bool => $f['name'] === Journal::DELETION_MARKER
            && $f['mimeType'] !== DriveClient::FOLDER_MIME_TYPE) !== [];
        $hasBackup = !$markerPresent && $remote !== null;
        $orphaned = !$hasBackup && ($items !== [] || $files !== [] || $rootItems > 0);
        $localBooks = $this->books->all();
        $hasLocal = $localBooks !== [];
        $evidence = $this->settings->get(self::KNOWN_NON_EMPTY) === '1';
        foreach ($localBooks as $book) {
            $evidence = $evidence || $book['book']['lastSyncedAt'] !== null;
        }
        $pause = $hasLocal && ($markerPresent || $orphaned || $evidence);
        if (!$pause && !$hasLocal) {
            if ($hasBackup) {
                $this->settings->delete(self::KNOWN_NON_EMPTY);
            }
        }
        if ($pause && !$recreate) {
            $this->record(['outcome' => 'remote_removed', 'files' => count($files), 'bytes' => $bytes]);
            return ['state' => 'remote_removed', 'files' => count($files), 'bytes' => $bytes];
        }
        // Recreating the index must never erase recoverable remote files.
        if (!$hasLocal && !$hasBackup) {
            return $this->finished(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0]);
        }
        return null;
    }

    private function finished(array $result): array
    {
        if ($this->books->count() > 0) {
            $this->settings->set(self::KNOWN_NON_EMPTY, '1');
        }
        $this->record(['outcome' => 'synced'] + $result);
        return ['state' => 'done', 'result' => $result];
    }

    private function failed(\Throwable $error): array
    {
        $error = SyncEngine::syncError($error);
        if ($error->reason === 'failed' || $error->reason === 'changed') {
            error_log('[Foliore] sync: ' . ($error->getPrevious() ?? $error));
        }
        $this->record(['outcome' => 'error', 'reason' => $error->reason]);
        return ['state' => 'error', 'reason' => $error->reason];
    }

    private function record(array $result): void
    {
        $this->settings->set(self::RESULT, json_encode(['at' => $this->now()] + $result, JSON_THROW_ON_ERROR));
    }

    private function store(): DriveStore
    {
        $this->settings->set(SyncDeletions::SCOPE_SETTING, $this->scope());
        return new DriveStore(($this->drive)($this->auth->accessToken($this->key)), $this->scope(), new RecordCache($this->pdo));
    }

    private function engine(RemoteStore $store): SyncEngine
    {
        return new SyncEngine($this->pdo, $this->blobs, $this->books, $this->settings, $this->temp, $store, $this->key, $this->deviceId,
            $this->clock, $this->log(...));
    }

    private function expired(array $run): bool
    {
        return $this->now() - $run['startedAt'] >= Journal::MAX_TRANSACTION_SECONDS;
    }

    private static function runProgress(array $run): array
    {
        $state = $run['state'];
        return match ($state['phase'] ?? '') {
            'download' => ['state' => 'running', 'phase' => 'downloading', 'current' => (int) $state['cursor'], 'total' => count($state['downloads'])],
            'index' => ['state' => 'running', 'phase' => 'checking', 'current' => (int) $state['cursor'], 'total' => count($state['index'] ?? [])],
            'upload' => ['state' => 'running', 'phase' => 'uploading', 'current' => (int) $state['cursor'], 'total' => count($state['uploads'])],
            default => ['state' => 'running', 'phase' => 'publishing', 'current' => 0, 'total' => 0],
        };
    }

    private function log(string $message): void
    {
        // Sync details are for debugging; nothing personal beyond book ids.
        if (getenv('FOLIORE_SYNC_LOG') === '1') {
            error_log('[Foliore] sync: ' . $message);
        }
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}

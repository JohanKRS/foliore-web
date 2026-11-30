<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Library\Importer;
use Foliore\Library\Reading;
use Foliore\Security\LibraryKey;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use Foliore\Storage\TempFiles;
use Foliore\Sync\FolderStore;
use Foliore\Sync\Journal;
use Foliore\Sync\RemoteStore;
use Foliore\Sync\SyncDeletions;
use Foliore\Sync\SyncEngine;
use PDO;

/** One Foliore Web install syncing with a folder that other installs share. */
final class SyncDevice
{
    public readonly PDO $pdo;
    public readonly BlobStore $blobs;
    public readonly Books $books;
    public readonly Settings $settings;
    public readonly LibraryKey $key;
    public int $now = 1_800_000_000;
    /** @var list<string> */
    public array $log = [];

    /** @param (\Closure(SyncDevice): RemoteStore)|null $storeFactory defaults to a FolderStore on $remoteDir */
    public function __construct(
        public readonly string $dataDir,
        public readonly string $remoteDir,
        public readonly string $deviceId,
        private readonly ?\Closure $storeFactory = null,
        string $scope = 'folder:test',
    ) {
        $this->pdo = Database::open($dataDir . '/foliore.sqlite');
        (new Migrator($this->pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $this->blobs = new BlobStore($this->pdo, $dataDir);
        $this->books = new Books($this->pdo);
        $this->settings = new Settings($this->pdo);
        $this->key = LibraryKey::generate();
        $this->settings->set(SyncDeletions::SCOPE_SETTING, $scope);
    }

    public function store(): RemoteStore
    {
        if ($this->storeFactory !== null) {
            return ($this->storeFactory)($this);
        }
        $store = new FolderStore($this->remoteDir);
        $store->clock = $this->now * 1000;
        return $store;
    }

    public function import(string $path): string
    {
        $result = (new Importer($this->pdo, $this->blobs, $this->books, $this->deviceId, $this->now))->import($path, basename($path), $this->key->publicKey);
        if ($result['status'] !== 'imported') {
            throw new \RuntimeException('Import failed: ' . json_encode($result));
        }
        return $result['bookId'];
    }

    public function editor(): Editor
    {
        return new Editor($this->pdo, $this->blobs, $this->books, new TempFiles($this->dataDir), $this->deviceId, $this->now);
    }

    public function edit(string $bookId, array $changes): void
    {
        $this->now += 10;
        $metadata = $this->books->get($bookId)['metadata'];
        $this->editor()->updateMetadata($bookId, array_replace($metadata, $changes));
    }

    /** Runs a whole sync; $budget seconds per step (0 makes every unit of work its own step). @return array{uploaded: int, downloaded: int, conflicted: int} */
    public function sync(float $budget = 30.0): array
    {
        $this->now += 60;
        $store = $this->store();
        $journal = new Journal($store, $this->now);
        $remote = $journal->read();
        $engine = $this->engine($store);
        $progress = $engine->begin($journal, $remote, $this->now);
        for ($steps = 0; $progress['state'] !== 'done'; $steps++) {
            if ($steps > 1000) {
                throw new \RuntimeException('Sync does not finish');
            }
            // A new request each time, as in the browser.
            $run = SyncEngine::current($this->pdo);
            $engine = $this->engine($store = $this->store());
            $engine->resume($run);
            $progress = $engine->step($budget);
        }
        return $progress['result'];
    }

    private function engine(RemoteStore $store): SyncEngine
    {
        return new SyncEngine($this->pdo, $this->blobs, $this->books, $this->settings, new TempFiles($this->dataDir), $store, $this->key,
            $this->deviceId, fn (): int => $this->now, function (string $message): void {
                $this->log[] = $message;
            });
    }

    public function trash(string $bookId): void
    {
        $this->now += 10;
        if ($this->editor()->trash([$bookId]) !== 1) {
            throw new \RuntimeException("$bookId was not moved to the Trash");
        }
    }

    public function restore(string $bookId): void
    {
        $this->now += 10;
        if ($this->editor()->restore([$bookId]) !== 1) {
            throw new \RuntimeException("$bookId was not restored");
        }
    }

    public function trashedAt(string $bookId): ?string
    {
        return $this->books->get($bookId)['book']['trashedAt'] ?? null;
    }

    public function reading(): Reading
    {
        return new Reading($this->pdo, $this->deviceId, fn (): int => $this->now * 1000);
    }

    public function title(string $bookId): ?string
    {
        return $this->books->get($bookId)['metadata']['title'] ?? null;
    }

    /** @return list<string> */
    public function titles(): array
    {
        $titles = array_map(static fn (array $b): string => $b['metadata']['title'], $this->books->all());
        sort($titles);
        return $titles;
    }
}

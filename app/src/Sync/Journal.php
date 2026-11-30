<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * The synced library's index, line by line the app's RemoteManifestJournal.kt:
 * immutable commits that each name the commits their writer had seen, so
 * devices never overwrite one another's index. Reading merges every commit of
 * the current deletion epoch; publishing adds one record plus a marker holding
 * its SHA-256. Both implementations must merge the same records into the same
 * library, which is why this mirrors the Kotlin code closely, down to how JSON
 * is compared and sorted.
 */
final class Journal
{
    public const COMMIT_PREFIX = 'foliore-v4-commit-';
    public const RECORD_PREFIX = 'foliore-v4-record-';
    public const DATA_PREFIX = 'foliore-v4-data-';
    public const DELETION_MARKER = 'library.deleted.json';
    public const RETENTION_MILLIS = 30 * 24 * 60 * 60 * 1000;
    public const MAX_TRANSACTION_SECONDS = 3600;
    /**
     * The record format this client writes. 2 came with the Trash (index
     * version 5, docs/trash.md): v4 clients stop at it instead of dropping
     * trashedAt from the books they publish again.
     */
    public const SCHEMA = 2;

    /** @var list<Commit> */
    private array $observed = [];
    private ?JsonObject $baseline = null;
    private string $epoch = '';

    /** @param \Closure(string): void|null $log */
    public function __construct(
        private readonly RemoteStore $store,
        private readonly int $startedAt,
        private readonly ?\Closure $log = null,
    ) {
    }

    /** Reads and merges the committed index; null when there is none. */
    public function read(): ?JsonObject
    {
        $entries = $this->store->listRootEntries();
        $this->epoch = $this->deletionEpoch(false);
        $this->observed = array_values(array_filter(
            $this->readCommitted($entries)['commits'],
            fn (Commit $commit): bool => $commit->epoch === $this->epoch,
        ));
        if ($this->observed === []) {
            $this->baseline = null;
            return null;
        }
        $this->baseline = self::merge($this->observed);
        return $this->baseline;
    }

    public function epoch(): string
    {
        return $this->epoch;
    }

    /** @return list<Commit> */
    public function observed(): array
    {
        return $this->observed;
    }

    /** What a later request needs to publish on top of this read. */
    public function export(): array
    {
        return ['epoch' => $this->epoch, 'observed' => array_map(static fn (Commit $c): string => $c->encode(), $this->observed)];
    }

    public static function restore(RemoteStore $store, int $startedAt, array $state, ?\Closure $log = null): self
    {
        $journal = new self($store, $startedAt, $log);
        $journal->epoch = (string) $state['epoch'];
        foreach ($state['observed'] as $text) {
            $commit = Commit::decode((string) $text);
            if ($commit === null) {
                throw new SyncError('changed', 'Saved sync state is damaged');
            }
            $journal->observed[] = $commit;
        }
        $journal->baseline = $journal->observed === [] ? null : self::merge($journal->observed);
        return $journal;
    }

    /** Publishes a manifest as a new commit on top of what read() saw. */
    public function publish(JsonObject $manifest, int $now): string
    {
        if ($now - $this->startedAt >= self::MAX_TRANSACTION_SECONDS) {
            throw new SyncError('changed', 'Sync expired; retry before publishing');
        }
        $prior = [];
        foreach ($this->baseline?->objects('books') ?? [] as $book) {
            $prior[self::id($book)] = $book;
        }
        $explicit = [];
        foreach ($this->observed as $commit) {
            foreach ($commit->books() as $book) {
                $explicit[self::id($book)] = true;
            }
        }
        $materialize = [];
        foreach ($prior as $id => $book) {
            if (!isset($explicit[$id]) && $book->has('conflictOriginId')) {
                $materialize[$id] = true;
                $materialize[self::content($book->get('conflictOriginId'))] = true;
            }
        }
        // Concurrent heads that the merge resolved (a deletion beating an unseen
        // edit): record the outcome once so later readers see a single head.
        foreach (self::liveVersionsById($this->observed) as $id => $versions) {
            if (count($versions) > 1) {
                $materialize[$id] = true;
            }
        }
        $changed = [];
        foreach ($manifest->objects('books') as $book) {
            $id = self::id($book);
            $previous = $prior[$id] ?? null;
            if (isset($materialize[$id]) || $previous === null || !Json::equals($previous->without('mergeBase'), $book)) {
                $changed[] = $previous !== null && $previous->has('metadataSnapshot')
                    ? $book->with(['mergeBase' => $previous->get('metadataSnapshot')])
                    : $book;
            }
        }
        // The first commit records the full library; later ones the causal changes.
        $payload = $this->observed === [] ? $manifest : $manifest->with(['books' => $changed]);
        $commit = new Commit(self::uuid4(), array_map(static fn (Commit $c): string => $c->id, $this->observed), $payload, self::SCHEMA, $this->epoch);
        $encoded = $commit->encode();
        $recordPath = self::RECORD_PREFIX . $commit->id . '.json';
        $this->store->writeText($recordPath, $encoded);
        if ($this->store->readText($recordPath) !== $encoded) {
            throw new SyncError('changed', 'Could not verify index record');
        }
        if ($this->deletionEpoch() !== $this->epoch) {
            throw new SyncError('changed', 'Remote library was deleted during sync');
        }
        $digest = hash('sha256', $encoded);
        $markerPath = self::COMMIT_PREFIX . $commit->id . '.json';
        $this->store->writeText($markerPath, $digest, 'text/plain');
        if ($this->store->readText($markerPath) !== $digest) {
            throw new SyncError('changed', 'Could not verify commit marker');
        }
        return $commit->id;
    }

    /**
     * Valid commits in listing order, and complete commits whose records
     * cannot be used.
     *
     * @param list<RemoteEntry> $entries
     * @return array{commits: list<Commit>, entries: list<RemoteEntry>, damaged: list<RemoteEntry>}
     */
    private function readCommitted(array $entries): array
    {
        $candidates = array_values(array_filter($entries, static fn (RemoteEntry $e): bool => !$e->isDirectory && str_starts_with($e->name, self::COMMIT_PREFIX)));
        $named = [];
        $damaged = [];
        foreach ($candidates as $index => $entry) {
            $id = self::commitId($entry->name);
            if (!RemotePath::isSafeId($id)) {
                $damaged[$index] = 'unexpected name';
                continue;
            }
            $named[$index] = $id;
        }
        // Transfer errors propagate: they say nothing about the records, and the sync is retried.
        $markers = $this->store->readTexts(array_values(array_map(static fn (int $i): string => $candidates[$i]->name, array_keys($named))));
        $recordPaths = [];
        foreach ($named as $index => $id) {
            // Only a complete 64-character checksum publishes a record.
            if (preg_match('/^[a-f0-9]{64}$/D', (string) ($markers[$candidates[$index]->name] ?? '')) !== 1) {
                unset($named[$index]);
                continue;
            }
            $recordPaths[$index] = self::RECORD_PREFIX . $id . '.json';
        }
        $records = $this->store->readTexts(array_values($recordPaths));
        $commits = [];
        $commitEntries = [];
        foreach ($candidates as $index => $entry) {
            if (!isset($named[$index]) && !isset($damaged[$index])) {
                continue; // not committed
            }
            if (!isset($damaged[$index])) {
                $text = $records[$recordPaths[$index]] ?? null;
                $marker = (string) $markers[$entry->name];
                if ($text === null) {
                    $damaged[$index] = 'record missing';
                } elseif (hash('sha256', $text) !== $marker) {
                    $damaged[$index] = 'checksum mismatch';
                } else {
                    $commit = Commit::decode($text);
                    if ($commit === null) {
                        $damaged[$index] = 'invalid record';
                    } elseif ($commit->schema > self::SCHEMA) {
                        // A newer format must stop this version instead of being read as this one.
                        throw new SyncError('unsupported', 'Unsupported library version');
                    } elseif ($commit->id !== $named[$index] || $commit->schema < 1) {
                        $damaged[$index] = 'invalid commit';
                    } else {
                        $commits[] = $commit;
                        $commitEntries[] = $entry;
                        continue;
                    }
                }
            }
            $this->log("Skipping unreadable sync record {$entry->name}: {$damaged[$index]}");
        }
        ksort($damaged);
        return [
            'commits' => $commits,
            'entries' => $commitEntries,
            'damaged' => array_values(array_map(static fn (int $i): RemoteEntry => $candidates[$i], array_keys($damaged))),
        ];
    }

    private function deletionEpoch(bool $refresh = true): string
    {
        if ($refresh) {
            $this->store->listRootEntries();
        }
        $text = $this->store->readText(self::DELETION_MARKER);
        return $text === null ? '' : hash('sha256', $text);
    }

    /** Keeps recovery history for 30 days; only collects objects owned by this protocol. */
    public function collectGarbage(?int $nowMillis = null): void
    {
        $entries = $this->store->listRootEntries();
        $clock = $nowMillis ?? $this->store->currentTimeMillis();
        if ($clock === null) {
            return;
        }
        $cutoff = $clock - self::RETENTION_MILLIS;
        $old = static fn (RemoteEntry $e): bool => $e->modifiedAtMillis >= 1 && $e->modifiedAtMillis < $cutoff;
        $owned = static fn (RemoteEntry $e): bool => $e->isDirectory
            ? str_starts_with($e->name, self::DATA_PREFIX)
            : str_starts_with($e->name, self::COMMIT_PREFIX) || str_starts_with($e->name, self::RECORD_PREFIX);
        if (array_filter($entries, static fn (RemoteEntry $e): bool => $old($e) && $owned($e)) === []) {
            return;
        }
        $collectionEpoch = $this->deletionEpoch(false);
        $committed = $this->readCommitted($entries);
        $commits = $committed['commits'];
        $commitEntries = $committed['entries'];
        $damagedNames = array_map(static fn (RemoteEntry $e): string => $e->name, $committed['damaged']);
        $inEpoch = array_values(array_filter($commits, static fn (Commit $c): bool => $c->epoch === $collectionEpoch));
        $newest = null;
        foreach ($inEpoch as $commit) {
            if ($newest === null || Json::compareText(self::updatedAt($newest), self::updatedAt($commit)) < 0) {
                $newest = $commit;
            }
        }
        $liveBookIds = [];
        if ($inEpoch !== []) {
            foreach (self::merge($inEpoch)->objects('books') as $book) {
                if (!$book->isTrue('deleted')) {
                    $liveBookIds[self::id($book)] = true;
                }
            }
        }
        $children = [];
        foreach ($commits as $commit) {
            foreach ($commit->parents as $parent) {
                $children[$parent][] = $commit;
            }
        }
        $obsolete = [];
        foreach ($commits as $index => $candidate) {
            if (count($obsolete) >= 100) {
                break;
            }
            $entry = $commitEntries[$index];
            if (!$old($entry) || $candidate->id === $newest?->id) {
                continue;
            }
            $successors = $children[$candidate->id] ?? [];
            $readingCovered = $candidate->epoch !== $collectionEpoch
                || ReadingState::read($candidate->manifest)->forBooks($liveBookIds)->isEmpty();
            foreach ($successors as $other) {
                $readingCovered = $readingCovered || ReadingState::covers($candidate->manifest, $other->manifest, $liveBookIds);
            }
            $booksCovered = true;
            if ($candidate->epoch === $collectionEpoch) {
                foreach ($candidate->books() as $book) {
                    $id = self::id($book);
                    $found = false;
                    foreach ($successors as $other) {
                        foreach ($other->books() as $later) {
                            if (self::id($later) === $id) {
                                $found = true;
                                break 2;
                            }
                        }
                    }
                    if (!$found) {
                        $booksCovered = false;
                        break;
                    }
                }
            }
            if ($readingCovered && $booksCovered) {
                $obsolete[$index] = $entry->name;
            }
        }
        // Remove redundant index records before their payloads. A failure leaves
        // extra data behind, never an index pointing at a collected file.
        $this->store->deleteTrees(array_values($obsolete));
        $this->store->deleteTrees(array_values(array_map(static fn (string $name): string => self::RECORD_PREFIX . self::commitId($name) . '.json', $obsolete)));
        $referenced = [];
        $committedNames = [];
        foreach ($commits as $index => $commit) {
            $entry = $commitEntries[$index];
            $committedNames[$entry->name] = true;
            if (isset($obsolete[$index])) {
                continue;
            }
            $sources = $entry->modifiedAtMillis >= $cutoff
                ? [$commit->manifest]
                : array_values(array_filter($commit->books(), static fn (JsonObject $b): bool => !$b->isTrue('deleted')));
            foreach ($sources as $source) {
                foreach (self::references($source) as $name) {
                    $referenced[$name] = true;
                }
            }
        }
        // Unreadable commits are kept with their records: another client may read them, or someone may repair them.
        $recordNames = [];
        foreach (array_merge(array_keys($committedNames), $damagedNames) as $name) {
            $recordNames[self::RECORD_PREFIX . self::commitId($name) . '.json'] = true;
        }
        $stray = [];
        foreach ($entries as $entry) {
            if (count($stray) >= 100) {
                break;
            }
            if ($entry->isDirectory || !$old($entry)) {
                continue;
            }
            if ((str_starts_with($entry->name, self::RECORD_PREFIX) && !isset($recordNames[$entry->name]))
                || (str_starts_with($entry->name, self::COMMIT_PREFIX) && !isset($committedNames[$entry->name]) && !in_array($entry->name, $damagedNames, true))) {
                $stray[] = $entry->name;
            }
        }
        $this->store->deleteTrees($stray);
        // Nobody can tell which books an unreadable commit points to: keep every payload.
        if ($damagedNames !== []) {
            $this->log('Keeping all book files while ' . count($damagedNames) . ' sync record(s) cannot be read');
            return;
        }
        $payloads = [];
        foreach ($entries as $entry) {
            if (count($payloads) >= 100) {
                break;
            }
            if ($entry->isDirectory && str_starts_with($entry->name, self::DATA_PREFIX) && $old($entry) && !isset($referenced[$entry->name])) {
                $payloads[] = $entry->name;
            }
        }
        $this->store->deleteTrees($payloads);
    }

    /**
     * Each book's versions that no later commit has seen, in a stable order.
     *
     * @param list<Commit> $commits
     * @return array<string, list<JsonObject>>
     */
    public static function liveVersionsById(array $commits): array
    {
        $versions = [];
        foreach ($commits as $commit) {
            foreach ($commit->books() as $book) {
                $versions[self::id($book)][] = [$commit, $book];
            }
        }
        $live = [];
        foreach ($versions as $id => $group) {
            $heads = [];
            foreach ($group as [$commit, $book]) {
                foreach ($group as [$other]) {
                    if (in_array($commit->id, $other->parents, true)) {
                        continue 2;
                    }
                }
                $heads[] = $book;
            }
            $heads = Json::distinct($heads);
            usort($heads, static fn (JsonObject $a, JsonObject $b): int => Json::compareText(Json::encode($a), Json::encode($b)));
            $live[(string) $id] = $heads;
        }
        return $live;
    }

    /** @param list<Commit> $commits */
    public static function merge(array $commits): JsonObject
    {
        if ($commits === []) {
            throw new \LogicException('Nothing to merge');
        }
        $explicit = [];
        foreach ($commits as $commit) {
            foreach ($commit->books() as $book) {
                $explicit[self::id($book)] = true;
            }
        }
        $books = [];
        $seen = [];
        $add = static function (JsonObject $book) use (&$books, &$seen): void {
            $id = self::id($book);
            if (!isset($seen[$id])) {
                $seen[$id] = true;
                $books[] = $book;
            }
        };
        foreach (self::liveVersionsById($commits) as $bookId => $live) {
            $bookId = (string) $bookId;
            // A deletion is final (Johan, 29/11/2026): an edit published by a device
            // that had not seen it yet must not bring the book back, not even as a copy.
            foreach ($live as $version) {
                if ($version->isTrue('deleted')) {
                    $add($version);
                    continue 2;
                }
            }
            // The Trash is a state, not an edit (docs/trash.md): in the Trash if any
            // version is, with the latest time; the content merges without it.
            $trashedAt = Trash::latest(array_map(static fn (JsonObject $v): mixed => $v->get('trashedAt'), $live));
            $versions = Json::distinct(array_map(static fn (JsonObject $v): JsonObject => $v->without('trashedAt'), $live));
            $merged = self::mergeIndependentMetadata($versions);
            if ($merged !== null) {
                $add(Trash::withState($merged, $trashedAt));
                continue;
            }
            $primary = $versions[0];
            $add(Trash::withState($primary, $trashedAt));
            foreach (array_slice($versions, 1) as $version) {
                $recoveryId = self::nameUuid($bookId . Json::encode($version));
                if (!isset($explicit[$recoveryId])) {
                    $add(Trash::withState($version->with(['bookId' => $recoveryId, 'conflictOriginId' => $bookId]), $trashedAt));
                }
            }
        }
        $latest = $commits[0];
        foreach ($commits as $commit) {
            if (Json::compareText(self::updatedAt($latest), self::updatedAt($commit)) < 0) {
                $latest = $commit;
            }
        }
        $parents = [];
        foreach ($commits as $commit) {
            foreach ($commit->parents as $parent) {
                $parents[$parent] = true;
            }
        }
        $prompts = [];
        foreach ($commits as $head) {
            if (isset($parents[$head->id])) {
                continue;
            }
            foreach ($head->manifest->list('aiCoverPrompts') as $prompt) {
                if (!$prompt instanceof JsonObject) {
                    throw new SyncError('failed', 'Invalid AI cover prompt record');
                }
                $key = $prompt->has('id') ? 's:' . self::content($prompt->get('id')) : 'missing';
                $time = $prompt->int('selectedAtEpochMillis') ?? 0;
                if (!isset($prompts[$key]) || $prompts[$key][0] < $time) {
                    $prompts[$key] = [$time, $prompt];
                }
            }
        }
        $liveBookIds = [];
        foreach ($books as $book) {
            if (!$book->isTrue('deleted')) {
                $liveBookIds[self::id($book)] = true;
            }
        }
        $reading = ReadingState::mergeAll(array_map(static fn (Commit $c): JsonObject => $c->manifest, $commits), $liveBookIds);
        return $latest->manifest->with([
            'books' => $books,
            'aiCoverPrompts' => array_values(array_map(static fn (array $p): JsonObject => $p[1], $prompts)),
            'readingState' => $reading->encode(),
        ]);
    }

    /**
     * Concurrent edits of different metadata fields from the same base merge
     * into one version, when the EPUB and cover are the same.
     *
     * @param list<JsonObject> $versions
     */
    public static function mergeIndependentMetadata(array $versions): ?JsonObject
    {
        if (count($versions) < 2) {
            return null;
        }
        foreach ($versions as $version) {
            if ($version->isTrue('deleted') || !$version->get('mergeBase') instanceof JsonObject || !$version->get('metadataSnapshot') instanceof JsonObject) {
                return null;
            }
        }
        $bases = Json::distinct(array_map(static fn (JsonObject $v): mixed => $v->get('mergeBase'), $versions));
        if (count($bases) !== 1
            || count(Json::distinct(array_map(static fn (JsonObject $v): mixed => $v->get('coverHash'), $versions))) !== 1
            || count(Json::distinct(array_map(static fn (JsonObject $v): mixed => $v->has('originalHashSha256') ? [$v->get('originalHashSha256')] : 'missing', $versions))) !== 1) {
            return null;
        }
        /** @var JsonObject $base */
        $base = $bases[0];
        $snapshots = array_map(static fn (JsonObject $v): JsonObject => $v->get('metadataSnapshot'), $versions);
        $ignored = ['bookId', 'schemaVersion', 'revision', 'updatedAt', 'updatedByDeviceId', 'status', 'originalHashSha256'];
        $merged = clone $base;
        $fields = array_keys($base->fields);
        foreach ($snapshots as $snapshot) {
            $fields = array_merge($fields, array_keys($snapshot->fields));
        }
        foreach ($fields as $field) {
            $field = (string) $field;
            if (in_array($field, $ignored, true)) {
                continue;
            }
            $changes = Json::distinct(array_values(array_filter(
                array_map(static fn (JsonObject $s): mixed => $s->get($field), $snapshots),
                static fn (mixed $value): bool => !Json::equals($value, $base->get($field)),
            )));
            if (count($changes) > 1) {
                return null;
            }
            if (count($changes) === 1) {
                $merged->set($field, $changes[0]);
            }
        }
        $primary = $versions[0];
        $revision = null;
        $time = '';
        foreach ($versions as $version) {
            if (Json::compareText(Json::encode($version), Json::encode($primary)) < 0) {
                $primary = $version;
            }
            $value = $version->int('revision');
            if ($value === null) {
                throw new SyncError('failed', 'Book entry without a revision');
            }
            $revision = max($revision ?? $value, $value);
            $updatedAt = $version->get('updatedAt');
            if ($updatedAt !== null && Json::compareText($time, self::content($updatedAt)) < 0) {
                $time = self::content($updatedAt);
            }
        }
        $bookkeeping = ['revision' => new JsonNumber((string) ($revision + 1)), 'updatedAt' => $time, 'updatedByDeviceId' => 'merge'];
        $merged = $merged->with($bookkeeping)->with(['status' => 'OUTDATED_PREPARED']);
        return $primary->with($bookkeeping)->with(['metadataSnapshot' => $merged, 'preparedFile' => null, 'autoMerged' => true]);
    }

    /** UUID.nameUUIDFromBytes: an MD5-based (version 3) UUID. */
    public static function nameUuid(string $bytes): string
    {
        $hash = md5($bytes, true);
        $hash[6] = chr((ord($hash[6]) & 0x0f) | 0x30);
        $hash[8] = chr((ord($hash[8]) & 0x3f) | 0x80);
        return self::formatUuid($hash);
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return self::formatUuid($bytes);
    }

    public static function id(JsonObject $book): string
    {
        if (!$book->has('bookId') || $book->get('bookId') instanceof JsonObject || is_array($book->get('bookId')) || $book->get('bookId') === null) {
            throw new SyncError('failed', 'Book entry without an id');
        }
        return self::content($book->get('bookId'));
    }

    /** JsonPrimitive.content */
    public static function content(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value instanceof JsonNumber => $value->literal,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            default => throw new SyncError('failed', 'Expected a JSON primitive'),
        };
    }

    /** manifest["updatedAt"]?.jsonPrimitive?.content.orEmpty() */
    private static function updatedAt(Commit $commit): string
    {
        return $commit->manifest->has('updatedAt') ? self::content($commit->manifest->get('updatedAt')) : '';
    }

    /** Older folder writes could append .txt to a JSON-named marker. */
    public static function commitId(string $name): string
    {
        foreach (['.json.txt', '.json'] as $suffix) {
            if (str_ends_with($name, $suffix)) {
                $name = substr($name, 0, -strlen($suffix));
                break;
            }
        }
        return str_starts_with($name, self::COMMIT_PREFIX) ? substr($name, strlen(self::COMMIT_PREFIX)) : $name;
    }

    /** @return list<string> data folders a JSON value points to */
    private static function references(mixed $value): array
    {
        if ($value instanceof JsonObject) {
            $value = array_values($value->fields);
        }
        if (is_array($value)) {
            $found = [];
            foreach ($value as $item) {
                array_push($found, ...self::references($item));
            }
            return $found;
        }
        if (is_string($value) && str_starts_with($value, self::DATA_PREFIX)) {
            return [explode('/', $value, 2)[0]];
        }
        return [];
    }

    private static function formatUuid(string $bytes): string
    {
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    private function log(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}

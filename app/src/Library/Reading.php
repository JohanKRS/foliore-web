<?php

declare(strict_types=1);

namespace Foliore\Library;

use Foliore\Install\Installer;
use Foliore\Storage\Database;
use Foliore\Json\Json;
use Foliore\Json\JsonNumber;
use Foliore\Json\JsonObject;
use PDO;

/**
 * This library's reading positions and bookmarks, as the app's records
 * (ReadingStateRepository.kt). Every write is a merge, record by record, so
 * two browsers reading the same book never undo each other's newer position.
 */
final class Reading
{
    /** @param \Closure(): int $nowMillis */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $deviceId,
        private readonly \Closure $nowMillis,
    ) {
    }

    public function state(): ReadingState
    {
        $positions = [];
        $bookmarks = [];
        foreach ($this->pdo->query('SELECT kind, record_json FROM reading_record ORDER BY kind, id') as $row) {
            $record = Json::decodeObject((string) $row['record_json']);
            if ($row['kind'] === 'position') {
                $positions[] = $record;
            } else {
                $bookmarks[] = $record;
            }
        }
        return ReadingState::of($positions, $bookmarks);
    }

    /** Merges records in; returns true when anything here changed. */
    public function merge(ReadingState $incoming): bool
    {
        if ($incoming->isEmpty()) {
            return false;
        }
        return Database::transaction($this->pdo, fn (): bool => $this->mergeInTransaction($incoming));
    }

    private function mergeInTransaction(ReadingState $incoming): bool
    {
        $existingPositions = [];
        $existingBookmarks = [];
        $fetch = $this->pdo->prepare('SELECT record_json FROM reading_record WHERE kind = ? AND id = ?');
        $seen = [];
        foreach ([['position', 'bookId', $incoming->positions], ['bookmark', 'id', $incoming->bookmarks]] as [$kind, $key, $records]) {
            foreach ($records as $record) {
                $id = (string) $record->get($key);
                $tag = $kind . ':' . $id;
                if (isset($seen[$tag])) {
                    continue;
                }
                $seen[$tag] = true;
                $fetch->execute([$kind, $id]);
                $json = $fetch->fetchColumn();
                if ($json === false) {
                    continue;
                }
                $decoded = Json::decodeObject((string) $json);
                if ($kind === 'position') {
                    $existingPositions[] = $decoded;
                } else {
                    $existingBookmarks[] = $decoded;
                }
            }
        }
        $current = ReadingState::of($existingPositions, $existingBookmarks);
        $merged = $current->merge($incoming);
        $stored = [];
        foreach ([['position', 'bookId', $current->positions], ['bookmark', 'id', $current->bookmarks]] as [$kind, $key, $records]) {
            foreach ($records as $record) {
                $stored[$kind . ':' . $record->get($key)] = Json::encode($record);
            }
        }
        $write = $this->pdo->prepare('INSERT INTO reading_record (kind, id, book_id, record_json) VALUES (?, ?, ?, ?)
            ON CONFLICT (kind, id) DO UPDATE SET book_id = excluded.book_id, record_json = excluded.record_json');
        $changed = false;
        foreach ([['position', 'bookId', $merged->positions], ['bookmark', 'id', $merged->bookmarks]] as [$kind, $key, $records]) {
            foreach ($records as $record) {
                $id = (string) $record->get($key);
                $json = Json::encode($record);
                if (($stored[$kind . ':' . $id] ?? null) !== $json) {
                    $write->execute([$kind, $id, (string) $record->get('bookId'), $json]);
                    $changed = true;
                }
            }
        }
        return $changed;
    }

    public function forget(string $bookId): void
    {
        $this->pdo->prepare('DELETE FROM reading_record WHERE book_id = ?')->execute([$bookId]);
        $this->pdo->prepare('DELETE FROM reading_progress WHERE book_id = ?')->execute([$bookId]);
    }

    public function position(string $bookId, string $contentHash): ?JsonObject
    {
        foreach ($this->records('position', $bookId) as $record) {
            if ($record->get('contentHash') === $contentHash) {
                return $record;
            }
        }
        return null;
    }

    /** @return list<JsonObject> the book's bookmarks, oldest first */
    public function bookmarks(string $bookId, string $contentHash): array
    {
        $bookmarks = array_values(array_filter(
            $this->records('bookmark', $bookId),
            static fn (JsonObject $b): bool => $b->get('contentHash') === $contentHash && $b->get('deleted') !== true,
        ));
        usort($bookmarks, static fn (JsonObject $a, JsonObject $b): int => ((int) $a->int('clock')) <=> ((int) $b->int('clock')));
        return $bookmarks;
    }

    /**
     * ReadingStateRepository.savePosition: a new record unless the book is
     * already there. $recordedAt, in epoch milliseconds, is when a position
     * read without a connection was taken: it is dropped when a newer one was
     * saved since, from this browser or another.
     */
    public function savePosition(string $bookId, string $contentHash, JsonObject $locator, ?int $recordedAt = null, ?string $from = null): bool
    {
        $current = $this->position($bookId, $contentHash);
        if ($current !== null && Json::equals($current->object('locator'), $locator)) {
            return false;
        }
        if ($current !== null && $recordedAt !== null && (int) $current->int('clock') > $recordedAt) {
            return false;
        }
        return Database::transaction($this->pdo, function () use ($bookId, $contentHash, $locator, $recordedAt, $from): bool {
            $fresh = $this->position($bookId, $contentHash);
            if ($fresh !== null && Json::equals($fresh->object('locator'), $locator)) {
                return false;
            }
            if ($fresh !== null && $recordedAt !== null && (int) $fresh->int('clock') > $recordedAt) {
                return false;
            }
            $record = [
                'bookId' => $bookId,
                'contentHash' => $contentHash,
                'locator' => $locator,
                'clock' => new JsonNumber((string) $this->nextClock()),
                'deviceId' => $this->deviceId,
            ];
            if ($from !== null) {
                $record['from'] = $from;
            }
            $saved = $this->mergeInTransaction(ReadingState::of([new JsonObject($record)]));
            // Reading on in a book abandoned takes the mark away; a place taken offline before it was marked does not.
            if ($saved) {
                $this->pdo->prepare('UPDATE reading_progress SET abandoned_at = NULL WHERE book_id = ? AND abandoned_at < ?')
                    ->execute([$bookId, $recordedAt ?? ($this->nowMillis)() + 1]);
            }
            return $saved;
        });
    }

    /**
     * The kind of device a request comes from, as a reader names it when it asks
     * before going back to a place read there: a device signed in with a code
     * (the Kindle app), or a browser's phone, tablet or computer, by its user agent.
     */
    public static function from(string $sessionKind, string $userAgent): string
    {
        if ($sessionKind === 'device') {
            return 'kindle';
        }
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Kindle/i', $userAgent) === 1
            || (stripos($userAgent, 'Android') !== false && stripos($userAgent, 'Mobile') === false)
            || (stripos($userAgent, 'Macintosh') !== false && stripos($userAgent, 'Mobile/') !== false)) {
            return 'tablet';
        }
        if (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $userAgent) === 1) {
            return 'phone';
        }
        return 'computer';
    }

    /** From here on, a book read this far is read: the reader is at its end. */
    public const FINISHED = 0.995;

    /**
     * How far through the whole book the reader is, (chapter + progression)
     * / chapters as the reader's footer shows it, and when it was last open.
     * Kept for this library only, like ReadingStateRepository.saveProgress.
     * Reaching the end marks the book read, once (and no longer abandoned);
     * reading on to the end from further back (again, after it was read) is
     * when its reading ended.
     */
    public function saveProgress(string $bookId, string $contentHash, float $fraction): void
    {
        if (!is_finite($fraction)) {
            return;
        }
        $fraction = max(0.0, min(1.0, $fraction));
        $now = ($this->nowMillis)();
        $finished = $fraction >= self::FINISHED ? $now : null;
        // A book first opened at its end (a place kept from elsewhere) was not read here.
        $this->pdo->prepare('INSERT INTO reading_progress (book_id, content_hash, fraction, read_at, finished_at, read_on) VALUES (?, ?, ?, ?, ?, NULL)
            ON CONFLICT (book_id) DO UPDATE SET content_hash = excluded.content_hash, fraction = excluded.fraction, read_at = excluded.read_at,
              finished_at = coalesce(reading_progress.finished_at, excluded.finished_at),
              read_on = CASE WHEN excluded.finished_at IS NOT NULL AND reading_progress.fraction < ? THEN excluded.read_at ELSE reading_progress.read_on END,
              abandoned_at = CASE WHEN excluded.finished_at IS NOT NULL THEN NULL ELSE reading_progress.abandoned_at END')
            ->execute([$bookId, $contentHash, $fraction, $now, $finished, self::FINISHED]);
    }

    /** The most a single report of reading time may add: the reader sends it at every page turn and as it closes. */
    public const MAX_REPORTED_SECONDS = 3600;

    /**
     * Adds time spent reading a book to the hour it was read in: now, or
     * $atMillis for time read without a connection. An hour holds an hour of
     * one book at most.
     */
    public function addTime(string $bookId, int $seconds, ?int $atMillis = null): void
    {
        $seconds = max(0, min(self::MAX_REPORTED_SECONDS, $seconds));
        if ($seconds === 0) {
            return;
        }
        // A browser's clock ahead of the server's does not put reading in the future.
        $now = ($this->nowMillis)();
        $hour = intdiv(min($atMillis ?? $now, $now), 3_600_000);
        $this->pdo->prepare('INSERT INTO reading_time (hour, book_id, seconds) VALUES (?, ?, ?)
            ON CONFLICT (hour, book_id) DO UPDATE SET seconds = min(3600, reading_time.seconds + excluded.seconds)')
            ->execute([$hour, $bookId, $seconds]);
    }

    /**
     * Every hour with reading in it, oldest first, as [epoch hour, book id, seconds].
     *
     * @return list<array{0: int, 1: string, 2: int}>
     */
    public function time(): array
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT hour, book_id, seconds FROM reading_time ORDER BY hour, book_id') as $row) {
            $rows[] = [(int) $row['hour'], (string) $row['book_id'], (int) $row['seconds']];
        }
        return $rows;
    }

    /**
     * Where the person is with a book, from its reading activity (see
     * activity): abandoned, read, being read (opened and not at its end, or
     * read and opened again since) or unread, as the library's filters say.
     *
     * @param array{fraction: ?float, lastReadAt: int, finishedAt: ?int, readOn: ?int, abandonedAt: ?int}|null $activity
     */
    public static function status(?array $activity): string
    {
        if ($activity === null) {
            return 'unread';
        }
        if ($activity['abandonedAt'] !== null) {
            return 'abandoned';
        }
        $atEnd = ($activity['fraction'] ?? 0.0) >= self::FINISHED;
        if ($activity['finishedAt'] !== null) {
            return $activity['lastReadAt'] > $activity['finishedAt'] && !$atEnd ? 'reading' : 'read';
        }
        return $activity['lastReadAt'] > 0 && !$atEnd ? 'reading' : 'unread';
    }

    /** A book read here this recently, and not to its end, is finished when it is marked read. */
    public const BEING_READ_MS = 30 * 86_400_000;

    /**
     * Marks the book read by hand: its progress is full, and when it was last
     * read stays as it was (0 for a book never opened here). When its reading
     * ended is known only for a book being read here: then, now. A book read
     * elsewhere or long ago keeps the date it had, or none. A book abandoned
     * is no longer; how far it had been read is kept aside (see markAbandoned).
     */
    public function markFinished(string $bookId, string $contentHash): void
    {
        $now = ($this->nowMillis)();
        $this->pdo->prepare('INSERT INTO reading_progress (book_id, content_hash, fraction, read_at, finished_at, read_on) VALUES (?, ?, 1.0, 0, ?, NULL)
            ON CONFLICT (book_id) DO UPDATE SET content_hash = excluded.content_hash, fraction = 1.0, finished_at = excluded.finished_at,
              read_on = CASE WHEN reading_progress.fraction > 0 AND reading_progress.fraction < ? AND reading_progress.read_at >= ?
                THEN excluded.finished_at ELSE reading_progress.read_on END,
              stopped_at = CASE WHEN reading_progress.fraction < ? THEN reading_progress.fraction ELSE reading_progress.stopped_at END,
              abandoned_at = NULL')
            ->execute([$bookId, $contentHash, $now, self::FINISHED, $now - self::BEING_READ_MS, self::FINISHED]);
    }

    /**
     * Marks the book abandoned: started and left. It is no longer read, and
     * keeps its place and how far it was read, or, for a book marked read by
     * hand, how far it had been read before (nothing for a book never read
     * here). When it was last read stays: that is when it was left.
     */
    public function markAbandoned(string $bookId, string $contentHash): void
    {
        $now = ($this->nowMillis)();
        $this->pdo->prepare('INSERT INTO reading_progress (book_id, content_hash, fraction, read_at, finished_at, read_on, abandoned_at) VALUES (?, ?, 0.0, 0, NULL, NULL, ?)
            ON CONFLICT (book_id) DO UPDATE SET content_hash = excluded.content_hash, finished_at = NULL, abandoned_at = excluded.abandoned_at,
              fraction = CASE WHEN reading_progress.fraction < ? THEN reading_progress.fraction ELSE coalesce(reading_progress.stopped_at, 0.0) END')
            ->execute([$bookId, $contentHash, $now, self::FINISHED]);
    }

    /**
     * When the reading of a book read ended, as the person tells it (epoch
     * milliseconds), or that it is not known (null). False when the book is
     * not marked read.
     */
    public function setReadOn(string $bookId, ?int $readOn): bool
    {
        $stmt = $this->pdo->prepare('UPDATE reading_progress SET read_on = ? WHERE book_id = ? AND finished_at IS NOT NULL');
        $stmt->execute([$readOn, $bookId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Marks the book not read: its progress and its place go, so that it opens
     * from the start and is not one being read. Its bookmarks stay.
     */
    public function markUnread(string $bookId): void
    {
        Database::transaction($this->pdo, function () use ($bookId): void {
            $this->pdo->prepare("DELETE FROM reading_record WHERE kind = 'position' AND book_id = ?")->execute([$bookId]);
            $this->pdo->prepare('DELETE FROM reading_progress WHERE book_id = ?')->execute([$bookId]);
        });
    }

    /**
     * The library's reading activity, as LibraryViewModel.readingActivity:
     * the progress read here (null when this edition was never opened here),
     * the last time the book was read anywhere, by this progress or the
     * newest saved position, when it was marked read (null when it is not),
     * when its reading ended (null when that is not known) and when it was
     * marked abandoned (null when it is not). Books never read nor marked are
     * left out.
     *
     * @param array<string, string> $hashes the content hash of each book, by id
     * @return array<string, array{fraction: ?float, lastReadAt: int, finishedAt: ?int, readOn: ?int, abandonedAt: ?int}>
     */
    public function activity(array $hashes): array
    {
        $progress = $this->pdo->query('SELECT book_id, content_hash, fraction, read_at, finished_at, read_on, abandoned_at FROM reading_progress');
        $positions = $this->pdo->query("SELECT book_id, record_json FROM reading_record WHERE kind = 'position'");
        return $this->collect($hashes, $progress, $positions);
    }

    /**
     * Where each book was left, by book id, for the books of $hashes (book id
     * => content hash) that have a place: the reader's records, as export()
     * gives them.
     *
     * @param array<string, string> $hashes
     * @return array<string, array{locator: array, clock: int, deviceId: string}>
     */
    public function positions(array $hashes): array
    {
        $positions = [];
        // As position() finds it: the first record of the book's text.
        foreach ($this->pdo->query("SELECT book_id, record_json FROM reading_record WHERE kind = 'position' ORDER BY id") as $row) {
            $bookId = (string) $row['book_id'];
            if (!isset($hashes[$bookId]) || isset($positions[$bookId])) {
                continue;
            }
            $record = Json::decodeObject((string) $row['record_json']);
            if ($hashes[$bookId] === $record->get('contentHash')) {
                $positions[$bookId] = self::export($record);
            }
        }
        return $positions;
    }

    /**
     * The same for one book, reading only its own rows (a book's page asks for it).
     *
     * @return array{fraction: ?float, lastReadAt: int, finishedAt: ?int, readOn: ?int, abandonedAt: ?int}|null
     */
    public function activityOf(string $bookId, string $contentHash): ?array
    {
        $progress = $this->pdo->prepare('SELECT book_id, content_hash, fraction, read_at, finished_at, read_on, abandoned_at FROM reading_progress WHERE book_id = ?');
        $progress->execute([$bookId]);
        $positions = $this->pdo->prepare("SELECT book_id, record_json FROM reading_record WHERE kind = 'position' AND book_id = ?");
        $positions->execute([$bookId]);
        return $this->collect([$bookId => $contentHash], $progress, $positions)[$bookId] ?? null;
    }

    /**
     * @param array<string, string> $hashes
     * @param iterable<array<string, mixed>> $progress rows of reading_progress
     * @param iterable<array<string, mixed>> $positions position rows of reading_record
     * @return array<string, array{fraction: ?float, lastReadAt: int, finishedAt: ?int, readOn: ?int, abandonedAt: ?int}>
     */
    private function collect(array $hashes, iterable $progress, iterable $positions): array
    {
        $activity = [];
        foreach ($progress as $row) {
            $bookId = (string) $row['book_id'];
            if (($hashes[$bookId] ?? null) === $row['content_hash']) {
                $activity[$bookId] = [
                    'fraction' => (float) $row['fraction'],
                    'lastReadAt' => (int) $row['read_at'],
                    'finishedAt' => $row['finished_at'] === null ? null : (int) $row['finished_at'],
                    'readOn' => $row['finished_at'] === null || $row['read_on'] === null ? null : (int) $row['read_on'],
                    'abandonedAt' => $row['abandoned_at'] === null ? null : (int) $row['abandoned_at'],
                ];
            }
        }
        foreach ($positions as $row) {
            $bookId = (string) $row['book_id'];
            $record = Json::decodeObject((string) $row['record_json']);
            if (($hashes[$bookId] ?? null) !== $record->get('contentHash')) {
                continue;
            }
            $clock = (int) $record->int('clock');
            $activity[$bookId] = [
                'fraction' => $activity[$bookId]['fraction'] ?? null,
                'lastReadAt' => max($activity[$bookId]['lastReadAt'] ?? 0, $clock),
                'finishedAt' => $activity[$bookId]['finishedAt'] ?? null,
                'readOn' => $activity[$bookId]['readOn'] ?? null,
                'abandonedAt' => $activity[$bookId]['abandonedAt'] ?? null,
            ];
        }
        return array_filter($activity, static fn (array $entry): bool => $entry['lastReadAt'] > 0 || $entry['finishedAt'] !== null || $entry['abandonedAt'] !== null);
    }

    /** ReadingStateRepository.addBookmark: one bookmark per point of the book. */
    public function addBookmark(string $bookId, string $contentHash, JsonObject $locator, string $title): ?string
    {
        return Database::transaction($this->pdo, function () use ($bookId, $contentHash, $locator, $title): ?string {
            foreach ($this->bookmarks($bookId, $contentHash) as $bookmark) {
                $other = $bookmark->object('locator');
                if ($other?->get('href') === $locator->get('href') && $other?->int('textOffset') === $locator->int('textOffset')) {
                    return null;
                }
            }
            $id = Installer::uuid();
            $this->mergeInTransaction(ReadingState::of([], [new JsonObject([
                'id' => $id,
                'bookId' => $bookId,
                'contentHash' => $contentHash,
                'locator' => $locator,
                'title' => mb_substr($title, 0, 240),
                'clock' => new JsonNumber((string) $this->nextClock()),
                'deviceId' => $this->deviceId,
                'deleted' => false,
            ])]));
            return $id;
        });
    }

    /** ReadingStateRepository.deleteBookmark: a newer copy of the record, marked deleted. */
    public function deleteBookmark(string $id): bool
    {
        return Database::transaction($this->pdo, function () use ($id): bool {
            $stmt = $this->pdo->prepare("SELECT record_json FROM reading_record WHERE kind = 'bookmark' AND id = ?");
            $stmt->execute([$id]);
            $json = $stmt->fetchColumn();
            if ($json === false) {
                return false;
            }
            $bookmark = Json::decodeObject((string) $json);
            return $this->mergeInTransaction(ReadingState::of([], [$bookmark->with([
                'deleted' => true,
                'clock' => new JsonNumber((string) $this->nextClock()),
                'deviceId' => $this->deviceId,
            ])]));
        });
    }

    /**
     * The book's place and bookmarks in its text $from, moved to its new text
     * $to (its file was replaced, Library\FileReplacer): each goes where
     * $place finds it in the new file, as a newer record, so that every
     * device goes there. Its progress and marks (read, abandoned) stay.
     * Runs inside the caller's transaction.
     *
     * @param \Closure(array{href: string, progression: float, textOffset: int, quote: string}): ?array{href: string, progression: float, textOffset: int, quote: string} $place
     */
    public function moveToText(string $bookId, string $from, string $to, \Closure $place): void
    {
        $moved = ['positions' => [], 'bookmarks' => []];
        $clock = $this->nextClock();
        foreach (['position' => 'positions', 'bookmark' => 'bookmarks'] as $kind => $list) {
            foreach ($this->records($kind, $bookId) as $record) {
                if ($record->get('contentHash') !== $from || $record->get('deleted') === true) {
                    continue;
                }
                $exported = self::export($record)['locator'];
                $found = $place($exported);
                $locator = $found === null ? null : self::locator($found);
                if ($locator === null) {
                    continue;
                }
                $moved[$list][] = $record->with([
                    'contentHash' => $to,
                    'locator' => $locator,
                    'clock' => new JsonNumber((string) $clock++),
                    'deviceId' => $this->deviceId,
                ]);
            }
        }
        $this->mergeInTransaction(ReadingState::of($moved['positions'], $moved['bookmarks']));
        $this->pdo->prepare('UPDATE reading_progress SET content_hash = ? WHERE book_id = ? AND content_hash = ?')->execute([$to, $bookId, $from]);
    }

    /**
     * A locator from the browser, as the app would store it, or null when it
     * is not one the app would accept.
     *
     * @param mixed $value
     */
    public static function locator(mixed $value): ?JsonObject
    {
        if (!is_array($value) || !is_string($value['href'] ?? null)) {
            return null;
        }
        $progression = $value['progression'] ?? 0;
        $offset = $value['textOffset'] ?? 0;
        $quote = $value['quote'] ?? '';
        if (!is_int($progression) && !is_float($progression) || !is_int($offset) || !is_string($quote)) {
            return null;
        }
        $locator = new JsonObject([
            'href' => $value['href'],
            'progression' => JsonNumber::double((float) $progression),
            'textOffset' => new JsonNumber((string) $offset),
            'quote' => $quote,
        ]);
        return ReadingState::isValidLocator($locator) ? $locator : null;
    }

    /** A record as the browser gets it. @return array<string, mixed> */
    public static function export(JsonObject $record): array
    {
        $locator = $record->object('locator');
        $out = [
            'locator' => [
                'href' => (string) $locator?->get('href'),
                'progression' => $locator?->get('progression') instanceof JsonNumber ? $locator->get('progression')->toFloat() : 0.0,
                'textOffset' => (int) $locator?->int('textOffset'),
                'quote' => (string) $locator?->get('quote'),
            ],
            'clock' => (int) $record->int('clock'),
            'deviceId' => (string) $record->get('deviceId'),
        ];
        if ($record->has('from')) {
            $out['from'] = (string) $record->get('from');
        }
        if ($record->has('id')) {
            $out = ['id' => (string) $record->get('id'), 'title' => (string) $record->get('title')] + $out;
        }
        return $out;
    }

    private function nextClock(): int
    {
        $now = ($this->nowMillis)();
        try {
            $max = (int) $this->pdo->query("SELECT COALESCE(MAX(CAST(json_extract(record_json, '$.clock') AS INTEGER)), 0) FROM reading_record")->fetchColumn();
            return max($now, $max + 1);
        } catch (\PDOException) {
            return $this->state()->nextClock($now);
        }
    }

    /** @return list<JsonObject> */
    private function records(string $kind, string $bookId): array
    {
        $stmt = $this->pdo->prepare('SELECT record_json FROM reading_record WHERE kind = ? AND book_id = ? ORDER BY id');
        $stmt->execute([$kind, $bookId]);
        return array_map(static fn (string $json): JsonObject => Json::decodeObject($json), $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}

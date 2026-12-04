<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Security\LibraryKey;
use PDO;

/**
 * The person's conversations with the AI (migration 018): beside a book's
 * covers or details, beside the covers or details of several books, and in
 * the reader. Each holds what the page shows (what was asked, answered and
 * drawn) and the work still to do, which runs on the server whether the page
 * is open or not (Api\AiConversationController).
 *
 * A conversation is sealed with the library's public key, like the covers
 * the AI draws: anything on the server can write it, and only a signed-in
 * session opens it. Its kind, books, status and progress stay readable, for
 * the list and for the progress shown in the header.
 */
final class Conversations
{
    public const KINDS = ['covers', 'series-covers', 'metadata', 'batch', 'reader', 'edit', 'library'];
    /** How many conversations an account keeps: past that, the oldest that are not working go. */
    public const MAX = 200;
    /** A process that has not beaten for this long was stopped by the server. */
    public const RUNNER_GONE = 120;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * A new conversation, sealed.
     *
     * @param list<string> $bookIds
     */
    public function create(string $kind, array $bookIds, array $state, string $publicKey, int $now): string
    {
        $id = bin2hex(random_bytes(16));
        $meta = self::meta($state);
        $this->pdo->prepare('INSERT INTO ai_conversation (id, kind, book_ids, status, progress, state, summary, created_at, updated_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $kind, self::books($bookIds), $meta['status'], $meta['progress'], self::seal($state, $publicKey), self::seal($meta['summary'], $publicKey), $now, $now, $now]);
        $this->trim();
        return $id;
    }

    /**
     * The newest conversation of this kind about exactly these books, if any.
     *
     * @param list<string> $bookIds
     */
    public function find(string $kind, array $bookIds): ?string
    {
        $statement = $this->pdo->prepare('SELECT id FROM ai_conversation WHERE kind = ? AND book_ids = ? ORDER BY updated_at DESC, created_at DESC LIMIT 1');
        $statement->execute([$kind, self::books($bookIds)]);
        $id = $statement->fetchColumn();
        return is_string($id) ? $id : null;
    }

    /**
     * A conversation, opened.
     *
     * @return array{id: string, kind: string, bookIds: list<string>, status: string, progress: array, state: array, createdAt: int, updatedAt: int, seenAt: int}|null
     */
    public function get(string $id, LibraryKey $key): ?array
    {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        $state = self::open((string) $row['state'], $key);
        return $state === null ? null : self::shape($row) + ['state' => $state];
    }

    /**
     * Changes a conversation while no one else can: reads it, gives its state
     * to $change, and writes what comes back, in one transaction. Null when
     * the conversation is gone.
     *
     * @param callable(array): array $change
     * @return array{id: string, kind: string, bookIds: list<string>, status: string, progress: array, state: array, createdAt: int, updatedAt: int, seenAt: int}|null
     */
    public function change(string $id, LibraryKey $key, callable $change, int $now): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->row($id);
            $state = $row === null ? null : self::open((string) $row['state'], $key);
            if ($row === null || $state === null) {
                $this->pdo->exec('COMMIT');
                return null;
            }
            $before = self::meta($state);
            $was = $state;
            $state = $change($state);
            if ($state === $was) {
                $this->pdo->exec('COMMIT');
                return self::shape($row) + ['state' => $state];
            }
            $meta = self::meta($state);
            // Only what the list shows dates the conversation: work taken or given back does not.
            $now = $before['status'] === $meta['status'] && $before['summary'] === $meta['summary'] ? (int) $row['updated_at'] : $now;
            $this->pdo->prepare('UPDATE ai_conversation SET status = ?, progress = ?, state = ?, summary = ?, updated_at = ? WHERE id = ?')
                ->execute([$meta['status'], $meta['progress'], self::seal($state, $key->publicKey), self::seal($meta['summary'], $key->publicKey), $now, $id]);
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $error;
        }
        $row['status'] = $meta['status'];
        $row['progress'] = $meta['progress'];
        $row['updated_at'] = $now;
        return self::shape($row) + ['state' => $state];
    }

    /**
     * Makes the summary of a conversation that is not working again with
     * $settle (Work::settle), without dating it: it keeps its place in the
     * list and does not show as new. The new summary; null when the
     * conversation is gone, working or cannot be opened.
     *
     * @param callable(array): array $settle
     */
    public function resummarize(string $id, LibraryKey $key, callable $settle): ?array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $row = $this->row($id);
            $state = $row === null || $row['status'] === 'working' ? null : self::open((string) $row['state'], $key);
            if ($state === null) {
                $this->pdo->exec('COMMIT');
                return null;
            }
            $state = $settle($state);
            $meta = self::meta($state);
            $this->pdo->prepare('UPDATE ai_conversation SET state = ?, summary = ? WHERE id = ?')
                ->execute([self::seal($state, $key->publicKey), self::seal($meta['summary'], $key->publicKey), $id]);
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $error;
        }
        return $meta['summary'];
    }

    /**
     * Every conversation, the newest first, with what its list shows: the
     * last thing said, and whether something came since the person last saw it.
     *
     * @return list<array{id: string, kind: string, bookIds: list<string>, status: string, progress: array, summary: array, createdAt: int, updatedAt: int, seenAt: int}>
     */
    public function list(LibraryKey $key, ?string $status = null): array
    {
        $columns = 'id, kind, book_ids, status, progress, summary, created_at, updated_at, seen_at';
        $statement = $status === null
            ? $this->pdo->query("SELECT $columns FROM ai_conversation ORDER BY updated_at DESC, created_at DESC")
            : $this->pdo->prepare("SELECT $columns FROM ai_conversation WHERE status = ? ORDER BY updated_at DESC, created_at DESC");
        if ($status !== null) {
            $statement->execute([$status]);
        }
        $list = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $summary = $row['summary'] === '' ? [] : self::open((string) $row['summary'], $key);
            $list[] = self::shape($row) + ['summary' => $summary ?? []];
        }
        return $list;
    }

    /** The ids of the conversations whose work is not done, with when they last changed. */
    public function working(): array
    {
        return $this->pdo->query("SELECT id, updated_at FROM ai_conversation WHERE status = 'working'")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public function delete(string $id): bool
    {
        $this->pdo->prepare('DELETE FROM ai_runner WHERE conversation_id = ?')->execute([$id]);
        $statement = $this->pdo->prepare('DELETE FROM ai_conversation WHERE id = ?');
        $statement->execute([$id]);
        return $statement->rowCount() === 1;
    }

    /** The person saw the conversation as it is now. */
    public function seen(string $id, int $now): void
    {
        $this->pdo->prepare('UPDATE ai_conversation SET seen_at = MAX(?, updated_at) WHERE id = ?')->execute([$now, $id]);
    }

    /** A process working on the conversation says it is still there. */
    public function beat(string $runner, string $conversation, int $now, ?int $pid = null): void
    {
        $this->pdo->prepare('INSERT INTO ai_runner (id, conversation_id, pid, beat_at) VALUES (?, ?, ?, ?)
            ON CONFLICT (id) DO UPDATE SET beat_at = excluded.beat_at')->execute([$runner, $conversation, $pid, $now]);
    }

    /** A process is done with the conversation. */
    public function leave(string $runner): void
    {
        $this->pdo->prepare('DELETE FROM ai_runner WHERE id = ?')->execute([$runner]);
    }

    /**
     * The processes still working on the conversation; the ones the server
     * stopped are forgotten.
     *
     * @return list<string>
     */
    public function runners(string $conversation, int $now): array
    {
        $statement = $this->pdo->prepare('SELECT id, pid, beat_at FROM ai_runner WHERE conversation_id = ?');
        $statement->execute([$conversation]);
        $live = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $silent = $now - (int) $row['beat_at'];
            $pid = (int) ($row['pid'] ?? 0);
            // Where the server shows its processes (Linux), a stopped one is seen sooner.
            $gone = $silent > self::RUNNER_GONE || ($pid > 0 && $silent > 20 && @is_dir('/proc/self') && !@file_exists('/proc/' . $pid));
            if ($gone) {
                $this->leave((string) $row['id']);
            } else {
                $live[] = (string) $row['id'];
            }
        }
        return $live;
    }

    /** What the columns left readable say, from the state's meta: its status, progress and summary. */
    private static function meta(array $state): array
    {
        $meta = is_array($state['meta'] ?? null) ? $state['meta'] : [];
        return [
            'status' => ($meta['status'] ?? 'idle') === 'working' ? 'working' : 'idle',
            'progress' => json_encode(is_array($meta['progress'] ?? null) ? $meta['progress'] : new \stdClass(), JSON_THROW_ON_ERROR),
            'summary' => is_array($meta['summary'] ?? null) ? $meta['summary'] : [],
        ];
    }

    /** The oldest conversations that are not working go, past MAX. */
    private function trim(): void
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM ai_conversation')->fetchColumn();
        if ($count > self::MAX) {
            $this->pdo->prepare("DELETE FROM ai_conversation WHERE id IN (SELECT id FROM ai_conversation WHERE status != 'working' ORDER BY updated_at ASC LIMIT ?)")
                ->execute([$count - self::MAX]);
        }
    }

    /** @param list<string> $bookIds */
    private static function books(array $bookIds): string
    {
        $ids = array_values(array_unique(array_map('strval', $bookIds)));
        sort($ids);
        return json_encode($ids, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ai_conversation WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private static function shape(array $row): array
    {
        $books = json_decode((string) $row['book_ids'], true);
        $progress = json_decode((string) $row['progress'], true);
        return [
            'id' => (string) $row['id'],
            'kind' => (string) $row['kind'],
            'bookIds' => is_array($books) ? array_values(array_filter($books, 'is_string')) : [],
            'status' => (string) $row['status'],
            'progress' => is_array($progress) ? $progress : [],
            'createdAt' => (int) $row['created_at'],
            'updatedAt' => (int) $row['updated_at'],
            'seenAt' => (int) $row['seen_at'],
        ];
    }

    private static function seal(array $value, string $publicKey): string
    {
        return base64_encode(sodium_crypto_box_seal(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $publicKey));
    }

    private static function open(string $sealed, LibraryKey $key): ?array
    {
        $raw = base64_decode($sealed, true);
        $opened = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        $value = $opened === false ? null : json_decode($opened, true);
        return is_array($value) ? $value : null;
    }
}

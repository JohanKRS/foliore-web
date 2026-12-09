<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Ai\Conversations;
use Foliore\Ai\Work\CoversWork;
use Foliore\Ai\Work\EditWork;
use Foliore\Ai\Work\LibraryWork;
use Foliore\Ai\Work\SeriesWork;
use Foliore\Ai\Work\Work;
use Foliore\App;
use Foliore\Background\Heartbeat;
use Foliore\Background\Jobs;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\CoverHistory;
use Foliore\Metadata\Fields;
use Foliore\Metadata\Languages;
use Foliore\Security\LibraryKey;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;

/**
 * The person's conversations with the AI, whose work goes on on the server
 * when the page is closed (Ai\Conversations, Ai\Work): the list, one
 * conversation as the page shows it, what the person does in it, and the
 * processes that do its work (ai/conversation-run, a background request of
 * its own). A process the server stopped is seen when the page asks, and
 * its work is taken up again.
 */
final class AiConversationController
{
    /** The most books a conversation is about: a series, or the books of a batch. */
    public const MAX_BOOKS = 200;

    public function __construct(private readonly App $app)
    {
    }

    /** Every conversation, the newest first; the work of the ones that are working is taken up again where it stopped. */
    public function list(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $kick = [];
        foreach (array_keys($this->conversations()->working()) as $id) {
            [$part] = $this->revive($request, (string) $id, $key);
            $kick += $part;
        }
        $conversations = $this->conversations();
        $list = $conversations->list($key);
        // A summary made before the list showed what it shows now is made again, once.
        foreach ($list as $index => $conversation) {
            $work = Work::for($conversation['kind']);
            if ($conversation['status'] !== 'working' && $work->outdated($conversation['summary'])) {
                $list[$index]['summary'] = $conversations->resummarize($conversation['id'], $key, $work->settle(...)) ?? $conversation['summary'];
            }
        }
        // The covers the person deleted since are left out of the pile (the books' own covers stand in when none is left).
        $drawn = [];
        foreach ($list as $conversation) {
            array_push($drawn, ...array_values(array_filter((array) ($conversation['summary']['covers'] ?? []), 'is_string')));
        }
        if ($drawn !== []) {
            $kept = CoverHistory::kept($this->app->pdo(), $drawn);
            foreach ($list as $index => $conversation) {
                if (is_array($conversation['summary']['covers'] ?? null)) {
                    $list[$index]['summary']['covers'] = array_values(array_filter($conversation['summary']['covers'], static fn (mixed $id): bool => is_string($id) && isset($kept[$id])));
                }
            }
        }
        return Response::json(['conversations' => $list, 'kick' => (object) $kick]);
    }

    /** One conversation as the page shows it; with seen, the person saw it as it is now. */
    public function get(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = $request->json();
        $id = self::id($data['id'] ?? null);
        [$kick, $found] = $this->revive($request, $id, $key);
        if (($data['seen'] ?? false) === true) {
            $now = $this->app->now();
            $this->conversations()->seen($id, $now);
            if ($found !== null) {
                $found['seenAt'] = max($now, $found['updatedAt']);
            }
        }
        return Response::json(['conversation' => $this->shown($id, $key, $found), 'kick' => (object) $kick]);
    }

    /**
     * What a device (Foliore for Kindle) may do in a conversation: it only
     * talks, about the library (a message, or stopping the answer) and about
     * the book it reads (the conversation kept as it has it). It applies
     * nothing to the books and starts no other work.
     */
    private const DEVICE_ACTIONS = ['library' => ['ask', 'stop'], 'reader' => ['save']];

    private static function allowed(array $session, string $kind, string $action): void
    {
        if ($session['kind'] === Sessions::DEVICE && !in_array($action, self::DEVICE_ACTIONS[$kind] ?? [], true)) {
            throw new HttpError(403, 'not_for_devices', 'A device cannot do this.');
        }
    }

    /** The newest conversation of a kind about exactly these books, to go on with it; null when there is none. */
    public function find(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = $request->json();
        $kind = self::kind($data);
        $id = $this->conversations()->find($kind, self::bookIds($data, $kind));
        if ($id === null) {
            return Response::json(['conversation' => null, 'kick' => (object) []]);
        }
        [$kick, $found] = $this->revive($request, $id, $key);
        return Response::json(['conversation' => $this->shown($id, $key, $found), 'kick' => (object) $kick]);
    }

    /**
     * What the person did in a conversation (asked for covers, wrote,
     * stopped, applied what it brought…); without an id, in a new one about
     * these books. The work it makes starts at once, in processes of its own.
     */
    public function act(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = self::checked($request->json());
        $action = Guard::string($data, 'action', 32);
        $conversations = $this->conversations();
        $now = $this->app->now();
        if (($data['id'] ?? null) === null) {
            if ($action === 'applied') {
                throw new HttpError(404, 'conversation_not_found');
            }
            $kind = self::kind($data);
            self::allowed($session, $kind, $action);
            $bookIds = self::bookIds($data, $kind);
            $hashes = (new Books($this->app->pdo()))->contentHashes($bookIds);
            foreach ($bookIds as $bookId) {
                if (!isset($hashes[$bookId])) {
                    throw new HttpError(404, 'book_not_found');
                }
            }
            $work = Work::for($kind);
            $id = $conversations->create($kind, $bookIds, $work->settle($work->fresh(['bookIds' => $bookIds] + $data)), $key->publicKey, $now);
        } else {
            $id = self::id($data['id']);
            $meta = $this->metaOf($id);
            if ($meta === null) {
                throw new HttpError(404, 'conversation_not_found');
            }
            $kind = $meta['kind'];
            self::allowed($session, $kind, $action);
        }
        $work = Work::for($kind);
        // What the person applied from it is kept with it, whatever the AI is doing.
        $changed = $kind === 'library' && in_array($action, ['apply', 'undo'], true)
            ? $this->libraryChanges($id, $key, $action, $data, $now)
            : $conversations->change($id, $key, static fn (array $state): array => $action === 'applied'
                ? $work->markApplied($state, $data)
                : $work->act($state, $action, $data), $now);
        if ($changed === null) {
            throw new HttpError(404, 'conversation_not_found');
        }
        $conversations->seen($id, $now);
        $changed['seenAt'] = max($now, $changed['updatedAt']);
        $kick = [];
        if ($changed['status'] === 'working' && $kind !== 'reader') {
            [$kick, $changed] = $this->revive($request, $id, $key);
        }
        return Response::json(['conversation' => $this->shown($id, $key, $changed), 'kick' => (object) $kick]);
    }

    /**
     * Saves in the books the changes the person chose of an answer in the
     * conversation about the library (apply), or puts back what they were
     * (undo): all the books in one transaction, then the conversation keeps
     * what each field was. A field changed again since is left as it is
     * now, and a book gone from the library is skipped.
     */
    private function libraryChanges(string $id, LibraryKey $key, string $action, array $data, int $now): ?array
    {
        $conversations = $this->conversations();
        $found = $conversations->get($id, $key) ?? throw new HttpError(404, 'conversation_not_found');
        $work = new LibraryWork();
        [$entry, $chosen] = $work->changesOf($found['state'], $data);
        if (($action === 'apply') !== ($entry['applied'] === null)) {
            throw new HttpError(409, 'conflict', $action === 'apply' ? 'These changes were applied already.' : 'These changes are not applied.');
        }
        $pdo = $this->app->pdo();
        $books = new Books($pdo);
        $editor = LibraryController::editorFor($this->app);
        $indices = $action === 'apply' ? $chosen : $entry['applied'];
        $byBook = [];
        foreach ($indices as $index) {
            $byBook[$entry['changes'][$index]['bookId']][$index] = $entry['changes'][$index];
        }
        $previous = Database::transaction($pdo, static function () use ($action, $byBook, $books, $editor, $entry): array {
            $previous = [];
            foreach ($byBook as $bookId => $changes) {
                $item = $books->get((string) $bookId);
                if ($item === null || $item['book']['trashedAt'] !== null) {
                    continue;
                }
                $draft = $item['metadata'];
                $touched = [];
                foreach ($changes as $index => $change) {
                    $field = $change['field'];
                    if ($action === 'apply') {
                        $previous[$index] = ['was' => $draft[$field] ?? null];
                        $draft[$field] = $change['to'];
                        $touched[] = $index;
                    } elseif (isset($entry['previous'][$index]) && self::same($draft[$field] ?? null, $entry['previous'][$index]['set'] ?? null)) {
                        $draft[$field] = $entry['previous'][$index]['was'];
                        $touched[] = $index;
                    }
                }
                if ($touched === []) {
                    continue;
                }
                $saved = $editor->updateMetadata((string) $bookId, $draft)['metadata'];
                if ($action === 'apply') {
                    foreach ($touched as $index) {
                        $previous[$index]['set'] = $saved[$changes[$index]['field']] ?? null;
                    }
                }
            }
            return $previous;
        });
        if ($action === 'apply' && $previous === []) {
            throw new HttpError(404, 'book_not_found');
        }
        $applied = array_keys($previous);
        sort($applied);
        return $conversations->change($id, $key, static fn (array $state): array => $work->recorded($state, $entry['key'], $applied, $action === 'apply' ? $previous : null), $now);
    }

    /** Whether a field still has the value it was given (a series number may come back as a whole number). */
    private static function same(mixed $now, mixed $set): bool
    {
        if ((is_int($now) || is_float($now)) && (is_int($set) || is_float($set))) {
            return (float) $now === (float) $set;
        }
        return $now === $set;
    }

    /**
     * What drew one cover (of a series' set, or one version of a book), as the
     * image model got it: the prompt word for word and the images that went
     * with it. Kept with the conversation, and asked for only when opened.
     */
    public function prompt(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $data = $request->json();
        $found = $this->conversations()->get(self::id($data['id'] ?? null), $key);
        if ($found === null) {
            throw new HttpError(404, 'conversation_not_found');
        }
        $option = $data['option'] ?? null;
        if (is_string($option) && $option !== '') {
            $sent = match ($found['kind']) {
                'covers' => (new CoversWork())->promptOf($found['state'], $option),
                'edit' => (new EditWork())->promptOfOption($found['state'], $option),
                default => null,
            };
        } else {
            $set = $data['set'] ?? null;
            $book = $data['book'] ?? null;
            $sent = !is_string($set) || !is_string($book) ? null : match ($found['kind']) {
                'series-covers' => (new SeriesWork())->promptOf($found['state'], $set, $book),
                'edit' => (new EditWork())->promptOf($found['state'], $set, $book),
                default => null,
            };
        }
        if ($sent === null) {
            throw new HttpError(404, 'not_found');
        }
        return Response::json(['sent' => $sent]);
    }

    /** Conversations the person saw as they are now without opening them (the phone's bar, put away). */
    public function seen(Request $request): Response
    {
        Guard::session($this->app, $request);
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > Conversations::MAX) {
            throw new HttpError(400, 'invalid_field', 'ids must list the conversations seen.', ['field' => 'ids']);
        }
        $clean = array_map([self::class, 'id'], $ids);
        $now = $this->app->now();
        $conversations = $this->conversations();
        if ($clean !== []) {
            \Foliore\Storage\Database::transaction($this->app->pdo(), static function () use ($clean, $conversations, $now): void {
                foreach ($clean as $id) {
                    $conversations->seen($id, $now);
                }
            });
        }
        return Response::json(['ok' => true]);
    }

    /** Deletes a conversation; its work ends with it. */
    public function delete(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->conversations()->delete(self::id($request->json()['id'] ?? null));
        return Response::json(['ok' => true]);
    }

    /**
     * A process that works on a conversation (a background request): takes
     * its items one by one until none is left that it can do now, and puts
     * what each brought into it. It beats while it works, so the page sees
     * when the server stopped it.
     */
    public function run(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $id = self::id($request->json()['id'] ?? null);
        $conversations = $this->conversations();
        $found = $conversations->get($id, $key);
        if ($found === null) {
            return Response::json(['done' => true]);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $work = Work::for($found['kind']);
        $runner = bin2hex(random_bytes(8));
        $pid = getmypid() ?: null;
        $beat = fn () => $conversations->beat($runner, $id, $this->app->now(), $pid);
        $beat();
        $outer = Heartbeat::current();
        Heartbeat::set(static function () use ($outer, $beat): void {
            if ($outer !== null) {
                $outer();
            }
            $beat();
        });
        $ai = new AiController($this->app);
        $ask = static fn (string $route, array $body): array => $ai->answer($route, $body, $session);
        try {
            while (true) {
                $item = null;
                $live = [];
                $claimed = $conversations->change($id, $key, function (array $state) use ($work, $runner, $conversations, $id, &$item, &$live): array {
                    [$state, $item] = $work->claim($state, $runner);
                    $live = $conversations->runners($id, $this->app->now());
                    return $state;
                }, $this->app->now());
                if ($claimed === null || $item === null) {
                    break;
                }
                // More can be done at once than processes are at it: another one starts, where the server has them.
                if ($work->wanted($claimed['state']) > count($live)) {
                    (new Jobs($this->app))->launch($request, 'ai/conversation-run', ['id' => $id]);
                }
                try {
                    $result = $work->execute($item, $claimed['state'], $ask);
                    $failure = null;
                } catch (\Throwable $error) {
                    $result = null;
                    $failure = Work::failure($error);
                }
                $beat();
                $taken = $item;
                $done = $conversations->change($id, $key, static fn (array $state): array => $work->finish($state, $taken['id'], $result, $failure, $runner), $this->app->now());
                if ($done === null) {
                    break;
                }
            }
        } finally {
            Heartbeat::set($outer);
            $conversations->leave($runner);
        }
        return Response::json(['done' => true]);
    }

    /**
     * Work taken by processes the server stopped is given back, and as many
     * processes start as the work can use: in processes of their own where
     * the server has them; the others are the page's to start (kick).
     *
     * @return array{0: array<string, int>, 1: ?array} kick map and the decrypted conversation if loaded
     */
    private function revive(Request $request, string $id, LibraryKey $key): array
    {
        $meta = $this->metaOf($id);
        if ($meta === null || $meta['kind'] === 'reader' || $meta['status'] !== 'working') {
            return [[], null];
        }
        $conversations = $this->conversations();
        $work = Work::for($meta['kind']);
        $live = [];
        $changed = $conversations->change($id, $key, function (array $current) use ($conversations, $id, $work, &$live): array {
            $live = $conversations->runners($id, $this->app->now());
            return $work->release($current, $live);
        }, $this->app->now());
        if ($changed === null) {
            return [[], null];
        }
        $wanted = $work->wanted($changed['state']) - count($live);
        $jobs = new Jobs($this->app);
        for ($started = 0; $started < $wanted; $started++) {
            if (!$jobs->launch($request, 'ai/conversation-run', ['id' => $id])) {
                return [[$id => $wanted - $started], $started > 0 ? null : $changed];
            }
        }
        return [[], $started > 0 ? null : $changed];
    }

    /** The conversation as the page shows it. */
    private function shown(string $id, LibraryKey $key, ?array $loaded = null): array
    {
        $found = $loaded ?? $this->conversations()->get($id, $key) ?? throw new HttpError(404, 'conversation_not_found');
        $state = $found['state'];
        unset($found['state']);
        return $found + ['view' => Work::for($found['kind'])->view($state)];
    }

    /** @return array{kind: string, status: string}|null */
    private function metaOf(string $id): ?array
    {
        $statement = $this->app->pdo()->prepare('SELECT kind, status FROM ai_conversation WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : ['kind' => (string) $row['kind'], 'status' => (string) $row['status']];
    }

    private function conversations(): Conversations
    {
        return new Conversations($this->app->pdo());
    }

    /** What the page sent, with the details of the book in the shape the app keeps, and the language it shows. */
    private static function checked(array $data): array
    {
        if (array_key_exists('metadata', $data)) {
            if (!is_array($data['metadata'])) {
                throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
            }
            $data['metadata'] = Fields::sanitize($data['metadata']);
        }
        if (array_key_exists('uiLanguage', $data)) {
            $shown = is_string($data['uiLanguage']) ? Languages::code(mb_substr($data['uiLanguage'], 0, 32)) : null;
            $data['uiLanguage'] = $shown ?? 'en';
        }
        return $data;
    }

    private static function id(mixed $id): string
    {
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new HttpError(404, 'conversation_not_found');
        }
        return $id;
    }

    private static function kind(array $data): string
    {
        $kind = $data['kind'] ?? null;
        if (!in_array($kind, Conversations::KINDS, true)) {
            throw new HttpError(400, 'invalid_field', 'Unknown kind of conversation.', ['field' => 'kind']);
        }
        return $kind;
    }

    /**
     * The books a conversation is about; none for the one about the whole library.
     *
     * @return list<string>
     */
    private static function bookIds(array $data, string $kind): array
    {
        if ($kind === 'library') {
            return [];
        }
        $ids = [];
        foreach (is_array($data['bookIds'] ?? null) ? $data['bookIds'] : [] as $id) {
            if (is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) === 1 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($ids === [] || count($ids) > self::MAX_BOOKS) {
            throw new HttpError(400, 'invalid_field', 'bookIds must list the conversation\'s books.', ['field' => 'bookIds']);
        }
        return $ids;
    }
}

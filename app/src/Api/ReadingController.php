<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Json\JsonObject;
use Foliore\Library\Reading;
use Foliore\Storage\Database;

/**
 * The reader's positions and bookmarks, in the Foliore app's records. The
 * reader saves its position as the person reads and as they leave the book;
 * a position read without a connection comes later, with the time it was taken.
 */
final class ReadingController
{
    public function __construct(private readonly App $app)
    {
    }

    /** GET reading?id=: where the book was left and its bookmarks. */
    public function show(Request $request): Response
    {
        Guard::session($this->app, $request);
        $book = $this->book($request->query['id'] ?? null);
        return Response::json($this->view($book));
    }

    /**
     * The reader moved through the book (locator), or only measured where it
     * is after laying the chapter out (fraction, for the library's progress).
     * at: when a position read offline was taken, in epoch milliseconds.
     * contentHash: the text it was read in; a place in a file the book no
     * longer has (it was replaced) is not kept, only the time read.
     * The answer has the clock of the position the server now keeps (null
     * without one), so that an open reader can tell a place saved later by
     * another browser from its own.
     */
    public function position(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $from = Reading::from((string) $session['kind'], $request->userAgent());
        $save = function () use ($book, $data, $from): array {
            $saved = $this->save($book, $data, $from);
            $kept = $this->reading()->position($book['id'], $book['originalHashSha256']);
            return ['saved' => $saved, 'clock' => $kept === null ? null : (int) $kept->int('clock')];
        };
        if (!array_key_exists('reportId', $data)) {
            return Response::json($save());
        }
        $id = $data['reportId'];
        if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            throw new HttpError(400, 'invalid_field', 'Invalid reading report ID.', ['field' => 'reportId']);
        }
        $pdo = $this->app->pdo();
        return Response::json(Database::transaction($pdo, static function () use ($pdo, $book, $id, $save): array {
            $find = $pdo->prepare('SELECT saved, clock FROM reading_report WHERE book_id = ? AND report_id = ?');
            $find->execute([$book['id'], $id]);
            $receipt = $find->fetch();
            if ($receipt !== false) {
                return ['saved' => (bool) $receipt['saved'], 'clock' => $receipt['clock'] === null ? null : (int) $receipt['clock']];
            }
            $answer = $save();
            $pdo->prepare('INSERT INTO reading_report (book_id, report_id, saved, clock) VALUES (?, ?, ?, ?)')
                ->execute([$book['id'], $id, (int) $answer['saved'], $answer['clock']]);
            return $answer;
        }));
    }

    /**
     * POST reading/finished { ids, finished }: marks books read, or not read
     * (which takes their progress and place away). Answers with each book's
     * reading activity as the library lists it.
     */
    public function finished(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        if (!is_bool($data['finished'] ?? null)) {
            throw new HttpError(400, 'invalid_field', 'finished must be true or false.', ['field' => 'finished']);
        }
        return $this->mark($data['ids'] ?? null, $data['finished'] ? 'read' : 'unread');
    }

    /**
     * POST reading/status { ids, status }: marks books read, abandoned
     * (started and left: they keep their place) or unread (their progress and
     * place go). Answers as reading/finished.
     */
    public function status(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $status = $data['status'] ?? null;
        if (!in_array($status, self::STATUSES, true)) {
            throw new HttpError(400, 'invalid_field', 'status must be read, abandoned or unread.', ['field' => 'status']);
        }
        return $this->mark($data['ids'] ?? null, $status);
    }

    /** What a book can be marked, by hand. */
    public const STATUSES = ['read', 'abandoned', 'unread'];

    private function mark(mixed $ids, string $status): Response
    {
        if (!is_array($ids) || $ids === [] || count($ids) > 10000) {
            throw new HttpError(400, 'invalid_field', 'ids must be a list of books.', ['field' => 'ids']);
        }
        $bookIds = [];
        foreach (array_values($ids) as $id) {
            if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
                throw new HttpError(404, 'book_not_found');
            }
            $bookIds[] = $id;
        }
        $hashes = (new Books($this->app->pdo()))->contentHashes($bookIds);
        $books = [];
        foreach ($bookIds as $id) {
            if (!isset($hashes[$id])) {
                throw new HttpError(404, 'book_not_found');
            }
            $books[] = ['id' => $id, 'originalHashSha256' => $hashes[$id]];
        }
        $reading = $this->reading();
        Database::transaction($this->app->pdo(), function () use ($books, $reading, $status): void {
            foreach ($books as $book) {
                match ($status) {
                    'read' => $reading->markFinished($book['id'], $book['originalHashSha256']),
                    'abandoned' => $reading->markAbandoned($book['id'], $book['originalHashSha256']),
                    default => $reading->markUnread($book['id']),
                };
            }
        });
        $activity = $reading->activity($hashes);
        $out = [];
        foreach ($books as $book) {
            $out[$book['id']] = $activity[$book['id']] ?? null;
        }
        return Response::json(['reading' => $out]);
    }

    /**
     * POST reading/read-on { id, readOn }: when the reading of a book read
     * ended, a day the person chose (epoch milliseconds), or null for no known
     * date. Answers with the book's reading activity as the library lists it.
     */
    public function readOn(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $readOn = $data['readOn'] ?? null;
        // A day chosen in a time zone ahead of the server's may be its tomorrow.
        if (!array_key_exists('readOn', $data) || $readOn !== null && (!is_int($readOn) || $readOn <= 0 || $readOn > $this->app->nowMillis() + 86_400_000)) {
            throw new HttpError(400, 'invalid_field', 'The date read is not valid.', ['field' => 'readOn']);
        }
        $reading = $this->reading();
        if (!$reading->setReadOn($book['id'], $readOn)) {
            throw new HttpError(409, 'not_read', 'The book is not marked read.');
        }
        return Response::json(['reading' => $reading->activityOf($book['id'], $book['originalHashSha256'])]);
    }

    /**
     * GET stats: what the statistics page needs besides the library's list,
     * the hours spent reading: [epoch hour (UTC), book id, seconds], oldest first.
     */
    public function stats(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['time' => $this->reading()->time()]);
    }

    public function addBookmark(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
        $this->reading()->addBookmark($book['id'], $book['originalHashSha256'], $this->locator($data['locator'] ?? null), $title);
        return Response::json(['bookmarks' => $this->bookmarks($book)]);
    }

    public function deleteBookmark(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $id = Guard::string($data, 'bookmark', 128);
        $reading = $this->reading();
        foreach ($reading->bookmarks($book['id'], $book['originalHashSha256']) as $bookmark) {
            if ($bookmark->get('id') === $id) {
                $reading->deleteBookmark($id);
            }
        }
        return Response::json(['bookmarks' => $this->bookmarks($book)]);
    }

    /**
     * Saves the position and the progress a request carries; both are optional.
     *
     * @param array{id: string, originalHashSha256: string} $book
     * @param array<string, mixed> $data
     */
    private function save(array $book, array $data, ?string $from = null): bool
    {
        $reading = $this->reading();
        $locator = isset($data['locator']) ? $this->locator($data['locator']) : null;
        $fraction = $data['fraction'] ?? null;
        if ($fraction !== null && (!is_int($fraction) && !is_float($fraction) || $fraction < 0 || $fraction > 1)) {
            throw new HttpError(400, 'invalid_field', 'The reading progress is not valid.', ['field' => 'fraction']);
        }
        $at = $data['at'] ?? null;
        // The Kindle's 32-bit JSON writes a time in ms as a decimal (1796588296000.0) before Foliore for Kindle 0.3.4.
        if (is_float($at) && $at === floor($at) && $at > 0 && $at < 2 ** 53) {
            $at = (int) $at;
        }
        if ($at !== null && (!is_int($at) || $at <= 0)) {
            throw new HttpError(400, 'invalid_field', 'The time of the reading position is not valid.', ['field' => 'at']);
        }
        $seconds = $data['seconds'] ?? null;
        if ($seconds !== null && (!is_int($seconds) || $seconds < 0 || $seconds > Reading::MAX_REPORTED_SECONDS)) {
            throw new HttpError(400, 'invalid_field', 'The reading time is not valid.', ['field' => 'seconds']);
        }
        $text = $data['contentHash'] ?? null;
        if ($text !== null && !is_string($text)) {
            throw new HttpError(400, 'invalid_field', 'The book\'s content hash is not valid.', ['field' => 'contentHash']);
        }
        if ($text !== null && $text !== $book['originalHashSha256']) {
            // Read in the book's file before it was replaced: the place and the progress were of that text.
            $locator = null;
            $fraction = null;
        }
        $saved = $locator !== null && $reading->savePosition($book['id'], $book['originalHashSha256'], $locator, $at, $from);
        if ($fraction !== null) {
            $reading->saveProgress($book['id'], $book['originalHashSha256'], (float) $fraction);
        }
        if ($seconds !== null) {
            $reading->addTime($book['id'], $seconds, $at);
        }
        return $saved;
    }

    /** @param array{id: string, originalHashSha256: string} $book */
    private function view(array $book): array
    {
        return $this->stateOf($book['id'], $book['originalHashSha256']);
    }

    /**
     * Where the book was left and its bookmarks, as GET reading answers (the
     * reader also gets them with books/read).
     *
     * @return array{contentHash: string, position: ?array, bookmarks: list<array>}
     */
    public function stateOf(string $bookId, string $contentHash): array
    {
        $position = $this->reading()->position($bookId, $contentHash);
        $exported = $position === null ? null : Reading::export($position);
        return ['contentHash' => $contentHash, 'position' => $exported, 'bookmarks' => $this->bookmarks(['id' => $bookId, 'originalHashSha256' => $contentHash])];
    }

    /** @param array{id: string, originalHashSha256: string} $book */
    private function bookmarks(array $book): array
    {
        return array_map([Reading::class, 'export'], $this->reading()->bookmarks($book['id'], $book['originalHashSha256']));
    }

    /** @return array{id: string, originalHashSha256: string} */
    private function book(mixed $id): array
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
            throw new HttpError(404, 'book_not_found');
        }
        $hash = (new Books($this->app->pdo()))->contentHash($id);
        if ($hash === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return ['id' => $id, 'originalHashSha256' => $hash];
    }

    private function locator(mixed $value): JsonObject
    {
        $locator = Reading::locator($value);
        if ($locator === null) {
            throw new HttpError(400, 'invalid_field', 'The reading position is not valid.', ['field' => 'locator']);
        }
        return $locator;
    }

    private function reading(): Reading
    {
        return new Reading($this->app->pdo(), $this->deviceId(), fn (): int => $this->app->nowMillis());
    }

    private function deviceId(): string
    {
        return (string) $this->app->settings()->get('device_id', 'web');
    }
}

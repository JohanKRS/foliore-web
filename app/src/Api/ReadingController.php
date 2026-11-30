<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\Reading;
use Foliore\Security\LibraryKey;
use Foliore\Sync\ReadingChannel;

/**
 * The reader's positions and bookmarks, in the app's records. With Google
 * Drive connected, they also travel by the reading channel: the reader asks
 * for the other devices' files when a book opens (reading/pull) and sends
 * this library's when the person leaves it (reading/leave).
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

    /** Brings the other devices' positions first; a failed pull only means the book opens with what is here. */
    public function pull(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = $this->book($request->json()['id'] ?? null);
        $channel = $this->channel(Guard::libraryKey($this->app, $session));
        $outcome = 'off';
        if ($channel !== null) {
            try {
                $channel->pull();
                $outcome = 'done';
            } catch (\Throwable $error) {
                error_log('[Foliore] reading pull: ' . $error->getMessage());
                $outcome = 'failed';
            }
        }
        return Response::json(['channel' => $outcome] + $this->view($book));
    }

    /**
     * The reader moved through the book (locator), or only measured where it
     * is after laying the chapter out (fraction, for the library's progress).
     */
    public function position(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $saved = $this->save($book, $data);
        return Response::json(['saved' => $saved]);
    }

    /**
     * The person left the book or the page: saves the last position and sends
     * this library's reading file, finishing even if the page is gone.
     */
    public function leave(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $book = $this->book($data['id'] ?? null);
        $saved = $this->save($book, $data);
        ignore_user_abort(true);
        $channel = $this->channel(Guard::libraryKey($this->app, $session));
        $outcome = 'off';
        if ($channel !== null) {
            try {
                $outcome = $channel->push() ? 'sent' : 'unchanged';
            } catch (\Throwable $error) {
                error_log('[Foliore] reading push: ' . $error->getMessage());
                $outcome = 'failed';
            }
        }
        return Response::json(['saved' => $saved, 'channel' => $outcome]);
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
    private function save(array $book, array $data): bool
    {
        $reading = $this->reading();
        $locator = isset($data['locator']) ? $this->locator($data['locator']) : null;
        $fraction = $data['fraction'] ?? null;
        if ($fraction !== null && (!is_int($fraction) && !is_float($fraction) || $fraction < 0 || $fraction > 1)) {
            throw new HttpError(400, 'invalid_field', 'The reading progress is not valid.', ['field' => 'fraction']);
        }
        $saved = $locator !== null && $reading->savePosition($book['id'], $book['originalHashSha256'], $locator);
        if ($fraction !== null) {
            $reading->saveProgress($book['id'], $book['originalHashSha256'], (float) $fraction);
        }
        return $saved;
    }

    /** @param array{id: string, originalHashSha256: string} $book */
    private function view(array $book): array
    {
        $deviceId = $this->deviceId();
        $position = $this->reading()->position($book['id'], $book['originalHashSha256']);
        $exported = null;
        if ($position !== null) {
            $exported = Reading::export($position);
            $exported['own'] = $exported['deviceId'] === $deviceId;
            $exported['deviceName'] = $exported['own'] ? null : (ReadingChannel::deviceNames($this->app->settings())[$exported['deviceId']] ?? null);
        }
        return ['contentHash' => $book['originalHashSha256'], 'position' => $exported, 'bookmarks' => $this->bookmarks($book)];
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
        $book = (new Books($this->app->pdo()))->get($id);
        if ($book === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return ['id' => $book['book']['id'], 'originalHashSha256' => $book['book']['originalHashSha256']];
    }

    private function locator(mixed $value): \Foliore\Sync\JsonObject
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

    /** The channel, when Google Drive is connected and this library was synced. */
    private function channel(LibraryKey $key): ?ReadingChannel
    {
        $settings = $this->app->settings();
        $auth = SyncController::googleAuth($this->app);
        if (!$auth->available() || !$auth->connected() || $settings->get('sync.libraryId') === null) {
            return null;
        }
        $pdo = $this->app->pdo();
        $books = new Books($pdo);
        return new ReadingChannel(
            $pdo,
            SyncController::driveClient($this->app, $auth->accessToken($key)),
            $settings,
            $this->reading(),
            $this->deviceId(),
            'Foliore Web',
            fn (): int => $this->app->nowMillis(),
            static function () use ($books): array {
                $ids = [];
                foreach ($books->all() as $book) {
                    $ids[(string) $book['book']['id']] = true;
                }
                return $ids;
            },
        );
    }
}

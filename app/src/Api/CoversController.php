<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\CoverHistory;
use Foliore\Storage\BlobStore;

/**
 * The cover history ("All covers" in the account menu, "Cover history" on a
 * book): every cover each book has had or could have, to look at, use as
 * the book's cover again, download or delete. The book's own cover is one of
 * them and can't be deleted while it is in use.
 */
final class CoversController
{
    /** Covers deleted in one request, at most. */
    private const MAX_DELETE = 200;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * The covers of one book (book), or of every book in the library, newest
     * first, with the books they belong to and the space they take.
     */
    public function list(Request $request): Response
    {
        Guard::session($this->app, $request);
        $books = new Books($this->app->pdo());
        $history = $this->history();
        $bookId = isset($request->query['book']) ? $this->book($request->query['book'], $books) : null;
        $shelf = $bookId === null ? $books->shelf(true) : [$books->get($bookId)];
        $byId = [];
        foreach ($shelf as $item) {
            $byId[$item['book']['id']] = $item;
            // A cover from before the history began, or set some other way, joins it.
            $cover = $item['book']['coverImagePath'];
            $thumb = $item['book']['coverThumbPath'];
            if ($cover !== null && $thumb !== null && $history->holding($item['book']['id'], $cover) === null) {
                $history->add($item['book']['id'], 'library', $cover, $thumb, 0, 0, $item['book']['updatedAt']);
            }
        }
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $covers = [];
        $total = 0;
        foreach ($history->entries($bookId) as $entry) {
            $item = $byId[$entry['bookId']] ?? null;
            if ($item === null) {
                continue;
            }
            $bytes = ($blobs->info($entry['cover'])['size'] ?? 0) + ($blobs->info($entry['thumb'])['size'] ?? 0);
            $total += $bytes;
            $covers[] = [
                'id' => $entry['id'],
                'bookId' => $entry['bookId'],
                'source' => $entry['source'],
                'width' => $entry['width'] ?: null,
                'height' => $entry['height'] ?: null,
                'bytes' => $bytes,
                'createdAt' => $entry['createdAt'],
                'details' => (object) $entry['details'],
                'current' => $entry['cover'] === $item['book']['coverImagePath'],
            ];
        }
        $listed = [];
        foreach ($byId as $id => $item) {
            if ($bookId !== null || array_filter($covers, static fn (array $cover): bool => $cover['bookId'] === $id) !== []) {
                $listed[] = LibraryController::summary($item);
            }
        }
        return Response::json(['books' => $listed, 'covers' => $covers, 'bytes' => $total]);
    }

    /** One cover of the history, its thumbnail or (size=full) the cover; download=1 saves it. */
    public function image(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $history = $this->history();
        $entry = $history->get(is_string($request->query['id'] ?? null) ? $request->query['id'] : '');
        if ($entry === null) {
            throw new HttpError(404, 'not_found');
        }
        $full = ($request->query['size'] ?? '') === 'full' || isset($request->query['download']);
        $image = (new BlobStore($this->app->pdo(), $this->app->libraryDir()))
            ->readString($full ? $entry['cover'] : $entry['thumb'], Guard::libraryKey($this->app, $session), EpubArchive::ENTRY_BYTES);
        if ($full && $entry['width'] === 0) {
            // Covers from before the history learn their size the first time they are opened.
            [$width, $height] = CoverHistory::size($image);
            $history->setSize($entry['id'], $width, $height);
        }
        $response = new Response(200, $image, 'image/jpeg');
        $response->headers['Cache-Control'] = 'private, max-age=31536000, immutable';
        if (isset($request->query['download'])) {
            $title = (string) ((new Books($this->app->pdo()))->get($entry['bookId'])['metadata']['title'] ?? 'cover');
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $title)) ?: 'cover';
            $response->headers['Content-Disposition'] = "attachment; filename=\"cover.jpg\"; filename*=UTF-8''" . rawurlencode($name . ' - ' . substr($entry['id'], 0, 6) . '.jpg');
        }
        return $response;
    }

    /** Makes a cover of the history the book's cover. */
    public function use(Request $request): Response
    {
        Guard::session($this->app, $request);
        $entry = $this->history()->get(Guard::string($request->json(), 'id', 64));
        if ($entry === null) {
            throw new HttpError(404, 'not_found');
        }
        $book = LibraryController::editorFor($this->app)->useHistoryCover($entry['bookId'], $entry['id']);
        return Response::json(['book' => LibraryController::detail($book, new Books($this->app->pdo()))]);
    }

    /** Deletes covers of the history; the ones books use stay. */
    public function delete(Request $request): Response
    {
        Guard::session($this->app, $request);
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_DELETE) {
            throw new HttpError(400, 'invalid_field', 'ids must be a list of covers.', ['field' => 'ids']);
        }
        $books = new Books($this->app->pdo());
        $history = $this->history();
        $blobs = [];
        $deleted = 0;
        $kept = 0;
        foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
            $entry = $history->get($id);
            if ($entry === null) {
                continue;
            }
            if (($books->get($entry['bookId'])['book']['coverImagePath'] ?? null) === $entry['cover']) {
                $kept++;
                continue;
            }
            array_push($blobs, ...$history->remove($id));
            $deleted++;
        }
        (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->deleteUnused($blobs);
        return Response::json(['deleted' => $deleted, 'inUse' => $kept]);
    }

    /** The cover inside the book's EPUB, added to its history (for books whose cover changed before the history began). */
    public function original(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $bookId = $this->book($request->json()['book'] ?? null, new Books($this->app->pdo()));
        $entry = LibraryController::editorFor($this->app)->keepOriginalCover($bookId, Guard::libraryKey($this->app, $session));
        return Response::json(['cover' => ['id' => $entry['id'], 'source' => $entry['source'], 'createdAt' => $entry['createdAt']]]);
    }

    private function book(mixed $id, Books $books): string
    {
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1 || $books->get($id) === null) {
            throw new HttpError(404, 'book_not_found');
        }
        return $id;
    }

    private function history(): CoverHistory
    {
        $pdo = $this->app->pdo();
        return new CoverHistory($pdo, new BlobStore($pdo, $this->app->libraryDir()));
    }
}

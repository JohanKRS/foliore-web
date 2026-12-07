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
use Foliore\Library\Importer;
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
        $shelf = $bookId === null ? $books->shelfSummaries(true) : [$books->get($bookId)];
        $byId = [];
        foreach ($shelf as $item) {
            if ($item !== null) {
                $byId[$item['book']['id']] = $item;
            }
        }
        $entries = $history->entriesWithSizes($bookId);
        // Track which (bookId, coverBlob) pairs are already in cover_history without N separate holding() queries.
        $held = [];
        foreach ($entries as $entry) {
            $held[$entry['bookId'] . ':' . $entry['cover']] = true;
        }
        $addedMissing = false;
        foreach ($byId as $id => $item) {
            // A cover from before the history began, or set some other way, joins it.
            $cover = $item['book']['coverImagePath'];
            $thumb = $item['book']['coverThumbPath'];
            if ($cover !== null && $thumb !== null && !isset($held[$id . ':' . $cover])) {
                $history->add($id, 'library', $cover, $thumb, 0, 0, $item['book']['updatedAt']);
                $addedMissing = true;
            }
        }
        if ($addedMissing) {
            $entries = $history->entriesWithSizes($bookId);
        }
        $covers = [];
        $booksWithCovers = [];
        $total = 0;
        foreach ($entries as $entry) {
            $item = $byId[$entry['bookId']] ?? null;
            if ($item === null) {
                continue;
            }
            $bytes = $entry['bytes'];
            $total += $bytes;
            $booksWithCovers[$entry['bookId']] = true;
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
            if ($bookId !== null || isset($booksWithCovers[$id])) {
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
        $blob = $full ? $entry['cover'] : $entry['thumb'];
        $etag = '"' . $blob . '"';
        if (!isset($request->query['download']) && !($full && $entry['width'] === 0)) {
            $ifNoneMatch = trim((string) $request->header('If-None-Match'));
            if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
                $response = new Response(304, '', 'image/jpeg');
                $response->headers['ETag'] = $etag;
                $response->headers['Cache-Control'] = 'private, max-age=31536000, immutable';
                return $response;
            }
        }
        $image = (new BlobStore($this->app->pdo(), $this->app->libraryDir()))
            ->readString($blob, Guard::libraryKey($this->app, $session), EpubArchive::ENTRY_BYTES);
        if ($full && $entry['width'] === 0) {
            // Covers from before the history learn their size the first time they are opened.
            [$width, $height] = CoverHistory::size($image);
            $history->setSize($entry['id'], $width, $height);
        }
        $response = new Response(200, $image, 'image/jpeg');
        $response->headers['ETag'] = $etag;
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
        $pdo = $this->app->pdo();
        $books = new Books($pdo);
        $history = $this->history();
        $blobs = [];
        $deleted = 0;
        $kept = 0;
        $bookCovers = [];
        \Foliore\Storage\Database::transaction($pdo, function () use ($ids, $books, $history, $pdo, &$blobs, &$deleted, &$kept, &$bookCovers): void {
            $removeStmt = $pdo->prepare('DELETE FROM cover_history WHERE id = ?');
            foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
                $entry = $history->get($id);
                if ($entry === null) {
                    continue;
                }
                $bookId = $entry['bookId'];
                if (!array_key_exists($bookId, $bookCovers)) {
                    $bookCovers[$bookId] = $books->coverBlob($bookId, true);
                }
                if ($bookCovers[$bookId] === $entry['cover']) {
                    $kept++;
                    continue;
                }
                $removeStmt->execute([$id]);
                array_push($blobs, $entry['cover'], $entry['thumb']);
                $deleted++;
            }
        });
        (new BlobStore($pdo, $this->app->libraryDir()))->deleteUnused($blobs);
        return Response::json(['deleted' => $deleted, 'inUse' => $kept]);
    }

    /**
     * An image sent for a book (pasted, dropped or picked in Edit › Covers),
     * kept in its history as one of its covers, without using it: the book
     * keeps its cover until this one is used (covers/use).
     */
    public function add(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $books = new Books($this->app->pdo());
        $bookId = $this->book($request->query['book'] ?? null, $books);
        if ($books->get($bookId)['book']['trashedAt'] !== null) {
            throw new HttpError(404, 'book_not_found');
        }
        $bytes = $request->binary();
        if ($bytes === '') {
            throw new HttpError(400, 'unreadable_image');
        }
        $now = $this->app->now();
        $kept = $this->history()->keep($bookId, 'uploaded', $bytes, Guard::libraryKey($this->app, $session)->publicKey, $now, Importer::timestamp($now));
        if ($kept === null) {
            throw new HttpError(422, 'unreadable_image');
        }
        $entry = $this->history()->get($kept['id']);
        return Response::json(['cover' => [
            'id' => $entry['id'],
            'bookId' => $bookId,
            'source' => $entry['source'],
            'width' => $entry['width'],
            'height' => $entry['height'],
            'createdAt' => $entry['createdAt'],
            'current' => false,
        ]]);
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

<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubCleaner;
use Foliore\Epub\EpubError;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Library\FileReplacer;
use Foliore\Library\Ratings;
use Foliore\Library\Reading;
use Foliore\Library\Trash;
use Foliore\Metadata\Enricher;
use Foliore\Metadata\HttpFailure;
use Foliore\Security\LibraryKey;
use Foliore\Sharing\Shares;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;
use Foliore\Storage\TempFiles;

/**
 * The library: list, details, edits, covers, downloads and deletion. Files are
 * only ever sent by PHP, decrypted on the way, to a signed-in browser.
 */
final class LibraryController
{
    public function __construct(private readonly App $app)
    {
    }

    /** The books in the library, without the Trash, and how many are in the Trash. */
    public function list(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->deleteExpiredTrash();
        $shelf = new Books($this->app->pdo());
        $books = $shelf->shelfSummaries(true);
        $activity = $this->readingActivity($books);
        return Response::json([
            'books' => array_map(
                static fn (array $item): array => self::summary($item) + ['reading' => $activity[$item['book']['id']] ?? null],
                $books,
            ),
            'trash' => $shelf->trashCount(),
        ]);
    }

    /** The books in the Trash, most recently moved first (docs/trash.md). */
    public function trash(Request $request): Response
    {
        Guard::session($this->app, $request);
        $this->deleteExpiredTrash();
        $books = (new Books($this->app->pdo()))->shelfSummaries(false);
        usort($books, static fn (array $a, array $b): int => Trash::compare((string) $b['book']['trashedAt'], (string) $a['book']['trashedAt']));
        return Response::json([
            'books' => array_map(static fn (array $item): array => self::summary($item) + [
                'deleteAt' => self::deleteAt($item['book']['trashedAt']),
            ], $books),
        ]);
    }

    public function moveToTrash(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['trashed' => $this->editor()->trash($this->bookIds($request->json()['ids'] ?? null))]);
    }

    public function restore(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['restored' => $this->editor()->restore($this->bookIds($request->json()['ids'] ?? null))]);
    }

    public function emptyTrash(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['deleted' => $this->editor()->emptyTrash()]);
    }

    /** When a book in the Trash is deleted by itself, in epoch milliseconds; null for a time that is not one. */
    private static function deleteAt(?string $trashedAt): ?int
    {
        $millis = $trashedAt === null ? null : Trash::millis($trashedAt);
        return $millis === null ? null : $millis + Trash::RETENTION_SECONDS * 1000;
    }

    private function deleteExpiredTrash(): void
    {
        $this->editor()->deleteExpiredTrash();
    }

    public function show(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['book' => self::bookView($this->app, $this->bookId($request->query['id'] ?? null))]);
    }

    /** A book as GET books/get gives it: its details and its reading (progress, when it was last read). */
    public static function bookView(App $app, string $id): array
    {
        $books = new Books($app->pdo());
        $book = $books->get($id);
        if ($book === null) {
            throw new HttpError(404, 'book_not_found');
        }
        $reading = (new Reading($app->pdo(), (string) $app->settings()->get('device_id', 'web'), fn (): int => $app->nowMillis()))
            ->activityOf((string) $book['book']['id'], (string) $book['book']['originalHashSha256']);
        return self::detail($book, $books) + ['reading' => $reading];
    }

    /**
     * Progress read here and when each book was last read, for the grid and
     * "Recently read".
     *
     * @param list<array{book: array<string, mixed>}> $books
     * @return array<string, array{fraction: ?float, lastReadAt: int, finishedAt: ?int, readOn: ?int, abandonedAt: ?int}>
     */
    private function readingActivity(array $books): array
    {
        $hashes = [];
        foreach ($books as $item) {
            $hashes[(string) $item['book']['id']] = (string) $item['book']['originalHashSha256'];
        }
        $deviceId = (string) $this->app->settings()->get('device_id', 'web');
        return (new Reading($this->app->pdo(), $deviceId, fn (): int => $this->app->nowMillis()))->activity($hashes);
    }

    public function update(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $metadata = $data['metadata'] ?? null;
        if (!is_array($metadata)) {
            throw new HttpError(400, 'invalid_field', 'metadata must be an object.', ['field' => 'metadata']);
        }
        $book = $this->editor()->updateMetadata($this->bookId($data['id'] ?? null), $metadata);
        return Response::json(['book' => self::detail($book, new Books($this->app->pdo()))]);
    }

    public function updateBatch(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $patch = $data['patch'] ?? null;
        if (!is_array($patch)) {
            throw new HttpError(400, 'invalid_field', 'patch must be an object.', ['field' => 'patch']);
        }
        return Response::json(['updated' => $this->editor()->updateBatch($this->bookIds($data['ids'] ?? null), $patch)]);
    }

    /**
     * POST books/rating { ids, rating }: gives the books 1 to 5 stars, or takes
     * their rating away (null). Answers with each book's rating.
     */
    public function rate(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $ids = $this->bookIds($data['ids'] ?? null);
        $rating = $data['rating'] ?? null;
        if ($rating !== null && (!is_int($rating) || $rating < Ratings::LOWEST || $rating > Ratings::HIGHEST)) {
            throw new HttpError(400, 'invalid_field', 'rating must be 1 to 5, or null.', ['field' => 'rating']);
        }
        $known = (new Books($this->app->pdo()))->contentHashes($ids);
        foreach ($ids as $id) {
            if (!isset($known[$id])) {
                throw new HttpError(404, 'book_not_found');
            }
        }
        $ratings = new Ratings($this->app->pdo(), fn (): int => $this->app->nowMillis());
        $ratings->set($ids, $rating);
        return Response::json(['ratings' => (object) $ratings->of($ids)]);
    }

    public function delete(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['deleted' => $this->editor()->delete($this->bookIds($request->json()['ids'] ?? null))]);
    }

    public function cover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $full = ($request->query['size'] ?? '') === 'full';
        $blob = (new Books($this->app->pdo()))->coverBlob($this->bookId($request->query['id'] ?? null), $full);
        if ($blob === null) {
            throw new HttpError(404, 'not_found');
        }
        $etag = '"' . $blob . '"';
        $cacheControl = ($request->query['v'] ?? null) === $blob
            ? 'private, max-age=31536000, immutable'
            : 'private, no-cache';
        $ifNoneMatch = trim((string) $request->header('If-None-Match'));
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
            $response = new Response(304, '', 'image/jpeg');
            $response->headers['ETag'] = $etag;
            $response->headers['Cache-Control'] = $cacheControl;
            return $response;
        }
        $image = $this->blobs()->readString($blob, Guard::libraryKey($this->app, $session), EpubArchive::ENTRY_BYTES);
        $response = new Response(200, $image, 'image/jpeg');
        $response->headers['ETag'] = $etag;
        // Immutable only when the address carries the served cover's version.
        $response->headers['Cache-Control'] = $cacheControl;
        return $response;
    }

    public function uploadCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $bytes = $request->binary();
        if ($bytes === '') {
            throw new HttpError(400, 'unreadable_image');
        }
        $book = $this->editor()->replaceCover($this->bookId($request->query['id'] ?? null), $bytes, Guard::libraryKey($this->app, $session));
        return Response::json(['book' => self::detail($book, new Books($this->app->pdo()))]);
    }

    /** A cover from a metadata result, fetched again by this server from the catalog. */
    public function coverFromUrl(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $url = Guard::string($data, 'url', 600);
        if (!Enricher::coverAddress($url)) {
            throw new HttpError(400, 'invalid_field', 'url must be a catalog cover.', ['field' => 'url']);
        }
        $bookId = $this->bookId($data['id'] ?? null);
        try {
            $bytes = $this->app->metadataFetcher()->get($url, 12.0, true);
        } catch (HttpFailure) {
            throw new HttpError(502, 'metadata_unavailable');
        }
        if (Enricher::coverSize($bytes) === null) {
            throw new HttpError(422, 'unreadable_image');
        }
        $book = $this->editor()->replaceCover($bookId, $bytes, Guard::libraryKey($this->app, $session), 'found', ['from' => (string) parse_url($url, PHP_URL_HOST)]);
        return Response::json(['book' => self::detail($book, new Books($this->app->pdo()))]);
    }

    public function recoverCover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = $this->editor()->recoverCover($this->bookId($request->json()['id'] ?? null), Guard::libraryKey($this->app, $session));
        return Response::json(['book' => self::detail($book, new Books($this->app->pdo()))]);
    }

    public function prepare(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = $this->editor()->prepare($this->bookId($request->json()['id'] ?? null), Guard::libraryKey($this->app, $session));
        return Response::json(['book' => self::detail($book, new Books($this->app->pdo()))]);
    }

    /** Makes sure the prepared EPUB is current; the browser then downloads it from the returned address. */
    public function export(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = $this->editor()->export($this->bookId($request->json()['id'] ?? null), Guard::libraryKey($this->app, $session));
        return Response::json([
            'book' => self::detail($book, new Books($this->app->pdo())),
            'download' => 'index.php?api=books/file&id=' . rawurlencode($book['book']['id']) . '&v=' . rawurlencode((string) $book['book']['preparedFilePath']),
            'fileName' => PreparedEpub::exportFileName($book['metadata']['title'], $book['metadata']['authors']),
        ]);
    }

    /**
     * GET books/read?id=: everything the reader needs to open a book in one
     * answer: the book, the address and version of the EPUB it reads (see
     * Editor::readingCopy, which only prepares the book when its cover changed)
     * and where it was left, with its bookmarks. A GET, so the page can ask for
     * it while it starts; the session cookie never goes with a request from
     * another site (SameSite=Strict).
     */
    public function read(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        [$book, $blobId] = $this->editor()->readingCopy($this->bookId($request->query['id'] ?? null), Guard::libraryKey($this->app, $session));
        return Response::json([
            'book' => self::detail($book, new Books($this->app->pdo())),
            'file' => 'index.php?api=books/file&id=' . rawurlencode($book['book']['id']) . '&v=' . rawurlencode($blobId),
            'version' => $blobId,
            'reading' => (new ReadingController($this->app))->stateOf($book['book']['id'], $book['book']['originalHashSha256']),
        ]);
    }

    /** The book for the reader: its prepared EPUB is made current and its address returned. */
    public function open(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = $this->editor()->ensurePrepared($this->bookId($request->json()['id'] ?? null), Guard::libraryKey($this->app, $session));
        return Response::json([
            'book' => self::detail($book, new Books($this->app->pdo())),
            'file' => 'index.php?api=books/file&id=' . rawurlencode($book['book']['id']) . '&v=' . rawurlencode((string) $book['book']['preparedFilePath']),
        ]);
    }

    /**
     * The prepared EPUB, as a download; or, when v names the book's original
     * EPUB (the reader's copy, see read()), that one.
     */
    public function file(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = (new Books($this->app->pdo()))->get($this->bookId($request->query['id'] ?? null));
        $original = $book === null ? null : $book['book']['originalFilePath'];
        $blobId = $original !== null && ($request->query['v'] ?? null) === $original ? $original : ($book['book']['preparedFilePath'] ?? null);
        if ($blobId === null) {
            throw new HttpError(404, 'not_found');
        }
        return $this->download(
            $blobId,
            Guard::libraryKey($this->app, $session),
            PreparedEpub::exportFileName($book['metadata']['title'], $book['metadata']['authors']),
            'application/epub+zip',
        );
    }

    /** One of the files as they were imported. */
    public function original(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $books = new Books($this->app->pdo());
        $bookId = $this->bookId($request->query['id'] ?? null);
        foreach ($books->originals($bookId) as $original) {
            if ($original['id'] === ($request->query['original'] ?? null)) {
                return $this->download(
                    $original['blobId'],
                    Guard::libraryKey($this->app, $session),
                    $original['name'],
                    match ($original['format']) {
                        'EPUB' => 'application/epub+zip',
                        'MOBI' => 'application/x-mobipocket-ebook',
                        'AZW3' => 'application/vnd.amazon.ebook',
                        default => 'application/octet-stream',
                    },
                );
            }
        }
        throw new HttpError(404, 'not_found');
    }

    /**
     * POST books/clean-check { id }: what Clean EPUB would change in the
     * book's file (Epub\EpubCleaner), kind by kind, and its size before and
     * after; no findings when there is nothing to clean.
     */
    public function cleanCheck(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = $this->bookId($request->json()['id'] ?? null);
        $result = $this->cleaned($id, Guard::libraryKey($this->app, $session), [], static fn (string $path): ?array => null);
        return Response::json([
            'findings' => $result['changed'] ? $result['findings'] : [],
            'size' => $result['size'],
            'cleanedSize' => $result['cleanedSize'],
        ]);
    }

    /**
     * POST books/clean { id, skip }: the book's file cleaned, but the kinds
     * of change in skip, becomes its file (Library\FileReplacer: the details,
     * cover and reading stay; the file before stays among the original files
     * when it is one). 409 nothing_to_clean when nothing would change.
     */
    public function clean(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $id = $this->bookId($data['id'] ?? null);
        $skip = $data['skip'] ?? [];
        if (!is_array($skip) || !array_is_list($skip) || array_diff($skip, EpubCleaner::KINDS) !== []) {
            throw new HttpError(400, 'invalid_field', 'skip must list kinds of change.', ['field' => 'skip']);
        }
        $key = Guard::libraryKey($this->app, $session);
        $result = $this->cleaned($id, $key, array_values(array_map('strval', $skip)), function (string $path) use ($id, $key): array {
            $item = (new Books($this->app->pdo()))->get($id);
            $name = $item === null ? 'book.epub' : PreparedEpub::exportFileName($item['metadata']['title'], $item['metadata']['authors']);
            return self::replacerFor($this->app)->replace($id, $path, $name, $key, null, false);
        });
        $replaced = $result['replaced'] ?? null;
        if (!$result['changed'] || $replaced === null) {
            throw new HttpError(409, 'nothing_to_clean', 'There is nothing to clean in this book\'s file.');
        }
        if ($replaced['status'] !== 'replaced') {
            throw new HttpError(422, 'cannot_clean', 'The cleaned file could not take the book\'s place.', ['reason' => $replaced['reason'] ?? null]);
        }
        return Response::json(['book' => self::bookView($this->app, $id)]);
    }

    /**
     * The book's file cleaned into a temporary file, given to $then while it
     * is there.
     *
     * @param list<string> $skip
     * @param \Closure(string): ?array $then
     * @return array{changed: bool, findings: list<array>, size: int, cleanedSize: int, replaced?: ?array}
     */
    private function cleaned(string $id, LibraryKey $key, array $skip, \Closure $then): array
    {
        $item = (new Books($this->app->pdo()))->get($id);
        if ($item === null) {
            throw new HttpError(404, 'book_not_found');
        }
        if ($item['book']['trashedAt'] !== null) {
            throw new HttpError(409, 'book_in_trash');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $temp = new TempFiles($this->app->libraryDir());
        $source = $temp->create('.epub');
        $cleaned = $temp->create('.epub');
        try {
            try {
                $this->blobs()->readToFile($item['book']['originalFilePath'], $key, $source);
                $result = EpubCleaner::clean($source, $cleaned, $skip, $temp);
            } catch (BlobError | EpubError) {
                throw new HttpError(422, 'cannot_read_file', 'The book\'s file could not be read.');
            }
            if ($result['changed']) {
                $result['replaced'] = $then($cleaned);
            }
            return $result;
        } finally {
            @unlink($source);
            @unlink($cleaned);
            $temp->cleanUp();
        }
    }

    public function deleteOriginal(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $bookId = $this->bookId($data['id'] ?? null);
        $this->editor()->deleteOriginal($bookId, Guard::string($data, 'original', 64));
        $books = new Books($this->app->pdo());
        $book = $books->get($bookId);
        return Response::json(['book' => $book === null ? null : self::detail($book, $books)]);
    }

    /** What the grid needs for one book. */
    public static function summary(array $item): array
    {
        $book = $item['book'];
        $metadata = $item['metadata'];
        return [
            'id' => $book['id'],
            'title' => $metadata['title'],
            'subtitle' => $metadata['subtitle'],
            'authors' => $metadata['authors'],
            'sortAuthor' => $metadata['sortAuthor'],
            'language' => $metadata['language'],
            'publisher' => $metadata['publisher'],
            'publishedDate' => $metadata['publishedDate'],
            'tags' => $metadata['tags'],
            'isbn' => $metadata['isbn'],
            'seriesName' => $metadata['seriesName'],
            'seriesIndex' => $metadata['seriesIndex'],
            'status' => $book['status'],
            'importedAt' => $book['importedAt'],
            'updatedAt' => $book['updatedAt'],
            'revision' => $book['revision'],
            'cover' => $book['coverThumbPath'],
            // The large cover's version too, so a book's page can show it before its details arrive.
            'coverFull' => $book['coverImagePath'],
            'trashedAt' => $book['trashedAt'],
            // The person's 1 to 5 stars, or null.
            'rating' => $book['rating'] ?? null,
        ];
    }

    public static function detail(array $item, Books $books): array
    {
        $book = $item['book'];
        $metadata = $item['metadata'];
        return self::summary($item) + [
            'description' => $metadata['description'],
            'identifiers' => (object) $metadata['identifiers'],
            'source' => $metadata['source'],
            'fileSizeBytes' => $book['fileSizeBytes'],
            'lastPreparedAt' => $book['lastPreparedAt'],
            'lastExportedAt' => $book['lastExportedAt'],
            'technicalStatus' => $book['technicalStatus'],
            'prepared' => $book['preparedFilePath'] !== null,
            'technical' => $item['technical'],
            'originals' => array_map(static fn (array $original): array => [
                'id' => $original['id'],
                'name' => $original['name'],
                'format' => $original['format'],
                'size' => $original['size'],
            ], $books->originals($book['id'])),
            'exportFileName' => PreparedEpub::exportFileName($metadata['title'], $metadata['authors']),
        ];
    }

    private function download(string $blobId, \Foliore\Security\LibraryKey $key, string $name, string $type): Response
    {
        $blobs = $this->blobs();
        $info = $blobs->info($blobId);
        if ($info === null) {
            throw new HttpError(404, 'file_missing');
        }
        $response = Response::stream(static function (callable $write) use ($blobs, $blobId, $key): void {
            try {
                $blobs->read($blobId, $key, $write);
            } catch (BlobError $error) {
                error_log('[Foliore] ' . $error->getMessage() . ' (' . $blobId . ')');
            }
        }, $type, $name, $info['size']);
        $response->headers['Cache-Control'] = 'private, no-store';
        return $response;
    }

    private function editor(): Editor
    {
        return self::editorFor($this->app);
    }

    public static function replacerFor(App $app): FileReplacer
    {
        $pdo = $app->pdo();
        return new FileReplacer(
            $pdo,
            new BlobStore($pdo, $app->libraryDir()),
            new Books($pdo),
            new TempFiles($app->libraryDir()),
            (string) $app->settings()->get('device_id', 'web'),
            $app->now(),
            fn (): int => $app->nowMillis(),
        );
    }

    public static function editorFor(App $app): Editor
    {
        $pdo = $app->pdo();
        return new Editor(
            $pdo,
            new BlobStore($pdo, $app->libraryDir()),
            new Books($pdo),
            new TempFiles($app->libraryDir()),
            (string) $app->settings()->get('device_id', 'web'),
            $app->now(),
            // A book deleted for good (from the Trash, with the Trash emptied or after its 30 days) leaves
            // the account's share links, and its copies are deleted (docs/sharing.md).
            static function (array $bookIds) use ($app): void {
                $account = $app->account();
                if ($account !== null) {
                    (new Shares($app->instancePdo(), $app->config()->dataDir()))->forgetBooks($account->id, $bookIds);
                }
            },
        );
    }

    private function blobs(): BlobStore
    {
        return new BlobStore($this->app->pdo(), $this->app->libraryDir());
    }

    private function bookId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value) !== 1) {
            throw new HttpError(404, 'book_not_found');
        }
        return $value;
    }

    /** @return list<string> */
    private function bookIds(mixed $value): array
    {
        if (!is_array($value) || $value === [] || count($value) > 10000) {
            throw new HttpError(400, 'invalid_field', 'ids must be a list of books.', ['field' => 'ids']);
        }
        return array_values(array_map(fn (mixed $id): string => $this->bookId($id), $value));
    }
}

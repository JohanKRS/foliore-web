<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Library\Reading;
use Foliore\Metadata\Enricher;
use Foliore\Metadata\HttpFailure;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;
use Foliore\Storage\TempFiles;
use Foliore\Sync\GoogleAuth;
use Foliore\Sync\Trash;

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
        $books = $shelf->shelf(true);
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
        $books = (new Books($this->app->pdo()))->shelf(false);
        usort($books, static fn (array $a, array $b): int => Trash::compare((string) $b['book']['trashedAt'], (string) $a['book']['trashedAt']));
        return Response::json([
            'books' => array_map(static fn (array $item): array => self::summary($item) + [
                'deleteAt' => self::deleteAt($item['book']['trashedAt']),
            ], $books),
            'syncing' => $this->syncing(),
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

    /** Whether this library syncs with Drive: then the sync empties the Trash, after hearing from the other devices. */
    private function syncing(): bool
    {
        return GoogleAuth::isConnected($this->app->settings());
    }

    private function deleteExpiredTrash(): void
    {
        if (!$this->syncing()) {
            $this->editor()->deleteExpiredTrash();
        }
    }

    public function show(Request $request): Response
    {
        Guard::session($this->app, $request);
        $books = new Books($this->app->pdo());
        $book = $books->get($this->bookId($request->query['id'] ?? null));
        if ($book === null) {
            throw new HttpError(404, 'book_not_found');
        }
        $activity = $this->readingActivity([$book]);
        return Response::json(['book' => self::detail($book, $books) + ['reading' => $activity[$book['book']['id']] ?? null]]);
    }

    /**
     * Progress read here and when each book was last read, for the grid and
     * "Recently read".
     *
     * @param list<array{book: array<string, mixed>}> $books
     * @return array<string, array{fraction: ?float, lastReadAt: int}>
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

    public function delete(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['deleted' => $this->editor()->delete($this->bookIds($request->json()['ids'] ?? null))]);
    }

    public function cover(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = (new Books($this->app->pdo()))->get($this->bookId($request->query['id'] ?? null));
        $full = ($request->query['size'] ?? '') === 'full';
        $blob = $book === null ? null : ($full ? $book['book']['coverImagePath'] : $book['book']['coverThumbPath']);
        if ($blob === null) {
            throw new HttpError(404, 'not_found');
        }
        $image = $this->blobs()->readString($blob, Guard::libraryKey($this->app, $session), EpubArchive::ENTRY_BYTES);
        $response = new Response(200, $image, 'image/jpeg');
        // The address carries the cover's version, so a changed cover gets a new one.
        $response->headers['Cache-Control'] = 'private, max-age=31536000, immutable';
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
        $book = $this->editor()->replaceCover($bookId, $bytes, Guard::libraryKey($this->app, $session));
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

    /** The prepared EPUB, as a download. */
    public function file(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $book = (new Books($this->app->pdo()))->get($this->bookId($request->query['id'] ?? null));
        if ($book === null || $book['book']['preparedFilePath'] === null) {
            throw new HttpError(404, 'not_found');
        }
        return $this->download(
            $book['book']['preparedFilePath'],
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
            'syncStatus' => $book['syncStatus'],
            'importedAt' => $book['importedAt'],
            'updatedAt' => $book['updatedAt'],
            'revision' => $book['revision'],
            'cover' => $book['coverThumbPath'],
            'trashedAt' => $book['trashedAt'],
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
            'lastSyncedAt' => $book['lastSyncedAt'],
            'technicalStatus' => $book['technicalStatus'],
            'prepared' => $book['preparedFilePath'] !== null,
            'coverFull' => $book['coverImagePath'],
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

    public static function editorFor(App $app): Editor
    {
        $pdo = $app->pdo();
        return new Editor(
            $pdo,
            new BlobStore($pdo, $app->config()->dataDir()),
            new Books($pdo),
            new TempFiles($app->config()->dataDir()),
            (string) $app->settings()->get('device_id', 'web'),
            $app->now(),
        );
    }

    private function blobs(): BlobStore
    {
        return new BlobStore($this->app->pdo(), $this->app->config()->dataDir());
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

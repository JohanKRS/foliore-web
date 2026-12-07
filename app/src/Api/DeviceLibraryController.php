<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Avatar;
use Foliore\App;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Library\Reading;
use Foliore\Storage\BlobError;
use Foliore\Storage\BlobStore;

/**
 * The library for a device that keeps a copy of it (Foliore for Kindle,
 * docs/devices.md): the list it syncs with, and each book's EPUB.
 *
 * A device keeps the prepared EPUB of every book in the library, never the
 * imported files. It shows the details from the list, not from the EPUB, so
 * a book's file version follows only what the reader shows: its text and its
 * cover. Editing the details downloads nothing again.
 */
final class DeviceLibraryController
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * GET device/library: every book in the library (none from the Trash),
     * with what the grid and the book's page show, where it was left and the
     * versions of its cover and file. Answers 304 to If-None-Match when
     * nothing changed since.
     */
    public function library(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $books = new Books($this->app->pdo());
        $shelf = $books->shelfSummaries(true);
        $descriptions = $books->descriptions();
        $hashes = [];
        foreach ($shelf as $item) {
            $hashes[(string) $item['book']['id']] = (string) $item['book']['originalHashSha256'];
        }
        $reading = new Reading($this->app->pdo(), (string) $this->app->settings()->get('device_id', 'web'), fn (): int => $this->app->nowMillis());
        $activity = $reading->activity($hashes);
        $positions = $reading->positions($hashes);
        $account = $session['account'];
        $body = [
            'account' => [
                'id' => $account->id,
                'username' => $account->username,
                'avatar' => Avatar::url($account->id, (new Avatar($this->app->instancePdo()))->version($account->id)),
            ],
            'books' => array_map(static function (array $item) use ($descriptions, $activity, $positions): array {
                $id = (string) $item['book']['id'];
                return LibraryController::summary($item) + [
                    'description' => $descriptions[$id] ?? null,
                    'reading' => $activity[$id] ?? null,
                    'position' => $positions[$id] ?? null,
                    'file' => self::fileVersion($item['book']),
                    // The text the book's place is in (GET reading's contentHash): another one when its file was replaced.
                    'contentHash' => (string) $item['book']['originalHashSha256'],
                ];
            }, $shelf),
        ];
        $json = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $etag = '"' . substr(hash('sha256', $json), 0, 32) . '"';
        $response = self::notModified($request, $etag, 'application/json; charset=utf-8')
            ?? new Response(200, $json, 'application/json; charset=utf-8');
        $response->headers['ETag'] = $etag;
        $response->headers['Cache-Control'] = 'private, no-cache';
        return $response;
    }

    /**
     * GET device/file?id=: the book's prepared EPUB, made current first, with
     * its file version as ETag (304 to If-None-Match when it is the same).
     */
    public function file(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = $request->query['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
            throw new HttpError(404, 'book_not_found');
        }
        $book = (new Books($this->app->pdo()))->get($id);
        if ($book === null || $book['book']['trashedAt'] !== null) {
            throw new HttpError(404, 'book_not_found');
        }
        $etag = '"' . self::fileVersion($book['book']) . '"';
        $unchanged = self::notModified($request, $etag, 'application/epub+zip');
        if ($unchanged !== null) {
            $unchanged->headers['ETag'] = $etag;
            return $unchanged;
        }
        $key = Guard::libraryKey($this->app, $session);
        $book = LibraryController::editorFor($this->app)->ensurePrepared($id, $key);
        $blobId = (string) $book['book']['preparedFilePath'];
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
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
        }, 'application/epub+zip', PreparedEpub::exportFileName($book['metadata']['title'], $book['metadata']['authors']), $info['size']);
        $response->headers['ETag'] = $etag;
        $response->headers['Cache-Control'] = 'private, no-store';
        return $response;
    }

    /**
     * A book's file version for a device: its text and its cover, which is
     * what a reader shows of the prepared EPUB.
     *
     * @param array{originalHashSha256: string, coverImagePath: ?string} $book
     */
    public static function fileVersion(array $book): string
    {
        return substr(hash('sha256', $book['originalHashSha256'] . "\n" . ($book['coverImagePath'] ?? '')), 0, 24);
    }

    private static function notModified(Request $request, string $etag, string $type): ?Response
    {
        $sent = trim((string) $request->header('If-None-Match'));
        return $sent === $etag || $sent === 'W/' . $etag ? new Response(304, '', $type) : null;
    }
}

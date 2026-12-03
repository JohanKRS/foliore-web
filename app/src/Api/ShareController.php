<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\PreparedEpub;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Sharing\Shares;
use Foliore\Storage\BlobStore;

/** The signed-in account's share links (see Sharing\Shares): making one, listing them and ending them. */
final class ShareController
{
    public function __construct(private readonly App $app)
    {
    }

    public function list(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $shares = $this->shares();
        $shares->purge($this->app->now());
        return Response::json([
            'shares' => array_map(self::describe(...), $shares->forUser($session['account']->id, $this->app->now())),
            'days' => intdiv(Shares::LIFETIME, 86400),
        ]);
    }

    /** Makes a link for the books in ids, in that order. Each book goes as its prepared EPUB, made current first. */
    public function create(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > Shares::MAX_BOOKS || array_filter($ids, static fn (mixed $id): bool => !is_string($id) || $id === '' || strlen($id) > 64) !== []) {
            throw new HttpError(400, 'invalid_field', 'ids must list from 1 to ' . Shares::MAX_BOOKS . ' books.', ['field' => 'ids']);
        }
        $shares = $this->shares();
        $now = $this->app->now();
        $shares->purge($now);
        if ($shares->countForUser($session['account']->id, $now) >= Shares::MAX_LINKS) {
            throw new HttpError(409, 'too_many_shares', 'This account has too many links. End some of them in Settings.');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $key = Guard::libraryKey($this->app, $session);
        $editor = LibraryController::editorFor($this->app);
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $books = [];
        foreach (array_values(array_unique($ids)) as $id) {
            $book = $editor->export($id, $key);
            $prepared = (string) $book['book']['preparedFilePath'];
            $thumb = $book['book']['coverThumbPath'];
            $books[] = [
                'bookId' => $book['book']['id'],
                'title' => (string) $book['metadata']['title'],
                'authors' => array_values($book['metadata']['authors']),
                'fileName' => PreparedEpub::exportFileName($book['metadata']['title'], $book['metadata']['authors']),
                'cover' => $thumb === null ? null : $blobs->readString($thumb, $key, EpubArchive::ENTRY_BYTES),
                'content' => static function (callable $write) use ($blobs, $prepared, $key): void {
                    $blobs->read($prepared, $key, $write);
                },
            ];
        }
        $made = $shares->create($session['account']->id, $books, $now);
        return Response::json([
            'share' => self::describe($made['share']),
            // Relative to the folder Foliore is in; the page makes the whole address from its own.
            'url' => 'index.php?share=' . $made['token'],
        ]);
    }

    public function delete(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        if (!$this->shares()->delete($id, $session['account']->id)) {
            throw new HttpError(404, 'not_found');
        }
        return Response::json(['deleted' => true]);
    }

    private function shares(): Shares
    {
        return new Shares($this->app->instancePdo(), $this->app->config()->dataDir());
    }

    /**
     * A link for its owner's list. The address is not part of it: only the
     * link itself carries the key.
     *
     * @param array<string, mixed> $share
     * @return array<string, mixed>
     */
    private static function describe(array $share): array
    {
        return [
            'id' => $share['id'],
            'createdAt' => $share['createdAt'],
            'expiresAt' => $share['expiresAt'],
            'books' => array_map(static fn (array $item): array => [
                'id' => $item['bookId'],
                'title' => $item['title'],
                'authors' => $item['authors'],
                'size' => $item['size'],
            ], $share['items']),
        ];
    }
}

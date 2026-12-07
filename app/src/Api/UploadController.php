<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\Installer;
use Foliore\Library\Books;
use Foliore\Library\Editor;
use Foliore\Library\FileReplacer;
use Foliore\Library\Importer;
use Foliore\Security\LibraryKey;
use Foliore\Security\Vault;
use Foliore\Sharing\ShareLink;
use Foliore\Sharing\Shares;
use Foliore\Storage\BlobStore;
use Foliore\Storage\Database;
use Foliore\Storage\TempFiles;

/**
 * Book uploads in parts, so any size works under the host's request limit and
 * a dropped connection resumes where it stopped. Each part is sealed to the
 * library's public key as it arrives: nothing unencrypted is left behind if an
 * upload is abandoned. Finishing joins the parts and imports the book.
 *
 * A MOBI or AZW3 book is converted by the browser first. Its upload carries
 * the EPUB followed by the Kindle file, and `converted` says where the EPUB
 * ends.
 *
 * An upload started with `replace` (a book's id) is that book's new file
 * (Library\FileReplacer) instead of a new book.
 */
final class UploadController
{
    private const RECEIVING_EXPIRES = 24 * 3600;
    private const REVIEW_EXPIRES = 30 * 24 * 3600;
    public const EXTENSIONS = ['epub', 'mobi', 'azw3'];

    public function __construct(private readonly App $app)
    {
    }

    public function start(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $name = trim(Guard::string($data, 'name', 1024));
        $size = $data['size'] ?? null;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new HttpError(415, 'not_epub');
        }
        if (!is_int($size) || $size <= 0) {
            throw new HttpError(400, 'empty');
        }
        $converted = $data['converted'] ?? null;
        if ($extension === 'epub') {
            if ($converted !== null) {
                throw new HttpError(400, 'invalid_field', 'Only Kindle books are converted.', ['field' => 'converted']);
            }
            if ($size > EpubArchive::EPUB_BYTES) {
                throw new HttpError(413, 'too_large');
            }
        } else {
            // Kindle books are converted in the browser; the server never reads them.
            if (!is_int($converted) || $converted <= 0 || $converted >= $size) {
                throw new HttpError(415, 'not_epub');
            }
            if ($converted > EpubArchive::EPUB_BYTES || $size - $converted > EpubArchive::EPUB_BYTES) {
                throw new HttpError(413, 'too_large');
            }
        }
        $replace = $data['replace'] ?? null;
        if ($replace !== null) {
            $book = is_string($replace) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $replace) === 1 ? (new Books($this->app->pdo()))->get($replace) : null;
            if ($book === null) {
                throw new HttpError(404, 'book_not_found');
            }
            if ($book['book']['trashedAt'] !== null) {
                throw new HttpError(409, 'book_in_trash');
            }
        }
        $this->purgeStale();
        $id = Installer::uuid();
        $now = $this->app->now();
        $this->app->pdo()->prepare('INSERT INTO upload (id, name, size, received, parts, state, converted_size, replace_book_id, created_at, updated_at) VALUES (?, ?, ?, 0, 0, ?, ?, ?, ?, ?)')
            ->execute([$id, mb_substr($name, 0, 255), $size, 'receiving', $converted, $replace, $now, $now]);
        return Response::json(['id' => $id, 'partBytes' => self::partBytes()]);
    }

    public function part(Request $request): Response
    {
        Guard::session($this->app, $request);
        $upload = $this->upload($request->query['id'] ?? null, 'receiving');
        $offset = filter_var($request->query['offset'] ?? null, FILTER_VALIDATE_INT);
        $bytes = $request->binary();
        if ($offset !== (int) $upload['received']) {
            // The browser resends from what the server has.
            throw new HttpError(409, 'upload_offset', 'Resend from the received size.', ['received' => (int) $upload['received']]);
        }
        if ($bytes === '' || strlen($bytes) > self::partBytes() || $offset + strlen($bytes) > (int) $upload['size']) {
            throw new HttpError(400, 'upload_part_size');
        }
        $dir = $this->partsDir($upload['id']);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the upload folder');
        }
        $index = (int) $upload['parts'];
        $sealed = sodium_crypto_box_seal($bytes, Vault::publicKey($this->app->settings()));
        if (@file_put_contents($dir . '/' . $index . '.part', $sealed, LOCK_EX) !== strlen($sealed)) {
            throw new \RuntimeException('Cannot store the uploaded part (is the disk full?)');
        }
        $received = $offset + strlen($bytes);
        $updated = $this->app->pdo()->prepare('UPDATE upload SET received = ?, parts = ?, updated_at = ? WHERE id = ? AND received = ?');
        $updated->execute([$received, $index + 1, $this->app->now(), $upload['id'], $offset]);
        if ($updated->rowCount() === 0) {
            throw new HttpError(409, 'upload_offset_mismatch', 'Another upload request already updated this offset.');
        }
        return Response::json(['received' => $received]);
    }

    public function finish(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        // Reading, checking and encrypting a large book may outlast a slow host's default limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $upload = $this->upload($request->json()['id'] ?? null, 'receiving');
        if ((int) $upload['received'] !== (int) $upload['size']) {
            throw new HttpError(409, 'upload_incomplete', 'Some parts are missing.', ['received' => (int) $upload['received']]);
        }
        // Claim the upload atomically so concurrent finish requests cannot import twice.
        $claim = $this->app->pdo()->prepare('UPDATE upload SET state = ?, updated_at = ? WHERE id = ? AND state = ?');
        $claim->execute(['finishing', $this->app->now(), $upload['id'], 'receiving']);
        if ($claim->rowCount() === 0) {
            throw new HttpError(409, 'upload_not_found', 'This upload is already being finished.');
        }
        $temp = new TempFiles($this->app->libraryDir());
        $temp->purgeStale();
        $path = $temp->create('.epub');
        $source = $upload['converted_size'] === null ? null : $temp->create('.source');
        $completed = false;
        try {
            $this->joinParts($upload, $key, $path, $source);
            [$response, $completed] = $this->importJoined($upload, $key, $path, $source);
            return $response;
        } finally {
            if (!$completed) {
                // Release the claim so a transient failure (e.g. busy database) can still be retried with intact parts.
                try {
                    $this->app->pdo()->prepare('UPDATE upload SET state = ?, updated_at = ? WHERE id = ? AND state = ?')
                        ->execute(['receiving', $this->app->now(), $upload['id'], 'finishing']);
                } catch (\Throwable) {
                }
            }
            @unlink($path);
            if ($source !== null) {
                @unlink($source);
            }
            $temp->cleanUp();
        }
    }

    /**
     * POST uploads/link {url}: the books of a Foliore share link pasted in
     * Import books, on this server or another, before they are imported.
     */
    public function link(Request $request): Response
    {
        Guard::session($this->app, $request);
        $link = ShareLink::parse($this->app, $request, Guard::string($request->json(), 'url', 4096));
        return Response::json(['books' => $link->books()]);
    }

    /**
     * POST uploads/link-book {url, position, name}: one book of a share
     * link, imported as a book sent from this browser is (a copy already in
     * the library is a duplicate, a near one waits for the choice).
     */
    public function linkBook(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $data = $request->json();
        $link = ShareLink::parse($this->app, $request, Guard::string($data, 'url', 4096));
        $position = $data['position'] ?? null;
        if (!is_int($position) || $position < 0) {
            throw new HttpError(400, 'invalid_field', 'position must be a book of the link.', ['field' => 'position']);
        }
        $asked = is_string($data['name'] ?? null) ? basename(str_replace('\\', '/', $data['name'])) : '';
        $name = strtolower(pathinfo($asked, PATHINFO_EXTENSION)) === 'epub' ? mb_substr($asked, 0, 255) : 'book.epub';
        $this->purgeStale();
        $temp = new TempFiles($this->app->libraryDir());
        $temp->purgeStale();
        $path = $temp->create('.epub');
        try {
            $name = $link->saveBook($position, $path, $name);
            $size = (int) filesize($path);
            if ($size === 0) {
                throw new HttpError(502, 'share_unavailable');
            }
            $id = Installer::uuid();
            $now = $this->app->now();
            $this->app->pdo()->prepare('INSERT INTO upload (id, name, size, received, parts, state, converted_size, replace_book_id, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, NULL, NULL, ?, ?)')
                ->execute([$id, $name, $size, $size, 'finishing', $now, $now]);
            try {
                return $this->importJoined($this->upload($id, 'finishing'), $key, $path, null)[0];
            } catch (\Throwable $error) {
                $this->deleteUpload($id);
                throw $error;
            }
        } finally {
            @unlink($path);
            $temp->cleanUp();
        }
    }

    /**
     * Imports a book whose file is whole at path (a finished upload, or a
     * book of a share link): imported, a duplicate, or kept until the
     * person chooses which copy stays.
     *
     * @return array{0: Response, 1: bool} the answer, and whether the upload is done with
     */
    private function importJoined(array $upload, LibraryKey $key, string $path, ?string $source): array
    {
        if ($upload['replace_book_id'] !== null) {
            $result = $this->replacer()->replace((string) $upload['replace_book_id'], $path, (string) $upload['name'], $key, $source);
            $this->deleteUpload($upload['id']);
            if ($result['status'] === 'replaced') {
                $result['book'] = LibraryController::bookView($this->app, (string) $result['bookId']);
            }
            return [Response::json(['result' => $result + ['name' => $upload['name']]]), true];
        }
        $result = $this->importer()->import($path, (string) $upload['name'], $key->publicKey, false, $source);
        if ($result['status'] !== 'review') {
            $this->deleteParts($upload['id']);
            $this->deleteUpload($upload['id']);
            return [Response::json(['result' => $result + ['name' => $upload['name']]]), true];
        }
        // Same book as one under review from this batch: nothing new to choose.
        foreach ($this->reviews() as $other) {
            if (($other['review']['fingerprint'] ?? null) === $result['fingerprint']) {
                $this->deleteParts($upload['id']);
                $this->deleteUpload($upload['id']);
                return [Response::json(['result' => ['status' => 'duplicate', 'bookId' => $result['existing']['id'], 'name' => $upload['name']]]), true];
            }
        }
        // Kept, encrypted, until the person chooses which copy stays. So is the
        // cover shown while choosing.
        $thumb = $result['incomingThumb'] ?? null;
        unset($result['incomingThumb']);
        if (is_string($thumb)) {
            $result['incomingThumbSealed'] = base64_encode(sodium_crypto_box_seal($thumb, $key->publicKey));
        }
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        $blob = $blobs->putFile($path, $key->publicKey, $this->app->now());
        $sourceBlob = $source === null ? null : $blobs->putFile($source, $key->publicKey, $this->app->now())['id'];
        $this->app->pdo()->prepare('UPDATE upload SET state = ?, blob_id = ?, source_blob_id = ?, review_json = ?, updated_at = ? WHERE id = ?')
            ->execute(['review', $blob['id'], $sourceBlob, Books::json($result), $this->app->now(), $upload['id']]);
        $this->deleteParts($upload['id']);
        return [Response::json(['result' => ['status' => 'review', 'review' => $this->reviewView($upload['id'], (string) $upload['name'], $result, $key), 'name' => $upload['name']]]), true];
    }

    /** Imports waiting for a duplicate choice, so the choice survives a page reload. */
    public function pending(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $reviews = $this->reviews();
        $key = $reviews === [] ? null : Guard::libraryKey($this->app, $session);
        return Response::json(['reviews' => array_map(
            fn (array $upload): array => $this->reviewView($upload['id'], $upload['name'], $upload['review'], $key),
            $reviews,
        )]);
    }

    /** Keeps the library's copy, or replaces it with the uploaded one. */
    public function resolve(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $choice = Guard::string($data, 'choice', 32);
        if (!in_array($choice, ['keep_library', 'use_imported'], true)) {
            throw new HttpError(400, 'invalid_field', 'Unknown choice.', ['field' => 'choice']);
        }
        $upload = $this->upload($data['id'] ?? null, 'review');
        $review = json_decode((string) $upload['review_json'], true) ?: [];
        $blobs = new BlobStore($this->app->pdo(), $this->app->libraryDir());
        if ($choice === 'keep_library') {
            $this->deleteUpload($upload['id']);
            $blobs->deleteUnused([$upload['blob_id'], $upload['source_blob_id']]);
            return Response::json(['result' => ['status' => 'duplicate', 'bookId' => $review['existing']['id'] ?? null, 'name' => $upload['name']]]);
        }
        $key = Guard::libraryKey($this->app, $session);
        $temp = new TempFiles($this->app->libraryDir());
        $path = $temp->create('.epub');
        $source = $upload['source_blob_id'] === null ? null : $temp->create('.source');
        try {
            $blobs->readToFile((string) $upload['blob_id'], $key, $path);
            if ($source !== null) {
                $blobs->readToFile((string) $upload['source_blob_id'], $key, $source);
            }
            $result = $this->importer()->import($path, (string) $upload['name'], $key->publicKey, true, $source);
        } finally {
            @unlink($path);
            if ($source !== null) {
                @unlink($source);
            }
            $temp->cleanUp();
        }
        if ($result['status'] === 'imported' && isset($review['existing']['id'])) {
            // The book stays, as its new file: the links made of the old one pass to it, and end when it is deleted for good.
            (new Shares($this->app->instancePdo(), $this->app->config()->dataDir()))
                ->moveBook($session['account']->id, (string) $review['existing']['id'], (string) $result['bookId']);
            $this->editor()->delete([(string) $review['existing']['id']]);
        }
        $this->deleteUpload($upload['id']);
        $blobs->deleteUnused([$upload['blob_id'], $upload['source_blob_id']]);
        return Response::json(['result' => $result + ['name' => $upload['name']]]);
    }

    public function cancel(Request $request): Response
    {
        Guard::session($this->app, $request);
        $id = $request->json()['id'] ?? null;
        $upload = is_string($id) ? $this->find($id) : null;
        if ($upload !== null) {
            $this->deleteUpload($upload['id']);
            (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->deleteUnused([$upload['blob_id'], $upload['source_blob_id']]);
        }
        return Response::json(['cancelled' => $upload !== null]);
    }

    /** The largest part the host accepts in one request, kept well under post_max_size. */
    public static function partBytes(): int
    {
        $limit = self::iniBytes((string) ini_get('post_max_size'));
        $ceiling = 8 * 1024 * 1024;
        if ($limit <= 0) {
            return $ceiling;
        }
        return max(256 * 1024, min($ceiling, intdiv($limit, 2)));
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** Both copies as they are now: the library's may have been edited since the upload. */
    private function reviewView(string $id, string $name, array $review, ?LibraryKey $key): array
    {
        $existing = null;
        $existingId = $review['existing']['id'] ?? null;
        $book = is_string($existingId) ? (new Books($this->app->pdo()))->get($existingId) : null;
        if ($book !== null) {
            $existing = [
                'id' => $book['book']['id'],
                'title' => $book['metadata']['title'],
                'authors' => $book['metadata']['authors'],
                'publisher' => $book['metadata']['publisher'],
                'publishedDate' => $book['metadata']['publishedDate'],
                'language' => $book['metadata']['language'],
                'cover' => $book['book']['coverThumbPath'],
            ];
        }
        $incoming = ($review['incoming'] ?? []) + ['title' => $name, 'authors' => [], 'publisher' => null, 'publishedDate' => null, 'language' => null];
        $incoming['cover'] = null;
        $sealed = $review['incomingThumbSealed'] ?? null;
        if ($key !== null && is_string($sealed)) {
            $thumb = sodium_crypto_box_seal_open((string) base64_decode($sealed, true), $key->keypair());
            if (is_string($thumb)) {
                $incoming['cover'] = 'data:image/jpeg;base64,' . base64_encode($thumb);
            }
        }
        return ['id' => $id, 'name' => $name, 'existing' => $existing, 'incoming' => $incoming];
    }

    /**
     * Writes the uploaded bytes to $path; for a converted Kindle book, the
     * EPUB goes to $path and the Kindle file after it to $source.
     *
     * @param array<string, mixed> $upload
     */
    private function joinParts(array $upload, LibraryKey $key, string $path, ?string $source = null): void
    {
        $boundary = $source === null ? (int) $upload['size'] : (int) $upload['converted_size'];
        $output = fopen($path, 'wb');
        $rest = $source === null ? null : fopen($source, 'wb');
        if ($output === false || $rest === false) {
            throw new \RuntimeException('Cannot write a temporary file');
        }
        try {
            $dir = $this->partsDir($upload['id']);
            $written = 0;
            for ($index = 0; $index < (int) $upload['parts']; $index++) {
                $sealed = @file_get_contents($dir . '/' . $index . '.part');
                $bytes = $sealed === false ? false : sodium_crypto_box_seal_open($sealed, $key->keypair());
                if ($bytes === false) {
                    throw new HttpError(409, 'upload_damaged');
                }
                $head = max(0, min(strlen($bytes), $boundary - $written));
                fwrite($output, substr($bytes, 0, $head));
                if ($head < strlen($bytes)) {
                    if ($rest === null) {
                        throw new HttpError(409, 'upload_damaged');
                    }
                    fwrite($rest, substr($bytes, $head));
                }
                $written += strlen($bytes);
            }
            if ($written !== (int) $upload['size']) {
                throw new HttpError(409, 'upload_damaged');
            }
        } finally {
            fclose($output);
            if ($rest !== null) {
                fclose($rest);
            }
        }
    }

    /** @return array<string, mixed> */
    private function upload(mixed $id, string $state): array
    {
        $upload = is_string($id) ? $this->find($id) : null;
        if ($upload === null || $upload['state'] !== $state) {
            throw new HttpError(404, 'upload_not_found');
        }
        return $upload;
    }

    /** @return array<string, mixed>|null */
    private function find(string $id): ?array
    {
        if (!BlobStore::validId($id)) {
            return null;
        }
        $statement = $this->app->pdo()->prepare('SELECT * FROM upload WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array{id: string, name: string, review: array}> */
    private function reviews(): array
    {
        $rows = $this->app->pdo()->query("SELECT id, name, review_json FROM upload WHERE state = 'review' ORDER BY created_at")->fetchAll();
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'review' => json_decode((string) $row['review_json'], true) ?: [],
        ], $rows);
    }

    private function deleteUpload(string $id): void
    {
        $this->deleteParts($id);
        $this->app->pdo()->prepare('DELETE FROM upload WHERE id = ?')->execute([$id]);
    }

    private function deleteParts(string $id): void
    {
        $dir = $this->partsDir($id);
        foreach (glob($dir . '/*.part') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    private function purgeStale(): void
    {
        $now = $this->app->now();
        $statement = $this->app->pdo()->prepare("SELECT id, blob_id, source_blob_id FROM upload WHERE (state IN ('receiving', 'finishing') AND updated_at < ?) OR (state = 'review' AND updated_at < ?)");
        $statement->execute([$now - self::RECEIVING_EXPIRES, $now - self::REVIEW_EXPIRES]);
        $blobs = [];
        foreach ($statement->fetchAll() as $row) {
            $this->deleteUpload((string) $row['id']);
            $blobs[] = $row['blob_id'];
            $blobs[] = $row['source_blob_id'];
        }
        (new BlobStore($this->app->pdo(), $this->app->libraryDir()))->deleteUnused($blobs);
    }

    private function partsDir(string $id): string
    {
        return $this->app->libraryDir() . '/tmp/uploads/' . $id;
    }

    private function importer(): Importer
    {
        $pdo = $this->app->pdo();
        return new Importer(
            $pdo,
            new BlobStore($pdo, $this->app->libraryDir()),
            new Books($pdo),
            (string) $this->app->settings()->get('device_id', 'web'),
            $this->app->now(),
        );
    }

    private function editor(): Editor
    {
        return LibraryController::editorFor($this->app);
    }

    private function replacer(): FileReplacer
    {
        return LibraryController::replacerFor($this->app);
    }
}

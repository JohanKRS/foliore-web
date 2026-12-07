<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;

final class LibraryApiTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';

    private function app(): App
    {
        return new App($this->root, fn (): int => $this->now);
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: string} app, cookies, csrf header, recovery key */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        $app = $this->app();
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery',
            'passwordConfirm' => 'correct horse battery',
            'dataDir' => '',
            'language' => 'en',
            'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $body = self::body($response);
        $this->assertTrue(is_string($body['recoveryKey']));
        return [$app, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => $body['csrf']], $body['recoveryKey']];
    }

    /** Uploads a file in parts of $partBytes and returns the import result. */
    private function upload(App $app, array $cookies, array $csrf, string $path, string $name = 'book.epub', int $partBytes = 4096): array
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => $name, 'size' => strlen($bytes)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        for ($offset = 0; $offset < strlen($bytes); $offset += $partBytes) {
            $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => (string) $offset], substr($bytes, $offset, $partBytes), $cookies, $csrf);
            $this->assertSame(200, $part->status, $part->body);
        }
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result'];
    }

    /** @return list<string> every file under the data folder, read raw */
    private function dataFiles(): array
    {
        $contents = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/data', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $contents[] = (string) file_get_contents($file->getPathname());
            }
        }
        return $contents;
    }

    public function testImportListAndShow(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $result = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Memórias Póstumas', 'authors' => ['Machado de Assis'], 'date' => '1881']), 'memorias.epub');
        $this->assertSame('imported', $result['status']);
        $bookId = $result['bookId'];

        $books = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'];
        $this->assertSame(1, count($books));
        $this->assertSame('Memórias Póstumas', $books[0]['title']);
        $this->assertSame(['Machado de Assis'], $books[0]['authors']);
        $this->assertSame('Machado de Assis', $books[0]['sortAuthor']);
        $this->assertSame('1881', $books[0]['publishedDate']);
        $this->assertSame('IMPORTED', $books[0]['status']);
        $this->assertFalse(array_key_exists('syncStatus', $books[0]), 'nothing about a sync');
        $this->assertSame(1, $books[0]['revision']);
        $this->assertSame('2027-01-15T08:00:00Z', $books[0]['importedAt']);

        $detail = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7'))['error'] ?? null;
        $this->assertSame('book_not_found', $detail['code'] ?? null, 'the id is required');
        $show = $app->handle(new \Foliore\Http\Request('GET', ['api' => 'books/get', 'id' => $bookId], ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'books.example.org', 'SCRIPT_NAME' => '/library/index.php'], $cookies));
        $book = self::body($show)['book'];
        $this->assertSame('memorias.epub', $book['originals'][0]['name']);
        $this->assertSame('OEBPS/content.opf', $book['technical']['opfPath']);
        $this->assertSame('Machado de Assis - Memórias Póstumas.epub', $book['exportFileName']);

        $changes = Database::open($this->root . '/data/foliore.sqlite')->query('SELECT line FROM book_change')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['{"type":"imported","at":"2027-01-15T08:00:00Z","bookId":"' . $bookId . '"}'], $changes);

        $cover = $this->rawRequest($app, 'GET', ['api' => 'books/cover', 'id' => $bookId, 'v' => (string) $books[0]['cover']], '', $cookies);
        $this->assertSame(200, $cover->status);
        $this->assertSame('image/jpeg', $cover->headers['Content-Type']);
        $this->assertSame([420, 630], array_slice(getimagesizefromstring($cover->body), 0, 2));
        $this->assertTrue(str_contains($cover->headers['Cache-Control'], 'private'));

        $this->assertSame(401, $this->rawRequest($app, 'GET', ['api' => 'books/cover', 'id' => $bookId], '')->status, 'covers need a session');
        $this->assertSame(401, $this->request($app, 'GET', 'books')->status);
    }

    public function testNothingIsStoredUnencrypted(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $marker = 'UNIQUE-MARKER-' . bin2hex(random_bytes(8));
        $path = $this->makeEpub(['text' => $marker]);
        // Stop halfway: the parts already sent are sealed too.
        $bytes = (string) file_get_contents($path);
        $start = self::body($this->request($app, 'POST', 'uploads/start', ['name' => 'half.epub', 'size' => strlen($bytes)], $cookies, $csrf));
        $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $start['id'], 'offset' => '0'], substr($bytes, 0, intdiv(strlen($bytes), 2)), $cookies, $csrf);
        $this->assertSame('imported', $this->upload($app, $cookies, $csrf, $path)['status']);
        $coverJpeg = self::jpeg(600, 900, [40, 90, 160]);
        foreach ($this->dataFiles() as $contents) {
            $this->assertFalse(str_contains($contents, $marker), 'book text found unencrypted in the data folder');
            $this->assertFalse(str_contains($contents, 'META-INF/container.xml'), 'EPUB structure found unencrypted');
            $this->assertFalse(str_contains($contents, substr($coverJpeg, 0, 64)), 'cover found unencrypted');
        }
        $this->assertSame([], glob($this->root . '/data/tmp/*.epub') ?: [], 'no temporary book is left');
    }

    public function testDuplicatesAndReview(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $path = $this->makeEpub(['title' => 'Original']);
        $first = $this->upload($app, $cookies, $csrf, $path);
        $again = $this->upload($app, $cookies, $csrf, $path, 'copy.epub');
        $this->assertSame('duplicate', $again['status']);
        $this->assertSame($first['bookId'], $again['bookId']);

        $edition = $this->makeEpub(['title' => 'New edition', 'cover' => self::jpeg(300, 450, [1, 2, 3])]);
        $review = $this->upload($app, $cookies, $csrf, $edition, 'edition.epub');
        $this->assertSame('review', $review['status']);
        $this->assertSame('Original', $review['review']['existing']['title']);
        $this->assertSame('New edition', $review['review']['incoming']['title']);
        $pending = self::body($this->request($app, 'GET', 'uploads', null, $cookies))['reviews'];
        $this->assertSame($review['review']['id'], $pending[0]['id']);
        $this->assertTrue(str_starts_with((string) $pending[0]['incoming']['cover'], 'data:image/jpeg;base64,'), 'the incoming cover is shown');
        $this->assertSame([300, 450], array_slice(getimagesizefromstring(base64_decode(substr($pending[0]['incoming']['cover'], 23))), 0, 2));
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        $stored = (string) $pdo->query("SELECT review_json FROM upload WHERE state = 'review'")->fetchColumn();
        $this->assertFalse(str_contains($stored, substr($pending[0]['incoming']['cover'], 23, 64)), 'the incoming cover is not stored unencrypted');

        $this->now += 60;
        $resolved = self::body($this->request($app, 'POST', 'uploads/resolve', ['id' => $review['review']['id'], 'choice' => 'use_imported'], $cookies, $csrf))['result'];
        $this->assertSame('imported', $resolved['status']);
        $books = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'];
        $this->assertSame(['New edition'], array_column($books, 'title'), 'the library copy was replaced');
        $this->assertSame([], self::body($this->request($app, 'GET', 'uploads', null, $cookies))['reviews']);

        $third = $this->upload($app, $cookies, $csrf, $path, 'back.epub');
        $this->assertSame('review', $third['status']);
        $kept = self::body($this->request($app, 'POST', 'uploads/resolve', ['id' => $third['review']['id'], 'choice' => 'keep_library'], $cookies, $csrf))['result'];
        $this->assertSame('duplicate', $kept['status']);
        $this->assertSame(1, count(self::body($this->request($app, 'GET', 'books', null, $cookies))['books']));
        $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM blob')->fetchColumn(), 'only the remaining book, cover and thumbnail');
        $this->assertSame(3, count(glob($this->root . '/data/blobs/*') ?: []));
    }

    /** A converted Kindle book goes up as the EPUB followed by the Kindle file. */
    private function uploadKindle(App $app, array $cookies, array $csrf, string $epub, string $source, string $name): array
    {
        $bytes = $epub . $source;
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => $name, 'size' => strlen($bytes), 'converted' => strlen($epub)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        for ($offset = 0; $offset < strlen($bytes); $offset += 4096) {
            $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => (string) $offset], substr($bytes, $offset, 4096), $cookies, $csrf);
            $this->assertSame(200, $part->status, $part->body);
        }
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result'];
    }

    public function testKindleBooksArriveConvertedWithTheirOriginal(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $epub = (string) file_get_contents($this->makeEpub(['title' => 'Kindle book']));
        // The server never reads the Kindle file: any bytes do here.
        $source = substr(str_repeat("BOOKMOBI\x00kindle source\x01", 600), 0, 9001);
        $result = $this->uploadKindle($app, $cookies, $csrf, $epub, $source, 'Kindle Book.azw3');
        $this->assertSame('imported', $result['status']);
        $book = self::body($this->rawRequest($app, 'GET', ['api' => 'books/get', 'id' => $result['bookId']], '', $cookies))['book'];
        $this->assertSame('Kindle book', $book['metadata']['title'] ?? $book['title'] ?? null);
        $this->assertSame([['name' => 'Kindle Book.azw3', 'format' => 'AZW3', 'size' => strlen($source)]],
            array_map(static fn (array $original): array => array_diff_key($original, ['id' => 0]), $book['originals']));
        $original = $this->rawRequest($app, 'GET', ['api' => 'books/original', 'id' => $result['bookId'], 'original' => $book['originals'][0]['id']], '', $cookies);
        $this->assertSame($source, $original->output(), 'the Kindle file is kept as it was chosen');
        $this->assertSame('application/vnd.amazon.ebook', $original->headers['Content-Type']);
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertSame(hash('sha256', $epub), (string) $pdo->query('SELECT original_hash_sha256 FROM book')->fetchColumn(), 'the book is the EPUB, like the app');
        $this->assertSame([], array_merge(glob($this->root . '/data/tmp/*.source') ?: [], glob($this->root . '/data/tmp/*.epub') ?: []), 'no temporary file is left');
        foreach ($this->dataFiles() as $contents) {
            $this->assertFalse(str_contains($contents, 'kindle source'), 'the Kindle file is stored encrypted');
        }

        // The same converted EPUB again: already in the library.
        $this->assertSame('duplicate', $this->uploadKindle($app, $cookies, $csrf, $epub, $source, 'again.mobi')['status']);

        // Like the app, a conversion must open without errors.
        $brokenPath = $this->temporaryDir() . '/broken.epub';
        $zip = new \ZipArchive();
        $zip->open($brokenPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('OEBPS/part00000.html', '<html/>');
        $zip->close();
        $broken = $this->uploadKindle($app, $cookies, $csrf, (string) file_get_contents($brokenPath), $source, 'broken.mobi');
        $this->assertSame(['failed', 'conversion_failed'], [$broken['status'], $broken['reason']]);

        // Same content with another cover: the person chooses, and the Kindle file follows the choice.
        $edition = (string) file_get_contents($this->makeEpub(['title' => 'Kindle book, new cover', 'cover' => self::jpeg(300, 450, [1, 2, 3])]));
        $otherSource = str_repeat('another kindle file ', 50);
        $review = $this->uploadKindle($app, $cookies, $csrf, $edition, $otherSource, 'Edition.mobi');
        $this->assertSame('review', $review['status']);
        $this->now += 60;
        $resolved = self::body($this->request($app, 'POST', 'uploads/resolve', ['id' => $review['review']['id'], 'choice' => 'use_imported'], $cookies, $csrf))['result'];
        $this->assertSame('imported', $resolved['status']);
        $book = self::body($this->rawRequest($app, 'GET', ['api' => 'books/get', 'id' => $resolved['bookId']], '', $cookies))['book'];
        $this->assertSame(['Edition.mobi', 'MOBI', strlen($otherSource)], [$book['originals'][0]['name'], $book['originals'][0]['format'], $book['originals'][0]['size']]);
        $original = $this->rawRequest($app, 'GET', ['api' => 'books/original', 'id' => $resolved['bookId'], 'original' => $book['originals'][0]['id']], '', $cookies);
        $this->assertSame($otherSource, $original->output());
        $this->assertSame('application/x-mobipocket-ebook', $original->headers['Content-Type']);

        $third = $this->uploadKindle($app, $cookies, $csrf, $epub, $source, 'Kindle Book.azw3');
        $this->assertSame('review', $third['status']);
        $this->request($app, 'POST', 'uploads/resolve', ['id' => $third['review']['id'], 'choice' => 'keep_library'], $cookies, $csrf);
        $this->assertSame(4, (int) $pdo->query('SELECT COUNT(*) FROM blob')->fetchColumn(), 'the book, its Kindle file, cover and thumbnail');
        $this->assertSame(4, count(glob($this->root . '/data/blobs/*') ?: []));
    }

    public function testKindleUploadChecks(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $start = fn (array $data): ?string => self::errorCode($this->request($app, 'POST', 'uploads/start', $data, $cookies, $csrf));
        $this->assertSame('not_epub', $start(['name' => 'book.mobi', 'size' => 10]), 'the browser converts Kindle books first');
        $this->assertSame('not_epub', $start(['name' => 'book.azw3', 'size' => 10, 'converted' => 10]));
        $this->assertSame('not_epub', $start(['name' => 'book.azw3', 'size' => 10, 'converted' => '5']));
        $this->assertSame('invalid_field', $start(['name' => 'book.epub', 'size' => 10, 'converted' => 5]));
        $this->assertSame('too_large', $start(['name' => 'big.mobi', 'size' => 300 * 1024 * 1024, 'converted' => 10]));
        $this->assertSame('too_large', $start(['name' => 'big.mobi', 'size' => 300 * 1024 * 1024, 'converted' => 290 * 1024 * 1024]));
        $this->assertSame(null, $start(['name' => 'fine.azw3', 'size' => 400 * 1024 * 1024, 'converted' => 200 * 1024 * 1024]), 'each file has its own limit');
    }

    public function testUploadChecks(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $this->assertSame('not_epub', self::errorCode($this->request($app, 'POST', 'uploads/start', ['name' => 'book.pdf', 'size' => 10], $cookies, $csrf)));
        $this->assertSame('too_large', self::errorCode($this->request($app, 'POST', 'uploads/start', ['name' => 'big.epub', 'size' => 300 * 1024 * 1024], $cookies, $csrf)));
        $id = self::body($this->request($app, 'POST', 'uploads/start', ['name' => 'b.epub', 'size' => 10], $cookies, $csrf))['id'];
        $wrong = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '5'], '12345', $cookies, $csrf);
        $this->assertSame(409, $wrong->status);
        $this->assertSame(0, self::body($wrong)['error']['received']);
        $json = $this->request($app, 'POST', 'uploads/part', ['x' => 1], $cookies, $csrf);
        $this->assertSame('binary_required', self::errorCode($json));
        $noCsrf = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], '12345', $cookies);
        $this->assertSame('bad_csrf_token', self::errorCode($noCsrf));
        $this->assertSame('upload_incomplete', self::errorCode($this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf)));
        $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], '0123456789', $cookies, $csrf);
        $failed = self::body($this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf))['result'];
        $this->assertSame(['status' => 'failed', 'reason' => 'cannot_open', 'name' => 'b.epub'], $failed);
    }

    public function testEditPrepareDownloadAndDelete(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Draft']))['bookId'];
        $this->now += 10;
        $edited = $this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => [
            'title' => '  Final title ', 'subtitle' => '', 'authors' => ['Ana Maria', ' ', 'Bruno'], 'sortAuthor' => 'Maria, Ana',
            'language' => 'pt-BR', 'publisher' => 'Casa', 'publishedDate' => 'March 3, 2001', 'description' => 'Sobre.', 'tags' => ['Ficção', ''],
            'isbn' => '9780306406157', 'seriesName' => 'Saga', 'seriesIndex' => '2,5',
        ]], $cookies, $csrf);
        $this->assertSame(200, $edited->status, $edited->body);
        $book = self::body($edited)['book'];
        $this->assertSame('Final title', $book['title']);
        $this->assertSame(null, $book['subtitle']);
        $this->assertSame(['Ana Maria', 'Bruno'], $book['authors']);
        $this->assertSame('2001-03-03', $book['publishedDate']);
        $this->assertSame(['Ficção'], $book['tags']);
        $this->assertSame(2.5, $book['seriesIndex']);
        $this->assertSame('EDITED', $book['status']);
        $this->assertSame('MANUAL', $book['source']);
        $this->assertSame(2, $book['revision']);
        $this->assertSame('title_required', self::errorCode($this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => ' ']], $cookies, $csrf)));

        $export = self::body($this->request($app, 'POST', 'books/export', ['id' => $bookId], $cookies, $csrf));
        $this->assertSame('PREPARED', $export['book']['status']);
        $this->assertSame(3, $export['book']['revision']);
        $this->assertSame('Ana Maria - Final title.epub', $export['fileName']);
        parse_str((string) parse_url($export['download'], PHP_URL_QUERY), $query);
        $file = $this->rawRequest($app, 'GET', $query, '', $cookies);
        $this->assertSame(200, $file->status);
        $this->assertSame('application/epub+zip', $file->headers['Content-Type']);
        $this->assertTrue(str_contains($file->headers['Content-Disposition'], "filename*=UTF-8''Ana%20Maria%20-%20Final%20title.epub"));
        $epub = $file->output();
        $this->assertSame((int) $file->headers['Content-Length'], strlen($epub));
        $downloaded = $this->temporaryDir() . '/downloaded.epub';
        file_put_contents($downloaded, $epub);
        $archive = \Foliore\Epub\EpubArchive::open($downloaded);
        $parsed = (new \Foliore\Epub\EpubParser())->parse($archive);
        $archive->close();
        $this->assertSame('Final title', $parsed['metadata']['title']);
        $this->assertSame(['Ana Maria', 'Bruno'], $parsed['metadata']['authors']);

        $this->now += 10;
        $again = self::body($this->request($app, 'POST', 'books/export', ['id' => $bookId], $cookies, $csrf));
        $this->assertSame(3, $again['book']['revision'], 'a current prepared EPUB is not written again');

        $cover = $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $bookId], self::jpeg(800, 1200, [200, 0, 0]), $cookies, $csrf);
        $this->assertSame(200, $cover->status, $cover->body);
        $this->assertSame('OUTDATED_PREPARED', self::body($cover)['book']['status']);
        $this->assertTrue(self::body($cover)['book']['cover'] !== $again['book']['cover']);
        $this->assertSame('unreadable_image', self::errorCode($this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $bookId], 'nope', $cookies, $csrf)));

        $original = $this->rawRequest($app, 'GET', ['api' => 'books/original', 'id' => $bookId, 'original' => $again['book']['originals'][0]['id']], '', $cookies);
        $this->assertSame(200, $original->status);
        $this->assertSame('Draft', (function (string $bytes): ?string {
            $path = $this->temporaryDir() . '/original.epub';
            file_put_contents($path, $bytes);
            $archive = \Foliore\Epub\EpubArchive::open($path);
            return (new \Foliore\Epub\EpubParser())->parse($archive)['metadata']['title'];
        })($original->output()), 'the original is kept as imported');

        $lines = Database::open($this->root . '/data/foliore.sqlite')->query('SELECT line FROM book_change ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['imported', 'metadata_updated', 'prepared_epub', 'cover_updated'], array_map(static fn (string $line): string => json_decode($line, true)['type'], $lines));

        $deleted = self::body($this->request($app, 'POST', 'books/delete', ['ids' => [$bookId]], $cookies, $csrf));
        $this->assertSame(1, $deleted['deleted']);
        $this->assertSame([], glob($this->root . '/data/blobs/*') ?: [], 'every file of the book is gone');
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        foreach (['book', 'book_metadata', 'epub_technical_info', 'book_original', 'book_change', 'blob'] as $table) {
            $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $table);
        }
    }

    /**
     * The reader's copy (books/read): editing a book's details does not make
     * the server prepare it again, nor the browser download it again; a cover
     * chosen in Foliore does.
     */
    public function testReaderOpensWithoutPreparingAgainAfterEdits(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Draft']))['bookId'];
        $blobs = fn (): int => count(glob($this->root . '/data/blobs/*') ?: []);
        $read = fn (): array => self::body($this->request($app, 'GET', 'books/read', null, $cookies, [], '127.0.0.1', ['id' => $bookId]));
        $fileOf = function (array $opened) use ($app, $cookies): string {
            parse_str((string) parse_url($opened['file'], PHP_URL_QUERY), $query);
            $file = $this->rawRequest($app, 'GET', $query, '', $cookies);
            $this->assertSame(200, $file->status);
            $path = $this->temporaryDir() . '/read.epub';
            file_put_contents($path, $file->output());
            return $path;
        };
        $coverIn = static function (string $path): string {
            $archive = \Foliore\Epub\EpubArchive::open($path);
            $parsed = (new \Foliore\Epub\EpubParser())->parse($archive);
            $bytes = (string) $archive->readBytes((string) $parsed['coverPath']);
            $archive->close();
            return $bytes;
        };

        // A book never prepared reads its original: nothing is written.
        $first = $read();
        $this->assertSame(1, $first['book']['revision']);
        $this->assertSame('IMPORTED', $first['book']['status']);
        $this->assertSame(null, $first['reading']['position']);
        $this->assertSame([], $first['reading']['bookmarks']);
        $original = $first['version'];
        $this->assertTrue(str_ends_with($first['file'], '&v=' . $original));
        $this->assertSame('Draft', (function (string $path): ?string {
            $archive = \Foliore\Epub\EpubArchive::open($path);
            return (new \Foliore\Epub\EpubParser())->parse($archive)['metadata']['title'];
        })($fileOf($first)));

        $this->now += 10;
        $metadata = ['title' => 'Final', 'authors' => ['Ana']];
        $this->assertSame(200, $this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => $metadata], $cookies, $csrf)->status);
        $again = $read();
        $this->assertSame($original, $again['version'], 'new details do not change what the reader reads');
        $this->assertSame('Final', $again['book']['title']);
        $this->assertSame(2, $again['book']['revision']);

        // Once prepared (an export), the reader keeps that EPUB through later edits.
        $export = self::body($this->request($app, 'POST', 'books/export', ['id' => $bookId], $cookies, $csrf));
        $prepared = $read()['version'];
        $this->assertTrue($prepared !== $original);
        $this->assertTrue(str_contains($export['download'], 'v=' . $prepared));
        $files = $blobs();
        $this->now += 10;
        $this->assertSame(200, $this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Later'] + $metadata], $cookies, $csrf)->status);
        $later = $read();
        $this->assertSame($prepared, $later['version']);
        $this->assertSame('OUTDATED_PREPARED', $later['book']['status'], 'the reader does not prepare it');
        $this->assertSame($files, $blobs());

        // A cover chosen in Foliore shows in the reader: the book is prepared with it, once.
        $jpeg = self::jpeg(800, 1200, [200, 0, 0]);
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $bookId], $jpeg, $cookies, $csrf)->status);
        $withCover = $read();
        $this->assertTrue($withCover['version'] !== $prepared);
        $this->assertSame('PREPARED', $withCover['book']['status']);
        $cover = $coverIn($fileOf($withCover));
        $this->assertSame([800, 1200], array_slice(getimagesizefromstring($cover), 0, 2), 'the chosen cover is in the EPUB read');
        $this->assertSame($withCover['version'], $read()['version'], 'and it is not prepared again');

        // The EPUB's own cover again: the original, which has it.
        $this->assertSame(200, $this->request($app, 'POST', 'books/recover-cover', ['id' => $bookId], $cookies, $csrf)->status);
        $this->assertSame($original, $read()['version']);

        // Any other version asks for the prepared EPUB, as exports always did.
        $file = $this->rawRequest($app, 'GET', ['api' => 'books/file', 'id' => $bookId, 'v' => 'old'], '', $cookies);
        $this->assertSame(200, $file->status);
        $this->assertTrue(str_contains($file->headers['Content-Disposition'], 'Later.epub'));

        $this->assertSame(401, $this->request($app, 'GET', 'books/read', null, [], [], '127.0.0.1', ['id' => $bookId])->status);
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'GET', 'books/read', null, $cookies, [], '127.0.0.1', ['id' => 'nope'])));

        // The list carries each large cover's version, for a book's page to show at once.
        $listed = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0];
        $detail = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '127.0.0.1', ['id' => $bookId]))['book'];
        $this->assertSame($detail['coverFull'], $listed['coverFull']);
        $this->assertTrue(is_string($listed['coverFull']));
    }

    public function testTrash(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $file = $this->makeEpub(['title' => 'Lucíola']);
        $bookId = $this->upload($app, $cookies, $csrf, $file)['bookId'];
        $otherId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Senhora', 'identifier' => 'urn:x:senhora', 'text' => 'Outro']))['bookId'];
        $this->now += 10;
        $this->assertSame(['trashed' => 1], self::body($this->request($app, 'POST', 'books/trash', ['ids' => [$bookId, 'missing']], $cookies, $csrf)));

        $list = self::body($this->request($app, 'GET', 'books', null, $cookies));
        $this->assertSame([$otherId], array_column($list['books'], 'id'));
        $this->assertSame(1, $list['trash']);
        $trash = self::body($this->request($app, 'GET', 'trash', null, $cookies));
        $this->assertSame([$bookId], array_column($trash['books'], 'id'));
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now), $trash['books'][0]['trashedAt']);
        $this->assertSame(($this->now + 30 * 86400) * 1000, $trash['books'][0]['deleteAt']);
        $this->assertSame('book_in_trash', self::errorCode($this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'X']], $cookies, $csrf)));
        $this->assertSame('book_in_trash', self::errorCode($this->request($app, 'POST', 'books/prepare', ['id' => $bookId], $cookies, $csrf)));

        // The same file again is a new book; the trashed one stays in the Trash.
        $again = $this->upload($app, $cookies, $csrf, $file);
        $this->assertSame('imported', $again['status']);
        $this->assertTrue($again['bookId'] !== $bookId);
        $this->request($app, 'POST', 'books/delete', ['ids' => [$again['bookId']]], $cookies, $csrf);

        $this->assertSame(['restored' => 1], self::body($this->request($app, 'POST', 'books/restore', ['ids' => [$bookId, $otherId]], $cookies, $csrf)));
        $this->assertSame(0, self::body($this->request($app, 'GET', 'books', null, $cookies))['trash']);
        $this->assertSame(200, $this->request($app, 'POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Lucíola (1862)']], $cookies, $csrf)->status);

        $this->request($app, 'POST', 'books/trash', ['ids' => [$bookId, $otherId]], $cookies, $csrf);
        $this->assertSame(['deleted' => 2], self::body($this->request($app, 'POST', 'trash/empty', [], $cookies, $csrf)));
        $this->assertSame([], self::body($this->request($app, 'GET', 'trash', null, $cookies))['books']);
        $this->assertSame([], glob($this->root . '/data/blobs/*') ?: []);

        // 30 days in the Trash delete a book when the library is listed.
        $kept = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Kept', 'identifier' => 'urn:x:kept', 'text' => 'Kept']))['bookId'];
        $gone = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Gone', 'identifier' => 'urn:x:gone', 'text' => 'Gone']))['bookId'];
        $this->request($app, 'POST', 'books/trash', ['ids' => [$gone]], $cookies, $csrf);
        $this->now += 29 * 86400;
        $this->request($app, 'POST', 'books/trash', ['ids' => [$kept]], $cookies, $csrf);
        $this->now += 86400;
        $this->assertSame(1, self::body($this->request($app, 'GET', 'books', null, $cookies))['trash']);
        $this->assertSame([$kept], array_column(self::body($this->request($app, 'GET', 'trash', null, $cookies))['books'], 'id'));
    }

    /** An image pasted, dropped or picked in Edit › Covers joins the book's covers without being used (covers/add). */
    public function testAnImageSentJoinsTheCovers(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Iracema', 'identifier' => 'urn:x:iracema', 'text' => 'Iracema']))['bookId'];
        $coverOf = fn (): mixed => self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['cover'];
        $before = $coverOf();

        $added = $this->rawRequest($app, 'POST', ['api' => 'covers/add', 'book' => $bookId], self::jpeg(600, 900, [0, 90, 200]), $cookies, $csrf);
        $this->assertSame(200, $added->status, $added->body);
        $cover = self::body($added)['cover'];
        $this->assertSame(['uploaded', $bookId, false, 600, 900], [$cover['source'], $cover['bookId'], $cover['current'], $cover['width'], $cover['height']]);
        $this->assertSame($before, $coverOf(), 'the book keeps its cover');
        $listed = self::body($this->request($app, 'GET', 'covers', null, $cookies, [], '203.0.113.7', ['book' => $bookId]))['covers'];
        $this->assertSame([$cover['id'], false], [$listed[0]['id'], $listed[0]['current']], 'the newest of its covers');

        // Used, it is the book's cover.
        $used = self::body($this->request($app, 'POST', 'covers/use', ['id' => $cover['id']], $cookies, $csrf));
        $this->assertTrue($used['book']['cover'] !== $before);

        $this->assertSame('unreadable_image', self::errorCode($this->rawRequest($app, 'POST', ['api' => 'covers/add', 'book' => $bookId], 'nope', $cookies, $csrf)));
        $this->assertSame('book_not_found', self::errorCode($this->rawRequest($app, 'POST', ['api' => 'covers/add', 'book' => 'nope'], self::jpeg(10, 10, [0, 0, 0]), $cookies, $csrf)));
        $this->assertSame('bad_csrf_token', self::errorCode($this->rawRequest($app, 'POST', ['api' => 'covers/add', 'book' => $bookId], self::jpeg(10, 10, [0, 0, 0]), $cookies)));
        $this->request($app, 'POST', 'books/trash', ['ids' => [$bookId]], $cookies, $csrf);
        $this->assertSame('book_not_found', self::errorCode($this->rawRequest($app, 'POST', ['api' => 'covers/add', 'book' => $bookId], self::jpeg(10, 10, [0, 0, 0]), $cookies, $csrf)), 'not to a book in the Trash');
    }

    public function testRatings(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Iracema', 'identifier' => 'urn:x:iracema', 'text' => 'Iracema']))['bookId'];
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Senhora', 'identifier' => 'urn:x:senhora', 'text' => 'Senhora']))['bookId'];
        $ratingOf = function (string $id) use ($app, $cookies): mixed {
            $list = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'];
            return array_column($list, 'rating', 'id')[$id];
        };
        $this->assertSame(null, $ratingOf($first));

        $rated = self::body($this->request($app, 'POST', 'books/rating', ['ids' => [$first, $second], 'rating' => 4], $cookies, $csrf));
        $this->assertSame([$first => 4, $second => 4], $rated['ratings']);
        $this->assertSame(4, $ratingOf($second));
        $this->request($app, 'POST', 'books/rating', ['ids' => [$first], 'rating' => 5], $cookies, $csrf);
        $this->assertSame(5, self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $first]))['book']['rating']);

        // Editing the book keeps its rating, and the answer carries it.
        $edited = self::body($this->request($app, 'POST', 'books/update', ['id' => $first, 'metadata' => ['title' => 'Iracema (1865)']], $cookies, $csrf));
        $this->assertSame(5, $edited['book']['rating']);

        // Out of range, not a whole number, or a book that is not there: nothing changes.
        foreach ([0, 6, 3.5, '4'] as $wrong) {
            $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'books/rating', ['ids' => [$first], 'rating' => $wrong], $cookies, $csrf)));
        }
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'books/rating', ['ids' => [$first, 'missing'], 'rating' => 1], $cookies, $csrf)));
        $this->assertSame(5, $ratingOf($first));

        // null takes it away.
        $cleared = self::body($this->request($app, 'POST', 'books/rating', ['ids' => [$second], 'rating' => null], $cookies, $csrf));
        $this->assertSame([$second => null], $cleared['ratings']);
        $this->assertSame(null, $ratingOf($second));

        // The Trash keeps it; deleting the book for good takes it away.
        $this->request($app, 'POST', 'books/trash', ['ids' => [$first]], $cookies, $csrf);
        $this->assertSame([5], array_column(self::body($this->request($app, 'GET', 'trash', null, $cookies))['books'], 'rating'));
        $this->request($app, 'POST', 'books/restore', ['ids' => [$first]], $cookies, $csrf);
        $this->assertSame(5, $ratingOf($first));
        $this->request($app, 'POST', 'books/delete', ['ids' => [$first]], $cookies, $csrf);
        $this->assertSame(0, (int) $app->pdo()->query('SELECT count(*) FROM book_rating')->fetchColumn());
    }

    public function testOnlineMetadataThroughTheApi(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Dune', 'authors' => ['Frank Herbert']]))['bookId'];
        $asked = [];
        $cover = self::jpeg(400, 600, [200, 120, 40]);
        $app->metadataFetch = static function (string $url) use (&$asked, $cover): string {
            $asked[] = $url;
            return match (true) {
                str_starts_with($url, 'https://openlibrary.org/search.json') => '{"docs":[{"key":"/works/OL893415W","title":"Dune","author_name":["Frank Herbert"],'
                    . '"author_key":["OL79034A"],"editions":{"numFound":3,"docs":[{"key":"/books/OL1M","title":"Dune","language":["eng"],"isbn":["9780441172719"],'
                    . '"publisher":["Ace"],"publish_date":["1990"],"cover_i":123}]}}]}',
                $url === 'https://openlibrary.org/books/OL1M.json' => '{"key":"/books/OL1M","title":"Dune","publishers":["Ace Books"],"publish_date":"1990",'
                    . '"isbn_13":["9780441172719"],"works":[{"key":"/works/OL893415W"}],"series":["Dune ; 1"],"covers":[123]}',
                $url === 'https://openlibrary.org/works/OL893415W.json' => '{"key":"/works/OL893415W","title":"Dune","description":{"value":"A desert planet."},"subjects":["Science fiction"]}',
                str_starts_with($url, 'https://covers.openlibrary.org/') => $cover,
                str_starts_with($url, 'https://archive.org/advancedsearch.php') => '{"response":{"docs":[]}}',
                str_starts_with($url, 'https://catalogue.bnf.fr/') => '<r xmlns:srw="http://www.loc.gov/zing/srw/"><srw:numberOfRecords>0</srw:numberOfRecords></r>',
                default => throw new \Foliore\Metadata\HttpFailure(404),
            };
        };
        $draft = ['title' => 'Dune', 'authors' => ['Frank Herbert'], 'language' => 'en', 'isbn' => null];
        $this->assertSame(401, $this->request($app, 'POST', 'metadata/search', ['id' => $bookId, 'metadata' => $draft], [], $csrf)->status);
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'metadata/search', ['id' => 'nope', 'metadata' => $draft], $cookies, $csrf)));
        $search = $this->request($app, 'POST', 'metadata/search', ['id' => $bookId, 'metadata' => $draft], $cookies, $csrf);
        $this->assertSame(200, $search->status, $search->body);
        $found = self::body($search);
        $this->assertSame('ready', $found['status']);
        $first = $found['candidates'][0];
        $this->assertSame(['openlibrary:/books/OL1M', 'Ace', '9780441172719'], [$first['id'], $first['metadata']['publisher'], $first['metadata']['isbn']]);
        $this->assertTrue(str_contains($search->body, '"identifiers":{'));

        $resolved = $this->request($app, 'POST', 'metadata/resolve', ['candidate' => $first], $cookies, $csrf);
        $this->assertSame(200, $resolved->status, $resolved->body);
        $detail = self::body($resolved)['candidate'];
        $this->assertSame(['Ace Books', 'Dune', 1, 'A desert planet.', true], [$detail['metadata']['publisher'], $detail['metadata']['seriesName'],
            $detail['metadata']['seriesIndex'], $detail['metadata']['description'], $detail['detailsResolved']]);
        $coverUrl = 'https://covers.openlibrary.org/b/id/123-L.jpg?default=false';
        $this->assertSame(['url' => $coverUrl, 'width' => 400, 'height' => 600], $detail['cover']);

        $preview = $this->request($app, 'GET', 'metadata/cover', null, $cookies, [], '203.0.113.7', ['url' => $coverUrl]);
        $this->assertSame([200, 'image/jpeg', $cover], [$preview->status, $preview->headers['Content-Type'], $preview->body]);
        $this->assertSame(400, $this->request($app, 'GET', 'metadata/cover', null, $cookies, [], '203.0.113.7', ['url' => 'https://example.com/a.jpg'])->status);
        $this->assertSame(400, $this->request($app, 'POST', 'metadata/resolve', ['candidate' => ['id' => 'x']], $cookies, $csrf)->status);

        $before = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['coverFull'];
        $applied = $this->request($app, 'POST', 'books/cover-from-url', ['id' => $bookId, 'url' => $coverUrl], $cookies, $csrf);
        $this->assertSame(200, $applied->status, $applied->body);
        $this->assertFalse(self::body($applied)['book']['coverFull'] === $before);
        $this->assertSame(400, $this->request($app, 'POST', 'books/cover-from-url', ['id' => $bookId, 'url' => 'https://example.com/a.jpg'], $cookies, $csrf)->status);
        // Catalog answers were kept: showing and applying the cover asked for it once.
        $this->assertSame(1, count(array_filter($asked, static fn (string $url): bool => $url === $coverUrl)));
    }

    public function testPublishedCoversFromTheCatalogsWithNoAi(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Torto Arado', 'authors' => ['Itamar Vieira Junior']]))['bookId'];
        $images = [
            123 => self::jpeg(400, 600, [200, 120, 40]),
            456 => self::jpeg(330, 500, [40, 120, 200]),
            789 => self::jpeg(330, 500, [40, 120, 200]),
            999 => self::jpeg(600, 400, [10, 10, 10]),
        ];
        $asked = [];
        $app->metadataFetch = static function (string $url) use (&$asked, $images): string {
            $asked[] = $url;
            if (preg_match('~^https://covers\.openlibrary\.org/b/id/(\d+)-L\.jpg\?default=false$~', $url, $match) === 1 && isset($images[(int) $match[1]])) {
                return $images[(int) $match[1]];
            }
            return match (true) {
                str_starts_with($url, 'https://openlibrary.org/search.json') => '{"docs":[{"key":"/works/OL1W","title":"Torto Arado","author_name":["Itamar Vieira Junior"],'
                    . '"editions":{"numFound":4,"docs":[{"key":"/books/OL1M","title":"Torto Arado","language":["por"],"publisher":["Todavia"],"publish_date":["2019"],"cover_i":123}]}}]}',
                $url === 'https://openlibrary.org/works/OL1W/editions.json?limit=50' => json_encode(['entries' => [
                    ['key' => '/books/OL2M', 'covers' => [999], 'languages' => [['key' => '/languages/por']], 'publishers' => ['Wide'], 'publish_date' => '2020'],
                    ['key' => '/books/OL3M', 'covers' => [456], 'languages' => [['key' => '/languages/eng']], 'publishers' => ['Verso'], 'publish_date' => 'May 2023'],
                    ['key' => '/books/OL4M', 'covers' => [-1]],
                    ['key' => '/books/OL1M', 'covers' => [123], 'languages' => [['key' => '/languages/por']], 'publishers' => ['Todavia']],
                    ['key' => '/books/OL5M', 'covers' => [789], 'languages' => [['key' => '/languages/por']], 'publishers' => ['Leya'], 'publish_date' => '2019'],
                ]]),
                str_starts_with($url, 'https://archive.org/advancedsearch.php') => '{"response":{"docs":[]}}',
                str_starts_with($url, 'https://catalogue.bnf.fr/') => '<r xmlns:srw="http://www.loc.gov/zing/srw/"><srw:numberOfRecords>0</srw:numberOfRecords></r>',
                default => throw new \Foliore\Metadata\HttpFailure(404),
            };
        };
        $draft = ['title' => 'Torto Arado', 'authors' => ['Itamar Vieira Junior'], 'language' => 'pt-BR'];
        $this->assertSame(401, $this->request($app, 'POST', 'metadata/covers', ['id' => $bookId, 'metadata' => $draft], [], $csrf)->status);
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'metadata/covers', ['id' => 'nope', 'metadata' => $draft], $cookies, $csrf)));
        // No AI key is needed: the exact edition first, then the work's other editions in the book's language; a cover that is
        // not cover-shaped, and the same image again, are left out.
        $answer = $this->request($app, 'POST', 'metadata/covers', ['id' => $bookId, 'metadata' => $draft], $cookies, $csrf);
        $this->assertSame(200, $answer->status, $answer->body);
        $result = self::body($answer);
        $this->assertSame('ready', $result['status']);
        $this->assertSame([['Todavia, 2019', 400, 600], ['Leya, 2019', 330, 500]],
            array_map(static fn (array $c): array => [$c['label'], $c['width'], $c['height']], $result['found']));
        $this->assertSame(0, count(array_filter($asked, static fn (string $url): bool => !str_contains($url, 'openlibrary.org') && !str_contains($url, 'archive.org')
            && !str_contains($url, 'bnf.fr'))), 'only the open catalogs are asked');
        // A cover found is used like the AI's.
        $before = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $bookId]))['book']['coverFull'];
        $used = $this->request($app, 'POST', 'ai/use-cover', ['id' => $bookId, 'candidate' => $result['found'][1]['id']], $cookies, $csrf);
        $this->assertSame(200, $used->status, $used->body);
        $this->assertFalse(self::body($used)['book']['coverFull'] === $before);

        // Nothing found in the catalogs: empty, not an error.
        $empty = self::body($this->request($app, 'POST', 'metadata/covers', ['id' => $bookId, 'metadata' => ['title' => 'Zzqx', 'authors' => []]], $cookies, $csrf));
        $this->assertSame(['empty', []], [$empty['status'], $empty['found']]);
    }

    public function testBatchEdit(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'One', 'text' => 'one']))['bookId'];
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Two', 'text' => 'two']))['bookId'];
        $this->assertSame('batch_no_changes', self::errorCode($this->request($app, 'POST', 'books/update-batch', ['ids' => [$first], 'patch' => ['publisher' => ' ']], $cookies, $csrf)));
        $result = self::body($this->request($app, 'POST', 'books/update-batch', ['ids' => [$second, $first], 'patch' => ['seriesName' => 'Saga', 'seriesIndexStart' => 3, 'tags' => ['A', 'B']]], $cookies, $csrf));
        $this->assertSame(2, $result['updated']);
        $books = [];
        foreach (self::body($this->request($app, 'GET', 'books', null, $cookies))['books'] as $book) {
            $books[$book['id']] = $book;
        }
        $this->assertSame(3.0, (float) $books[$second]['seriesIndex']);
        $this->assertSame(4.0, (float) $books[$first]['seriesIndex']);
        $this->assertSame(['A', 'B'], $books[$first]['tags']);
        $this->assertSame(['Ada Lovelace'], $books[$first]['authors'], 'fields left out are kept');
    }

    public function testPasswordChangeAndReinstallKeepTheBooksReadable(): void
    {
        [$app, $cookies, $csrf, $recovery] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->makeEpub())['bookId'];
        $changed = $this->request($app, 'POST', 'settings/password', ['current' => 'correct horse battery', 'new' => 'new secret phrase', 'confirm' => 'new secret phrase'], $cookies, $csrf);
        $this->assertSame(200, $changed->status, $changed->body);
        $this->assertSame(200, $this->rawRequest($app, 'GET', ['api' => 'books/cover', 'id' => $bookId], '', $cookies)->status, 'this browser keeps access');

        $login = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'admin', 'password' => 'new secret phrase']);
        $this->assertSame(200, $login->status, $login->body);
        $this->assertSame(null, self::body($login)['recoveryKey']);
        $fresh = [Sessions::COOKIE => (string) self::cookieValue($login, Sessions::COOKIE)];
        $this->assertSame(200, $this->rawRequest($this->app(), 'GET', ['api' => 'books/cover', 'id' => $bookId], '', $fresh)->status);

        // Forgot the password: delete config.php and install again over the same folder.
        unlink($this->root . '/config.php');
        $prepare = $this->request($this->app(), 'POST', 'install/prepare', ['dataDir' => 'data']);
        $this->assertSame(200, $prepare->status, $prepare->body);
        $prepared = self::body($prepare);
        $this->assertTrue($prepared['needsRecoveryKey']);
        $input = ['password' => 'third password', 'passwordConfirm' => 'third password', 'dataDir' => 'data', 'language' => 'en', 'theme' => 'system'];
        $this->assertSame('recovery_key_required', self::errorCode($this->request($this->app(), 'POST', 'install/finish', $input)));
        $this->assertSame('wrong_recovery_key', self::errorCode($this->request($this->app(), 'POST', 'install/finish', $input + ['recoveryKey' => 'AAAA-BBBB-CCCC-DDDD-EEEE-FFFF-GGGG-HHHH'])));
        $this->assertFalse(is_file($this->root . '/config.php'));
        $installed = $this->request($this->app(), 'POST', 'install/finish', $input + ['recoveryKey' => strtolower($recovery)]);
        $this->assertSame(200, $installed->status, $installed->body);
        $this->assertSame(null, self::body($installed)['recoveryKey'], 'the recovery key stays the same');
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($installed, Sessions::COOKIE)];
        $this->assertSame(200, $this->rawRequest($this->app(), 'GET', ['api' => 'books/cover', 'id' => $bookId], '', $cookies)->status);
        $this->assertSame(1, count(self::body($this->request($this->app(), 'GET', 'books', null, $cookies))['books']));
    }

    public function testNewRecoveryKeyNeedsThePassword(): void
    {
        [$app, $cookies, $csrf, $recovery] = $this->installed();
        $this->assertSame('wrong_current_password', self::errorCode($this->request($app, 'POST', 'settings/recovery-key', ['password' => 'wrong one'], $cookies, $csrf)));
        $new = self::body($this->request($app, 'POST', 'settings/recovery-key', ['password' => 'correct horse battery'], $cookies, $csrf))['recoveryKey'];
        $this->assertTrue($new !== $recovery && strlen($new) === 39);
    }

    public function testOlderSessionsAndLibrariesGetAKeyAtSignIn(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        // As left by the first version: no library key, a session without one.
        $pdo->exec("DELETE FROM settings WHERE key LIKE 'vault.%'");
        $pdo->exec('UPDATE sessions SET vault_key = NULL');
        $this->assertSame('not_signed_in', self::errorCode($this->request($app, 'POST', 'uploads/finish', ['id' => 'x'], $cookies, $csrf)));
        $this->assertSame('not_signed_in', self::errorCode($this->request($app, 'GET', 'books', null, $cookies)), 'that session is closed');
        $login = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery']);
        $this->assertTrue(is_string(self::body($login)['recoveryKey']), 'the first sign-in after the update shows a recovery key');
        $fresh = [Sessions::COOKIE => (string) self::cookieValue($login, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($login)['csrf']];
        $this->assertSame('imported', $this->upload($this->app(), $fresh, $csrf, $this->makeEpub())['status']);
    }
}

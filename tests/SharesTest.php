<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\Sessions;
use Foliore\Sharing\ShareError;
use Foliore\Sharing\ShareFile;
use Foliore\Sharing\Shares;
use Foliore\Storage\Database;

/** Share links: made by a signed-in account, opened by anyone who has the address, for a week. */
final class SharesTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';

    /** @var (\Closure(string): ?string)|null another server's answers, for a link of another Foliore */
    private ?\Closure $elsewhere = null;

    private function app(): App
    {
        $app = new App($this->root, fn (): int => $this->now);
        $app->shareFetch = $this->elsewhere;
        return $app;
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} the administrator's cookies and CSRF header */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        // The share page writes its text from the same files the browser loads.
        symlink(dirname(__DIR__) . '/assets', $this->root . '/assets');
        $response = $this->request($this->app(), 'POST', 'install/finish', [
            'username' => 'Johan', 'password' => 'admin password', 'passwordConfirm' => 'admin password',
            'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [[Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    private function upload(array $cookies, array $csrf, array $epub): string
    {
        $bytes = (string) file_get_contents($this->makeEpub($epub));
        $start = $this->request($this->app(), 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        $this->assertSame(200, $this->rawRequest($this->app(), 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf)->status);
        $finish = $this->request($this->app(), 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result']['bookId'];
    }

    /** A visitor with no session: only the address. @param array<string, string> $query */
    private function visit(array $query, string $language = 'en-US,en;q=0.8', string $method = 'GET'): Response
    {
        return $this->app()->handle(new Request($method, $query, [
            'REQUEST_METHOD' => $method,
            'REMOTE_ADDR' => '198.51.100.20',
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'HTTP_ACCEPT_LANGUAGE' => $language,
        ], []));
    }

    private static function token(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return (string) $query['share'];
    }

    /** @return list<string> every file under the data folder's shares, read raw */
    private function shareFiles(): array
    {
        return array_map(static fn (string $path): string => (string) file_get_contents($path), glob($this->root . '/data/shares/*/*') ?: []);
    }

    public function testFileRoundTrip(): void
    {
        $dir = $this->temporaryDir();
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        foreach ([0, 1, 65535, 65536, 65537, 200_000] as $length) {
            $content = $length === 0 ? '' : random_bytes($length);
            $path = "$dir/$length.book";
            // Handed over in uneven pieces, as a library file is.
            $size = ShareFile::write($path, $key, 'place', static function (callable $write) use ($content): void {
                foreach (str_split($content, 70_001) as $piece) {
                    $write($piece);
                }
            });
            $this->assertSame($length, $size);
            $this->assertSame($content, ShareFile::readString($path, $key, 'place'), "$length bytes");
            $this->assertFalse($length > 100 && str_contains((string) file_get_contents($path), substr($content, 0, 32)), 'the file is encrypted');
        }
        $path = "$dir/200000.book";
        $this->assertThrows(ShareError::class, static fn () => ShareFile::readString($path, sodium_crypto_secretstream_xchacha20poly1305_keygen(), 'place'));
        $this->assertThrows(ShareError::class, static fn () => ShareFile::readString($path, $key, 'another place'));
        // A file cut at a part's end has no closing tag: it does not pass for a shorter book.
        $bytes = (string) file_get_contents($path);
        file_put_contents("$dir/cut.book", substr($bytes, 0, 9 + 24 + 65536 + 17));
        $this->assertThrows(ShareError::class, static fn () => ShareFile::readString("$dir/cut.book", $key, 'place'));
        file_put_contents("$dir/longer.book", $bytes . 'x');
        $this->assertThrows(ShareError::class, static fn () => ShareFile::readString("$dir/longer.book", $key, 'place'));
        $this->assertThrows(ShareError::class, static fn () => ShareFile::readString("$dir/missing.book", $key, 'place'));
    }

    public function testShareOneBook(): void
    {
        [$cookies, $csrf] = $this->installed();
        $bookId = $this->upload($cookies, $csrf, ['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis'], 'text' => 'Capitu e seus olhos de ressaca.']);

        $this->assertSame('not_signed_in', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$bookId]])));
        $this->assertSame('bad_csrf_token', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$bookId]], $cookies)));
        foreach ([null, [], 'x', [1], [''], array_fill(0, Shares::MAX_BOOKS + 1, $bookId)] as $ids) {
            $this->assertSame('invalid_field', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => $ids], $cookies, $csrf)));
        }
        $this->assertSame('book_not_found', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => ['nope']], $cookies, $csrf)));
        $this->assertSame([], glob($this->root . '/data/shares/*') ?: [], 'a refused link leaves nothing behind');

        $made = $this->request($this->app(), 'POST', 'shares/create', ['ids' => [$bookId]], $cookies, $csrf);
        $this->assertSame(200, $made->status, $made->body);
        $body = self::body($made);
        $this->assertTrue(preg_match('/^index\.php\?share=[A-Za-z0-9_-]{22}$/', $body['url']) === 1, $body['url']);
        $token = self::token($body['url']);
        $this->assertSame($this->now + 7 * 86400, $body['share']['expiresAt']);
        $this->assertSame('Dom Casmurro', $body['share']['books'][0]['title']);
        $this->assertFalse(str_contains($made->body, 'url":"' . $body['share']['id']), 'the id is not the token');
        $this->assertTrue($body['share']['id'] !== $token && !str_contains(json_encode($body['share']), $token));

        // The owner's list shows the link, never its address: only the link carries the key.
        $list = self::body($this->request($this->app(), 'GET', 'shares', null, $cookies));
        $this->assertSame(7, $list['days']);
        $this->assertSame([$body['share']['id']], array_column($list['shares'], 'id'));
        $this->assertFalse(str_contains(json_encode($list), $token));

        // Nothing in the data folder says what the token is or holds the book readable.
        $main = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertFalse(str_contains(json_encode($main->query('SELECT * FROM share')->fetchAll()), $token));
        $files = $this->shareFiles();
        $this->assertSame(2, count($files), 'the book and its cover');
        foreach ($files as $file) {
            $this->assertTrue(str_starts_with($file, ShareFile::MAGIC));
            $this->assertFalse(str_contains($file, 'mimetype') || str_contains($file, 'JFIF') || str_contains($file, $token), 'the copies are encrypted');
        }

        // The page, for a visitor who is not signed in, in their language.
        $page = $this->visit(['share' => $token], 'pt-PT,pt;q=0.9,en;q=0.5');
        $this->assertSame(200, $page->status);
        $this->assertTrue(str_starts_with($page->headers['Content-Type'], 'text/html'));
        $this->assertSame('private, no-store', $page->headers['Cache-Control']);
        $this->assertSame('noindex, nofollow', $page->headers['X-Robots-Tag']);
        $this->assertSame('no-referrer', $page->headers['Referrer-Policy']);
        $this->assertTrue(str_contains($page->headers['Content-Security-Policy'], "default-src 'none'"), 'the page runs no script');
        $this->assertFalse(str_contains($page->body, '<script'));
        foreach (['<html lang="pt-BR"', 'Dom Casmurro', 'Machado de Assis', 'Baixar EPUB', 'Este link funciona até',
            'href="index.php?share=' . $token . '&amp;file=0"', 'download="Machado de Assis - Dom Casmurro.epub"',
            '<meta property="og:title" content="Dom Casmurro">',
            '<meta property="og:image" content="https://books.example.org/library/index.php?share=' . $token . '&amp;cover=0">'] as $expected) {
            $this->assertTrue(str_contains($page->body, $expected), "the page has $expected");
        }
        $this->assertTrue(str_contains($this->visit(['share' => $token], 'de')->body, 'EPUB herunterladen'));
        $this->assertTrue(str_contains($this->visit(['share' => $token], '')->body, 'Baixar EPUB'), 'without a language, the installation\'s own');
        $this->assertTrue(str_contains($this->visit(['share' => $token], 'xx')->body, 'Baixar EPUB'));

        // The book itself: the EPUB as Export gives it, whole.
        $file = $this->visit(['share' => $token, 'file' => '0']);
        $this->assertSame(200, $file->status);
        $this->assertSame('application/epub+zip', $file->headers['Content-Type']);
        $this->assertTrue(str_contains($file->headers['Content-Disposition'], "filename*=UTF-8''Machado%20de%20Assis%20-%20Dom%20Casmurro.epub"));
        $epub = $file->output();
        $this->assertSame((string) strlen($epub), $file->headers['Content-Length']);
        $this->assertSame($body['share']['books'][0]['size'], strlen($epub));
        $path = $this->temporaryDir() . '/shared.epub';
        file_put_contents($path, $epub);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $this->assertSame('application/epub+zip', $zip->getFromName('mimetype'));
        $this->assertTrue(str_contains((string) $zip->getFromName('OEBPS/text/chapter.xhtml'), 'olhos de ressaca'));
        $zip->close();
        $export = self::body($this->request($this->app(), 'POST', 'books/export', ['id' => $bookId], $cookies, $csrf));
        parse_str((string) parse_url($export['download'], PHP_URL_QUERY), $query);
        $this->assertSame(hash('sha256', $this->rawRequest($this->app(), 'GET', $query, '', $cookies)->output()), hash('sha256', $epub));

        $cover = $this->visit(['share' => $token, 'cover' => '0']);
        $this->assertSame(200, $cover->status);
        $this->assertSame('image/jpeg', $cover->headers['Content-Type']);
        $this->assertTrue(getimagesizefromstring($cover->body) !== false);

        // What does not exist looks the same whatever the reason.
        $wrong = substr($token, 0, 21) . ($token[21] === 'A' ? 'B' : 'A');
        foreach ([['share' => $wrong], ['share' => 'short'], ['share' => ''], ['share' => $token, 'file' => '1'], ['share' => $token, 'file' => '-1'],
            ['share' => $token, 'file' => 'x'], ['share' => $token, 'cover' => '7'], ['share' => $wrong, 'file' => '0']] as $query) {
            $gone = $this->visit($query);
            $this->assertSame(404, $gone->status, json_encode($query));
            $this->assertTrue(str_contains($gone->body, 'This link no longer works'));
            $this->assertFalse(str_contains($gone->body, 'Dom Casmurro'));
        }
        $this->assertSame(404, $this->visit(['share' => $token], 'en', 'POST')->status, 'only read');

        // Editing the book afterwards does not change the copy; a week later the link is gone, with its files.
        $this->request($this->app(), 'POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Outro título', 'authors' => ['Machado de Assis']]], $cookies, $csrf);
        $this->assertTrue(str_contains($this->visit(['share' => $token])->body, 'Dom Casmurro'));
        $this->now += 7 * 86400 - 1;
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '0'])->status);
        $this->now += 1;
        $this->assertSame(404, $this->visit(['share' => $token])->status);
        $this->assertSame(404, $this->visit(['share' => $token, 'file' => '0'])->status);
        $this->assertSame([], self::body($this->request($this->app(), 'GET', 'shares', null, $cookies))['shares']);
        $this->assertSame(0, (int) $main->query('SELECT COUNT(*) FROM share')->fetchColumn() + (int) $main->query('SELECT COUNT(*) FROM share_item')->fetchColumn());
        // The folder goes when a later link is made or listed and it is an hour old by the file clock.
        touch($this->root . '/data/shares/' . $body['share']['id'], time() - 7200);
        $this->request($this->app(), 'GET', 'shares', null, $cookies);
        $this->assertSame([], glob($this->root . '/data/shares/*') ?: []);
    }

    public function testShareSeveralAndEnd(): void
    {
        [$cookies, $csrf] = $this->installed();
        $first = $this->upload($cookies, $csrf, ['title' => 'Iracema', 'authors' => ['José de Alencar'], 'identifier' => 'urn:uuid:11111111-1111-4111-8111-111111111111']);
        $second = $this->upload($cookies, $csrf, ['title' => 'O Cortiço', 'authors' => [], 'cover' => false, 'text' => 'Outro livro.', 'identifier' => 'urn:uuid:22222222-2222-4222-8222-222222222222']);

        $made = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$second, $first, $second]], $cookies, $csrf));
        $this->assertSame(['O Cortiço', 'Iracema'], array_column($made['share']['books'], 'title'), 'in the order asked, each book once');
        $token = self::token($made['url']);

        $page = $this->visit(['share' => $token]);
        foreach (['<meta property="og:title" content="2 books">', 'O Cortiço · Iracema', 'Unknown author', 'José de Alencar',
            'file=0', 'file=1', 'cover=1', 'aria-label="Download Iracema"'] as $expected) {
            $this->assertTrue(str_contains($page->body, $expected), "the page has $expected");
        }
        $this->assertFalse(str_contains($page->body, 'cover=0'), 'a book without a cover shows none');
        $this->assertSame(404, $this->visit(['share' => $token, 'cover' => '0'])->status);
        $this->assertTrue(str_contains($this->visit(['share' => $token, 'file' => '0'])->headers['Content-Disposition'], 'O%20Corti%C3%A7o.epub'));
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '1'])->status);

        // A second link for the same book is another link, with its own key.
        $other = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$first]], $cookies, $csrf));
        $this->assertTrue($other['url'] !== $made['url']);
        $this->assertSame([$other['share']['id'], $made['share']['id']], array_column(self::body($this->request($this->app(), 'GET', 'shares', null, $cookies))['shares'], 'id'));

        // Ending one deletes its copies and leaves the other.
        $this->assertSame('bad_csrf_token', self::errorCode($this->request($this->app(), 'POST', 'shares/delete', ['id' => $made['share']['id']], $cookies)));
        $this->assertSame('not_found', self::errorCode($this->request($this->app(), 'POST', 'shares/delete', ['id' => 'nope'], $cookies, $csrf)));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'shares/delete', ['id' => $made['share']['id']], $cookies, $csrf)->status);
        $this->assertSame(404, $this->visit(['share' => $token])->status);
        $this->assertSame(404, $this->visit(['share' => $token, 'file' => '0'])->status);
        $this->assertSame([$this->root . '/data/shares/' . $other['share']['id']], glob($this->root . '/data/shares/*') ?: []);
        $this->assertSame(200, $this->visit(['share' => self::token($other['url'])])->status);

        // A book in the Trash is not shared.
        $this->request($this->app(), 'POST', 'books/trash', ['ids' => [$second]], $cookies, $csrf);
        $this->assertSame('book_in_trash', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$first, $second]], $cookies, $csrf)));
        $this->assertSame(1, count(glob($this->root . '/data/shares/*') ?: []));
    }

    public function testDeletingABookForGoodEndsItsLinks(): void
    {
        [$cookies, $csrf] = $this->installed();
        $first = $this->upload($cookies, $csrf, ['title' => 'Iracema', 'authors' => ['José de Alencar'], 'identifier' => 'urn:uuid:11111111-1111-4111-8111-111111111111']);
        $second = $this->upload($cookies, $csrf, ['title' => 'O Cortiço', 'text' => 'Outro livro.', 'identifier' => 'urn:uuid:22222222-2222-4222-8222-222222222222']);
        $third = $this->upload($cookies, $csrf, ['title' => 'Helena', 'text' => 'Mais um livro.', 'identifier' => 'urn:uuid:33333333-3333-4333-8333-333333333333']);
        $alone = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$first]], $cookies, $csrf));
        $several = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$second, $first, $third]], $cookies, $csrf));
        $aloneToken = self::token($alone['url']);
        $token = self::token($several['url']);
        $folder = $this->root . '/data/shares/' . $several['share']['id'];
        $this->assertSame(6, count(glob("$folder/*") ?: []), 'three books and three covers');

        // In the Trash the book can still come back: its links go on working.
        $this->request($this->app(), 'POST', 'books/trash', ['ids' => [$first]], $cookies, $csrf);
        $this->assertSame(200, $this->visit(['share' => $aloneToken, 'file' => '0'])->status);
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '1'])->status);

        // Deleted for good, it leaves them: the link that had only it ends, the other keeps its other books.
        $this->assertSame(1, self::body($this->request($this->app(), 'POST', 'books/delete', ['ids' => [$first]], $cookies, $csrf))['deleted']);
        $this->assertSame(404, $this->visit(['share' => $aloneToken])->status);
        $this->assertSame(404, $this->visit(['share' => $aloneToken, 'file' => '0'])->status);
        $this->assertFalse(is_dir($this->root . '/data/shares/' . $alone['share']['id']), 'the ended link keeps no copy');
        $page = $this->visit(['share' => $token]);
        $this->assertSame(200, $page->status);
        $this->assertFalse(str_contains($page->body, 'Iracema'));
        foreach (['O Cortiço', 'Helena', 'file=0', 'file=2', 'cover=2'] as $expected) {
            $this->assertTrue(str_contains($page->body, $expected), "the page has $expected");
        }
        $this->assertFalse(str_contains($page->body, 'file=1'));
        $this->assertSame(404, $this->visit(['share' => $token, 'file' => '1'])->status);
        $this->assertSame(404, $this->visit(['share' => $token, 'cover' => '1'])->status);
        $this->assertTrue(str_contains($this->visit(['share' => $token, 'file' => '0'])->headers['Content-Disposition'], 'O%20Corti%C3%A7o'));
        $kept = $this->visit(['share' => $token, 'file' => '2']);
        $this->assertSame(200, $kept->status);
        $this->assertTrue(str_contains($kept->headers['Content-Disposition'], 'Helena'), 'each book that stays keeps its place');
        $this->assertSame(200, $this->visit(['share' => $token, 'cover' => '2'])->status);
        $this->assertSame(['0.book', '0.cover', '2.book', '2.cover'], array_map('basename', glob("$folder/*") ?: []), 'the deleted book\'s copy is gone');
        $list = self::body($this->request($this->app(), 'GET', 'shares', null, $cookies))['shares'];
        $this->assertSame([$several['share']['id']], array_column($list, 'id'));
        $this->assertSame(['O Cortiço', 'Helena'], array_column($list[0]['books'], 'title'));

        // Another account's links are not this account's to touch, whatever the book's id.
        (new Shares(Database::open($this->root . '/data/foliore.sqlite'), $this->root . '/data'))->forgetBooks('someone-else', [$second, $third]);
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '0'])->status);

        // Emptying the Trash does the same; the last book gone, the link ends.
        $this->request($this->app(), 'POST', 'books/trash', ['ids' => [$third]], $cookies, $csrf);
        $this->assertSame(1, self::body($this->request($this->app(), 'POST', 'trash/empty', [], $cookies, $csrf))['deleted']);
        $this->assertSame(404, $this->visit(['share' => $token, 'file' => '2'])->status);
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '0'])->status);
        $this->request($this->app(), 'POST', 'books/trash', ['ids' => [$second]], $cookies, $csrf);
        $this->assertSame(1, self::body($this->request($this->app(), 'POST', 'trash/empty', [], $cookies, $csrf))['deleted']);
        $this->assertSame(404, $this->visit(['share' => $token])->status);
        $this->assertSame([], glob($this->root . '/data/shares/*') ?: []);
        $main = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertSame(0, (int) $main->query('SELECT COUNT(*) FROM share')->fetchColumn() + (int) $main->query('SELECT COUNT(*) FROM share_item')->fetchColumn());
    }

    public function testAReplacedBookKeepsItsLinkUntilItIsDeleted(): void
    {
        [$cookies, $csrf] = $this->installed();
        $old = $this->upload($cookies, $csrf, ['title' => 'Primeira edição']);
        $made = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$old]], $cookies, $csrf));
        $token = self::token($made['url']);

        // The same book in another file, taken in place of the library's.
        $bytes = (string) file_get_contents($this->makeEpub(['title' => 'Segunda edição', 'cover' => self::jpeg(300, 450, [1, 2, 3])]));
        $id = self::body($this->request($this->app(), 'POST', 'uploads/start', ['name' => 'edition.epub', 'size' => strlen($bytes)], $cookies, $csrf))['id'];
        $this->rawRequest($this->app(), 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $review = self::body($this->request($this->app(), 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf))['result'];
        $this->assertSame('review', $review['status']);
        $new = self::body($this->request($this->app(), 'POST', 'uploads/resolve', ['id' => $review['review']['id'], 'choice' => 'use_imported'], $cookies, $csrf))['result'];
        $this->assertSame('imported', $new['status']);
        $this->assertTrue($new['bookId'] !== $old);

        // The link still hands out the copy made then, and now belongs to the book that stayed.
        $page = $this->visit(['share' => $token]);
        $this->assertSame(200, $page->status);
        $this->assertTrue(str_contains($page->body, 'Primeira edição'));
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '0'])->status);
        $this->assertSame([$new['bookId']], array_column(self::body($this->request($this->app(), 'GET', 'shares', null, $cookies))['shares'][0]['books'], 'id'));

        $this->request($this->app(), 'POST', 'books/trash', ['ids' => [$new['bookId']]], $cookies, $csrf);
        $this->assertSame(1, self::body($this->request($this->app(), 'POST', 'books/delete', ['ids' => [$new['bookId']]], $cookies, $csrf))['deleted']);
        $this->assertSame(404, $this->visit(['share' => $token])->status);
        $this->assertSame([], glob($this->root . '/data/shares/*') ?: []);
    }

    public function testAccountsShareApart(): void
    {
        [$admin, $adminCsrf] = $this->installed();
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $admin, $adminCsrf)->status);
        $signIn = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $this->assertSame(200, $signIn->status, $signIn->body);
        $ana = [Sessions::COOKIE => (string) self::cookieValue($signIn, Sessions::COOKIE)];
        $anaCsrf = ['X-Foliore-CSRF' => self::body($signIn)['csrf']];
        $anaId = self::body($this->request($this->app(), 'GET', 'state', null, $ana))['account']['id'];

        $book = $this->upload($ana, $anaCsrf, ['title' => 'Livro da Ana']);
        $made = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$book]], $ana, $anaCsrf));
        $token = self::token($made['url']);
        $this->assertSame(200, $this->visit(['share' => $token, 'file' => '0'])->status, 'a library of its own shares too');

        // Another account neither sees the link nor ends it, administrator or not.
        $this->assertSame([], self::body($this->request($this->app(), 'GET', 'shares', null, $admin))['shares']);
        $this->assertSame('not_found', self::errorCode($this->request($this->app(), 'POST', 'shares/delete', ['id' => $made['share']['id']], $admin, $adminCsrf)));
        $this->assertSame('book_not_found', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$book]], $admin, $adminCsrf)));
        $this->assertSame(200, $this->visit(['share' => $token])->status);

        // Deleting the account ends its links and deletes their copies.
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/delete', ['id' => $anaId, 'confirm' => 'ana'], $admin, $adminCsrf)->status);
        $this->assertSame(404, $this->visit(['share' => $token])->status);
        $this->assertSame([], glob($this->root . '/data/shares/*') ?: []);
    }

    /** Import books: a share link pasted, of this server (another account's) or of another Foliore. */
    public function testImportFromALink(): void
    {
        [$admin, $adminCsrf] = $this->installed();
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $admin, $adminCsrf)->status);
        $signIn = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $ana = [Sessions::COOKIE => (string) self::cookieValue($signIn, Sessions::COOKIE)];
        $anaCsrf = ['X-Foliore-CSRF' => self::body($signIn)['csrf']];
        $first = $this->upload($ana, $anaCsrf, ['title' => 'Iracema', 'authors' => ['José de Alencar'], 'identifier' => 'urn:x:iracema', 'text' => 'Verdes mares bravios.']);
        $second = $this->upload($ana, $anaCsrf, ['title' => 'Senhora', 'authors' => ['José de Alencar'], 'identifier' => 'urn:x:senhora', 'text' => 'Aurélia.']);
        $made = self::body($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$first, $second]], $ana, $anaCsrf));
        $token = self::token($made['url']);
        $address = 'https://books.example.org/library/' . $made['url'];

        // Its books, as anyone with the link reads them, for another server.
        $listing = $this->visit(['share' => $token, 'list' => '1']);
        $this->assertSame(200, $listing->status);
        $this->assertSame('noindex, nofollow', $listing->headers['X-Robots-Tag']);
        $this->assertSame(['Iracema', 'Senhora'], array_column(self::body($listing)['books'], 'title'));
        $this->assertSame(404, $this->visit(['share' => substr($token, 0, 21) . 'x', 'list' => '1'])->status);

        // Pasted in the administrator's library: the whole address, with words around it, or only its end.
        $link = fn (string $url): \Foliore\Http\Response => $this->request($this->app(), 'POST', 'uploads/link', ['url' => $url], $admin, $adminCsrf);
        foreach (["Olha estes: $address", $made['url']] as $pasted) {
            $books = self::body($link($pasted))['books'];
            $this->assertSame(['Iracema', 'Senhora'], array_column($books, 'title'));
            $this->assertSame([['José de Alencar'], ['José de Alencar']], array_column($books, 'authors'));
            $this->assertSame([0, 1], array_column($books, 'position'));
        }
        $this->assertSame('share_link_invalid', self::errorCode($link('https://books.example.org/library/')));
        $this->assertSame('share_gone', self::errorCode($link('index.php?share=' . str_repeat('A', 22))));
        $this->assertSame('not_signed_in', self::errorCode($this->request($this->app(), 'POST', 'uploads/link', ['url' => $address])));

        $import = fn (int $position, string $url = ''): array => self::body($this->request($this->app(), 'POST', 'uploads/link-book',
            ['url' => $url ?: $address, 'position' => $position, 'name' => 'Iracema.epub'], $admin, $adminCsrf));
        $imported = $import(0)['result'];
        $this->assertSame('imported', $imported['status']);
        $titles = fn (): array => array_column(self::body($this->request($this->app(), 'GET', 'books', null, $admin))['books'], 'title');
        $this->assertSame(['Iracema'], $titles());
        $this->assertSame('duplicate', $import(0)['result']['status'], 'a book already in the library is not imported twice');
        $this->assertSame('share_gone', self::errorCode($this->request($this->app(), 'POST', 'uploads/link-book', ['url' => $address, 'position' => 7], $admin, $adminCsrf)));
        $this->assertSame(0, (int) Database::open($this->root . '/data/foliore.sqlite')->query("SELECT COUNT(*) FROM upload")->fetchColumn() + count(glob($this->root . '/data/users/*/tmp/uploads/*') ?: []), 'nothing is left behind');

        // Another Foliore: fetched from it over HTTPS, by its list, or by its page for a server from before the list.
        $page = $this->visit(['share' => $token])->body;
        $file = $this->visit(['share' => $token, 'file' => '1'])->output();
        $asked = [];
        $list = true;
        $this->elsewhere = function (string $url) use (&$asked, &$list, $listing, $page, $file): ?string {
            $asked[] = $url;
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (isset($query['list'])) {
                return $list ? $listing->body : null;
            }
            return isset($query['file']) ? ($query['file'] === '1' ? $file : null) : $page;
        };
        $other = 'https://leitura.example.net/foliore/index.php?share=' . $token;
        $this->assertSame(['Iracema', 'Senhora'], array_column(self::body($link($other))['books'], 'title'));
        $this->assertSame('https://leitura.example.net/foliore/index.php?share=' . $token . '&list=1', $asked[0]);
        $list = false;
        $fromPage = self::body($link($other))['books'];
        $this->assertSame([['Iracema', ['José de Alencar'], 0], ['Senhora', ['José de Alencar'], 1]],
            array_map(static fn (array $book): array => [$book['title'], $book['authors'], $book['position']], $fromPage));
        $this->assertSame(['Iracema', 'Senhora'], array_column(self::body($link('https://leitura.example.net/foliore/?share=' . $token))['books'], 'title'), 'a folder, without index.php');
        $this->assertSame('imported', $import(1, $other)['result']['status']);
        $this->assertSame(['Iracema', 'Senhora'], $titles());
        $this->assertSame('share_unavailable', self::errorCode($this->request($this->app(), 'POST', 'uploads/link-book', ['url' => $other, 'position' => 0], $admin, $adminCsrf)));

        // Only public addresses are asked for.
        $asked = [];
        foreach (['https://127.0.0.1/index.php?share=' . $token, 'https://10.1.2.3/index.php?share=' . $token, 'https://localhost/index.php?share=' . $token] as $private) {
            $this->assertSame('share_link_invalid', self::errorCode($link($private)), $private);
        }
        $this->assertSame([], $asked);
    }

    public function testTooManyLinks(): void
    {
        [$cookies, $csrf] = $this->installed();
        $book = $this->upload($cookies, $csrf, ['title' => 'Um livro']);
        $userId = self::body($this->request($this->app(), 'GET', 'state', null, $cookies))['account']['id'];
        $main = Database::open($this->root . '/data/foliore.sqlite');
        $insert = $main->prepare('INSERT INTO share (id, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)');
        for ($index = 0; $index < Shares::MAX_LINKS; $index++) {
            $insert->execute([bin2hex(random_bytes(16)), $userId, $this->now, $this->now + 60]);
        }
        $this->assertSame('too_many_shares', self::errorCode($this->request($this->app(), 'POST', 'shares/create', ['ids' => [$book]], $cookies, $csrf)));
        $this->now += 60;
        $this->assertSame(200, $this->request($this->app(), 'POST', 'shares/create', ['ids' => [$book]], $cookies, $csrf)->status, 'expired links do not count');
    }

    public function testBeforeInstalling(): void
    {
        $this->root = $this->temporarySite();
        symlink(dirname(__DIR__) . '/assets', $this->root . '/assets');
        $gone = $this->visit(['share' => 'AAAAAAAAAAAAAAAAAAAAAA']);
        $this->assertSame(404, $gone->status);
        $this->assertTrue(str_contains($gone->body, 'This link no longer works'));
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Library\Reading;
use Foliore\Sync\Json;
use Foliore\Sync\JsonNumber;
use Foliore\Sync\JsonObject;
use Foliore\Sync\Journal;
use Foliore\Sync\ReadingChannel;
use Foliore\Sync\ReadingState;

require_once __DIR__ . '/SyncDevice.php';

/**
 * Reading positions and bookmarks: the app's records (ReadingState.kt), the
 * reader's API, the full sync carrying them both ways, and the reading
 * channel's file format.
 */
final class ReadingTest extends TestCase
{
    private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function locator(string $href, float $progression = 0.0, int $offset = 0, string $quote = ''): JsonObject
    {
        $locator = Reading::locator(['href' => $href, 'progression' => $progression, 'textOffset' => $offset, 'quote' => $quote]);
        if ($locator === null) {
            throw new \RuntimeException('invalid locator');
        }
        return $locator;
    }

    private static function position(string $bookId, JsonObject $locator, int $clock, string $deviceId): JsonObject
    {
        return new JsonObject(['bookId' => $bookId, 'contentHash' => self::HASH, 'locator' => $locator, 'clock' => new JsonNumber((string) $clock), 'deviceId' => $deviceId]);
    }

    public function testPositionsAndBookmarksAreTheAppsRecords(): void
    {
        $device = new SyncDevice($this->temporaryDir(), $this->temporaryDir(), 'web-a');
        $reading = $device->reading();
        $now = $device->now * 1000;

        $this->assertTrue($reading->savePosition('book-1', self::HASH, self::locator('OEBPS/ch1.xhtml', 0.25, 120, 'Era uma vez')));
        $this->assertFalse($reading->savePosition('book-1', self::HASH, self::locator('OEBPS/ch1.xhtml', 0.25, 120, 'Era uma vez')), 'the same place is not saved again');
        $position = $reading->position('book-1', self::HASH);
        $this->assertSame($now, $position->int('clock'));
        $this->assertSame('web-a', $position->get('deviceId'));
        $this->assertSame(null, $reading->position('book-1', str_repeat('b', 64)), 'another edition of the book starts over');

        // The newest record wins, whatever order the records come in.
        $this->assertFalse($reading->merge(ReadingState::of([self::position('book-1', self::locator('OEBPS/ch9.xhtml'), $now - 5000, 'android-1')])));
        $this->assertTrue($reading->merge(ReadingState::of([self::position('book-1', self::locator('OEBPS/ch2.xhtml', 0.5), $now + 5000, 'android-1')])));
        $this->assertSame('OEBPS/ch2.xhtml', $reading->position('book-1', self::HASH)->object('locator')->get('href'));
        // A page turned here afterwards is later than every record seen, even with a clock behind.
        $reading->savePosition('book-1', self::HASH, self::locator('OEBPS/ch3.xhtml'));
        $this->assertSame($now + 5001, $reading->position('book-1', self::HASH)->int('clock'));

        $id = $reading->addBookmark('book-1', self::HASH, self::locator('OEBPS/ch3.xhtml', 0.1, 40, 'Noite'), 'Capítulo três');
        $this->assertTrue(is_string($id) && preg_match('/^[0-9a-f-]{36}$/', $id) === 1);
        $this->assertSame(null, $reading->addBookmark('book-1', self::HASH, self::locator('OEBPS/ch3.xhtml', 0.2, 40), 'Again'), 'one bookmark per point');
        $this->assertSame(['Capítulo três'], array_map(static fn (JsonObject $b): string => $b->get('title'), $reading->bookmarks('book-1', self::HASH)));
        $this->assertTrue($reading->deleteBookmark($id));
        $this->assertSame([], $reading->bookmarks('book-1', self::HASH));
        $kept = $reading->state()->bookmarks;
        $this->assertSame(true, $kept[0]->get('deleted'), 'a deletion stays as a newer record, so other devices drop the bookmark too');

        foreach ([['href' => '../x.xhtml'], ['href' => '/x.xhtml'], ['href' => 'x.xhtml', 'progression' => 1.5], ['href' => 'x.xhtml', 'textOffset' => -1],
            ['href' => 'https://example.com/x'], ['href' => 'x.xhtml', 'quote' => str_repeat('a', 201)], ['href' => '']] as $bad) {
            $this->assertSame(null, Reading::locator($bad + ['progression' => 0, 'textOffset' => 0, 'quote' => '']), json_encode($bad));
        }

        $reading->retain(['book-2' => true]);
        $this->assertTrue($reading->state()->isEmpty(), 'records of books no longer here are dropped');
    }

    public function testTheReaderApi(): void
    {
        [$app, $cookies, $csrf] = $this->installedWithBook();
        $books = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'];
        $id = $books[0]['id'];

        $empty = self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]));
        $this->assertSame(null, $empty['position']);
        $this->assertSame([], $empty['bookmarks']);

        $locator = ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.5, 'textOffset' => 33, 'quote' => 'Hello'];
        $this->assertSame(['saved' => true], self::body($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => $locator], $cookies, $csrf)));
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => ['href' => '../../etc']], $cookies, $csrf)));
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => 'nope', 'locator' => $locator], $cookies, $csrf)));

        $added = self::body($this->request($app, 'POST', 'reading/bookmark', ['id' => $id, 'locator' => $locator, 'title' => 'Um'], $cookies, $csrf));
        $this->assertSame('Um', $added['bookmarks'][0]['title']);
        $shown = self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]));
        $this->assertSame($locator, $shown['position']['locator']);
        $this->assertSame(true, $shown['position']['own']);
        $removed = self::body($this->request($app, 'POST', 'reading/bookmark-delete', ['id' => $id, 'bookmark' => $added['bookmarks'][0]['id']], $cookies, $csrf));
        $this->assertSame([], $removed['bookmarks']);

        // Without Google Drive, leaving and pulling only save here.
        $this->assertSame(['saved' => true, 'channel' => 'off'], self::body($this->request($app, 'POST', 'reading/leave',
            ['id' => $id, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.75, 'textOffset' => 90, 'quote' => '']], $cookies, $csrf)));
        $this->assertSame('off', self::body($this->request($app, 'POST', 'reading/pull', ['id' => $id], $cookies, $csrf))['channel']);

        // The reader opens the prepared EPUB without counting it as an export.
        $open = self::body($this->request($app, 'POST', 'books/open', ['id' => $id], $cookies, $csrf));
        $this->assertTrue(str_starts_with($open['file'], 'index.php?api=books/file&id='));
        $this->assertSame(null, $open['book']['lastExportedAt']);

        // The reader's page has its own policy: the book's styles and fonts, nothing else that runs.
        $page = $app->handle(new \Foliore\Http\Request('GET', ['read' => $id], ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'], $cookies));
        $this->assertTrue(str_contains($page->body, 'data-page="reader"'));
        $policy = $page->headers['Content-Security-Policy'];
        $this->assertTrue(str_contains($policy, "style-src 'self' 'unsafe-inline' blob:") && str_contains($policy, "frame-src blob:"), $policy);
        $this->assertTrue(preg_match("/script-src 'self' 'nonce-[A-Za-z0-9_-]+';/", $policy) === 1, $policy);
        $library = $app->handle(new \Foliore\Http\Request('GET', [], ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'], $cookies));
        $this->assertTrue(str_contains($library->headers['Content-Security-Policy'], "style-src 'self';"), 'the rest of the app keeps the strict policy');
    }

    public function testTheFullSyncCarriesPositionsBothWays(): void
    {
        $remote = $this->temporaryDir();
        $a = new SyncDevice($this->temporaryDir(), $remote, 'web-a');
        $b = new SyncDevice($this->temporaryDir(), $remote, 'web-b');
        $id = $a->import($this->makeEpub(['title' => 'Lido']));
        $a->sync();
        $b->sync();
        $hash = $a->books->get($id)['book']['originalHashSha256'];

        $a->reading()->savePosition($id, $hash, self::locator('OEBPS/text/chapter.xhtml', 0.3, 10, 'Um'));
        $a->sync();
        $b->sync();
        $this->assertSame(10, $b->reading()->position($id, $hash)->object('locator')->int('textOffset'));
        $this->assertSame('web-a', $b->reading()->position($id, $hash)->get('deviceId'));

        $b->now += 600;
        $b->reading()->savePosition($id, $hash, self::locator('OEBPS/text/chapter.xhtml', 0.6, 20, 'Dois'));
        $b->reading()->addBookmark($id, $hash, self::locator('OEBPS/text/chapter.xhtml', 0.6, 20), 'Marcado');
        $b->sync();
        $a->sync();
        $this->assertSame(20, $a->reading()->position($id, $hash)->object('locator')->int('textOffset'));
        $this->assertSame(['Marcado'], array_map(static fn (JsonObject $x): string => $x->get('title'), $a->reading()->bookmarks($id, $hash)));

        $a->editor()->delete([$id]);
        $a->sync();
        $this->assertTrue($a->reading()->state()->isEmpty(), 'a deleted book takes its positions and bookmarks with it');
        $b->sync();
        $this->assertTrue($b->reading()->state()->isEmpty());
    }

    public function testReadingFilesFollowTheFormat(): void
    {
        $file = Json::encode(new JsonObject([
            'format' => ReadingChannel::FORMAT,
            'version' => new JsonNumber('1'),
            'libraryId' => 'lib-1',
            'deviceId' => 'android-1',
            'deviceName' => 'Pixel 8',
            'updatedAt' => new JsonNumber('1800000000000'),
            'positions' => [self::position('book-1', self::locator('a.xhtml'), 5, 'android-1'), new JsonObject(['bookId' => 'bad'])],
            'bookmarks' => [],
        ]));
        $decoded = ReadingChannel::decodeFile($file, 'lib-1');
        $this->assertSame('Pixel 8', $decoded['deviceName']);
        $this->assertSame(1, count($decoded['state']->positions), 'records that do not decode are left out');
        $this->assertSame(null, ReadingChannel::decodeFile($file, 'another-library'));
        $this->assertSame('android-1', ReadingChannel::decodeFile($file, null)['deviceId']);
        $this->assertSame(null, ReadingChannel::decodeFile(str_replace('"version":1', '"version":2', $file), 'lib-1'), 'a newer version is not read');
        $this->assertSame(null, ReadingChannel::decodeFile('{"format":"other","version":1,"deviceId":"x"}', null));
        $this->assertSame(null, ReadingChannel::decodeFile('not json', null));
        $this->assertTrue(ReadingChannel::isReadingFile('foliore-reading-android-1.json'));
        $this->assertFalse(ReadingChannel::isReadingFile(Journal::COMMIT_PREFIX . 'x.json'));
    }

    /** @return array{0: \Foliore\App, 1: array<string, string>, 2: array<string, string>} */
    private function installedWithBook(): array
    {
        $root = $this->temporarySite();
        $app = new \Foliore\App($root, static fn (): int => 1_800_000_000);
        $install = $this->request($app, 'POST', 'install/finish', ['password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system']);
        $cookies = [\Foliore\Security\Sessions::COOKIE => (string) self::cookieValue($install, \Foliore\Security\Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($install)['csrf']];
        $pdo = $app->pdo();
        (new \Foliore\Library\Importer($pdo, new \Foliore\Storage\BlobStore($pdo, $root . '/data'), new \Foliore\Library\Books($pdo), 'web-api', 1_800_000_000))
            ->import($this->makeEpub(['title' => 'Para ler']), 'ler.epub', \Foliore\Security\Vault::publicKey($app->settings()));
        return [$app, $cookies, $csrf];
    }
}

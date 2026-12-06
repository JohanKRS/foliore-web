<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Json\JsonNumber;
use Foliore\Json\JsonObject;
use Foliore\Library\Reading;
use Foliore\Library\ReadingState;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;

/** Reading positions and bookmarks: the app's records (ReadingState.kt) and the reader's API. */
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
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $now = 1_800_000_000_000;
        $reading = new Reading($pdo, 'web-a', static fn (): int => $now);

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
        $this->assertSame(true, $kept[0]->get('deleted'), 'a deletion stays as a newer record');

        foreach ([['href' => '../x.xhtml'], ['href' => '/x.xhtml'], ['href' => 'x.xhtml', 'progression' => 1.5], ['href' => 'x.xhtml', 'textOffset' => -1],
            ['href' => 'https://example.com/x'], ['href' => 'x.xhtml', 'quote' => str_repeat('a', 201)], ['href' => '']] as $bad) {
            $this->assertSame(null, Reading::locator($bad + ['progression' => 0, 'textOffset' => 0, 'quote' => '']), json_encode($bad));
        }

        // Progress counts for this edition only; the newest position tells when it was last read.
        $reading->saveProgress('book-1', self::HASH, 0.4);
        $reading->saveProgress('book-3', str_repeat('c', 64), 1.7);
        $activity = $reading->activity(['book-1' => self::HASH, 'book-2' => self::HASH, 'book-3' => str_repeat('d', 64)]);
        $this->assertSame(['book-1'], array_keys($activity), 'unread books and other editions are left out');
        $this->assertSame(0.4, $activity['book-1']['fraction']);
        $this->assertSame($now + 5001, $activity['book-1']['lastReadAt'], 'the newest of this progress and the position');
        $reading->merge(ReadingState::of([self::position('book-2', self::locator('a.xhtml'), $now + 9000, 'android-1')]));
        $this->assertSame(['fraction' => null, 'lastReadAt' => $now + 9000, 'finishedAt' => null, 'readOn' => null, 'abandonedAt' => null], $reading->activity(['book-2' => self::HASH])['book-2']);
        // One book's page reads only its own rows, with the same answer.
        $this->assertSame($activity['book-1'], $reading->activityOf('book-1', self::HASH));
        $this->assertSame(['fraction' => null, 'lastReadAt' => $now + 9000, 'finishedAt' => null, 'readOn' => null, 'abandonedAt' => null], $reading->activityOf('book-2', self::HASH));
        $this->assertSame(null, $reading->activityOf('book-3', str_repeat('d', 64)), 'another edition');
        $this->assertSame(null, $reading->activityOf('book-4', self::HASH), 'never read');


        // A position read offline comes later with its time: it only counts when nothing newer was saved since.
        $this->assertFalse($reading->savePosition('book-2', self::HASH, self::locator('b.xhtml'), $now + 8000), 'older than the saved one');
        $this->assertSame('a.xhtml', $reading->position('book-2', self::HASH)->object('locator')->get('href'));
        $this->assertTrue($reading->savePosition('book-2', self::HASH, self::locator('c.xhtml'), $now + 9500));
        $this->assertSame('c.xhtml', $reading->position('book-2', self::HASH)->object('locator')->get('href'));
        // Reaching the end marks the book read, once; reading it again keeps the mark.
        $reading->saveProgress('book-1', self::HASH, 0.996);
        $finished = $reading->activityOf('book-1', self::HASH)['finishedAt'];
        $this->assertSame(true, is_int($finished) && $finished > 0, 'read at the end');
        $reading->saveProgress('book-1', self::HASH, 0.1);
        $this->assertSame($finished, $reading->activityOf('book-1', self::HASH)['finishedAt'], 'read again from the start');
        // Marked read by hand: full progress; a book never opened is not one read recently.
        $reading->markFinished('book-4', self::HASH);
        $marked = $reading->activityOf('book-4', self::HASH);
        $this->assertSame(1.0, $marked['fraction']);
        $this->assertSame(0, $marked['lastReadAt']);
        $this->assertSame(true, $marked['finishedAt'] > 0);
        $this->assertSame(true, isset($reading->activity(['book-4' => self::HASH])['book-4']), 'listed although never opened');
        // Not read: the progress and the place go, the bookmarks stay.
        $bookmark = $reading->addBookmark('book-2', self::HASH, self::locator('b.xhtml'), 'Kept');
        $reading->markUnread('book-2');
        $this->assertSame(null, $reading->position('book-2', self::HASH));
        $this->assertSame(null, $reading->activityOf('book-2', self::HASH));
        $this->assertSame($bookmark, $reading->bookmarks('book-2', self::HASH)[0]->get('id'));
        $reading->markUnread('book-1');
        $this->assertSame(null, $reading->activityOf('book-1', self::HASH));
    }

    public function testTheTimeReadIsKeptByHour(): void
    {
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $now = 1_800_000_000_000;
        $reading = new Reading($pdo, 'web-a', static fn (): int => $now);
        $hour = intdiv($now, 3_600_000);

        $this->assertSame([], $reading->time());
        $reading->addTime('book-1', 300);
        $reading->addTime('book-1', 200);
        $reading->addTime('book-2', 60, $now - 3_600_000);
        $reading->addTime('book-2', 0);
        $reading->addTime('book-1', 120, $now + 86_400_000);
        $this->assertSame([[$hour - 1, 'book-2', 60], [$hour, 'book-1', 620]], $reading->time(), 'by hour and book, a clock ahead counting now');
        $reading->addTime('book-1', 50_000);
        $this->assertSame([[$hour - 1, 'book-2', 60], [$hour, 'book-1', 3600]], $reading->time(), 'an hour holds an hour at most');

        // The hours stay when the book is marked not read: they were read.
        $reading->markUnread('book-1');
        $this->assertSame(2, count($reading->time()));
    }

    public function testWhenTheReadingOfABookEnded(): void
    {
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $now = 1_800_000_000_000;
        $reading = new Reading($pdo, 'web-a', static function () use (&$now): int {
            return $now;
        });
        $readOn = static fn (string $id): ?int => $reading->activityOf($id, self::HASH)['readOn'] ?? null;
        $day = 86_400_000;

        // Read to the end here: finished then.
        $reading->saveProgress('read', self::HASH, 0.5);
        $now += 1000;
        $reading->saveProgress('read', self::HASH, 1.0);
        $this->assertSame($now, $reading->activityOf('read', self::HASH)['finishedAt']);
        $this->assertSame($now, $readOn('read'));
        // Marked read again, or opened again at the end: still then.
        $finished = $now;
        $now += $day;
        $reading->markFinished('read', self::HASH);
        $reading->saveProgress('read', self::HASH, 1.0);
        $this->assertSame($finished, $readOn('read'));
        // Read again to the end: the reading ended later.
        $reading->saveProgress('read', self::HASH, 0.1);
        $now += $day;
        $reading->saveProgress('read', self::HASH, 0.999);
        $this->assertSame($now, $readOn('read'));

        // Marked read without having been read here, or opened only: read, at no known date.
        $reading->markFinished('never', self::HASH);
        $this->assertSame($now, $reading->activityOf('never', self::HASH)['finishedAt']);
        $this->assertSame(null, $readOn('never'));
        $reading->saveProgress('opened', self::HASH, 0.0);
        $reading->markFinished('opened', self::HASH);
        $this->assertSame(null, $readOn('opened'));
        // First opened at its end (a place kept from elsewhere): read, but not here.
        $reading->saveProgress('elsewhere', self::HASH, 1.0);
        $this->assertSame($now, $reading->activityOf('elsewhere', self::HASH)['finishedAt']);
        $this->assertSame(null, $readOn('elsewhere'));

        // Being read here, then marked read: finished then; left long ago: no known date.
        $reading->saveProgress('reading', self::HASH, 0.9);
        $reading->saveProgress('left', self::HASH, 0.4);
        $now += Reading::BEING_READ_MS - 1000;
        $reading->markFinished('reading', self::HASH);
        $this->assertSame($now, $readOn('reading'));
        $now += 2000;
        $reading->markFinished('left', self::HASH);
        $this->assertSame(null, $readOn('left'));

        // Not read takes it all away.
        $reading->markUnread('reading');
        $this->assertSame(null, $reading->activityOf('reading', self::HASH));
    }

    public function testABookStartedAndLeftIsAbandoned(): void
    {
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $now = 1_800_000_000_000;
        $reading = new Reading($pdo, 'web-a', static function () use (&$now): int {
            return $now;
        });
        $of = static fn (string $id): ?array => $reading->activityOf($id, self::HASH);

        // Being read, then abandoned: not read, and it keeps its place, how far it was read and when it was left.
        $reading->savePosition('left', self::HASH, self::locator('ch3.xhtml', 0.5));
        $reading->saveProgress('left', self::HASH, 0.34);
        $left = $now;
        $now += 86_400_000;
        $reading->markAbandoned('left', self::HASH);
        $this->assertSame(['fraction' => 0.34, 'lastReadAt' => $left, 'finishedAt' => null, 'readOn' => null, 'abandonedAt' => $now], $of('left'));
        $this->assertSame('abandoned', Reading::status($of('left')));
        $this->assertSame('ch3.xhtml', $reading->position('left', self::HASH)->object('locator')->get('href'));
        // Opened again at the same place, it stays abandoned; reading on takes the mark away.
        $this->assertFalse($reading->savePosition('left', self::HASH, self::locator('ch3.xhtml', 0.5)));
        $this->assertSame('abandoned', Reading::status($of('left')));
        $this->assertTrue($reading->savePosition('left', self::HASH, self::locator('ch2.xhtml'), $now - 1000));
        $this->assertSame('abandoned', Reading::status($of('left')), 'a place taken offline before it was marked');
        $now += 1000;
        $this->assertTrue($reading->savePosition('left', self::HASH, self::locator('ch4.xhtml')));
        $this->assertSame(null, $of('left')['abandonedAt']);
        $this->assertSame('reading', Reading::status($of('left')));

        // The library's mark goes from read to abandoned: how far it had been read comes back.
        $reading->saveProgress('cycled', self::HASH, 0.6);
        $reading->markFinished('cycled', self::HASH);
        $this->assertSame(['read', 1.0], [Reading::status($of('cycled')), $of('cycled')['fraction']]);
        $reading->markAbandoned('cycled', self::HASH);
        $this->assertSame(['abandoned', 0.6, null], [Reading::status($of('cycled')), $of('cycled')['fraction'], $of('cycled')['finishedAt']]);
        $reading->markFinished('cycled', self::HASH);
        $this->assertSame(['read', null], [Reading::status($of('cycled')), $of('cycled')['abandonedAt']]);
        $reading->markUnread('cycled');
        $this->assertSame(null, $of('cycled'));
        $this->assertSame('unread', Reading::status(null));

        // Never opened here: abandoned at no known point, and still listed.
        $reading->markFinished('never', self::HASH);
        $reading->markAbandoned('never', self::HASH);
        $this->assertSame(['fraction' => 0.0, 'lastReadAt' => 0, 'finishedAt' => null, 'readOn' => null, 'abandonedAt' => $now], $of('never'));
        $this->assertSame(true, isset($reading->activity(['never' => self::HASH])['never']));

        // Read to the end after all: read, and no longer abandoned.
        $reading->markAbandoned('end', self::HASH);
        $reading->saveProgress('end', self::HASH, 1.0);
        $this->assertSame(['read', null], [Reading::status($of('end')), $of('end')['abandonedAt']]);
    }

    /** The books marked read before the reading's end was kept: only those read here have a date. */
    public function testTheBooksReadBeforeKeepTheirDates(): void
    {
        $older = $this->temporaryDir();
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.sql') ?: [] as $file) {
            if ((int) basename($file) <= 22) {
                copy($file, $older . '/' . basename($file));
            }
        }
        $pdo = Database::open($this->temporaryDir() . '/foliore.sqlite');
        (new Migrator($pdo, $older))->migrate();
        $now = 1_800_000_000_000;
        $insert = $pdo->prepare('INSERT INTO reading_progress (book_id, content_hash, fraction, read_at, finished_at) VALUES (?, ?, ?, ?, ?)');
        foreach ([
            ['reader', 1.0, $now - 5000, $now - 5000],
            ['reread', 0.3, $now, $now - 86_400_000],
            ['by-hand-never-opened', 1.0, 0, $now],
            ['by-hand-read-long-ago', 1.0, $now - 3 * 86_400_000, $now],
            ['by-hand-just-read', 1.0, $now - 1_800_000, $now],
            ['being-read', 0.5, $now, null],
        ] as [$id, $fraction, $readAt, $finishedAt]) {
            $insert->execute([$id, self::HASH, $fraction, $readAt, $finishedAt]);
        }
        (new Migrator($pdo, dirname(__DIR__) . '/app/migrations'))->migrate();
        $reading = new Reading($pdo, 'web-a', static fn (): int => $now);
        $dates = [];
        foreach (['reader', 'reread', 'by-hand-never-opened', 'by-hand-read-long-ago', 'by-hand-just-read', 'being-read'] as $id) {
            $dates[$id] = $reading->activityOf($id, self::HASH)['readOn'];
        }
        $this->assertSame([
            'reader' => $now - 5000,
            'reread' => $now - 86_400_000,
            'by-hand-never-opened' => null,
            'by-hand-read-long-ago' => null,
            'by-hand-just-read' => $now,
            'being-read' => null,
        ], $dates);
    }

    public function testTheKindOfDeviceAPlaceComesFrom(): void
    {
        $agents = [
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36' => 'phone',
            'Mozilla/5.0 (Android 14; Mobile; rv:133.0) Gecko/133.0 Firefox/133.0' => 'phone',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => 'phone',
            'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36' => 'tablet',
            'Mozilla/5.0 (iPad; CPU OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => 'tablet',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => 'tablet',
            'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0' => 'computer',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' => 'computer',
        ];
        foreach ($agents as $agent => $kind) {
            $this->assertSame($kind, Reading::from('browser', $agent), $agent);
        }
        $this->assertSame('kindle', Reading::from('device', 'LuaSocket'));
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
        $first = self::body($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => $locator], $cookies, $csrf));
        $this->assertTrue($first['saved']);
        // The answer carries the kept position's clock, as GET reading shows it, for an open reader to compare.
        $this->assertSame(self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['position']['clock'], $first['clock']);
        // And the kind of device it was read on (a browser without a phone's or tablet's user agent: a computer).
        $this->assertSame('computer', self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['position']['from']);
        $this->assertSame(['saved' => false, 'clock' => $first['clock']], self::body($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => $locator], $cookies, $csrf)), 'the same place again');
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => ['href' => '../../etc']], $cookies, $csrf)));
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => 'nope', 'locator' => $locator], $cookies, $csrf)));

        $added = self::body($this->request($app, 'POST', 'reading/bookmark', ['id' => $id, 'locator' => $locator, 'title' => 'Um'], $cookies, $csrf));
        $this->assertSame('Um', $added['bookmarks'][0]['title']);
        $shown = self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]));
        $this->assertSame($locator, $shown['position']['locator']);
        $removed = self::body($this->request($app, 'POST', 'reading/bookmark-delete', ['id' => $id, 'bookmark' => $added['bookmarks'][0]['id']], $cookies, $csrf));
        $this->assertSame([], $removed['bookmarks']);

        // The library learns how far the book was read and when, and the book page offers to continue.
        $this->assertSame(null, self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading']['fraction'], 'a position alone is not progress read here');
        $this->assertSame(['saved' => false, 'clock' => $first['clock']], self::body($this->request($app, 'POST', 'reading/position', ['id' => $id, 'fraction' => 0.375], $cookies, $csrf)));
        $listed = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading'];
        $this->assertSame(0.375, $listed['fraction']);
        $this->assertSame(1_800_000_000_000, $listed['lastReadAt']);
        $this->assertSame(0.375, self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $id]))['book']['reading']['fraction']);
        foreach ([1.5, -0.1, '0.5', true] as $bad) {
            $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'fraction' => $bad], $cookies, $csrf)), json_encode($bad));
        }

        // Leaving the book sends the last place with the progress; a place read offline carries its time.
        $later = self::body($this->request($app, 'POST', 'reading/position',
            ['id' => $id, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.75, 'textOffset' => 90, 'quote' => ''], 'fraction' => 0.5], $cookies, $csrf));
        $this->assertTrue($later['saved']);
        $this->assertTrue($later['clock'] > $first['clock'], 'a newer clock');
        $this->assertSame(0.5, self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading']['fraction']);
        $this->assertSame(['saved' => false, 'clock' => $later['clock']], self::body($this->request($app, 'POST', 'reading/position',
            ['id' => $id, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.1, 'textOffset' => 5, 'quote' => ''], 'at' => 1_700_000_000_000], $cookies, $csrf)), 'a newer place was saved since');
        $this->assertSame(90, self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['position']['locator']['textOffset']);
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'at' => 'yesterday'], $cookies, $csrf)));
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'at' => 1_700_000_000_000.5], $cookies, $csrf)));
        // A Kindle on a 32-bit system writes the time as a decimal: a whole one is taken.
        $kindle = self::body($this->request($app, 'POST', 'reading/position',
            ['id' => $id, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.9, 'textOffset' => 120, 'quote' => ''], 'at' => 2_000_000_000_000.0], $cookies, $csrf));
        $this->assertTrue($kindle['saved'], 'a time in ms written as 1796588296000.0');
        $this->assertSame('not_found', self::errorCode($this->request($app, 'POST', 'reading/leave', ['id' => $id], $cookies, $csrf)), 'the reading channel is gone');

        // Read and not read, for one book or many chosen in the library.
        $read = self::body($this->request($app, 'POST', 'reading/finished', ['ids' => [$id], 'finished' => true], $cookies, $csrf))['reading'][$id];
        $this->assertTrue($read['fraction'] == 1 && $read['finishedAt'] > 0, 'read: full progress');
        $this->assertSame($read['finishedAt'], self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading']['finishedAt']);
        $unread = self::body($this->request($app, 'POST', 'reading/finished', ['ids' => [$id], 'finished' => false], $cookies, $csrf));
        $this->assertSame([$id => null], $unread['reading']);
        $this->assertSame(null, self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading'], 'no progress, no place');
        $this->assertSame(null, self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['position']);
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/finished', ['ids' => [$id], 'finished' => 'yes'], $cookies, $csrf)));
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/finished', ['ids' => [], 'finished' => true], $cookies, $csrf)));
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'reading/finished', ['ids' => ['nope'], 'finished' => true], $cookies, $csrf)));
        // Abandoned, from the library's mark or the book's page: it keeps its place.
        $this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.3, 'textOffset' => 0, 'quote' => ''], 'fraction' => 0.3], $cookies, $csrf);
        $abandoned = self::body($this->request($app, 'POST', 'reading/status', ['ids' => [$id], 'status' => 'abandoned'], $cookies, $csrf))['reading'][$id];
        $this->assertSame([0.3, null], [$abandoned['fraction'], $abandoned['finishedAt']]);
        $this->assertTrue($abandoned['abandonedAt'] > 0);
        $this->assertSame($abandoned['abandonedAt'], self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading']['abandonedAt']);
        $this->assertSame('OEBPS/text/chapter.xhtml', self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['position']['locator']['href']);
        $this->assertTrue(self::body($this->request($app, 'POST', 'reading/status', ['ids' => [$id], 'status' => 'read'], $cookies, $csrf))['reading'][$id]['finishedAt'] > 0);
        $this->assertSame([$id => null], self::body($this->request($app, 'POST', 'reading/status', ['ids' => [$id], 'status' => 'unread'], $cookies, $csrf))['reading']);
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/status', ['ids' => [$id], 'status' => 'finished'], $cookies, $csrf)));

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
        // Only the reader may ask for the microphone, to talk about the book.
        $this->assertTrue(str_contains($page->headers['Permissions-Policy'], 'microphone=(self)'), $page->headers['Permissions-Policy']);
        $this->assertTrue(str_contains($library->headers['Permissions-Policy'], 'microphone=()'), $library->headers['Permissions-Policy']);
    }

    public function testTheTimeReadForTheStatistics(): void
    {
        [$app, $cookies, $csrf] = $this->installedWithBook();
        $id = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['id'];
        $hour = intdiv(1_800_000_000_000, 3_600_000);
        $this->assertSame(['time' => []], self::body($this->request($app, 'GET', 'stats', null, $cookies)));

        // The reader sends the time with its place, or alone; a place read offline brings its own hour.
        $locator = ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.5, 'textOffset' => 33, 'quote' => 'Hello'];
        $this->assertTrue(self::body($this->request($app, 'POST', 'reading/position', ['id' => $id, 'locator' => $locator, 'seconds' => 95], $cookies, $csrf))['saved']);
        $this->request($app, 'POST', 'reading/position', ['id' => $id, 'fraction' => 0.5, 'seconds' => 30], $cookies, $csrf);
        $this->request($app, 'POST', 'reading/position', ['id' => $id, 'seconds' => 40, 'at' => 1_800_000_000_000 - 7_200_000], $cookies, $csrf);
        $this->request($app, 'POST', 'reading/position', ['id' => $id, 'seconds' => 0], $cookies, $csrf);
        $this->assertSame(['time' => [[$hour - 2, $id, 40], [$hour, $id, 125]]], self::body($this->request($app, 'GET', 'stats', null, $cookies)));

        $report = ['id' => $id, 'seconds' => 37, 'reportId' => str_repeat('a', 32)];
        $ack = $this->request($app, 'POST', 'reading/position', $report, $cookies, $csrf);
        $this->assertSame(200, $ack->status);
        $this->assertSame(self::body($ack), self::body($this->request($app, 'POST', 'reading/position', $report, $cookies, $csrf)));
        $report['reportId'] = str_repeat('b', 32);
        $this->request($app, 'POST', 'reading/position', $report, $cookies, $csrf);
        $this->assertSame(['time' => [[$hour - 2, $id, 40], [$hour, $id, 199]]], self::body($this->request($app, 'GET', 'stats', null, $cookies)));
        $report['reportId'] = 'invalid';
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', $report, $cookies, $csrf)));

        foreach ([3601, -1, '5', 1.5, true] as $bad) {
            $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/position', ['id' => $id, 'seconds' => $bad], $cookies, $csrf)), json_encode($bad));
        }
        $this->assertSame('not_signed_in', self::errorCode($this->request($app, 'GET', 'stats')));
    }

    public function testTheDayABookWasReadIsTheReadersToGive(): void
    {
        [$app, $cookies, $csrf] = $this->installedWithBook();
        $id = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['id'];
        $now = 1_800_000_000_000;
        $this->assertSame('not_read', self::errorCode($this->request($app, 'POST', 'reading/read-on', ['id' => $id, 'readOn' => $now - 86_400_000], $cookies, $csrf)));

        // Marked read without having been read here: no known date, until one is given.
        $this->assertSame(null, self::body($this->request($app, 'POST', 'reading/finished', ['ids' => [$id], 'finished' => true], $cookies, $csrf))['reading'][$id]['readOn']);
        $given = self::body($this->request($app, 'POST', 'reading/read-on', ['id' => $id, 'readOn' => 1_700_000_000_000], $cookies, $csrf))['reading'];
        $this->assertSame([1_700_000_000_000, $now], [$given['readOn'], $given['finishedAt']], 'the day read, not when it was marked');
        $this->assertSame(1_700_000_000_000, self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['reading']['readOn']);
        // Today in a time zone ahead of the server's is allowed; later is not.
        $this->assertSame($now + 43_200_000, self::body($this->request($app, 'POST', 'reading/read-on', ['id' => $id, 'readOn' => $now + 43_200_000], $cookies, $csrf))['reading']['readOn']);
        $this->assertSame(null, self::body($this->request($app, 'POST', 'reading/read-on', ['id' => $id, 'readOn' => null], $cookies, $csrf))['reading']['readOn']);

        foreach (['yesterday', 0, -5, 1.5, $now + 2 * 86_400_000] as $bad) {
            $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/read-on', ['id' => $id, 'readOn' => $bad], $cookies, $csrf)), json_encode($bad));
        }
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'reading/read-on', ['id' => $id], $cookies, $csrf)), 'readOn is required, null for no date');
        $this->assertSame('book_not_found', self::errorCode($this->request($app, 'POST', 'reading/read-on', ['id' => 'nope', 'readOn' => null], $cookies, $csrf)));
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

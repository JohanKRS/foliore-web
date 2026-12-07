<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\TextPlaces;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;

/**
 * Replace EPUB (Library\FileReplacer): another edition of a book takes its
 * file's place, and what was done in Foliore stays: the details, the cover,
 * the rating, where it was read (found again in the new text), its progress.
 */
final class ReplaceFileTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';

    private const OLD_ONE = '<h2>CAPÍTULO I</h2><p>Verdes mares bravios de minha terra natal, onde canta a jandaia nas frondes da carnaúba;</p>'
        . '<p>Verdes mares, que brilhais como líquida esme-<br/>ralda aos raios do sol nascente, perlongando as alvas praias ensombradas de coqueiros;</p>';
    private const OLD_TWO = '<h2>CAPÍTULO II</h2><p>Além, muito além daquela serra, que ainda azula no horizonte, nasceu Iracema.</p>'
        . '<p><span>Iracema, a virgem dos lábios de mel,</span> que tinha os cabelos mais negros que a asa da graúna, e mais longos que seu talhe de palmeira.</p>'
        . '<p>O favo da jati não era doce como seu sorriso; nem a baunilha recendia no bosque como seu hálito perfumado.</p>';

    /** The well made edition: other files, other markup, a page before the text. */
    private const NEW_FRONT = '<h1>Iracema</h1><p>Lenda do Ceará. Edição revista, com notas.</p>';
    private const NEW_BODY = '<section><h2>I</h2><p>Verdes mares bravios de minha terra natal, onde canta a <em>jandaia</em> nas frondes da carnaúba;</p>'
        . '<p>Verdes mares, que brilhais como líquida esmeralda aos raios do sol nascente, perlongando as alvas praias ensombradas de coqueiros;</p></section>'
        . '<section><h2>II</h2><p>Além, muito além daquela serra, que ainda azula no horizonte, nasceu Iracema.</p>'
        . '<p>Iracema, a virgem dos lábios de mel, que tinha os cabelos mais negros que a asa da graúna, e mais longos que seu talhe de palmeira.</p>'
        . '<p>O favo da jati não era doce como seu sorriso; nem a baunilha recendia no bosque como seu hálito perfumado.</p></section>';

    public function testANewEditionKeepsWhatWasDoneInFoliore(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $oldFile = $this->edition(['OEBPS/Text/ch1.html' => self::OLD_ONE, 'OEBPS/Text/ch2.html' => self::OLD_TWO], self::jpeg(600, 900, [40, 90, 160]), 'iracema-velho.epub');
        $bookId = $this->upload($app, $cookies, $csrf, $oldFile, 'iracema-velho.epub')['bookId'];
        $oldHash = hash_file('sha256', $oldFile);

        // What was done in Foliore: details, a cover of its own, stars, a place, a bookmark, progress.
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Iracema', 'subtitle' => 'Lenda do Ceará', 'authors' => ['José de Alencar'],
            'tags' => ['Romance'], 'seriesName' => 'Romances indianistas', 'seriesIndex' => '2']])->status);
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $bookId], self::jpeg(600, 900, [150, 40, 30]), $cookies, $csrf)->status);
        $this->assertSame(200, $call('POST', 'books/rating', ['ids' => [$bookId], 'rating' => 5])->status);
        $place = $this->locatorAt('OEBPS/Text/ch2.html', self::OLD_TWO, 'Iracema, a virgem');
        $this->assertTrue(self::body($call('POST', 'reading/position', ['id' => $bookId, 'locator' => $place, 'fraction' => 0.6, 'seconds' => 300]))['saved']);
        $mark = $this->locatorAt('OEBPS/Text/ch1.html', self::OLD_ONE, 'Verdes mares, que brilhais');
        $this->assertSame(200, $call('POST', 'reading/bookmark', ['id' => $bookId, 'locator' => $mark, 'title' => 'Os mares'])->status);
        $this->assertSame(200, $call('POST', 'books/export', ['id' => $bookId])->status, 'a prepared EPUB of the old file');
        $before = self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book'];
        $token = self::body($this->request($app, 'POST', 'auth/device', ['username' => 'admin', 'password' => 'correct horse battery', 'name' => 'Kindle']))['token'];
        $device = fn (string $method, string $route, ?array $body = null, array $query = []) => $this->request($app, $method, $route, $body, [], ['Authorization' => 'Bearer ' . $token], '198.51.100.30', $query);
        $onKindle = array_column(self::body($device('GET', 'device/library'))['books'], null, 'id')[$bookId];
        $this->assertSame($oldHash, $onKindle['contentHash']);
        $kindleFile = $onKindle['file'];
        $oldPosition = self::body($call('GET', 'reading', null, ['id' => $bookId]))['position'];

        $this->now += 60;
        $newFile = $this->edition(['OEBPS/text/front.xhtml' => self::NEW_FRONT, 'OEBPS/text/body.xhtml' => self::NEW_BODY], self::jpeg(600, 900, [20, 120, 60]), 'Iracema - Standard.epub');
        $newHash = hash_file('sha256', $newFile);
        $result = $this->upload($app, $cookies, $csrf, $newFile, 'Iracema - Standard.epub', ['replace' => $bookId]);
        $this->assertSame(['replaced', $bookId, 'Iracema - Standard.epub'], [$result['status'], $result['bookId'], $result['name']]);
        $book = $result['book'];
        $this->assertSame($book, self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book'], 'the page gets the book as books/get has it');

        // The details, the cover and the stars are as they were; the book is one revision on.
        foreach (['title', 'subtitle', 'authors', 'tags', 'seriesName', 'seriesIndex', 'cover', 'coverFull', 'rating'] as $field) {
            $this->assertSame($before[$field], $book[$field], $field);
        }
        $this->assertSame($before['revision'] + 1, $book['revision']);
        $this->assertSame([false, 'EDITED', filesize($newFile)], [$book['prepared'], $book['status'], $book['fileSizeBytes']]);
        // Both files in the book's original files; the old one as it was.
        $this->assertSame(['iracema-velho.epub', 'Iracema - Standard.epub'], array_column($book['originals'], 'name'));
        $old = $this->rawRequest($app, 'GET', ['api' => 'books/original', 'id' => $bookId, 'original' => $book['originals'][0]['id']], '', $cookies);
        $this->assertSame(file_get_contents($oldFile), $old->output());
        $this->assertSame(0.6, $book['reading']['fraction'], 'the progress stays');

        // The place and the bookmark are found again in the new text, as newer places.
        $reading = self::body($call('GET', 'reading', null, ['id' => $bookId]));
        $this->assertSame($newHash, $reading['contentHash']);
        $expected = $this->locatorAt('OEBPS/text/body.xhtml', self::NEW_BODY, 'Iracema, a virgem');
        $this->assertSame([$expected['href'], $expected['textOffset'], $expected['quote']],
            [$reading['position']['locator']['href'], $reading['position']['locator']['textOffset'], $reading['position']['locator']['quote']]);
        $this->assertTrue($reading['position']['clock'] > $oldPosition['clock'], 'newer than any device\'s place in the old text');
        $bookmark = $this->locatorAt('OEBPS/text/body.xhtml', self::NEW_BODY, 'Verdes mares, que brilhais');
        $this->assertSame([['Os mares', $bookmark['textOffset'], $bookmark['href']]],
            array_map(static fn (array $b): array => [$b['title'], $b['locator']['textOffset'], $b['locator']['href']], $reading['bookmarks']));

        // The reader reads the new text, with the library's details and cover.
        $opened = self::body($call('GET', 'books/read', null, ['id' => $bookId]));
        $this->assertSame($newHash, $opened['reading']['contentHash']);
        parse_str((string) parse_url($opened['file'], PHP_URL_QUERY), $query);
        $path = $this->temporaryDir() . '/read.epub';
        file_put_contents($path, $this->rawRequest($app, 'GET', $query, '', $cookies)->output());
        $archive = EpubArchive::open($path);
        $this->assertTrue($archive->readBytes('OEBPS/text/body.xhtml') !== null);
        $parsed = (new \Foliore\Epub\EpubParser())->parse($archive);
        $archive->close();
        $this->assertSame('Iracema', $parsed['metadata']['title']);

        // The new file's cover joins the history as its EPUB's; "Capa do EPUB" is that one now.
        $covers = self::body($call('GET', 'covers', null, ['book' => $bookId]))['covers'];
        $this->assertSame(['original', 'uploaded', 'original'], array_column($covers, 'source'));
        $this->assertSame([false, true, false], array_column($covers, 'current'));
        $this->assertSame(200, $call('POST', 'books/recover-cover', ['id' => $bookId])->status);
        $current = array_values(array_filter(self::body($call('GET', 'covers', null, ['book' => $bookId]))['covers'], static fn (array $c): bool => $c['current']));
        $this->assertSame($covers[0]['id'], $current[0]['id']);

        // The Kindle sees another file and text, and its place there.
        $onKindle = array_column(self::body($device('GET', 'device/library'))['books'], null, 'id')[$bookId];
        $this->assertSame($newHash, $onKindle['contentHash']);
        $this->assertFalse($onKindle['file'] === $kindleFile, 'another file version: the Kindle downloads it again');
        $this->assertSame($expected['href'], $onKindle['position']['locator']['href']);
        // A place it read in the old text, sent later, is not kept; its time is.
        $stale = self::body($device('POST', 'reading/position', ['id' => $bookId, 'locator' => $place, 'fraction' => 0.1, 'seconds' => 120, 'contentHash' => $oldHash]));
        $this->assertFalse($stale['saved']);
        $this->assertSame($reading['position']['clock'], $stale['clock']);
        $this->assertSame(0.6, self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book']['reading']['fraction']);
        $this->assertSame('invalid_field', self::errorCode($device('POST', 'reading/position', ['id' => $bookId, 'fraction' => 0.2, 'contentHash' => 7])));
        $fresh = self::body($device('POST', 'reading/position', ['id' => $bookId, 'locator' => $expected, 'fraction' => 0.7, 'contentHash' => $newHash]));
        $this->assertSame(0.7, self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book']['reading']['fraction']);
        $this->assertTrue(is_int($fresh['clock']));

        // Nothing is left of the old text but its file, among the originals.
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM reading_progress WHERE content_hash = '$oldHash'")->fetchColumn());
        $this->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM upload')->fetchColumn(), 'the upload is done with');

        // Going back to the old file: it is among the original files already, and the place goes back too.
        $this->now += 60;
        $back = $this->upload($app, $cookies, $csrf, $oldFile, 'iracema-velho (1).epub', ['replace' => $bookId])['book'];
        $this->assertSame(['iracema-velho.epub', 'Iracema - Standard.epub'], array_column($back['originals'], 'name'));
        $this->assertSame($book['originals'][0]['id'], $back['originals'][0]['id']);
        $position = self::body($call('GET', 'reading', null, ['id' => $bookId]))['position']['locator'];
        $this->assertSame([$place['href'], $place['textOffset']], [$position['href'], $position['textOffset']]);
        $blobs = (int) $pdo->query('SELECT COUNT(*) FROM blob')->fetchColumn();
        $this->assertSame($blobs, count(glob($this->root . '/data/blobs/*') ?: []), 'no file left behind, none missing');
    }

    public function testTheKindleDownloadsTheNewFile(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->edition(['OEBPS/Text/ch1.html' => self::OLD_ONE], self::jpeg(600, 900, [40, 90, 160])))['bookId'];
        $token = self::body($this->request($app, 'POST', 'auth/device', ['username' => 'admin', 'password' => 'correct horse battery', 'name' => 'Kindle']))['token'];
        $version = fn (): string => array_column(self::body($this->request($app, 'GET', 'device/library', null, [], ['Authorization' => 'Bearer ' . $token]))['books'], null, 'id')[$bookId]['file'];
        $before = $version();
        $imported = self::body($this->request($app, 'GET', 'covers', null, $cookies, [], '203.0.113.7', ['book' => $bookId]))['covers'][0]['createdAt'];
        $this->now += 5;
        $this->upload($app, $cookies, $csrf, $this->edition(['OEBPS/text/body.xhtml' => self::NEW_BODY], self::jpeg(600, 900, [40, 90, 160])), 'new.epub', ['replace' => $bookId]);
        $this->assertFalse($before === $version(), 'another file version: the Kindle downloads it again');
        $file = $this->request($app, 'GET', 'device/file', null, [], ['Authorization' => 'Bearer ' . $token], '198.51.100.30', ['id' => $bookId]);
        $path = $this->temporaryDir() . '/kindle.epub';
        file_put_contents($path, $file->output());
        $archive = EpubArchive::open($path);
        $this->assertTrue($archive->readBytes('OEBPS/text/body.xhtml') !== null, 'the new text');
        $archive->close();
        // The same picture as the old file's cover: one EPUB cover in the history, dated as the new file's.
        $covers = self::body($this->request($app, 'GET', 'covers', null, $cookies, [], '203.0.113.7', ['book' => $bookId]))['covers'];
        $this->assertSame([['original', true]], array_map(static fn (array $c): array => [$c['source'], $c['current']], $covers));
        $this->assertTrue(strcmp($covers[0]['createdAt'], $imported) > 0, $covers[0]['createdAt']);
    }

    public function testABookWithoutACoverTakesTheNewFilesCover(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $bookId = $this->upload($app, $cookies, $csrf, $this->edition(['OEBPS/Text/ch1.html' => self::OLD_ONE], null))['bookId'];
        $this->assertSame(null, self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book']['coverFull']);
        $this->now += 5;
        $book = $this->upload($app, $cookies, $csrf, $this->edition(['OEBPS/text/body.xhtml' => self::NEW_BODY], self::jpeg(600, 900, [20, 120, 60])), 'new.epub', ['replace' => $bookId])['book'];
        $this->assertTrue($book['coverFull'] !== null);
        $this->assertSame('EDITED', $book['status']);
        // Its cover is its EPUB's own: the reader opens the file as it is, without preparing it.
        $this->assertSame(200, $call('GET', 'books/read', null, ['id' => $bookId])->status);
        $this->assertSame(null, Database::open($this->root . '/data/foliore.sqlite')->query('SELECT prepared_file_path FROM book')->fetchColumn());
    }

    public function testFilesThatCannotTakeTheBooksPlace(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $first = $this->edition(['OEBPS/Text/ch1.html' => self::OLD_ONE], null, 'one.epub');
        $bookId = $this->upload($app, $cookies, $csrf, $first)['bookId'];
        $second = $this->edition(['OEBPS/Text/ch2.html' => self::OLD_TWO], null, 'two.epub', 'O Outro');
        $otherId = $this->upload($app, $cookies, $csrf, $second)['bookId'];

        $this->assertSame(['failed', 'same_file'], $this->outcome($this->upload($app, $cookies, $csrf, $first, 'one.epub', ['replace' => $bookId])));
        $this->assertSame(['failed', 'other_book', 'O Outro'], $this->outcome($this->upload($app, $cookies, $csrf, $second, 'two.epub', ['replace' => $bookId])));
        $broken = $this->temporaryDir() . '/broken.epub';
        file_put_contents($broken, 'PK not really a zip file');
        $this->assertSame(['failed', 'cannot_open'], $this->outcome($this->upload($app, $cookies, $csrf, $broken, 'broken.epub', ['replace' => $bookId])));
        $book = self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book'];
        $this->assertSame([1, 1], [$book['revision'], count($book['originals'])], 'nothing changed');

        $start = fn (mixed $replace) => $this->request($app, 'POST', 'uploads/start', ['name' => 'x.epub', 'size' => 10, 'replace' => $replace], $cookies, $csrf);
        $this->assertSame('book_not_found', self::errorCode($start('nope')));
        $this->assertSame('book_not_found', self::errorCode($start(['x'])));
        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$otherId]])->status);
        $this->assertSame('book_in_trash', self::errorCode($start($otherId)));
    }

    /** Places found again by their letters, wherever the markup and the files changed. */
    public function testPlacesInAnotherEdition(): void
    {
        $old = EpubArchive::open($this->edition(['OEBPS/Text/ch1.html' => self::OLD_ONE, 'OEBPS/Text/ch2.html' => self::OLD_TWO], null, 'old.epub'));
        $new = EpubArchive::open($this->edition(['OEBPS/text/front.xhtml' => self::NEW_FRONT, 'OEBPS/text/body.xhtml' => self::NEW_BODY], null, 'new.epub'));
        $from = new TextPlaces($old);
        $to = new TextPlaces($new);
        $this->assertSame(2, $to->count());

        // A hyphen and a line break inside a word in the old text.
        $found = $to->find($from, $this->locatorAt('OEBPS/Text/ch1.html', self::OLD_ONE, 'ralda aos raios'));
        $expected = $this->locatorAt('OEBPS/text/body.xhtml', self::NEW_BODY, 'esmeralda aos raios');
        $this->assertSame([true, $expected['href'], $expected['textOffset']], [$found['found'], $found['href'], $found['textOffset']]);
        $this->assertTrue(str_starts_with($found['quote'], 'esmeralda aos raios do sol'), $found['quote'] . ' (at the word\'s start)');

        // Without a quote, the offset tells the place.
        $place = $this->locatorAt('OEBPS/Text/ch2.html', self::OLD_TWO, 'O favo da jati');
        $found = $to->find($from, ['quote' => ''] + $place);
        $this->assertSame([true, $this->locatorAt('OEBPS/text/body.xhtml', self::NEW_BODY, 'O favo da jati')['textOffset']], [$found['found'], $found['textOffset']]);

        // A passage the new edition doesn't have: the same share of the book.
        $found = $to->find($from, ['href' => 'OEBPS/Text/ch2.html', 'progression' => 0.5, 'textOffset' => 0, 'quote' => 'Um trecho que nenhuma das duas edições tem.']);
        $this->assertSame([false, 0, ''], [$found['found'], $found['textOffset'], $found['quote']]);
        $this->assertSame('OEBPS/text/body.xhtml', $found['href']);
        // A chapter the old file didn't have either.
        $found = $to->find($from, ['href' => 'OEBPS/Text/nowhere.html', 'progression' => 0.0, 'textOffset' => 0, 'quote' => '']);
        $this->assertSame(['OEBPS/text/front.xhtml', 0.0], [$found['href'], $found['progression']]);
        $old->close();
        $new->close();

        $this->assertSame('verdesmaresquebrilhais', TextPlaces::letters('Verdes mares, que brilhais'));
        $this->assertSame("Um\ndois", TextPlaces::chapterText('<html><head><title>x</title></head><body><script>no</script><pre>Um' . "\n" . 'dois</pre></body></html>'));
    }

    // --- Helpers ---------------------------------------------------------------

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: \Closure} */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        $app = new App($this->root, fn (): int => $this->now);
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        $call = fn (string $method, string $route, ?array $body = null, array $query = []) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : [], '203.0.113.7', $query);
        return [$app, $cookies, $csrf, $call];
    }

    /** Uploads a file (to import, or with replace to be a book's new file) and returns the result. */
    private function upload(App $app, array $cookies, array $csrf, string $path, string $name = 'book.epub', array $extra = []): array
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => $name, 'size' => strlen($bytes)] + $extra, $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        for ($offset = 0; $offset < strlen($bytes); $offset += 4096) {
            $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => (string) $offset], substr($bytes, $offset, 4096), $cookies, $csrf)->status);
        }
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $this->now += 1;
        return self::body($finish)['result'];
    }

    private function outcome(array $result): array
    {
        return array_values(array_filter([$result['status'], $result['reason'] ?? null, $result['title'] ?? null], static fn ($v): bool => $v !== null));
    }

    /**
     * An EPUB 3 with these chapters (archive path => body markup), in order.
     */
    private function edition(array $chapters, ?string $cover, string $file = 'book.epub', string $title = 'Iracema'): string
    {
        $path = $this->temporaryDir() . '/' . $file;
        $manifest = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';
        $spine = '';
        $links = '';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
            . '<rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $n = 0;
        foreach ($chapters as $href => $body) {
            $n++;
            $relative = substr($href, strlen('OEBPS/'));
            $manifest .= '<item id="c' . $n . '" href="' . $relative . '" media-type="application/xhtml+xml"/>';
            $spine .= '<itemref idref="c' . $n . '"/>';
            $links .= '<li><a href="' . $relative . '">' . $n . '</a></li>';
            $zip->addFromString($href, self::page($body));
        }
        if ($cover !== null) {
            $manifest .= '<item id="cover" href="images/cover.jpg" media-type="image/jpeg" properties="cover-image"/>';
            $zip->addFromString('OEBPS/images/cover.jpg', $cover);
        }
        $zip->addFromString('OEBPS/nav.xhtml', '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Contents</title></head>'
            . '<body><nav epub:type="toc"><ol>' . $links . '</ol></nav></body></html>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>' . $title . '</dc:title><dc:creator>José de Alencar</dc:creator><dc:language>pt</dc:language>'
            . '<dc:identifier id="id">urn:uuid:' . sprintf('%08x-1234-4123-8123-123456789abc', crc32($file . $title)) . '</dc:identifier><meta property="dcterms:modified">2020-01-01T00:00:00Z</meta></metadata>'
            . '<manifest>' . $manifest . '</manifest><spine>' . $spine . '</spine></package>');
        $zip->close();
        return $path;
    }

    private static function page(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Capítulo</title></head><body>' . $body . '</body></html>';
    }

    /** The reader's locator at the first $words in this chapter: offset in UTF-16 units, the next 100 as its quote. */
    private function locatorAt(string $href, string $body, string $words): array
    {
        $text = TextPlaces::chapterText(self::page($body));
        $at = strpos($text, $words);
        $this->assertTrue($at !== false, "'$words' in the chapter");
        $units = static fn (string $s): int => intdiv(strlen((string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
        $offset = $units(substr($text, 0, (int) $at));
        $rest = (string) mb_convert_encoding(substr($text, (int) $at), 'UTF-16LE', 'UTF-8');
        $quote = (string) mb_convert_encoding(substr($rest, 0, 200), 'UTF-8', 'UTF-16LE');
        return ['href' => $href, 'progression' => round($offset / max(1, $units($text)), 4), 'textOffset' => $offset, 'quote' => $quote];
    }
}

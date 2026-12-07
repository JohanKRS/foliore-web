<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubCleaner;
use Foliore\Epub\TextPlaces;
use Foliore\Security\Sessions;

/**
 * Clean EPUB (Epub\EpubCleaner, books/clean-check and books/clean): what a
 * reader doesn't need, or what is broken, taken out of a book's file, kind
 * by kind; the book stays as it was in Foliore.
 */
final class CleanEpubTest extends TestCase
{
    private int $now = 1_800_000_000;

    private const CHAPTER_ONE = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>I</title>'
        . '<link rel="stylesheet" type="text/css" href="../Styles/style.css"/><link rel="stylesheet" href="../Styles/gone.css"/>'
        . '<script type="text/javascript" src="../Scripts/app.js"></script></head>'
        . '<body style="font-family: Georgia; color: #333; margin: 2em">'
        . '<h2 style="font-size: 24px; font-style: italic" id="ch1">Capítulo I</h2>'
        . '<p onclick="go()">Verdes mares bravios de minha terra natal, onde canta a jan&#173;daia nas frondes da carnaúba; verdes mares, que brilhais como líquida esme-<br/>ralda aos raios do sol nascente.<a href="#n1x" id="r1"><sup>1</sup></a></p>'
        . '<p>Além, muito além daquela serra, que ainda azula no<br/>horizonte, nasceu Iracema, a da <a href="notes.xhtml#n1">nota</a>.</p>'
        . '<p>Iracema, a virgem dos lábios de mel, que tinha os cabelos mais negros que a asa da</p>'
        . '<p id="cut">graúna, e mais longos que seu talhe de palmeira, <span class="pagenum" id="page12">[12]</span>corria o sertão e as matas</p>'
        . '<p>do Ipu, onde campeava sua guerreira tribo, da grande nação tabajara.</p>'
        . '<p>&#160;</p><p>&#160;</p><p>&#160;</p>'
        . '<p>O favo da jati não era doce como seu sorriso; a esmeralda das águas, <font face="Arial" color="red">nem a baunilha</font>. Veja <a href="http://www.gutenberg.org/ebooks/1">o site</a> e <a href="missing.xhtml">o mapa</a>.</p>'
        . '<p><img src="../Images/gone.jpg" alt="Mapa do Ceará"/></p>'
        . '<p><img src="../Images/map.jpg" alt="Mapa"/></p>'
        . '<div class="poem"><p class="line">Verdes mares bravios de minha terra natal,<br/>onde canta a jandaia nas frondes da carnaúba</p></div>'
        . "\n" . '<p><span epub:type="pagebreak" id="page13" title="13">13</span>Um dia, ao pino do sol, ela repousava em um claro da floresta.</p>'
        . '<p>Banhava-lhe o corpo a sombra da oiticica.</p><p>Rumor suspeito quebra a doce harmonia da sesta.</p><p>Ergue a virgem os olhos.</p>'
        . '</body></html>';

    /** Not XML: what a careless tool wrote. */
    private const CHAPTER_TWO = '<html><head><title>II</title></head><body><h2>Capítulo II</h2>'
        . '<p>O favo da jati não era doce como seu sorriso<p>Nem a baunilha recendia no bosque &nbsp;como seu hálito perfumado.</body></html>';

    private const NOTES = '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>Notas</title></head><body>'
        . '<p id="n1"><a href="ch1.xhtml#r1">1</a> Jandaia: pássaro.</p></body></html>';

    private const NAV = '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Sumário</title></head>'
        . '<body><nav epub:type="toc"><ol>'
        . '<li><a href="Text/ch1.xhtml#ch1">I</a></li>'
        . '<li><a href="Text/ch2.xhtml#nowhere">II</a></li>'
        . '<li><a href="Text/ch3.xhtml">III</a></li>'
        . '<li><a href="Text/notes.xhtml">Notas</a></li>'
        . '</ol></nav></body></html>';

    private const STYLE = '@font-face { font-family: "Garamond"; src: url(../Fonts/garamond.ttf); }' . "\n"
        . 'body { font-family: Garamond, serif; font-size: 12pt; line-height: 1.6; color: #222; margin: 5%; text-align: justify; }' . "\n"
        . 'p { text-indent: 1.5em; margin: 0; font-size: 1em; }' . "\n"
        . '.poem { margin-left: 2em; font: italic 14px Garamond; }' . "\n"
        . 'code { font-family: monospace; }' . "\n";

    public function testAMessyEpubIsCleaned(): void
    {
        $source = $this->messyEpub();
        $target = $this->temporaryDir() . '/clean.epub';
        $result = EpubCleaner::clean($source, $target);
        $this->assertTrue($result['changed']);
        $found = array_column($result['findings'], 'count', 'kind');
        $this->assertSame([
            'links' => 2, 'scripts' => 2, 'fonts' => 1, 'styles' => 1, 'broken' => 1, 'missing' => 1, 'chapters' => 1, 'toc' => 2,
            'pages' => 2, 'hyphens' => 2, 'breaks' => 3, 'empty' => 2, 'images' => 1, 'unused' => 3,
        ], $found);
        $this->assertSame(EpubCleaner::KINDS, array_keys($found), 'in the order the window lists them');
        $this->assertSame([filesize($source), filesize($target)], [$result['size'], $result['cleanedSize']]);
        $this->assertTrue($result['cleanedSize'] < $result['size']);

        $archive = EpubArchive::open($target);
        $entries = $archive->listEntries();
        $this->assertSame('mimetype', $entries[0]);
        foreach (['OEBPS/Fonts/garamond.ttf', 'OEBPS/Scripts/app.js', 'OEBPS/Images/old.jpg', 'OEBPS/Thumbs.db'] as $gone) {
            $this->assertFalse(in_array($gone, $entries, true), "$gone is gone");
        }
        $opf = (string) $archive->readText('OEBPS/content.opf');
        foreach (['garamond.ttf', 'app.js', 'old.jpg', 'ch3.xhtml', 'idref="ch3"'] as $gone) {
            $this->assertFalse(str_contains($opf, $gone), "$gone is out of the package");
        }
        $this->assertTrue(str_contains($opf, 'cover.jpg') && str_contains($opf, 'idref="ch2"'));

        // The picture far larger than a screen is smaller; the cover is as it was.
        $map = getimagesizefromstring((string) $archive->readBytes('OEBPS/Images/map.jpg'));
        $this->assertSame([EpubCleaner::MAX_IMAGE, 1308], [$map[0], $map[1]]);
        $this->assertSame(self::jpeg(2400, 3600, [120, 30, 40]), $archive->readBytes('OEBPS/Images/cover.jpg'));

        // Only the publisher's look leaves the stylesheet.
        $css = (string) $archive->readText('OEBPS/Styles/style.css');
        $this->assertFalse(str_contains($css, '@font-face'));
        foreach (['Garamond', '12pt', 'line-height', '#222', 'justify', '5%', '14px'] as $gone) {
            $this->assertFalse(str_contains($css, $gone), "$gone is out of the stylesheet");
        }
        foreach (['text-indent: 1.5em', 'margin: 0', 'font-size: 1em', 'margin-left: 2em', 'italic', 'monospace'] as $kept) {
            $this->assertTrue(str_contains($css, $kept), "$kept stays in the stylesheet");
        }

        $one = (string) $archive->readText('OEBPS/Text/ch1.xhtml');
        $this->assertTrue((new \DOMDocument())->loadXML($one) !== false, 'still XML');
        $text = TextPlaces::chapterText($one);
        foreach ([
            'onde canta a jandaia nas frondes',
            'como líquida esmeralda aos raios do sol',
            'que ainda azula no horizonte, nasceu Iracema',
            'mais negros que a asa da graúna, e mais longos que seu talhe de palmeira, corria o sertão e as matas do Ipu, onde campeava',
            'nem a baunilha. Veja o site e o mapa.',
            'Mapa do Ceará',
            'Um dia, ao pino do sol',
        ] as $line) {
            $this->assertTrue(str_contains($text, $line), "'$line' in the chapter: $text");
        }
        foreach (['[12]', '13Um dia', "\u{AD}"] as $gone) {
            $this->assertFalse(str_contains($text, $gone), "'$gone' is out of the text");
        }
        foreach (['<script', 'onclick', 'gutenberg.org', 'missing.xhtml', 'gone.jpg', 'gone.css', '<font', 'Georgia', '24px', '#333'] as $gone) {
            $this->assertFalse(str_contains($one, $gone), "$gone is out of the chapter");
        }
        foreach (['href="#n1x"', 'href="notes.xhtml#n1"', 'id="page12"', 'id="page13"', 'id="cut"', 'id="ch1"', 'font-style: italic',
            'src="../Images/map.jpg"', 'href="../Styles/style.css"'] as $kept) {
            $this->assertTrue(str_contains($one, $kept), "$kept stays in the chapter");
        }
        // A poem's lines are its own; one empty paragraph stays between scenes.
        $this->assertTrue(str_contains($one, 'terra natal,<br/>onde canta'), $one);
        $this->assertSame(1, substr_count($one, "<p>\u{A0}</p>"));
        $this->assertFalse((bool) preg_match('#<(?!br|img|link|meta|hr)\w+[^>]*/>#', $one), 'no element written as XML only reads it');

        // The broken chapter is XML now; its text is the same.
        $two = (string) $archive->readText('OEBPS/Text/ch2.xhtml');
        $this->assertTrue((new \DOMDocument())->loadXML($two) !== false, 'XML now');
        $this->assertTrue(str_contains($two, 'xmlns="http://www.w3.org/1999/xhtml"'));
        $this->assertTrue(str_contains(TextPlaces::chapterText($two), 'O favo da jati não era doce como seu sorriso'));

        // The contents: no entry for the chapter that isn't there, and the one to a place that isn't, to its chapter.
        $nav = (string) $archive->readText('OEBPS/nav.xhtml');
        $this->assertFalse(str_contains($nav, 'ch3.xhtml') || str_contains($nav, '#nowhere'));
        $this->assertTrue(str_contains($nav, 'href="Text/ch2.xhtml"') && str_contains($nav, 'href="Text/ch1.xhtml#ch1"'));
        $this->assertSame(self::NOTES, $archive->readText('OEBPS/Text/notes.xhtml'), 'a chapter with nothing to clean is left as it was');
        $archive->close();

        // Clean once more: nothing left.
        $again = EpubCleaner::clean($target, $this->temporaryDir() . '/again.epub');
        $this->assertSame([false, []], [$again['changed'], $again['findings']]);
    }

    public function testKindsLeftOutStayAsTheyAre(): void
    {
        $source = $this->messyEpub();
        $target = $this->temporaryDir() . '/clean.epub';
        $result = EpubCleaner::clean($source, $target, ['fonts', 'styles', 'scripts', 'links', 'empty']);
        $this->assertTrue($result['changed']);
        $archive = EpubArchive::open($target);
        $this->assertTrue(in_array('OEBPS/Fonts/garamond.ttf', $archive->listEntries(), true));
        $this->assertTrue(in_array('OEBPS/Scripts/app.js', $archive->listEntries(), true), 'still used');
        $this->assertSame(self::STYLE, $archive->readText('OEBPS/Styles/style.css'));
        $one = (string) $archive->readText('OEBPS/Text/ch1.xhtml');
        foreach (['<script', 'onclick', 'Georgia', '24px', '<font', 'gutenberg.org', 'missing.xhtml'] as $kept) {
            $this->assertTrue(str_contains($one, $kept), "$kept stays");
        }
        $this->assertSame(3, substr_count($one, "<p>\u{A0}</p>"));
        $this->assertTrue(str_contains(TextPlaces::chapterText($one), 'como líquida esmeralda aos raios'), 'the rest is done');
        $archive->close();

        // Nothing chosen but what isn't there: the file is as it was.
        $none = EpubCleaner::clean($source, $this->temporaryDir() . '/none.epub', array_diff(EpubCleaner::KINDS, ['images', 'unused']));
        $this->assertTrue($none['changed']);
        $wellMade = $this->wellMadeEpub();
        $none = EpubCleaner::clean($wellMade, $this->temporaryDir() . '/none.epub');
        $this->assertSame([false, [], filesize($wellMade)], [$none['changed'], $none['findings'], $none['size']]);
    }

    public function testEmptyParagraphsAsSpacingAllGo(): void
    {
        $body = '';
        foreach (['Verdes mares bravios.', 'Verdes mares, que brilhais.', 'Além, muito além daquela serra.', 'O favo da jati.'] as $line) {
            $body .= "<p>$line</p>\n<p>&#160;</p>\n";
        }
        $source = $this->epub([
            'OEBPS/one.xhtml' => '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>I</title></head><body>' . $body . '</body></html>',
            'OEBPS/nav.xhtml' => '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Sumário</title></head>'
                . '<body><nav epub:type="toc"><ol><li><a href="one.xhtml">I</a></li></ol></nav></body></html>',
        ], '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="one" href="one.xhtml" media-type="application/xhtml+xml"/>', '<itemref idref="one"/>');
        $target = $this->temporaryDir() . '/clean.epub';
        $result = EpubCleaner::clean($source, $target);
        $this->assertSame([['kind' => 'empty', 'count' => 4]], $result['findings']);
        $archive = EpubArchive::open($target);
        $this->assertSame(0, substr_count((string) $archive->readText('OEBPS/one.xhtml'), "\u{A0}"));
        $archive->close();

        // At a chapter's end, all of them go at once, and a scene break stays.
        $source = $this->epub([
            'OEBPS/one.xhtml' => '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>I</title></head><body>'
                . "<p>Verdes mares bravios.</p>\n<p>Onde canta a jandaia.</p>\n<p>Nas frondes da carnaúba.</p>\n<p>&#160;</p>\n"
                . "<p>Verdes mares, que brilhais.</p>\n<p>Como líquida esmeralda.</p>\n<p>Aos raios do sol nascente.</p>\n<p>&#160;</p>\n<p>&#160;</p>\n</body></html>",
        ], '<item id="one" href="one.xhtml" media-type="application/xhtml+xml"/>', '<itemref idref="one"/>');
        $result = EpubCleaner::clean($source, $target);
        $this->assertSame([['kind' => 'empty', 'count' => 2]], $result['findings']);
        $this->assertFalse(EpubCleaner::clean($target, $this->temporaryDir() . '/again.epub')['changed']);
    }

    public function testCleanEpubFromTheBookPage(): void
    {
        [$app, $call] = $this->installed();
        $source = $this->messyEpub();
        $bookId = $this->upload($app, $source)['bookId'];
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $bookId, 'metadata' => ['title' => 'Iracema', 'authors' => ['José de Alencar'], 'tags' => ['Romance']]])->status);
        $place = ['href' => 'OEBPS/Text/ch1.xhtml', 'progression' => 0.4, 'textOffset' => self::offset(TextPlaces::chapterText(self::CHAPTER_ONE), 'Um dia, ao pino'), 'quote' => 'Um dia, ao pino do sol'];
        $this->assertTrue(self::body($call('POST', 'reading/position', ['id' => $bookId, 'locator' => $place, 'fraction' => 0.3, 'seconds' => 60]))['saved']);
        $before = self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book'];

        $check = self::body($call('POST', 'books/clean-check', ['id' => $bookId]));
        $this->assertSame(EpubCleaner::KINDS, array_column($check['findings'], 'kind'));
        $this->assertSame(filesize($source), $check['size']);
        $this->assertTrue($check['cleanedSize'] < $check['size']);
        $this->assertSame($before, self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book'], 'looking changes nothing');

        $this->assertSame('invalid_field', self::errorCode($call('POST', 'books/clean', ['id' => $bookId, 'skip' => ['everything']])));
        $this->now += 60;
        $book = self::body($call('POST', 'books/clean', ['id' => $bookId, 'skip' => ['fonts']]))['book'];
        foreach (['title', 'authors', 'tags', 'cover', 'coverFull'] as $field) {
            $this->assertSame($before[$field], $book[$field], $field);
        }
        $this->assertSame($before['revision'] + 1, $book['revision']);
        $this->assertSame($before['originals'], $book['originals'], 'the cleaned file is made from the book\'s, not one more original');
        $this->assertTrue($book['fileSizeBytes'] < $before['fileSizeBytes']);
        $this->assertSame(0.3, $book['reading']['fraction']);
        $reading = self::body($call('GET', 'reading', null, ['id' => $bookId]));
        $this->assertSame([$place['href'], 'Um dia, ao pino do sol'], [$reading['position']['locator']['href'], mb_substr($reading['position']['locator']['quote'], 0, 22)]);

        // The fonts stay, then go when asked; nothing is left after that.
        $check = self::body($call('POST', 'books/clean-check', ['id' => $bookId]));
        $this->assertSame(['fonts'], array_column($check['findings'], 'kind'));
        $this->now += 60;
        $this->assertSame(200, $call('POST', 'books/clean', ['id' => $bookId, 'skip' => []])->status);
        $this->assertSame([], self::body($call('POST', 'books/clean-check', ['id' => $bookId]))['findings']);
        $this->assertSame('nothing_to_clean', self::errorCode($call('POST', 'books/clean', ['id' => $bookId, 'skip' => []])));
        $this->assertSame(1, count(self::body($call('GET', 'books/get', null, ['id' => $bookId]))['book']['originals']));

        // The reader opens the cleaned text.
        $opened = self::body($call('GET', 'books/read', null, ['id' => $bookId]));
        $this->assertSame($opened['reading']['contentHash'], self::body($call('GET', 'reading', null, ['id' => $bookId]))['contentHash']);

        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$bookId]])->status);
        $this->assertSame('book_in_trash', self::errorCode($call('POST', 'books/clean-check', ['id' => $bookId])));
        $this->assertSame('book_not_found', self::errorCode($call('POST', 'books/clean', ['id' => '00000000-0000-4000-8000-000000000000', 'skip' => []])));
    }

    private function installed(): array
    {
        $root = $this->temporarySite();
        $app = new App($root, fn (): int => $this->now);
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $this->cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $this->csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        $call = fn (string $method, string $route, ?array $body = null, array $query = []) => $this->request($app, $method, $route, $body, $this->cookies, $method === 'POST' ? $this->csrf : [], '203.0.113.7', $query);
        return [$app, $call];
    }

    /** @var array<string, string> */
    private array $cookies = [];
    /** @var array<string, string> */
    private array $csrf = [];

    private function upload(App $app, string $path): array
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'iracema.epub', 'size' => strlen($bytes)], $this->cookies, $this->csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        for ($offset = 0; $offset < strlen($bytes); $offset += 65536) {
            $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => (string) $offset], substr($bytes, $offset, 65536), $this->cookies, $this->csrf)->status);
        }
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $this->cookies, $this->csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $result = self::body($finish)['result'];
        $this->assertSame('imported', $result['status'], json_encode($result));
        return $result;
    }

    private static function offset(string $text, string $words): int
    {
        $at = strpos($text, $words);
        return intdiv(strlen((string) mb_convert_encoding(substr($text, 0, (int) $at), 'UTF-16LE', 'UTF-8')), 2);
    }

    /** An EPUB 3 with most of what Clean EPUB takes out. */
    private function messyEpub(): string
    {
        return $this->epub([
            'OEBPS/Text/ch1.xhtml' => self::CHAPTER_ONE,
            'OEBPS/Text/ch2.xhtml' => self::CHAPTER_TWO,
            'OEBPS/Text/notes.xhtml' => self::NOTES,
            'OEBPS/nav.xhtml' => self::NAV,
            'OEBPS/Styles/style.css' => self::STYLE,
            'OEBPS/Fonts/garamond.ttf' => str_repeat("\0\1\0\0font", 2000),
            'OEBPS/Scripts/app.js' => 'function go() { alert(1); }',
            'OEBPS/Images/map.jpg' => self::noisy(2600, 1700),
            'OEBPS/Images/old.jpg' => self::jpeg(300, 200, [10, 10, 10]),
            'OEBPS/Images/cover.jpg' => self::jpeg(2400, 3600, [120, 30, 40]),
            'OEBPS/Thumbs.db' => 'junk',
        ], '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
            . '<item id="ch1" href="Text/ch1.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch2" href="Text/ch2.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="ch3" href="Text/ch3.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="notes" href="Text/notes.xhtml" media-type="application/xhtml+xml"/>'
            . '<item id="css" href="Styles/style.css" media-type="text/css"/>'
            . '<item id="font" href="Fonts/garamond.ttf" media-type="font/ttf"/>'
            . '<item id="js" href="Scripts/app.js" media-type="application/javascript"/>'
            . '<item id="map" href="Images/map.jpg" media-type="image/jpeg"/>'
            . '<item id="old" href="Images/old.jpg" media-type="image/jpeg"/>'
            . '<item id="cover" href="Images/cover.jpg" media-type="image/jpeg" properties="cover-image"/>',
            '<itemref idref="ch1"/><itemref idref="ch2"/><itemref idref="ch3"/><itemref idref="notes"/>');
    }

    private function wellMadeEpub(): string
    {
        return $this->epub([
            'OEBPS/Text/notes.xhtml' => '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>I</title></head><body>'
                . "\n<h2>I</h2>\n<p>Verdes mares bravios de minha terra natal, onde canta a jandaia nas frondes da carnaúba;</p>\n"
                . "<p>Verdes mares, que brilhais como líquida esmeralda aos raios do sol nascente.</p>\n<p>\u{A0}</p>\n<p>Além, muito além daquela serra.</p>\n</body></html>",
            'OEBPS/nav.xhtml' => '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"><head><title>Sumário</title></head>'
                . '<body><nav epub:type="toc"><ol><li><a href="Text/notes.xhtml">Notas</a></li></ol></nav></body></html>',
        ], '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>'
            . '<item id="notes" href="Text/notes.xhtml" media-type="application/xhtml+xml"/>', '<itemref idref="notes"/>');
    }

    /** @param array<string, string> $files */
    private function epub(array $files, string $manifest, string $spine): string
    {
        $path = $this->temporaryDir() . '/book.epub';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
            . '<rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="id">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Iracema</dc:title><dc:creator>José de Alencar</dc:creator><dc:language>pt</dc:language>'
            . '<dc:identifier id="id">urn:uuid:5b0a7c3e-1234-4123-8123-123456789abc</dc:identifier><meta property="dcterms:modified">2020-01-01T00:00:00Z</meta></metadata>'
            . '<manifest>' . $manifest . '</manifest><spine>' . $spine . '</spine></package>');
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        return $path;
    }

    /** A photograph-like picture: noise, which JPEG can't make small. */
    private static function noisy(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(7);
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagejpeg($image, null, 92);
        imagedestroy($image);
        return (string) ob_get_clean();
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Epub\ContentFingerprint;
use Foliore\Epub\CoverImage;
use Foliore\Epub\CoverReferences;
use Foliore\Epub\EpubArchive;
use Foliore\Epub\EpubError;
use Foliore\Epub\EpubParser;
use Foliore\Epub\PreparedEpub;
use Foliore\Storage\TempFiles;

final class EpubTest extends TestCase
{
    private function parse(string $path): array
    {
        $archive = EpubArchive::open($path);
        try {
            return (new EpubParser())->parse($archive);
        } finally {
            $archive->close();
        }
    }

    public function testReadsEpub3Metadata(): void
    {
        $parsed = $this->parse($this->makeEpub([
            'title' => 'Dom Casmurro &amp; outros',
            'authors' => ['Machado de Assis', 'Machado de Assis', 'Editor Name'],
            'language' => 'pt-BR',
            'identifier' => 'ISBN 978-0-306-40615-7',
            'publisher' => 'Penguin',
            'date' => '1899-03-01',
            'description' => 'Bento e Capitu.',
        ]));
        $this->assertTrue($parsed['isReadable']);
        $metadata = $parsed['metadata'];
        $this->assertSame('Dom Casmurro &amp; outros', $metadata['title'], 'one level of entities is decoded, like the app');
        $this->assertSame(['Machado de Assis', 'Editor Name'], $metadata['authors']);
        $this->assertSame('pt-BR', $metadata['language']);
        $this->assertSame(['isbn' => 'ISBN 978-0-306-40615-7'], $metadata['identifiers']);
        $this->assertSame('9780306406157', $metadata['isbn']);
        $this->assertSame('Penguin', $metadata['publisher']);
        $this->assertSame('1899-03-01', $metadata['publishedDate']);
        $this->assertSame('Bento e Capitu.', $metadata['description']);
        $technical = $parsed['technical'];
        $this->assertSame('3.0', $technical['epubVersion']);
        $this->assertSame('OEBPS/content.opf', $technical['opfPath']);
        $this->assertSame('OEBPS/nav.xhtml', $technical['navPath']);
        $this->assertSame('OEBPS/images/cover.jpg', $parsed['coverPath']);
        $this->assertTrue($technical['hasNav']);
        $this->assertFalse($technical['hasNcx']);
        $this->assertSame(4, $technical['manifestItemCount']);
        $this->assertSame(2, $technical['spineItemCount']);
        $this->assertSame([], $technical['errors']);
    }

    public function testFindsEpub2CoverAndToc(): void
    {
        $parsed = $this->parse($this->makeEpub(['version' => '2.0', 'extraMetadata' => '<dc:date opf:event="modification">2001-01-01</dc:date><dc:date opf:event="publication">May 5, 1990</dc:date>']));
        $this->assertSame('OEBPS/images/cover.jpg', $parsed['coverPath']);
        $this->assertSame('OEBPS/toc.ncx', $parsed['technical']['ncxPath']);
        $this->assertSame('1990-05-05', $parsed['metadata']['publishedDate'], 'the publication date wins over the modification date');
    }

    public function testUnreadableFiles(): void
    {
        $path = $this->temporaryDir() . '/broken.epub';
        file_put_contents($path, 'not a zip');
        $this->assertThrows(EpubError::class, static fn () => EpubArchive::open($path), 'not_zip');

        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->close();
        $parsed = $this->parse($path);
        $this->assertFalse($parsed['isReadable']);
        $this->assertSame(['Missing META-INF/container.xml'], $parsed['technical']['errors']);
    }

    public function testPublicationDates(): void
    {
        $this->assertSame('2020-05', EpubParser::publicationDateOrNull('2020-05'));
        $this->assertSame('2020-05-17', EpubParser::publicationDateOrNull('2020-05-17T10:00:00Z'));
        $this->assertSame('2020-02', EpubParser::publicationDateOrNull('February 2020'));
        $this->assertSame('2020', EpubParser::publicationDateOrNull('2020-13-01'));
        $this->assertSame('1999', EpubParser::publicationDateOrNull('c. 1999'));
        $this->assertSame(null, EpubParser::publicationDateOrNull('unknown'));
        $this->assertSame(null, EpubParser::publicationDateOrNull('  '));
    }

    public function testFingerprintIgnoresMetadataAndCover(): void
    {
        $first = $this->makeEpub(['title' => 'First', 'cover' => true]);
        $second = $this->makeEpub(['title' => 'Second edition', 'authors' => ['Someone'], 'cover' => self::jpeg(300, 450, [200, 10, 10])]);
        $other = $this->makeEpub(['text' => 'A different story.']);
        $fingerprint = function (string $path): ?string {
            $archive = EpubArchive::open($path);
            $parsed = (new EpubParser())->parse($archive);
            $value = ContentFingerprint::calculate($archive, $parsed['technical']['opfPath'], $parsed['coverPath'], $parsed['technical']['navPath'], $parsed['technical']['ncxPath']);
            $archive->close();
            return $value;
        };
        $this->assertTrue(strlen((string) $fingerprint($first)) === 64);
        $this->assertSame($fingerprint($first), $fingerprint($second));
        $this->assertTrue($fingerprint($first) !== $fingerprint($other));
    }

    public function testCoverImagesAreScaledLikeTheApp(): void
    {
        $rendered = CoverImage::render(self::jpeg(2800, 4200, [10, 20, 30]));
        $this->assertTrue($rendered !== null);
        $this->assertSame([1400, 2100], array_slice(getimagesizefromstring($rendered['cover']), 0, 2));
        $this->assertSame([420, 630], array_slice(getimagesizefromstring($rendered['thumb']), 0, 2));
        $small = CoverImage::render(self::jpeg(200, 300, [10, 20, 30]));
        $this->assertSame([200, 300], array_slice(getimagesizefromstring($small['cover']), 0, 2), 'small covers are not enlarged');
        $this->assertSame(null, CoverImage::render('<svg xmlns="http://www.w3.org/2000/svg"></svg>'));
        $this->assertSame(null, CoverImage::render('not an image'));
    }

    public function testCoverReferencePaths(): void
    {
        $this->assertSame('../images/new.jpg', CoverReferences::relative('OEBPS/text/cover.xhtml', 'OEBPS/images/new.jpg'));
        $this->assertSame('images/new.jpg', CoverReferences::relative('OEBPS/content.opf', 'OEBPS/images/new.jpg'));
        $this->assertSame('OEBPS/new.jpg', CoverReferences::relative('content.opf', 'OEBPS/new.jpg'));
        $html = '<img src="../images/cover.jpg"/><image xlink:href="../images/cover.jpg#x"/><div style="background: url(../images/cover.jpg)"></div><a href="http://example.com/images/cover.jpg">';
        $rewritten = CoverReferences::rewrite($html, 'OEBPS/text/cover.xhtml', 'OEBPS/images/cover.jpg', 'OEBPS/foliore-cover-1.jpg');
        $this->assertSame('<img src="../foliore-cover-1.jpg"/><image xlink:href="../foliore-cover-1.jpg#x"/><div style="background: url("../foliore-cover-1.jpg")"></div><a href="http://example.com/images/cover.jpg">', $rewritten);
    }

    public function testPreparedEpubCarriesTheLibraryMetadataAndCover(): void
    {
        $source = $this->makeEpub(['title' => 'Old title', 'authors' => ['Old Author'], 'description' => 'Old']);
        $destination = $this->temporaryDir() . '/prepared.epub';
        $cover = self::jpeg(500, 750, [0, 128, 0]);
        $metadata = ['title' => 'New title', 'authors' => ['Ana', 'Old Author'], 'language' => 'pt-BR', 'publisher' => null, 'publishedDate' => '2021-04', 'description' => null];
        PreparedEpub::write($source, $destination, $metadata, $cover, 1_800_000_000, new TempFiles($this->temporaryDir()));

        $zip = new \ZipArchive();
        $zip->open($destination);
        $this->assertSame('mimetype', $zip->getNameIndex(0));
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statIndex(0)['comp_method']);
        $this->assertSame(false, $zip->locateName('OEBPS/images/cover.jpg'), 'the old cover is gone');
        $opf = (string) $zip->getFromName('OEBPS/content.opf');
        $coverPage = (string) $zip->getFromName('OEBPS/text/cover.xhtml');
        $newCover = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (preg_match('~^OEBPS/foliore-cover-[0-9a-f-]{36}\.jpg$~', (string) $zip->getNameIndex($index)) === 1) {
                $newCover = (string) $zip->getNameIndex($index);
            }
        }
        $this->assertTrue($newCover !== null);
        $this->assertSame($cover, $zip->getFromName($newCover));
        $zip->close();
        $this->assertTrue(str_contains($coverPage, 'src="../' . substr($newCover, 6) . '"'), $coverPage);
        $this->assertTrue(str_contains($opf, '<meta property="dcterms:modified">2027-01-15T08:00:00Z</meta>'), $opf);
        $this->assertFalse(str_contains($opf, '<dc:description>'));

        $parsed = $this->parse($destination);
        $this->assertSame('New title', $parsed['metadata']['title']);
        $this->assertSame(['Ana', 'Old Author'], $parsed['metadata']['authors']);
        $this->assertSame('pt-BR', $parsed['metadata']['language']);
        $this->assertSame('2021-04', $parsed['metadata']['publishedDate']);
        $this->assertSame($newCover, $parsed['coverPath']);
        $this->assertSame('Author - Title.epub', PreparedEpub::exportFileName(' Title ', ['Author']));
        $this->assertSame('A B - C D.epub', PreparedEpub::exportFileName('C/D', ['A:B']));
    }

    public function testPreparedEpubAddsACoverWhenTheBookHadNone(): void
    {
        $source = $this->makeEpub(['cover' => false, 'version' => '2.0']);
        $destination = $this->temporaryDir() . '/prepared.epub';
        $metadata = ['title' => 'T', 'authors' => [], 'language' => null, 'publisher' => null, 'publishedDate' => null, 'description' => null];
        PreparedEpub::write($source, $destination, $metadata, self::jpeg(100, 150, [1, 2, 3]), 1_800_000_000, new TempFiles($this->temporaryDir()));
        $parsed = $this->parse($destination);
        $this->assertTrue(str_starts_with((string) $parsed['coverPath'], 'OEBPS/foliore-cover-'));
        $this->assertSame(['T'], $parsed['metadata']['authors'], 'a book needs a creator: the title stands in, like the app');
        $this->assertSame('und', $parsed['metadata']['language']);
    }

    public function testPreparedEpubRebuildsArchivesWithoutALeadingMimetype(): void
    {
        $source = $this->makeEpub();
        $zip = new \ZipArchive();
        $zip->open($source);
        $zip->deleteName('mimetype');
        $zip->close();
        $zip->open($source);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->close();
        $destination = $this->temporaryDir() . '/prepared.epub';
        $metadata = ['title' => 'Rebuilt', 'authors' => ['X'], 'language' => 'en', 'publisher' => null, 'publishedDate' => null, 'description' => null];
        $temp = new TempFiles($this->temporaryDir());
        PreparedEpub::write($source, $destination, $metadata, null, 1_800_000_000, $temp);
        $zip->open($destination);
        $this->assertSame('mimetype', $zip->getNameIndex(0));
        $this->assertSame(\ZipArchive::CM_STORE, $zip->statIndex(0)['comp_method']);
        $this->assertTrue($zip->locateName('OEBPS/images/cover.jpg') !== false, 'without a new cover the old one stays');
        $zip->close();
        $this->assertSame('Rebuilt', $this->parse($destination)['metadata']['title']);
    }
}

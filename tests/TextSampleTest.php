<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Epub\EpubArchive;
use Foliore\Epub\TextSample;

/**
 * The passage the AI reads for the author's voice: whole paragraphs from the
 * middle of the book, in reading order, not the foreword at its start.
 */
final class TextSampleTest extends TestCase
{
    public function testTheSampleComesFromTheMiddleOfTheBook(): void
    {
        $chapters = ['foreword' => self::chapter('Foreword', 'An introduction by another writer, who admires the author. ', 8)];
        for ($number = 1; $number <= 5; $number++) {
            $chapters["chapter$number"] = self::chapter("Chapter $number", "Chapter $number speaks in the author's own voice &amp; rhythm. ", 30);
        }
        $archive = EpubArchive::open($this->epub($chapters));
        try {
            $sample = (string) TextSample::middle($archive);
        } finally {
            $archive->close();
        }
        $this->assertTrue(str_contains($sample, 'Chapter 3 speaks'), $sample);
        $this->assertFalse(str_contains($sample, 'Foreword') || str_contains($sample, 'another writer'));
        $this->assertTrue(str_contains($sample, "voice & rhythm"), 'entities are decoded');
        $this->assertTrue(mb_strlen($sample) <= TextSample::MAX_CHARS && mb_strlen($sample) > 1000);
        $this->assertFalse(str_contains($sample, '<'), 'no markup');
    }

    public function testParagraphsKeepTheirOrderWithoutMarkup(): void
    {
        $this->assertSame(['Title', 'One two, three.', 'Four.', 'Five'], TextSample::paragraphs(
            '<html><head><title>T</title><style>p{}</style></head><body><h1>Title</h1><p>One <em>two</em>,&#160;three.</p>'
            . '<div>Four.<br/>Five</div><script>x()</script></body></html>'
        ));
    }

    public function testTooLittleTextIsNoSample(): void
    {
        $archive = EpubArchive::open($this->epub(['only' => self::chapter('Plates', 'A picture. ', 3)]));
        try {
            $this->assertSame(null, TextSample::middle($archive));
        } finally {
            $archive->close();
        }
    }

    private static function chapter(string $title, string $sentence, int $paragraphs): string
    {
        $body = "<h1>$title</h1>";
        for ($index = 0; $index < $paragraphs; $index++) {
            $body .= '<p>' . str_repeat($sentence, 3) . '</p>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml"><head><title>' . $title . '</title></head><body>' . $body . '</body></html>';
    }

    /** @param array<string, string> $documents XHTML by manifest id, in reading order */
    private function epub(array $documents): string
    {
        $path = $this->temporaryDir() . '/sample.epub';
        $manifest = '';
        $spine = '';
        foreach (array_keys($documents) as $id) {
            $manifest .= '<item id="' . $id . '" href="text/' . $id . '.xhtml" media-type="application/xhtml+xml"/>';
            $spine .= '<itemref idref="' . $id . '"/>';
        }
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
            . '<rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0" encoding="UTF-8"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0">'
            . '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Sample</dc:title></metadata>'
            . '<manifest>' . $manifest . '</manifest><spine>' . $spine . '</spine></package>');
        foreach ($documents as $id => $xhtml) {
            $zip->addFromString("OEBPS/text/$id.xhtml", $xhtml);
        }
        $zip->close();
        return $path;
    }
}

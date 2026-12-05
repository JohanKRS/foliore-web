<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Dictionary\DictZip;
use Foliore\Dictionary\StarDict;

/**
 * Dictionaries in the StarDict format (the one KOReader reads): words are
 * found by halves in the sorted index, in either letter case, and through
 * their other forms; definitions are read from the chunked .dict.dz.
 */
final class DictionaryTest extends TestCase
{
    public function testAWordIsFoundInEitherCaseAndThroughItsForms(): void
    {
        $dir = $this->dictionary('pt-pt', [
            'Pitanga' => '<p>município do Paraná</p>',
            'casa' => '<p>construção onde se mora</p>',
            'correr' => '<p>mover-se com rapidez</p>',
            'monotonia' => '<p>qualidade do que é monótono</p>',
            'pitanga' => '<p>fruto da pitangueira</p>',
            'água' => '<p>líquido</p>',
        ], ['correndo' => 'correr', 'casas' => 'casa', 'corremos' => 'correr']);
        $dictionary = new StarDict($dir, 'pt-pt');
        $this->assertFalse($dictionary->indexed());

        $this->assertSame(['correr'], self::words($dictionary->lookup('correndo')));
        $this->assertSame(['casa'], self::words($dictionary->lookup('Casas')));
        $this->assertSame(['monotonia'], self::words($dictionary->lookup('MONOTONIA')));
        // The same writing comes first.
        $this->assertSame(['pitanga', 'Pitanga'], self::words($dictionary->lookup('pitanga')));
        $this->assertSame(['Pitanga', 'pitanga'], self::words($dictionary->lookup('Pitanga')));
        $this->assertSame(['água'], self::words($dictionary->lookup('Água')));
        $this->assertSame([], $dictionary->lookup('saudade'));
        $this->assertSame([], $dictionary->lookup(''));
        $this->assertSame('<p>mover-se com rapidez</p>', $dictionary->lookup('correr')[0]['definition']);
        $this->assertTrue($dictionary->indexed(), 'the lookup indexes are written beside the dictionary');
        $this->assertSame('Test', $dictionary->info['bookname']);
    }

    public function testDefinitionsAcrossChunksAreWhole(): void
    {
        $words = [];
        for ($i = 0; $i < 400; $i++) {
            $words[sprintf('word%03d', $i)] = '<p>' . str_repeat("definition $i ", 20) . '</p>';
        }
        // Small chunks: most definitions start in one chunk and end in the next.
        $dir = $this->dictionary('en-en', $words, [], 1000);
        $dictionary = new StarDict($dir, 'en-en');
        foreach ([0, 1, 199, 200, 398, 399] as $i) {
            $found = $dictionary->lookup(sprintf('word%03d', $i));
            $this->assertSame($words[sprintf('word%03d', $i)], $found[0]['definition'] ?? null, "word $i");
        }
    }

    public function testADictZipIsAlsoPlainGzip(): void
    {
        $path = $this->temporaryDir() . '/x.dict.dz';
        $text = str_repeat('abcdefghij', 5000);
        DictZip::write($path, $text, 4096);
        $this->assertSame($text, gzdecode((string) file_get_contents($path)));
        $this->assertSame(substr($text, 4096 * 3 - 2, 9), (new DictZip($path))->read(4096 * 3 - 2, 9), 'a read across two chunks');
    }

    /** @param list<array{word: string}> $found */
    private static function words(array $found): array
    {
        return array_map(static fn (array $entry): string => $entry['word'], $found);
    }

    /**
     * Writes a StarDict dictionary the way StarDict sorts it.
     *
     * @param array<string, string> $words
     * @param array<string, string> $forms form => headword
     */
    private function dictionary(string $name, array $words, array $forms = [], int $chunk = 58315): string
    {
        $dir = $this->temporaryDir();
        $order = static function (string $a, string $b): int {
            $fold = static fn (string $s): string => strtr($s, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
            return strcmp($fold($a), $fold($b)) ?: strcmp($a, $b);
        };
        uksort($words, $order);
        $dict = '';
        $idx = '';
        $positions = [];
        foreach ($words as $word => $definition) {
            $positions[$word] = count($positions);
            $idx .= $word . "\0" . pack('NN', strlen($dict), strlen($definition));
            $dict .= $definition;
        }
        uksort($forms, $order);
        $syn = '';
        foreach ($forms as $form => $headword) {
            $syn .= $form . "\0" . pack('N', $positions[$headword]);
        }
        file_put_contents("$dir/$name.ifo", "StarDict's dict ifo file\nversion=3.0.0\nbookname=Test\nwordcount=" . count($words)
            . "\nsynwordcount=" . count($forms) . "\nidxfilesize=" . strlen($idx) . "\nsametypesequence=h\n");
        file_put_contents("$dir/$name.idx", $idx);
        if ($forms !== []) {
            file_put_contents("$dir/$name.syn", $syn);
        }
        DictZip::write("$dir/$name.dict.dz", $dict, $chunk);
        return $dir;
    }
}

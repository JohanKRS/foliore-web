<?php

declare(strict_types=1);

namespace Foliore\Epub;

/**
 * Places in a book's text as the reader names them (a locator: the chapter's
 * path, how far into it, the place in its text in UTF-16 units and the next
 * 100 units of text), so that a place in one file of a book can be found in
 * another file of the same book (Library\FileReplacer).
 *
 * A chapter's text is read as the web's reader counts it (assets/reader/
 * runtime.js) and as Foliore for Kindle reads it (reader/locator.lua,
 * chapterText): the text of the body, without script, style, nav and the like.
 * Two editions of a book part in their spaces, quotes, dashes, line breaks
 * and page numbers, so they are compared on their letters and digits alone,
 * in lower case. A passage is looked for in the whole book, nearest to where
 * it was; when it is not found, the place goes as far into the new file as it
 * was into the old one, by the size of each chapter's file, as the readers
 * count the percent read.
 */
final class TextPlaces
{
    /** The elements whose text the reader leaves out, with all that is in them. */
    private const SKIP = ['script', 'style', 'nav', 'noscript', 'iframe', 'object', 'embed', 'form', 'button', 'textarea',
        'audio', 'video', 'frame', 'frameset', 'template'];
    private const QUOTE_UNITS = 100;
    /** Letters looked for at once: enough to tell one passage from another. */
    private const NEEDLE = 40;
    /** A shorter run of letters is taken only this near to where the place was, as a part of the book. */
    private const NEAR = 0.08;
    /** The longest run of letters taken back to its start: a word, not a sentence without spaces. */
    private const WORD = 24;

    /** @var list<array{path: string, size: int}> */
    private array $sections;
    /** @var list<int> */
    private array $starts = [];
    private int $total = 0;
    /** @var array<int, string> */
    private array $texts = [];
    /** @var array<int, string> */
    private array $letters = [];

    public function __construct(private readonly EpubArchive $archive)
    {
        $this->sections = self::sections($archive);
        foreach ($this->sections as $section) {
            $this->starts[] = $this->total;
            $this->total += $section['size'];
        }
    }

    public function count(): int
    {
        return count($this->sections);
    }

    /**
     * Where a place of $from is in this book, as a locator; null when this
     * book has no chapter to read.
     *
     * @param array{href: string, progression: float, textOffset: int, quote: string} $locator
     * @return array{href: string, progression: float, textOffset: int, quote: string, found: bool}|null
     */
    public function find(self $from, array $locator): ?array
    {
        if ($this->sections === []) {
            return null;
        }
        [$fraction, $passage] = $from->where($locator);
        $needle = self::letters($passage);
        $tries = [[0, self::NEEDLE, false], [20, self::NEEDLE, false], [0, 20, true], [self::NEEDLE, 20, true]];
        foreach ($tries as [$skip, $length, $nearOnly]) {
            $part = mb_substr($needle, $skip, $length);
            if (mb_strlen($part) < min(12, mb_strlen($needle)) || $part === '') {
                continue;
            }
            $found = $this->nearest($part, $fraction, $nearOnly || mb_strlen($part) < 20);
            if ($found !== null) {
                [$index, $at] = $found;
                $before = strlen(mb_substr($needle, 0, $skip));
                return $this->locatorAt($index, max(0, $at - $before)) + ['found' => true];
            }
        }
        return $this->locatorAtFraction($fraction) + ['found' => false];
    }

    /**
     * How far into the book a place is (0 to 1, by the size of the chapters'
     * files) and the text from it on.
     *
     * @param array{href: string, progression: float, textOffset: int, quote: string} $locator
     * @return array{0: float, 1: string}
     */
    private function where(array $locator): array
    {
        $index = $this->indexOf($locator['href']);
        if ($index === null) {
            return [0.0, $locator['quote']];
        }
        $text = $this->text($index);
        $at = self::byteAt($text, max(0, $locator['textOffset']));
        $quote = $locator['quote'];
        if ($quote !== '' && substr($text, $at, strlen($quote)) !== $quote) {
            // As the reader does: the quote nearest after a little before the offset, or anywhere in the chapter.
            $from = self::byteAt($text, max(0, $locator['textOffset'] - 500));
            $found = strpos($text, $quote, $from);
            $found = $found === false ? strpos($text, $quote) : $found;
            if ($found !== false) {
                $at = $found;
            }
        }
        $passage = $quote !== '' ? $quote : self::slice($text, $at, self::QUOTE_UNITS);
        if ($locator['textOffset'] <= 0 && $quote === '') {
            return [$this->fraction($index, $locator['progression']), $passage];
        }
        $letters = $this->chapterLetters($index);
        $within = $letters === '' ? $locator['progression'] : strlen(self::letters(substr($text, 0, $at))) / strlen($letters);
        return [$this->fraction($index, $within), $passage];
    }

    /**
     * The run of letters nearest to $fraction of the book, as [chapter,
     * byte in its letters], or null. $nearOnly takes only one near it.
     *
     * @return array{0: int, 1: int}|null
     */
    private function nearest(string $needle, float $fraction, bool $nearOnly): ?array
    {
        $best = null;
        $distance = INF;
        foreach (array_keys($this->sections) as $index) {
            $letters = $this->chapterLetters($index);
            $length = strlen($letters);
            $offset = 0;
            while ($length > 0 && ($at = strpos($letters, $needle, $offset)) !== false) {
                $gap = abs($this->fraction($index, $at / $length) - $fraction);
                if ($gap < $distance) {
                    $best = [$index, $at];
                    $distance = $gap;
                }
                $offset = $at + 1;
            }
        }
        return $best === null || ($nearOnly && $distance > self::NEAR) ? null : $best;
    }

    /** @return array{href: string, progression: float, textOffset: int, quote: string} */
    private function locatorAt(int $index, int $letterByte): array
    {
        $text = $this->text($index);
        $letters = $this->chapterLetters($index);
        // The letter's place in the chapter's text: the runs of letters, counted until it.
        $at = strlen($text);
        $count = 0;
        if (preg_match_all('/[\p{L}\p{N}]+/u', $text, $runs, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($runs[0] as [$run, $offset]) {
                $lower = mb_strtolower($run);
                if ($count + strlen($lower) > $letterByte) {
                    // At its word's start, as a reader saves a place; not back through a long run of letters (Japanese, Chinese).
                    $inside = mb_strlen(substr($lower, 0, $letterByte - $count));
                    $at = $offset + ($inside <= self::WORD ? 0 : strlen(mb_substr($run, 0, $inside)));
                    break;
                }
                $count += strlen($lower);
            }
        }
        return [
            'href' => $this->sections[$index]['path'],
            'progression' => $letters === '' ? 0.0 : min(1.0, $letterByte / strlen($letters)),
            'textOffset' => self::units(substr($text, 0, $at)),
            'quote' => self::slice($text, $at, self::QUOTE_UNITS),
        ];
    }

    /** @return array{href: string, progression: float, textOffset: int, quote: string} */
    private function locatorAtFraction(float $fraction): array
    {
        $fraction = max(0.0, min(1.0, $fraction));
        $count = count($this->sections);
        $index = $count - 1;
        $within = 1.0;
        if ($this->total > 0) {
            $target = $fraction * $this->total;
            foreach ($this->sections as $i => $section) {
                if ($target < $this->starts[$i] + $section['size'] || $i === $count - 1) {
                    $index = $i;
                    $within = $section['size'] > 0 ? ($target - $this->starts[$i]) / $section['size'] : 0.0;
                    break;
                }
            }
        } else {
            $index = min($count - 1, (int) floor($fraction * $count));
            $within = $fraction * $count - $index;
        }
        return ['href' => $this->sections[$index]['path'], 'progression' => max(0.0, min(1.0, $within)), 'textOffset' => 0, 'quote' => ''];
    }

    /** How far through the book (0 to 1) a place $within (0 to 1) a chapter is, as the readers count the percent read. */
    private function fraction(int $index, float $within): float
    {
        $within = max(0.0, min(1.0, $within));
        if ($this->total <= 0) {
            return ($index + $within) / max(1, count($this->sections));
        }
        return max(0.0, min(1.0, ($this->starts[$index] + $this->sections[$index]['size'] * $within) / $this->total));
    }

    private function indexOf(string $href): ?int
    {
        foreach ($this->sections as $index => $section) {
            if ($section['path'] === $href) {
                return $index;
            }
        }
        return null;
    }

    private function text(int $index): string
    {
        return $this->texts[$index] ??= self::chapterText((string) $this->archive->readText($this->sections[$index]['path']));
    }

    private function chapterLetters(int $index): string
    {
        return $this->letters[$index] ??= self::letters($this->text($index));
    }

    /**
     * The book's chapters as the reader has them: the spine, without what is
     * not linear or not a page (EpubPublication in assets/js/reader/publication.js).
     *
     * @return list<array{path: string, size: int}>
     */
    public static function sections(EpubArchive $archive): array
    {
        $container = $archive->readText('META-INF/container.xml');
        if ($container === null || preg_match('/<(?:\w+:)?rootfile\s[^>]*?full-path\s*=\s*["\']([^"\']+)["\']/i', $container, $match) !== 1) {
            return [];
        }
        $opfPath = EpubParser::cleanXmlText($match[1]);
        $package = $archive->readText($opfPath);
        if ($package === null) {
            return [];
        }
        $items = [];
        preg_match_all('/<(?:\w+:)?item\s([^>]*)>/i', $package, $tags, PREG_SET_ORDER);
        foreach ($tags as $tag) {
            $id = EpubParser::attr($tag[1], 'id');
            $href = EpubParser::attr($tag[1], 'href');
            if ($id !== null && $href !== null) {
                $items[$id] = ['path' => EpubParser::resolveRelative($opfPath, $href), 'type' => EpubParser::attr($tag[1], 'media-type')];
            }
        }
        $sections = [];
        preg_match_all('/<(?:\w+:)?itemref\s([^>]*)>/i', $package, $refs, PREG_SET_ORDER);
        foreach ($refs as $ref) {
            $item = $items[EpubParser::attr($ref[1], 'idref') ?? ''] ?? null;
            if ($item === null || EpubParser::attr($ref[1], 'linear') === 'no'
                || !in_array($item['type'], ['application/xhtml+xml', 'text/html', 'image/svg+xml'], true) || !$archive->has($item['path'])) {
                continue;
            }
            $sections[] = ['path' => $item['path'], 'size' => (int) $archive->size($item['path'])];
        }
        return $sections;
    }

    /**
     * A chapter's text as the web's reader counts it: its body's text, as a
     * browser parses the file, without script, style, nav and the like.
     */
    public static function chapterText(string $source): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $source);
        if (preg_match('/<body[\s>\/]/i', $s, $match, PREG_OFFSET_CAPTURE) === 1) {
            // What follows the body's end is the body's too, to a browser.
            $s = substr($s, self::tagEnd($s, (int) $match[0][1]) + 1);
        }
        $out = '';
        $pos = 0;
        $n = strlen($s);
        $skipping = null;
        $depth = 0;
        $afterPre = false;
        while ($pos < $n) {
            $lt = strpos($s, '<', $pos);
            $stop = $lt === false ? $n : $lt;
            if ($stop > $pos && $skipping === null) {
                $text = substr($s, $pos, $stop - $pos);
                if ($afterPre && $text[0] === "\n") {
                    $text = substr($text, 1);
                }
                $out .= html_entity_decode($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
            }
            $afterPre = false;
            if ($lt === false) {
                break;
            }
            if (substr($s, $lt, 4) === '<!--') {
                $end = strpos($s, '-->', $lt + 4);
                $pos = $end === false ? $n : $end + 3;
            } elseif (substr($s, $lt, 9) === '<![CDATA[') {
                $end = strpos($s, ']]>', $lt + 9);
                $pos = $end === false ? $n : $end + 3;
            } elseif (preg_match('/\G<(\/?)([A-Za-z][\w:.-]*)/', $s, $tag, 0, $lt) !== 1) {
                $mark = $s[$lt + 1] ?? '';
                if ($mark === '!' || $mark === '?' || ($mark === '/' && ($s[$lt + 2] ?? '') !== '')) {
                    $pos = self::tagEnd($s, $lt) + 1;
                } else {
                    if ($skipping === null) {
                        $out .= '<';
                    }
                    $pos = $lt + 1;
                }
            } else {
                $gt = self::tagEnd($s, $lt);
                $empty = ($s[$gt - 1] ?? '') === '/';
                $name = (string) preg_replace('/^.*:/', '', strtolower($tag[2]));
                $closing = $tag[1] === '/';
                if ($skipping !== null) {
                    if ($name === $skipping) {
                        $depth += $closing ? -1 : ($empty ? 0 : 1);
                        if ($depth === 0) {
                            $skipping = null;
                        }
                    }
                } elseif (!$closing && !$empty) {
                    if (in_array($name, self::SKIP, true) || ($name === 'mark' && stripos(substr($s, $lt, $gt - $lt), 'data-foliore-hidden') !== false)) {
                        $skipping = $name;
                        $depth = 1;
                    } elseif ($name === 'pre' || $name === 'listing') {
                        $afterPre = true;
                    }
                }
                $pos = $gt + 1;
            }
        }
        return $out;
    }

    /** What two editions are compared on: letters and digits, in lower case. */
    public static function letters(string $text): string
    {
        if (preg_match_all('/[\p{L}\p{N}]+/u', $text, $runs) === false) {
            return '';
        }
        return implode('', array_map('mb_strtolower', $runs[0]));
    }

    /** Where a tag that starts at $lt ends (its ">"), past quoted values. */
    private static function tagEnd(string $s, int $lt): int
    {
        $i = $lt + 1;
        $n = strlen($s);
        while ($i < $n) {
            $j = strcspn($s, '>"\'', $i) + $i;
            if ($j >= $n) {
                return $n - 1;
            }
            if ($s[$j] === '>') {
                return $j;
            }
            $close = strpos($s, $s[$j], $j + 1);
            if ($close === false) {
                return $n - 1;
            }
            $i = $close + 1;
        }
        return $n - 1;
    }

    /** The byte in $text where $units UTF-16 units from its start end (never half a character). */
    private static function byteAt(string $text, int $units): int
    {
        if ($units <= 0) {
            return 0;
        }
        $utf16 = (string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $head = substr($utf16, 0, $units * 2);
        $last = strlen($head) >= 2 ? ord($head[strlen($head) - 1]) : 0;
        if ($last >= 0xD8 && $last <= 0xDB) {
            $head = substr($head, 0, -2);
        }
        return strlen((string) mb_convert_encoding($head, 'UTF-8', 'UTF-16LE'));
    }

    /** UTF-16 units of a text, as a browser counts its length. */
    private static function units(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** The text from byte $at, up to $units UTF-16 units. */
    private static function slice(string $text, int $at, int $units): string
    {
        $rest = substr($text, $at, $units * 4);
        return substr($rest, 0, self::byteAt($rest, $units));
    }
}

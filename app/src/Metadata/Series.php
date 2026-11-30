<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * Series and the book's place in them, from catalog fields (MetadataSeries.kt):
 * "The Expanse ; 5", "Three-body trilogy -- Book III", "Book Two of Space
 * Odyssey". A number is only read from series fields, never from a title like
 * "2001" or "1984".
 *
 * A series is ['name' => string, 'index' => ?float].
 */
final class Series
{
    private const ORDINAL = '(?:[0-9]+(?:[.,][0-9]+)?|[IVXLCDM]+|one|two|three|four|five|six|seven|eight|nine|ten|first|second|third|fourth|fifth)';
    private const VOLUME = '(?:book|bk\.?|livro|volume|vol\.?|v\.?|tome|t\.?|part|pt\.?)';
    private const WORDS = ['one' => 1, 'first' => 1, 'two' => 2, 'second' => 2, 'three' => 3, 'third' => 3, 'four' => 4, 'fourth' => 4,
        'five' => 5, 'fifth' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];

    public static function key(string $name): string
    {
        $key = Text::normalize($name);
        if (str_starts_with($key, 'the ')) {
            $key = substr($key, 4);
        }
        return str_ends_with($key, ' series') ? substr($key, 0, -7) : $key;
    }

    /** String.catalogSeries: a series field read as name and number. Only series fields allow a bare trailing number. */
    public static function parse(string $value, bool $allowBareNumber = true): ?array
    {
        $raw = str_replace('_', ' ', (string) preg_replace('/^series\s*:\s*/iu', '', trim($value)));
        $ordinal = self::ORDINAL;
        $volume = self::VOLUME;
        if (preg_match("/^{$volume}\\s*({$ordinal})\\s+(?:of|in|de|da|do)\\s+(.+)$/iu", $raw, $m) === 1) {
            $name = self::name($m[2]);
            $number = self::number($m[1]);
            return $name === null || $number === null ? null : ['name' => $name, 'index' => $number];
        }
        if (preg_match("/^(.+?)\\s*(?:[,;:–—-]+\\s*)?(?:\\b{$volume}\\s*|#\\s*)({$ordinal})\\.?$/iu", $raw, $m) === 1
            || preg_match("/^(.+?)\\s*(?:--|[;#–—])\\s*({$ordinal})\\.?$/iu", $raw, $m) === 1) {
            $name = self::name($m[1]);
            $number = self::number($m[2]);
            return $name === null || $number === null ? null : ['name' => $name, 'index' => $number];
        }
        if ($allowBareNumber && preg_match('/^(.+?)\s+(\d+(?:[.,]\d+)?)$/u', $raw, $m) === 1) {
            $number = self::number($m[2]);
            $name = self::name($m[1]);
            if ($number !== null && $name !== null) {
                return ['name' => $name, 'index' => $number];
            }
        }
        $name = self::name($raw);
        return $name === null ? null : ['name' => $name, 'index' => null];
    }

    /** String.seriesDetails @return array{0: string, 1: ?float} */
    public static function details(string $value): array
    {
        $series = self::parse($value);
        return $series === null ? [trim($value), null] : [$series['name'], $series['index']];
    }

    /**
     * catalogSeries(explicit, titles, subjects): a numbered series annotation
     * in a title or field first, then a named series with a standalone
     * "Book 2" title.
     *
     * @param list<string> $explicit
     * @param list<string> $titles
     * @param list<string> $subjects
     */
    public static function from(array $explicit = [], array $titles = [], array $subjects = []): ?array
    {
        $fields = array_values(array_filter(array_map(static fn (string $s): ?array => self::parse($s), $explicit)));
        $tagged = array_values(array_filter(array_map(
            static fn (string $s): ?array => stripos($s, 'series:') === 0 ? self::parse($s) : null,
            $subjects,
        )));
        $annotations = [];
        foreach ($titles as $text) {
            $parts = [$text];
            if (preg_match_all('/[\[(]([^\[\]()]+)[\])]/u', $text, $matches) > 0) {
                array_push($parts, ...$matches[1]);
            }
            foreach ($parts as $part) {
                $series = self::parse($part, false);
                if ($series !== null && $series['index'] !== null) {
                    $annotations[] = $series;
                }
            }
        }
        foreach (array_merge($annotations, $fields) as $series) {
            if ($series['index'] !== null) {
                return $series;
            }
        }
        $named = $tagged[0] ?? $fields[0] ?? null;
        if ($named === null) {
            return null;
        }
        $standalone = null;
        foreach ($titles as $title) {
            if (preg_match('/^' . self::VOLUME . '\s*(' . self::ORDINAL . ')\.?$/iu', trim($title), $m) === 1) {
                $standalone = self::number($m[1]);
                if ($standalone !== null) {
                    break;
                }
            }
        }
        return ['name' => $named['name'], 'index' => $standalone];
    }

    /** JsonObject.catalogSeries: an Open Library edition or work. */
    public static function fromRecord(array $record): ?array
    {
        return self::from(
            Text::values($record, 'series'),
            array_values(array_filter([Text::text($record, 'title'), Text::text($record, 'subtitle')])),
            Text::strings($record, 'subjects'),
        );
    }

    public static function apply(array $metadata, ?array $series): array
    {
        return $series === null ? $metadata : array_merge($metadata, ['seriesName' => $series['name'], 'seriesIndex' => $series['index']]);
    }

    /**
     * seriesFromWorkEditions: the place in a series that other editions of the
     * same work agree on. Only series cross editions, never dates or ISBNs.
     */
    public static function fromWorkEditions(string $workKey, array $editions, ?string $preferredName, ?string $language): ?array
    {
        $evidence = [];
        foreach (Text::objects($editions, 'entries') as $edition) {
            $sameWork = false;
            foreach (Text::objects($edition, 'works') as $work) {
                $sameWork = $sameWork || Text::text($work, 'key') === $workKey;
            }
            if (!$sameWork) {
                continue;
            }
            $series = self::fromRecord($edition);
            if ($series === null || $series['index'] === null) {
                continue;
            }
            $editionLanguage = null;
            foreach (Text::objects($edition, 'languages') as $item) {
                $editionLanguage ??= Languages::base(Text::text($item, 'key'));
            }
            $evidence[] = [$series, $editionLanguage];
        }
        $matching = $preferredName === null ? [] : array_values(array_filter(
            $evidence,
            static fn (array $e): bool => self::key($e[0]['name']) === self::key($preferredName),
        ));
        $preferred = Languages::base($language);
        $relevant = $matching;
        if ($relevant === []) {
            $relevant = array_values(array_filter($evidence, static fn (array $e): bool => $preferred !== null && $e[1] === $preferred));
        }
        if ($relevant === []) {
            $relevant = array_values(array_filter($evidence, static fn (array $e): bool => $e[1] === null));
        }
        if ($relevant === []) {
            $relevant = $evidence;
        }
        // Editions split differently disagree on the number; that is no reason to guess one.
        $numbers = array_unique(array_map(static fn (array $e): string => (string) $e[0]['index'], $relevant));
        if ($relevant === [] || count($numbers) !== 1) {
            return null;
        }
        $chosen = $relevant[0];
        foreach ($relevant as $e) {
            if ($e[1] !== null && $e[1] === $preferred) {
                $chosen = $e;
                break;
            }
        }
        $series = $chosen[0];
        return $matching !== [] && $preferredName !== null ? ['name' => $preferredName, 'index' => $series['index']] : $series;
    }

    private static function name(string $value): ?string
    {
        $name = (string) preg_replace('/^[\s,;:\-–—]+|[\s,;:\-–—]+$/u', '', $value);
        if (preg_match('/\p{L}/u', $name) !== 1 || preg_match('/^\d+(?:st|nd|rd|th)?\s+ed\.?$/iu', $name) === 1) {
            return null;
        }
        $first = mb_substr($name, 0, 1);
        return mb_strtoupper($first) . mb_substr($name, 1);
    }

    private static function number(string $value): ?float
    {
        $decimal = str_replace(',', '.', $value);
        if (is_numeric($decimal)) {
            $number = (float) $decimal;
            return is_finite($number) && $number >= 0 && $number <= 999 ? $number : null;
        }
        $word = self::WORDS[strtolower($value)] ?? null;
        if ($word !== null) {
            return (float) $word;
        }
        $roman = strtoupper($value);
        if ($roman === '' || preg_match('/^X{0,3}(IX|IV|V?I{0,3})$/', $roman) !== 1) {
            return null;
        }
        $values = ['I' => 1, 'V' => 5, 'X' => 10];
        $total = 0;
        $length = strlen($roman);
        for ($i = 0; $i < $length; $i++) {
            $current = $values[$roman[$i]];
            $total += $i < $length - 1 && $current < $values[$roman[$i + 1]] ? -$current : $current;
        }
        return (float) $total;
    }
}

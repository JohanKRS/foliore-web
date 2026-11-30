<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * The fields a catalog result can fill (MetadataField.kt), and the records
 * this lookup passes around:
 *
 * - metadata: title, subtitle, authors, sortAuthor, language, publisher,
 *   publishedDate, description, tags, isbn, identifiers, seriesName,
 *   seriesIndex (BookMetadataDraft);
 * - candidate: one result, with its metadata and where it came from
 *   (MetadataLookupCandidate).
 */
final class Fields
{
    public const ALL = ['title', 'subtitle', 'authors', 'sortAuthor', 'series', 'seriesIndex', 'language', 'publisher',
        'publishedDate', 'tags', 'isbn', 'description', 'identifiers', 'cover'];

    /** Every field but the cover, which is only taken when asked. @return list<string> */
    public static function defaultSelection(): array
    {
        return array_values(array_diff(self::ALL, ['cover']));
    }

    public static function emptyMetadata(string $title): array
    {
        return [
            'title' => $title, 'subtitle' => null, 'authors' => [], 'sortAuthor' => null, 'language' => null,
            'publisher' => null, 'publishedDate' => null, 'description' => null, 'tags' => [], 'isbn' => null,
            'identifiers' => [], 'seriesName' => null, 'seriesIndex' => null,
        ];
    }

    /** A metadata record with every key, from what a request sent. */
    public static function metadata(array $values): array
    {
        $metadata = self::emptyMetadata('');
        foreach ($metadata as $key => $default) {
            if (array_key_exists($key, $values)) {
                $metadata[$key] = $values[$key];
            }
        }
        return $metadata;
    }

    /**
     * A metadata record from the browser with each field of its type and
     * length (the book's draft for a search, or a result sent back).
     */
    public static function sanitize(array $values): array
    {
        $text = static function (mixed $value, int $max): ?string {
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                return null;
            }
            $value = trim($value);
            return $value === '' ? null : mb_substr($value, 0, $max);
        };
        $list = static function (mixed $value, int $max) use ($text): array {
            $items = [];
            foreach (is_array($value) ? array_values($value) : [] as $item) {
                $item = $text($item, 500);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            return array_slice(array_values(array_unique($items)), 0, $max);
        };
        $identifiers = [];
        foreach (is_array($values['identifiers'] ?? null) ? $values['identifiers'] : [] as $key => $value) {
            $key = $text((string) $key, 64);
            $value = $text($value, 500);
            if ($key !== null && $value !== null && count($identifiers) < 24) {
                $identifiers[$key] = $value;
            }
        }
        $index = $values['seriesIndex'] ?? null;
        $index = is_int($index) || is_float($index) ? (float) $index : (is_string($index) && is_numeric($index) ? (float) $index : null);
        return [
            'title' => $text($values['title'] ?? null, 1000) ?? '',
            'subtitle' => $text($values['subtitle'] ?? null, 1000),
            'authors' => $list($values['authors'] ?? [], 24),
            'sortAuthor' => $text($values['sortAuthor'] ?? null, 500),
            'language' => $text($values['language'] ?? null, 64),
            'publisher' => $text($values['publisher'] ?? null, 500),
            'publishedDate' => $text($values['publishedDate'] ?? null, 64),
            'description' => $text($values['description'] ?? null, 20000),
            'tags' => $list($values['tags'] ?? [], 64),
            'isbn' => $text($values['isbn'] ?? null, 64),
            'identifiers' => $identifiers,
            'seriesName' => $text($values['seriesName'] ?? null, 500),
            'seriesIndex' => $index !== null && is_finite($index) && $index >= 0 && $index <= 9999 ? $index : null,
        ];
    }

    public static function candidate(string $id, string $sourceName, array $metadata, array $more = []): array
    {
        return $more + [
            'id' => $id,
            'sourceName' => $sourceName,
            'metadata' => $metadata,
            'cover' => null,
            'sourceUrl' => null,
            'matchedIsbns' => [],
            'coverUrls' => [],
            'editionKey' => null,
            'workKey' => null,
            'editionResolved' => false,
            'sourceLanguage' => null,
            'authorKeys' => [],
            'detailsResolved' => false,
            'workEditionCount' => 0,
            'seriesWorkKeys' => [],
        ];
    }

    public static function available(string $field, array $metadata): bool
    {
        $filled = static fn (mixed $value): bool => is_string($value) && trim($value) !== '';
        return match ($field) {
            'title' => $filled($metadata['title']),
            'subtitle' => $filled($metadata['subtitle']),
            'authors' => $metadata['authors'] !== [],
            'sortAuthor' => $filled($metadata['sortAuthor']),
            'series' => $filled($metadata['seriesName']),
            'seriesIndex' => $metadata['seriesIndex'] !== null,
            'language' => $filled($metadata['language']),
            'publisher' => $filled($metadata['publisher']),
            'publishedDate' => $filled($metadata['publishedDate']),
            'tags' => $metadata['tags'] !== [],
            'isbn' => $filled($metadata['isbn']),
            'description' => $filled($metadata['description']),
            'identifiers' => $metadata['identifiers'] !== [],
            default => false,
        };
    }

    /**
     * applySelectedMetadata: the selected fields from a result. Missing values
     * and unchecked fields never erase what is there.
     *
     * @param list<string> $selected
     */
    public static function apply(array $current, array $incoming, array $selected): array
    {
        $use = static fn (string $field): bool => in_array($field, $selected, true) && self::available($field, $incoming);
        $result = $current;
        foreach (['title' => 'title', 'subtitle' => 'subtitle', 'authors' => 'authors', 'sortAuthor' => 'sortAuthor',
            'series' => 'seriesName', 'publisher' => 'publisher', 'publishedDate' => 'publishedDate',
            'description' => 'description', 'tags' => 'tags', 'isbn' => 'isbn'] as $field => $key) {
            if ($use($field)) {
                $result[$key] = $incoming[$key];
            }
        }
        if ($use('seriesIndex') && ($use('series') || (is_string($current['seriesName']) && trim($current['seriesName']) !== ''))) {
            $result['seriesIndex'] = $incoming['seriesIndex'];
        }
        if ($use('language')) {
            $result['language'] = Languages::code($incoming['language']) ?? $incoming['language'];
        }
        if ($use('identifiers')) {
            $isbn = in_array('isbn', $selected, true);
            $added = array_filter($incoming['identifiers'], static fn (string $key): bool => $isbn || stripos($key, 'isbn') === false, ARRAY_FILTER_USE_KEY);
            $result['identifiers'] = array_merge($current['identifiers'], $added);
        }
        return $result;
    }

    /** complementWith: fills what one result lacks from the same edition found elsewhere. */
    public static function complement(array $candidate, array $other): array
    {
        $metadata = $candidate['metadata'];
        $missing = array_values(array_filter(self::ALL, static fn (string $field): bool => !self::available($field, $metadata)));
        if ($metadata['seriesName'] !== null && $other['metadata']['seriesName'] !== null
            && Series::key($metadata['seriesName']) !== Series::key($other['metadata']['seriesName'])) {
            $missing = array_values(array_diff($missing, ['seriesIndex']));
        }
        $merged = self::apply($metadata, $other['metadata'], $missing);
        $merged['identifiers'] = array_merge($other['metadata']['identifiers'], $metadata['identifiers']);
        return array_merge($candidate, [
            'metadata' => $merged,
            'matchedIsbns' => self::union($candidate['matchedIsbns'], $other['matchedIsbns']),
            'coverUrls' => self::union($candidate['coverUrls'], $other['coverUrls']),
            'sourceName' => implode(' · ', self::union(explode(' · ', $candidate['sourceName']), explode(' · ', $other['sourceName']))),
            'editionKey' => $candidate['editionKey'] ?? $other['editionKey'],
            'workKey' => $candidate['workKey'] ?? $other['workKey'],
            'authorKeys' => $candidate['authorKeys'] !== [] ? $candidate['authorKeys'] : $other['authorKeys'],
            'workEditionCount' => max($candidate['workEditionCount'], $other['workEditionCount']),
            'seriesWorkKeys' => self::union($candidate['seriesWorkKeys'], $other['seriesWorkKeys']),
            'sourceLanguage' => $candidate['sourceLanguage'] ?? $other['sourceLanguage'],
        ]);
    }

    /** The values of both lists, in order, once each. @param list<string> $a @param list<string> $b @return list<string> */
    public static function union(array $a, array $b): array
    {
        return array_values(array_unique(array_merge($a, $b)));
    }
}

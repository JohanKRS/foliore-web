<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * The details of one chosen result (MetadataCandidateEnricher.kt): its Open
 * Library edition, work and series, and a cover that is big enough. Optional
 * details never decide whether the search worked.
 */
final class Enricher
{
    /**
     * enrichMetadata. $progress->candidate always holds the result so far, so
     * what was found before the time ran out is kept.
     */
    public static function metadata(array $candidate, \stdClass $progress): \Generator
    {
        $result = $candidate;
        $progress->candidate = $result;
        // A result from another catalog can find the same work by its edition ISBN.
        // This only adds series data; it never replaces that result's edition fields.
        if ($candidate['workKey'] === null && $candidate['editionKey'] === null && $candidate['metadata']['seriesIndex'] === null) {
            $isbn = SearchRules::bestIsbn($candidate['metadata']);
            if ($isbn !== null) {
                try {
                    $edition = HttpFailure::json(yield "https://openlibrary.org/isbn/$isbn.json");
                    $detail = OpenLibrary::edition($edition, Fields::emptyMetadata(''), $isbn);
                    if ($detail !== null) {
                        $result['workKey'] = $detail['workKey'];
                        $result['metadata'] = Series::apply($result['metadata'], Series::fromRecord($edition));
                        $progress->candidate = $result;
                    }
                } catch (HttpFailure) {
                }
            }
        }
        $editionKey = $candidate['editionResolved'] ? null : Text::editionKey($candidate['editionKey']);
        if ($editionKey !== null) {
            try {
                $edition = HttpFailure::json(yield "https://openlibrary.org$editionKey.json");
                $detail = OpenLibrary::edition($edition, $candidate['metadata']);
                if ($detail !== null) {
                    $metadata = Fields::apply($candidate['metadata'], $detail['metadata'], Fields::defaultSelection());
                    $result = array_merge($candidate, [
                        'metadata' => Series::apply($metadata, Series::fromRecord($edition)),
                        'matchedIsbns' => OpenLibrary::isbns(array_merge($detail['matchedIsbns'], $candidate['matchedIsbns'])),
                        'workKey' => $detail['workKey'] ?? $candidate['workKey'],
                        'sourceLanguage' => $detail['sourceLanguage'] ?? $candidate['sourceLanguage'],
                        'coverUrls' => Fields::union($detail['coverUrls'], $candidate['coverUrls']),
                        'authorKeys' => $detail['authorKeys'],
                        'editionResolved' => true,
                    ]);
                    $progress->candidate = $result;
                }
            } catch (HttpFailure) {
            }
        }
        $workKey = Text::workKey($result['workKey']);
        if ($workKey !== null) {
            try {
                $work = HttpFailure::json(yield "https://openlibrary.org$workKey.json");
                $series = Series::fromRecord($work);
                $metadata = $result['metadata'];
                if ($series !== null) {
                    $sameSeries = is_string($metadata['seriesName']) && Series::key($metadata['seriesName']) === Series::key($series['name']);
                    $metadata = Series::apply($metadata, ['name' => $series['name'], 'index' => $series['index'] ?? ($sameSeries ? $metadata['seriesIndex'] : null)]);
                }
                $subjects = array_filter(Text::strings($work, 'subjects'), static fn (string $s): bool => mb_strlen($s) <= 80 && stripos($s, 'series:') !== 0);
                $metadata['description'] = $result['metadata']['description'] ?? Text::description($work);
                $metadata['tags'] = array_slice(array_values(array_unique(array_merge($result['metadata']['tags'], $subjects))), 0, 16);
                $authorKeys = $result['authorKeys'];
                if ($authorKeys === []) {
                    foreach (Text::objects($work, 'authors') as $item) {
                        $author = Text::obj($item, 'author');
                        $key = $author === null ? null : Text::authorKey(Text::text($author, 'key'));
                        if ($key !== null) {
                            $authorKeys[] = $key;
                        }
                    }
                }
                $result = array_merge($result, ['metadata' => $metadata, 'authorKeys' => $authorKeys]);
                $progress->candidate = $result;
            } catch (HttpFailure) {
            }
            if ($result['metadata']['seriesIndex'] === null) {
                try {
                    $editions = HttpFailure::json(yield "https://openlibrary.org$workKey/editions.json?limit=50");
                    $series = Series::fromWorkEditions($workKey, $editions, $result['metadata']['seriesName'], $result['metadata']['language']);
                    if ($series !== null) {
                        $result['metadata'] = Series::apply($result['metadata'], $series);
                        $progress->candidate = $result;
                    }
                } catch (HttpFailure) {
                }
            }
        }
        if ($result['metadata']['seriesIndex'] === null) {
            // Duplicate work records can be incomplete. The search already checked the
            // title, author and language; only series fields cross this link.
            foreach (array_slice($candidate['seriesWorkKeys'], 0, 1) as $other) {
                $other = Text::workKey($other);
                if ($other === null) {
                    continue;
                }
                try {
                    $work = HttpFailure::json(yield "https://openlibrary.org$other.json");
                    $name = Series::fromRecord($work)['name'] ?? $result['metadata']['seriesName'];
                    $editions = HttpFailure::json(yield "https://openlibrary.org$other/editions.json?limit=50");
                    $series = Series::fromWorkEditions($other, $editions, $name, $result['metadata']['language']);
                    if ($series !== null) {
                        $result['metadata'] = Series::apply($result['metadata'], $series);
                        $progress->candidate = $result;
                    }
                } catch (HttpFailure) {
                }
            }
        }
        if ($result['metadata']['authors'] === []) {
            $authors = [];
            foreach (array_slice($result['authorKeys'], 0, 4) as $key) {
                $key = Text::authorKey($key);
                if ($key === null) {
                    continue;
                }
                try {
                    $name = Text::text(HttpFailure::json(yield "https://openlibrary.org$key.json"), 'name');
                    if ($name !== null) {
                        $authors[] = $name;
                    }
                } catch (HttpFailure) {
                }
            }
            if ($authors !== []) {
                $result['metadata']['authors'] = $authors;
                $result['metadata']['sortAuthor'] = Text::sortAuthor($authors[0]);
                $progress->candidate = $result;
            }
        }
        if ($result['metadata']['seriesName'] !== $candidate['metadata']['seriesName'] || $result['metadata']['seriesIndex'] !== $candidate['metadata']['seriesIndex']) {
            $result['sourceName'] = implode(' · ', Fields::union(explode(' · ', $result['sourceName']), [OpenLibrary::NAME]));
        }
        $progress->candidate = $result;
        return $result;
    }

    /**
     * enrichCover: the first of the result's first two covers that is a real
     * cover (at least 160×200, portrait, at most 80 megapixels).
     *
     * @return array{url: string, width: int, height: int}|null
     */
    public static function cover(array $candidate): \Generator
    {
        foreach (array_slice($candidate['coverUrls'], 0, 2) as $url) {
            if (!self::coverAddress($url)) {
                continue;
            }
            try {
                $size = self::coverSize(yield ['url' => $url, 'image' => true]);
                if ($size !== null) {
                    return ['url' => $url, 'width' => $size[0], 'height' => $size[1]];
                }
            } catch (HttpFailure) {
            }
        }
        return null;
    }

    /** The cover addresses results carry: Open Library covers and Internet Archive item images. */
    public static function coverAddress(string $url): bool
    {
        return preg_match('~^https://covers\.openlibrary\.org/b/(?:id|isbn)/[0-9X]+-L\.jpg\?default=false$~', $url) === 1
            || preg_match('~^https://archive\.org/services/img/[A-Za-z0-9][A-Za-z0-9_.-]{0,199}$~', $url) === 1;
    }

    /** Width and height of an image that can be a book cover, or null. @return array{0: int, 1: int}|null */
    public static function coverSize(string $bytes): ?array
    {
        $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            return null;
        }
        [$width, $height] = $size;
        return $width >= 160 && $height >= 200 && $height >= $width && $width * $height <= 80_000_000 ? [$width, $height] : null;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * How results are matched to the book and ranked (MetadataSearchRules.kt):
 * an exact ISBN first, then title, author and language; related books
 * (graphic novels, study guides, collections) are left out.
 */
final class SearchRules
{
    private const ADAPTATIONS = ['graphic novel', 'roman graphique', 'coloring book', 'colouring book', 'study guide',
        'summary and analysis', 'bandes dessinees', 'bande dessinee', 'guia de estudo', 'resumo e analise'];

    /** A valid ISBN as ISBN-13, from ISBN-10 or ISBN-13 with any punctuation. */
    public static function isbn(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $value = (string) preg_replace('/^(?:urn:)?isbn(?:-1[03])?:?\s*/i', '', trim($raw));
        $value = strtoupper((string) preg_replace('/[\s-]/u', '', $value));
        $digitsSum = static function (string $digits): int {
            $sum = 0;
            for ($i = 0, $n = strlen($digits); $i < $n; $i++) {
                $sum += (int) $digits[$i] * ($i % 2 === 0 ? 1 : 3);
            }
            return $sum;
        };
        if (strlen($value) === 13 && ctype_digit($value) && str_starts_with($value, '97') && $digitsSum($value) % 10 === 0) {
            return $value;
        }
        if (strlen($value) !== 10 || !ctype_digit(substr($value, 0, 9)) || !(ctype_digit($value[9]) || $value[9] === 'X')) {
            return null;
        }
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += ($value[$i] === 'X' ? 10 : (int) $value[$i]) * (10 - $i);
        }
        if ($sum % 11 !== 0) {
            return null;
        }
        $stem = '978' . substr($value, 0, 9);
        return $stem . ((10 - $digitsSum($stem) % 10) % 10);
    }

    /** The draft's ISBN, or one in an identifier named like an ISBN. */
    public static function bestIsbn(array $metadata): ?string
    {
        $isbn = self::isbn($metadata['isbn']);
        if ($isbn !== null) {
            return $isbn;
        }
        foreach ($metadata['identifiers'] as $key => $value) {
            if (stripos((string) $key, 'isbn') !== false && ($found = self::isbn((string) $value)) !== null) {
                return $found;
            }
        }
        return null;
    }

    /** The title as written, without its subtitle or bracketed notes, and each "aka" alternative. @return list<string> */
    public static function titleVariants(string $title): array
    {
        $clean = trim(str_replace(['’', '“', '”'], ["'", '"', '"'], $title));
        $colon = strpos($clean, ':');
        $short = trim((string) preg_replace('/\s*[\[(].*?[\])]\s*/u', ' ', $colon === false ? $clean : substr($clean, 0, $colon)));
        $variants = [];
        $seen = [];
        foreach (array_merge([$clean, $short], preg_split('/\s+(?:aka|a\.k\.a\.)\s+/iu', $short) ?: []) as $variant) {
            $key = Text::normalize($variant);
            if (trim($variant) === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $variants[] = $variant;
        }
        return array_slice($variants, 0, 4);
    }

    public static function score(array $candidate, array $draft): float
    {
        $metadata = $candidate['metadata'];
        $requestedIsbn = self::bestIsbn($draft);
        $exactIsbn = $requestedIsbn !== null && in_array($requestedIsbn, $candidate['matchedIsbns'], true);
        $requestedText = Text::normalize($draft['title'] . ' ' . ($draft['subtitle'] ?? ''));
        $candidateText = Text::normalize($metadata['title'] . ' ' . ($metadata['subtitle'] ?? ''));
        if (!$exactIsbn) {
            foreach (self::ADAPTATIONS as $adaptation) {
                if (str_contains($candidateText, $adaptation) && !str_contains($requestedText, $adaptation)) {
                    return -1.0;
                }
            }
        }
        $candidateTitle = (string) $metadata['title'];
        $colon = strpos($candidateTitle, ':');
        $afterColon = $colon === false ? $candidateTitle : substr($candidateTitle, $colon + 1);
        $requestedWords = explode(' ', Text::normalize($draft['title']));
        $shortTitleWithDifferentSubtitle = $colon !== false && !str_contains($draft['title'], ':')
            && count($requestedWords) <= 2
            && preg_match('/^\d{4}$/', Text::normalize($draft['title'])) !== 1
            && preg_match('/edition|edição|anniversary|novel|romance|being/iu', $afterColon) !== 1;
        $comparable = $shortTitleWithDifferentSubtitle ? [$candidateTitle] : self::titleVariants($candidateTitle);
        $title = 0.0;
        foreach (self::titleVariants($draft['title']) as $requested) {
            foreach ($comparable as $other) {
                $title = max($title, self::similarity($requested, $other));
            }
        }
        $author = 0.0;
        foreach ($draft['authors'] as $requested) {
            foreach ($metadata['authors'] as $other) {
                $author = max($author, self::similarity($requested, $other));
            }
        }
        if (!$exactIsbn && $title < 0.70) {
            return -1.0;
        }
        $latin = static fn (array $names): bool => array_filter($names, static fn (string $n): bool => preg_match('/[A-Za-z]/', $n) === 1) !== [];
        if (!$exactIsbn && $latin($draft['authors']) && $latin($metadata['authors']) && $author < 0.20) {
            return -1.0;
        }
        $language = Languages::base($draft['language']);
        $remote = Languages::base($candidate['sourceLanguage']);
        $languageScore = $language === null || $remote === null ? 0.0 : ($language === $remote ? 12.0 : -15.0);
        $completeness = count(array_filter([$metadata['description'], $metadata['publisher'], $metadata['publishedDate']],
            static fn (mixed $v): bool => is_string($v) && trim($v) !== ''));
        // A direct edition lookup may list paperback and hardback ISBNs together; it is still more
        // specific than a scan listing ISBNs from several years.
        $exactCatalogEdition = $candidate['editionResolved'] && $candidate['sourceName'] === 'Open Library';
        $editionConfidence = $exactIsbn && (count($candidate['matchedIsbns']) === 1 || $exactCatalogEdition) ? 60.0 : 0.0;
        $catalog = in_array($candidate['sourceName'], ['Open Library', 'BnF'], true) ? 4.0 : 0.0;
        $established = min(log(max(0, $candidate['workEditionCount']) + 1.0) * 6, 24.0);
        $series = is_string($metadata['seriesName']) && trim($metadata['seriesName']) !== '' ? 4.0 : 0.0;
        return ($exactIsbn ? 200.0 : 0.0) + $title * 80 + $author * 35 + $languageScore + $completeness
            + $editionConfidence + $catalog + $established + $series;
    }

    /**
     * The best results, the same edition found by several catalogs merged
     * into one.
     *
     * @param list<array> $candidates
     * @return list<array>
     */
    public static function rank(array $candidates, array $draft, int $limit): array
    {
        $byId = [];
        foreach ($candidates as $candidate) {
            $byId[$candidate['id']] = isset($byId[$candidate['id']]) ? Fields::complement($byId[$candidate['id']], $candidate) : $candidate;
        }
        $scored = [];
        foreach ($byId as $candidate) {
            $score = self::score($candidate, $draft);
            if ($score >= 0) {
                $scored[] = [$candidate, $score];
            }
        }
        usort($scored, static fn (array $a, array $b): int => $b[1] <=> $a[1] ?: strcmp($a[0]['id'], $b[0]['id']));
        $editions = [];
        foreach ($scored as [$candidate]) {
            $same = null;
            foreach ($editions as $index => $existing) {
                $a = Languages::base($existing['sourceLanguage']);
                $b = Languages::base($candidate['sourceLanguage']);
                if (count($existing['matchedIsbns']) === 1 && count($candidate['matchedIsbns']) === 1
                    && $existing['matchedIsbns'] === $candidate['matchedIsbns'] && ($a === null || $b === null || $a === $b)) {
                    $same = $index;
                    break;
                }
            }
            if ($same !== null) {
                $editions[$same] = Fields::complement($editions[$same], $candidate);
            } else {
                $editions[] = $candidate;
            }
        }
        $ranked = [];
        foreach (array_slice($editions, 0, max(0, $limit)) as $candidate) {
            $related = array_values(array_filter($editions, static fn (array $other): bool => self::sameTitleAndAuthor($candidate, $other)));
            usort($related, static fn (array $a, array $b): int => $b['workEditionCount'] <=> $a['workEditionCount']);
            $keys = array_values(array_filter(array_map(static fn (array $c): ?string => $c['workKey'], $related),
                static fn (?string $key): bool => $key !== null && $key !== $candidate['workKey']));
            $candidate['seriesWorkKeys'] = array_slice(Fields::union($candidate['seriesWorkKeys'], $keys), 0, 1);
            $ranked[] = $candidate;
        }
        return $ranked;
    }

    private static function similarity(string $a, string $b): float
    {
        $x = array_unique(array_filter(explode(' ', Text::normalize($a)), static fn (string $w): bool => $w !== ''));
        $y = array_unique(array_filter(explode(' ', Text::normalize($b)), static fn (string $w): bool => $w !== ''));
        if ($x === [] || $y === []) {
            return 0.0;
        }
        return 2.0 * count(array_intersect($x, $y)) / (count($x) + count($y));
    }

    /** Another record of the same book (title, author, language), whose work may carry its series. */
    private static function sameTitleAndAuthor(array $a, array $b): bool
    {
        if ($a['workKey'] === $b['workKey'] || $b['workKey'] === null) {
            return false;
        }
        $titles = static fn (array $c): array => array_unique([
            Text::normalize($c['metadata']['title']),
            Text::normalize($c['metadata']['title'] . ' ' . ($c['metadata']['subtitle'] ?? '')),
        ]);
        if (array_intersect($titles($a), $titles($b)) === []) {
            return false;
        }
        $authors = static fn (array $c): array => array_unique(array_map([Text::class, 'normalize'], $c['metadata']['authors']));
        if (array_intersect($authors($a), $authors($b)) === [] && array_intersect($a['authorKeys'], $b['authorKeys']) === []) {
            return false;
        }
        $x = Languages::base($a['sourceLanguage']);
        $y = Languages::base($b['sourceLanguage']);
        return $x === null || $y === null || $x === $y;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * Internet Archive (InternetArchiveMetadataService.kt): bibliographic records
 * only. No borrowing, login or book downloads.
 */
final class InternetArchive
{
    public const NAME = 'Internet Archive';
    private const FIELDS = ['identifier', 'title', 'creator', 'publisher', 'date', 'language', 'isbn', 'subject', 'description', 'series', 'openlibrary_work'];

    public static function search(array $draft, int $limit): \Generator
    {
        $variants = SearchRules::titleVariants($draft['title']);
        $title = Text::searchPhrase((string) end($variants));
        if ($title === '') {
            return ['ok' => true, 'candidates' => []];
        }
        $author = isset($draft['authors'][0]) ? Text::searchPhrase(Text::authorSearchName($draft['authors'][0])) : '';
        $queries = [];
        $isbn = SearchRules::bestIsbn($draft);
        if ($isbn !== null) {
            $queries[] = "isbn:$isbn";
        }
        $queries[] = "title:(\"$title\")" . ($author === '' ? '' : " AND creator:(\"$author\")");
        $queries[] = "title:(\"$title\")";
        $queries = array_values(array_unique($queries));
        $fields = implode('', array_map(static fn (string $f): string => "&fl[]=$f", self::FIELDS));
        $found = [];
        $succeeded = false;
        foreach ($queries as $query) {
            try {
                $root = HttpFailure::json(yield 'https://archive.org/advancedsearch.php?q=' . urlencode("mediatype:texts AND ($query)")
                    . $fields . '&rows=16&output=json');
                $response = Text::obj($root, 'response') ?? throw new HttpFailure(0, 'Missing search response');
                $succeeded = true;
                foreach (Text::objects($response, 'docs') as $doc) {
                    $candidate = self::candidate($doc);
                    if ($candidate !== null) {
                        $found[] = $candidate;
                    }
                }
                $ranked = SearchRules::rank($found, $draft, $limit);
                if (count($ranked) >= 4 || (!str_starts_with($query, 'isbn:') && $ranked !== [])) {
                    return ['ok' => true, 'candidates' => $ranked];
                }
            } catch (HttpFailure $error) {
                if (in_array($error->status, [400, 401, 403, 429], true)) {
                    break;
                }
            }
        }
        $ranked = SearchRules::rank($found, $draft, $limit);
        return $succeeded || $ranked !== [] ? ['ok' => true, 'candidates' => $ranked] : ['ok' => false, 'candidates' => []];
    }

    /** internetArchiveCandidate: one item of an advanced search. */
    public static function candidate(array $doc): ?array
    {
        $id = Text::text($doc, 'identifier');
        if ($id === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,199}$/', $id) !== 1) {
            return null;
        }
        $title = Text::values($doc, 'title')[0] ?? null;
        $title = $title === null ? '' : Text::display($title);
        if ($title === '') {
            return null;
        }
        $authors = array_values(array_unique(array_filter(
            array_map([Text::class, 'catalogAuthor'], Text::values($doc, 'creator')),
            static fn (string $a): bool => trim($a) !== '',
        )));
        $isbns = OpenLibrary::isbns(Text::values($doc, 'isbn'));
        $language = null;
        foreach (Text::values($doc, 'language') as $value) {
            $language ??= Languages::code($value);
        }
        $subjects = Text::values($doc, 'subject');
        $series = Series::from(Text::values($doc, 'series'), [$title], $subjects);
        $descriptions = array_values(array_filter(
            array_map([Text::class, 'display'], Text::values($doc, 'description')),
            static fn (string $d): bool => mb_strlen($d) >= 80 && stripos($d, 'Includes bibliographical') !== 0,
        ));
        // Archive's Jan 1 timestamp stands for the catalog year, not a known publication day.
        $date = Text::text($doc, 'date');
        $year = $date !== null && preg_match('/^\d{4}/', $date, $m) === 1 ? $m[0] : null;
        $work = null;
        foreach (Text::values($doc, 'openlibrary_work') as $value) {
            $slash = strrpos($value, '/');
            $work ??= Text::workKey('/works/' . ($slash === false ? $value : substr($value, $slash + 1)));
        }
        $metadata = array_merge(Fields::emptyMetadata($title), [
            'authors' => $authors,
            'sortAuthor' => $authors === [] ? null : Text::sortAuthor($authors[0]),
            'seriesName' => $series['name'] ?? null,
            'seriesIndex' => $series['index'] ?? null,
            'language' => $language,
            'publisher' => Text::values($doc, 'publisher')[0] ?? null,
            'publishedDate' => $year,
            'description' => $descriptions === [] ? null : implode("\n\n", $descriptions),
            'tags' => OpenLibrary::tags($subjects, 80),
            'isbn' => $isbns[0] ?? null,
            'identifiers' => ['internet_archive' => $id],
        ]);
        $covers = array_map(static fn (string $isbn): string => "https://covers.openlibrary.org/b/isbn/$isbn-L.jpg?default=false", array_slice($isbns, 0, 2));
        $covers[] = "https://archive.org/services/img/$id";
        return Fields::candidate("archive:$id", self::NAME, $metadata, [
            'sourceUrl' => "https://archive.org/details/$id",
            'matchedIsbns' => $isbns,
            'sourceLanguage' => $language,
            'workKey' => $work,
            'coverUrls' => $covers,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Metadata;

use Foliore\Epub\EpubParser;

/**
 * Open Library (OpenLibraryMetadataService.kt): the exact edition by ISBN,
 * then title searches whose edition fields come from one edition, never
 * mixed from the work's other editions.
 *
 * Like every provider here, search() is a generator: it yields each address
 * it needs, receives the answer's text (or a HttpFailure thrown into it) and
 * returns ['ok' => bool, 'candidates' => list].
 */
final class OpenLibrary
{
    public const NAME = 'Open Library';
    private const FIELDS = 'key,title,author_name,author_key,subject,cover_i,editions,editions.key,editions.title,editions.subtitle,'
        . 'editions.series,editions.language,editions.isbn,editions.publisher,editions.publish_date,editions.cover_i';

    public static function search(array $draft, int $limit): \Generator
    {
        $successful = false;
        $failure = null;
        $found = [];
        $isbn = SearchRules::bestIsbn($draft);
        if ($isbn !== null) {
            try {
                $edition = HttpFailure::json(yield "https://openlibrary.org/isbn/$isbn.json");
                $candidate = self::edition($edition, Fields::emptyMetadata(''), $isbn);
                if ($candidate !== null) {
                    $found[] = $candidate;
                }
            } catch (HttpFailure $error) {
                if ($error->status !== 404) {
                    $failure = $error;
                }
                if ($error->status === 429) {
                    return ['ok' => false, 'candidates' => []];
                }
            }
        }
        $author = $draft['authors'][0] ?? '';
        $titles = array_slice(SearchRules::titleVariants($draft['title']), 0, 2);
        $queries = array_map(static fn (string $t): string => 'title=' . urlencode($t) . ($author === '' ? '' : '&author=' . urlencode($author)), $titles);
        if ($titles !== []) {
            $queries[] = 'title=' . urlencode($titles[count($titles) - 1]);
        }
        $queries = array_slice(array_values(array_unique($queries)), 0, 3);
        $language = Languages::base($draft['language']);
        foreach ($queries as $index => $query) {
            try {
                $root = HttpFailure::json(yield 'https://openlibrary.org/search.json?' . $query . '&limit=12&fields=' . self::FIELDS
                    . ($language === null ? '' : '&lang=' . urlencode($language)));
                $successful = true;
                foreach (Text::objects($root, 'docs') as $doc) {
                    $candidate = self::searchResult($doc);
                    if ($candidate !== null) {
                        $found[] = $candidate;
                    }
                }
                $ranked = SearchRules::rank($found, $draft, $limit);
                if (count($ranked) >= 4 || $index === count($queries) - 1) {
                    return ['ok' => true, 'candidates' => $ranked];
                }
            } catch (HttpFailure $error) {
                $failure = $error;
                if (in_array($error->status, [400, 401, 403, 429], true)) {
                    break;
                }
            }
        }
        if (($successful && $failure === null) || $found !== []) {
            return ['ok' => true, 'candidates' => SearchRules::rank($found, $draft, $limit)];
        }
        return ['ok' => false, 'candidates' => []];
    }

    /** openLibraryEdition: one edition record, with its own ISBNs, publisher and date. */
    public static function edition(array $edition, array $current, ?string $requestedIsbn = null): ?array
    {
        $key = Text::editionKey(Text::text($edition, 'key'));
        $title = Text::text($edition, 'title');
        if ($key === null || $title === null) {
            return null;
        }
        $title = Text::withoutAuthorByline($title, $current['authors']);
        $isbns = self::isbns(array_merge(Text::strings($edition, 'isbn_13'), Text::strings($edition, 'isbn_10')));
        if ($requestedIsbn !== null && $isbns !== [] && !in_array($requestedIsbn, $isbns, true)) {
            return null;
        }
        $isbn = $requestedIsbn ?? ($isbns[0] ?? null);
        $work = null;
        foreach (Text::objects($edition, 'works') as $item) {
            $work ??= Text::workKey(Text::text($item, 'key'));
        }
        $language = null;
        foreach (Text::objects($edition, 'languages') as $item) {
            $language ??= Languages::base(Text::text($item, 'key'));
        }
        $series = Series::fromRecord($edition);
        $cover = null;
        foreach (Text::items($edition, 'covers') as $id) {
            if (is_int($id) && $id > 0) {
                $cover = $id;
                break;
            }
        }
        $authorKeys = [];
        foreach (Text::objects($edition, 'authors') as $item) {
            $authorKey = Text::authorKey(Text::text($item, 'key'));
            if ($authorKey !== null) {
                $authorKeys[] = $authorKey;
            }
        }
        $tags = self::tags(Text::strings($edition, 'subjects'), 80);
        $metadata = array_merge(Fields::emptyMetadata($title), [
            'subtitle' => Text::text($edition, 'subtitle'),
            'authors' => $current['authors'],
            'sortAuthor' => $current['sortAuthor'],
            'tags' => $tags !== [] ? $tags : $current['tags'],
            'language' => $language,
            'publisher' => Text::strings($edition, 'publishers')[0] ?? null,
            'publishedDate' => EpubParser::publicationDateOrNull(Text::text($edition, 'publish_date')),
            'description' => Text::description($edition),
            'isbn' => $isbn,
            'seriesName' => $series['name'] ?? null,
            'seriesIndex' => $series['index'] ?? null,
            'identifiers' => ['openlibrary_edition' => $key] + ($work === null ? [] : ['openlibrary_work' => $work]),
        ]);
        return Fields::candidate("openlibrary:$key", self::NAME, $metadata, [
            'sourceUrl' => "https://openlibrary.org$key",
            'matchedIsbns' => self::isbns(array_merge($isbns, $requestedIsbn === null ? [] : [$requestedIsbn])),
            'editionKey' => $key,
            'workKey' => $work,
            'editionResolved' => true,
            'sourceLanguage' => $language,
            'authorKeys' => $authorKeys,
            'coverUrls' => $cover === null ? [] : ["https://covers.openlibrary.org/b/id/$cover-L.jpg?default=false"],
        ]);
    }

    /** One work from a title search, with the edition the search picked for it. */
    private static function searchResult(array $doc): ?array
    {
        $title = Text::text($doc, 'title');
        $workKey = Text::workKey(Text::text($doc, 'key'));
        if ($title === null || $workKey === null) {
            return null;
        }
        $editions = Text::obj($doc, 'editions');
        $selected = $editions === null ? null : (Text::objects($editions, 'docs')[0] ?? null);
        $editionKey = $selected === null ? null : Text::editionKey(Text::text($selected, 'key'));
        $isbns = $selected === null ? [] : self::isbns(Text::strings($selected, 'isbn'));
        $authors = Text::strings($doc, 'author_name');
        $series = Series::from(
            $selected === null ? [] : Text::values($selected, 'series'),
            array_values(array_filter([$selected === null ? null : Text::text($selected, 'subtitle'), $selected === null ? null : Text::text($selected, 'title'), Text::text($doc, 'title')])),
            Text::strings($doc, 'subject'),
        );
        $cover = ($selected === null ? null : Text::text($selected, 'cover_i')) ?? Text::text($doc, 'cover_i');
        $language = $selected === null ? null : Languages::base(Text::strings($selected, 'language')[0] ?? null);
        $authorKeys = [];
        foreach (Text::strings($doc, 'author_key') as $author) {
            $slash = strrpos($author, '/');
            $authorKey = Text::authorKey('/authors/' . ($slash === false ? $author : substr($author, $slash + 1)));
            if ($authorKey !== null) {
                $authorKeys[] = $authorKey;
            }
        }
        $metadata = array_merge(Fields::emptyMetadata(Text::withoutAuthorByline(($selected === null ? null : Text::text($selected, 'title')) ?? $title, $authors)), [
            'authors' => $authors,
            'seriesName' => $series['name'] ?? null,
            'seriesIndex' => $series['index'] ?? null,
            'subtitle' => $selected === null ? null : Text::text($selected, 'subtitle'),
            'publisher' => $selected === null ? null : (Text::values($selected, 'publisher')[0] ?? null),
            'publishedDate' => $selected === null ? null : EpubParser::publicationDateOrNull(Text::values($selected, 'publish_date')[0] ?? null),
            'sortAuthor' => $authors === [] ? null : Text::sortAuthor($authors[0]),
            // The work's own ISBN, language and publisher lists mix different editions.
            'language' => $language,
            'isbn' => $isbns[0] ?? null,
            'tags' => array_slice(array_values(array_unique(array_filter(
                Text::strings($doc, 'subject'),
                static fn (string $s): bool => mb_strlen($s) <= 42 && stripos($s, 'series:') !== 0,
            ))), 0, 16),
            'identifiers' => ['openlibrary_work' => $workKey] + ($editionKey === null ? [] : ['openlibrary_edition' => $editionKey]),
        ]);
        return Fields::candidate('openlibrary:' . ($editionKey ?? $workKey), self::NAME, $metadata, [
            'sourceUrl' => 'https://openlibrary.org' . ($editionKey ?? $workKey),
            'editionKey' => $editionKey,
            'workKey' => $workKey,
            'workEditionCount' => (int) ($editions === null ? 0 : (Text::text($editions, 'numFound') ?? 0)),
            'authorKeys' => $authorKeys,
            'coverUrls' => $cover !== null && ctype_digit($cover) && (int) $cover > 0 ? ["https://covers.openlibrary.org/b/id/$cover-L.jpg?default=false"] : [],
            'matchedIsbns' => $isbns,
            'sourceLanguage' => $language,
        ]);
    }

    /** Valid ISBNs as ISBN-13, sorted, once each. @param list<string> $values @return list<string> */
    public static function isbns(array $values): array
    {
        $isbns = array_values(array_unique(array_filter(array_map([SearchRules::class, 'isbn'], $values))));
        sort($isbns);
        return $isbns;
    }

    /** Subjects as tags, without series markers. @param list<string> $subjects @return list<string> */
    public static function tags(array $subjects, int $maxLength): array
    {
        return array_slice(array_values(array_unique(array_filter(
            $subjects,
            static fn (string $s): bool => mb_strlen($s) <= $maxLength && stripos($s, 'series:') !== 0,
        ))), 0, 16);
    }
}

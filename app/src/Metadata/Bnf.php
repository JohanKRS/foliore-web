<?php

declare(strict_types=1);

namespace Foliore\Metadata;

use Foliore\Epub\EpubParser;

/** The Bibliothèque nationale de France catalog (BnfMetadataService.kt), through its public SRU interface. */
final class Bnf
{
    public const NAME = 'BnF';
    private const DC = 'http://purl.org/dc/elements/1.1/';
    private const OAI_DC = 'http://www.openarchives.org/OAI/2.0/oai_dc/';
    private const DIAGNOSTIC = 'http://www.loc.gov/zing/srw/diagnostic/';

    public static function search(array $draft, int $limit): \Generator
    {
        $variants = SearchRules::titleVariants($draft['title']);
        $title = Text::searchPhrase((string) end($variants));
        if ($title === '') {
            return ['ok' => true, 'candidates' => []];
        }
        $author = isset($draft['authors'][0]) ? Text::searchPhrase(Text::authorSearchName($draft['authors'][0])) : '';
        // One bounded request covers the exact ISBN and the title.
        $titleQuery = "bib.title all \"$title\"" . ($author === '' ? '' : " and bib.author all \"$author\"");
        $isbn = SearchRules::bestIsbn($draft);
        $query = $isbn === null ? $titleQuery : "(bib.isbn all \"$isbn\") or ($titleQuery)";
        try {
            $xml = yield 'https://catalogue.bnf.fr/api/SRU?version=1.2&operation=searchRetrieve&recordSchema=dublincore&maximumRecords=24&query='
                . urlencode($query);
            return ['ok' => true, 'candidates' => SearchRules::rank(self::records($xml), $draft, $limit)];
        } catch (HttpFailure) {
            return ['ok' => false, 'candidates' => []];
        }
    }

    /**
     * parseBnfRecords: Dublin Core records as candidates.
     *
     * @return list<array>
     * @throws HttpFailure when the answer is not a clean result list
     */
    public static function records(string $xml): array
    {
        // No document types or entities at all: a catalog answer never needs them.
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new HttpFailure(0, 'Metadata provider sent a document type');
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded) {
            throw new HttpFailure(0, 'Metadata provider sent invalid XML');
        }
        if ($document->getElementsByTagNameNS(self::DIAGNOSTIC, 'diagnostic')->length > 0) {
            throw new HttpFailure(0, 'Metadata provider refused the search');
        }
        $candidates = [];
        foreach ($document->getElementsByTagNameNS(self::OAI_DC, 'dc') as $node) {
            $candidate = self::record($node);
            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }
        return $candidates;
    }

    private static function record(\DOMElement $node): ?array
    {
        $values = static function (string $name) use ($node): array {
            $found = [];
            foreach ($node->getElementsByTagNameNS(self::DC, $name) as $child) {
                $text = trim($child->textContent);
                if ($text !== '') {
                    $found[] = $text;
                }
            }
            return $found;
        };
        $types = $values('type');
        if ($types !== [] && array_filter($types, static fn (string $t): bool => in_array(mb_strtolower($t), ['text', 'printed text', 'texte imprimé'], true)) === []) {
            return null;
        }
        $identifiers = $values('identifier');
        $ark = null;
        foreach ($identifiers as $identifier) {
            if (preg_match('~^https?://catalogue\.bnf\.fr/ark:/(12148/[A-Za-z0-9]+)$~', $identifier, $m) === 1) {
                $ark = $m[1];
                break;
            }
        }
        $title = $values('title')[0] ?? null;
        if ($ark === null || $title === null) {
            return null;
        }
        $slash = strpos($title, ' / ');
        $title = trim($slash === false ? $title : substr($title, 0, $slash));
        // Contributors include translators and illustrators; they are not turned into authors.
        $authors = array_values(array_unique(array_map(static function (string $creator): string {
            $role = strpos($creator, '. Auteur');
            return Text::catalogAuthor($role === false ? $creator : substr($creator, 0, $role));
        }, $values('creator'))));
        $isbns = OpenLibrary::isbns($identifiers);
        $descriptions = $values('description');
        $collections = [];
        $summaries = [];
        foreach ($descriptions as $description) {
            $colon = strpos($description, ':');
            if ($colon === false) {
                continue;
            }
            if (mb_stripos($description, 'Collection :') === 0) {
                $collections[] = trim(substr($description, $colon + 1));
            } elseif (mb_stripos($description, 'Résumé :') === 0) {
                // Catalog notes and physical dimensions are not a synopsis.
                $summaries[] = trim(substr($description, $colon + 1));
            }
        }
        $subjects = $values('subject');
        $series = Series::from($collections, [$title], $subjects);
        $language = null;
        foreach ($values('language') as $value) {
            $language ??= Languages::code($value);
        }
        $summary = trim(implode("\n\n", $summaries));
        $metadata = array_merge(Fields::emptyMetadata($title), [
            'authors' => $authors,
            'sortAuthor' => $authors === [] ? null : Text::sortAuthor($authors[0]),
            'publisher' => $values('publisher')[0] ?? null,
            'publishedDate' => EpubParser::publicationDateOrNull($values('date')[0] ?? null),
            'language' => $language,
            'isbn' => $isbns[0] ?? null,
            'tags' => array_slice(array_values(array_unique($subjects)), 0, 16),
            'description' => $summary === '' ? null : $summary,
            'seriesName' => $series['name'] ?? null,
            'seriesIndex' => $series['index'] ?? null,
            'identifiers' => ['bnf' => $ark],
        ]);
        return Fields::candidate("bnf:$ark", self::NAME, $metadata, [
            'sourceUrl' => "https://catalogue.bnf.fr/ark:/$ark",
            'matchedIsbns' => $isbns,
            'sourceLanguage' => $language,
            'coverUrls' => array_map(static fn (string $isbn): string => "https://covers.openlibrary.org/b/isbn/$isbn-L.jpg?default=false", array_slice($isbns, 0, 2)),
        ]);
    }
}

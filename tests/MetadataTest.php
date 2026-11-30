<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Metadata\Bnf;
use Foliore\Metadata\Enricher;
use Foliore\Metadata\Fetcher;
use Foliore\Metadata\Fields;
use Foliore\Metadata\HttpFailure;
use Foliore\Metadata\InternetArchive;
use Foliore\Metadata\Languages;
use Foliore\Metadata\Lookup;
use Foliore\Metadata\OpenLibrary;
use Foliore\Metadata\SearchRules;
use Foliore\Metadata\Series;
use Foliore\Metadata\Text;
use PDO;

/**
 * Online metadata, ported from the app's tests (MetadataLookupTest,
 * OpenCatalogSourcesTest, MetadataSelectionTest, MetadataSeriesTest and
 * MetadataHttpClientTest), with the same Open Library fixtures.
 */
final class MetadataTest extends TestCase
{
    private static function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec((string) file_get_contents(dirname(__DIR__) . '/app/migrations/006_metadata_lookup.sql'));
        return $pdo;
    }

    /**
     * Runs one provider with answers from $answer, and records the addresses it asked for.
     *
     * @param \Closure(string): string $answer
     */
    private static function run(\Generator $task, \Closure $answer, ?\ArrayObject $urls = null): mixed
    {
        $urls ??= new \ArrayObject();
        $fetcher = new Fetcher(self::database(), static function (string $url) use ($answer, $urls): string {
            $urls[] = $url;
            return $answer($url);
        });
        return $fetcher->run(['task' => $task], 30)['task'] ?? null;
    }

    /** A provider that answers at once. */
    private static function answering(array $result): \Generator
    {
        if (false) {
            yield '';
        }
        return $result;
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . "/fixtures/metadata-series/$name.json");
    }

    private static function draft(array $changes = []): array
    {
        return array_merge(Fields::emptyMetadata("Death's End"), [
            'authors' => ['Cixin Liu'], 'language' => 'en-US', 'publisher' => 'Tor', 'publishedDate' => '2016',
            'description' => 'Existing description', 'isbn' => '9781466853454',
        ], $changes);
    }

    private static function candidate(string $id, string $title = "Death's End", string $author = 'Cixin Liu', ?string $language = 'en', array $matched = [], array $more = []): array
    {
        return Fields::candidate($id, 'test', self::draft(['title' => $title, 'authors' => [$author], 'language' => $language]),
            $more + ['matchedIsbns' => $matched, 'sourceLanguage' => $language]);
    }

    private static function ids(array $candidates): array
    {
        return array_map(static fn (array $c): string => $c['id'], $candidates);
    }

    // MetadataLookupTest

    public function testIsbnChecksumsAndEquivalentEditions(): void
    {
        $this->assertSame('9781466853454', SearchRules::isbn('ISBN-10: 146685345X'));
        $this->assertSame('9781466853454', SearchRules::isbn('978-1-4668-5345-4'));
        foreach (['9781466853455', '1466853451', 'uuid-9781466853454', '1234567890'] as $invalid) {
            $this->assertSame(null, SearchRules::isbn($invalid), $invalid);
        }
        $this->assertSame(null, SearchRules::bestIsbn(self::draft(['isbn' => null, 'identifiers' => ['other' => '9781466853454']])));
        $this->assertSame('9781466853454', SearchRules::bestIsbn(self::draft(['isbn' => null, 'identifiers' => ['isbn' => 'urn:isbn:9781466853454']])));
    }

    public function testExactIsbnWinsAndUnrelatedTitlesAreLeftOut(): void
    {
        $exact = self::candidate('exact', language: 'zh', matched: ['9781466853454']);
        $wrong = self::candidate('wrong', 'Gardening for beginners', 'Jane Doe');
        $this->assertSame('exact', SearchRules::rank([self::candidate('title'), $wrong, $exact], self::draft(), 8)[0]['id']);
        $this->assertSame([], SearchRules::rank([$wrong], self::draft(), 8));
    }

    public function testRanksByAuthorAndLanguageRatherThanProviderOrder(): void
    {
        $bad = self::candidate('first-provider', author: 'Someone Else', language: 'fr');
        $this->assertSame('second-provider', SearchRules::rank([$bad, self::candidate('second-provider')], self::draft(), 8)[0]['id']);
    }

    public function testInheritedIsbnDoesNotCollapseDistinctEditions(): void
    {
        $one = self::candidate('one');
        $one['metadata']['publisher'] = 'Tor';
        $two = self::candidate('two');
        $two['metadata']['publisher'] = 'Head of Zeus';
        $this->assertSame(2, count(SearchRules::rank([$one, $two], self::draft(), 8)));
        $one['matchedIsbns'] = $two['matchedIsbns'] = ['9781466853454'];
        $this->assertSame(1, count(SearchRules::rank([$one, $two], self::draft(), 8)));
    }

    public function testTitleVariantsAndLanguages(): void
    {
        $this->assertSame(['A Book: A subtitle', 'A Book'], SearchRules::titleVariants('A Book: A subtitle'));
        $this->assertSame(['Outlander aka Cross Stitch', 'Outlander', 'Cross Stitch'], SearchRules::titleVariants('Outlander aka Cross Stitch'));
        $this->assertSame('pt', Languages::base('pt-BR'));
        $this->assertSame('pt', Languages::base('/languages/por'));
    }

    public function testOpenLibraryUsesTheExactEditionRatherThanWorkLists(): void
    {
        $result = self::run(OpenLibrary::search(self::draft(), 8), static function (string $url): string {
            if (!str_ends_with($url, '/isbn/9781466853454.json')) {
                return '{"docs":[]}';
            }
            return '{"key":"/books/OL26214600M","title":"Death\'s End","isbn_13":["9781466853454"],"publishers":["Tor Books"],"publish_date":"2016",'
                . '"covers":[10745175],"languages":[{"key":"/languages/eng"}],"works":[{"key":"/works/OL17319605W"}]}';
        });
        $this->assertSame(true, $result['ok']);
        $this->assertSame(1, count($result['candidates']));
        $candidate = $result['candidates'][0];
        $this->assertSame('Tor Books', $candidate['metadata']['publisher']);
        $this->assertSame('en', $candidate['metadata']['language']);
        $this->assertSame('2016', $candidate['metadata']['publishedDate']);
        $this->assertSame('9781466853454', $candidate['metadata']['isbn']);
        $this->assertSame(['https://covers.openlibrary.org/b/id/10745175-L.jpg?default=false'], $candidate['coverUrls']);
    }

    public function testOpenLibraryRetriesWithoutTheAuthorAndKeepsEditionFieldsApart(): void
    {
        $urls = new \ArrayObject();
        $result = self::run(OpenLibrary::search(self::draft(['isbn' => null]), 8), static fn (string $url): string => str_contains($url, '&author=')
            ? '{"docs":[]}'
            : '{"docs":[{"key":"/works/OL17319605W","title":"死神永生","author_name":["Cixin Liu"],"language":["fra","eng"],"publisher":["Wrong publisher"],'
                . '"isbn":["9780765386632"],"first_publish_year":2010,"editions":{"docs":[{"key":"/books/OL26214600M","title":"Death\'s End","language":["eng"]}]}}]}', $urls);
        $this->assertSame(2, count($urls));
        $this->assertTrue(str_contains($urls[0], '&lang=en'));
        $candidate = $result['candidates'][0];
        $this->assertSame("Death's End", $candidate['metadata']['title']);
        $this->assertSame(null, $candidate['metadata']['publisher']);
        $this->assertSame(null, $candidate['metadata']['publishedDate']);
        $this->assertSame(null, $candidate['metadata']['isbn']);
        $this->assertSame([], $candidate['matchedIsbns']);
    }

    public function testAFailureIsNotNoMatchesAndPartialSuccessSurvives(): void
    {
        $lookup = new Lookup(new Fetcher(self::database(), static fn (string $url): string => throw new HttpFailure(0)));
        $failure = ['ok' => false, 'candidates' => []];
        $this->assertSame('failed', $lookup->collect(['a' => self::answering($failure), 'b' => self::answering($failure)], self::draft(), 8)['status']);
        $result = $lookup->collect(['a' => self::answering($failure), 'b' => self::answering(['ok' => true, 'candidates' => [self::candidate('good')]])], self::draft(), 8);
        $this->assertSame(['ready', ['good']], [$result['status'], self::ids($result['candidates'])]);
        $this->assertSame('empty', $lookup->collect(['a' => self::answering(['ok' => true, 'candidates' => []])], self::draft(), 8)['status']);
        $offline = self::run(OpenLibrary::search(self::draft(), 8), static fn (string $url): string => throw new HttpFailure(str_contains($url, '/isbn/') ? 404 : 0));
        $this->assertSame(false, $offline['ok']);
        // A lookup cut short by its deadline is a failure too, never "nothing found".
        $slow = (static function (): \Generator {
            yield 'https://openlibrary.org/search.json?q=slow';
            return ['ok' => true, 'candidates' => []];
        })();
        $this->assertSame('failed', (new Lookup(new Fetcher(self::database())))->collect(['slow' => $slow], self::draft(), 8, 0.0)['status']);
    }

    public function testAMissingIsbnEditionAndAnEmptySearchAreNotAnOutage(): void
    {
        $result = self::run(OpenLibrary::search(self::draft(), 8), static fn (string $url): string => str_contains($url, '/isbn/') ? throw new HttpFailure(404) : '{"docs":[]}');
        $this->assertSame(['ok' => true, 'candidates' => []], $result);
    }

    public function testRelatedBooksDoNotPassForTheNovel(): void
    {
        $request = self::draft(['title' => 'Outlander aka Cross Stitch', 'authors' => ['Diana Gabaldon'], 'isbn' => null]);
        $related = [];
        foreach (['Virgins (Outlander 0.5)', 'Outlander Collection', 'The Official Outlander Coloring Book'] as $i => $title) {
            $related[] = self::candidate("related$i", $title, 'Diana Gabaldon');
        }
        $related[] = self::candidate('novel', 'Outlander', 'Diana Gabaldon');
        $this->assertSame(['novel'], self::ids(SearchRules::rank($related, $request, 8)));
    }

    public function testGraphicAdaptationsDoNotMatchTheNovel(): void
    {
        $request = self::draft(['title' => 'Dune', 'authors' => ['Frank Herbert'], 'isbn' => null]);
        $graphic = self::candidate('graphic', 'Dune: The Graphic Novel', 'Frank Herbert');
        $this->assertSame([], SearchRules::rank([self::candidate('spinoff', 'Dune: Maison Harkonnen', 'Frank Herbert')], $request, 12));
        $this->assertSame([], SearchRules::rank([$graphic], $request, 12));
        $this->assertSame(1, count(SearchRules::rank([$graphic], array_merge($request, ['title' => 'Dune: The Graphic Novel']), 12)));
    }

    public function testConfirmedLanguageOutranksTheEpubsOwn(): void
    {
        $unknown = self::candidate('a-unknown');
        $unknown['sourceLanguage'] = null;
        $this->assertSame('confirmed', SearchRules::rank([$unknown, self::candidate('confirmed')], self::draft(), 8)[0]['id']);
    }

    // OpenCatalogSourcesTest

    public function testInternetArchiveReadsScalarAndListFields(): void
    {
        $candidate = InternetArchive::candidate(json_decode('{
            "identifier":"deathsend0000liuc", "title":"Death\'s end", "creator":"Liu, Cixin, author",
            "isbn":["9780765377104","0765377101"], "language":"eng", "publisher":"Tor", "date":"2016-01-01T00:00:00Z",
            "description":["604 pages ; 25 cm","A sufficiently detailed description of this science fiction novel and its imagined future world."],
            "subject":["Science fiction","Alien encounters"]}', true));
        $this->assertSame(['Cixin Liu'], $candidate['metadata']['authors']);
        $this->assertSame('Liu, Cixin', $candidate['metadata']['sortAuthor']);
        $this->assertSame('2016', $candidate['metadata']['publishedDate']);
        $this->assertSame('en', $candidate['metadata']['language']);
        $this->assertFalse(str_contains((string) $candidate['metadata']['description'], '604 pages'));
        $this->assertSame(['9780765377104'], $candidate['matchedIsbns']);
        $this->assertSame(null, InternetArchive::candidate(['identifier' => '../etc', 'title' => 'x']));
    }

    public function testInternetArchiveTriesTheIsbnThenTheTitle(): void
    {
        $urls = new \ArrayObject();
        $result = self::run(InternetArchive::search(array_merge(Fields::emptyMetadata('Dune'), ['isbn' => '9780441172719', 'authors' => ['Frank Herbert']]), 12),
            static fn (string $url): string => count($urls) === 1
                ? '{"response":{"docs":[]}}'
                : '{"response":{"docs":[{"identifier":"dune01","title":"Dune","creator":["Herbert, Frank"],"language":"eng"}]}}', $urls);
        $this->assertSame(2, count($urls));
        $this->assertTrue(str_contains(urldecode($urls[0]), 'isbn:9780441172719'));
        $this->assertSame('Dune', $result['candidates'][0]['metadata']['title']);
        $this->assertSame(false, self::run(InternetArchive::search(Fields::emptyMetadata('Dune'), 12), static fn (): string => throw new HttpFailure(0))['ok']);
    }

    public function testBnfReadsEditionFieldsAndDoesNotPromoteTranslators(): void
    {
        $xml = '<response xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">
          <oai_dc:dc><dc:identifier>http://catalogue.bnf.fr/ark:/12148/cb12345x</dc:identifier>
          <dc:identifier>ISBN 9782070612758</dc:identifier><dc:title>Le petit prince / Antoine de Saint-Exupéry</dc:title>
          <dc:creator>Saint-Exupéry, Antoine de (1900-1944). Auteur du texte</dc:creator>
          <dc:contributor>Someone Else. Traducteur</dc:contributor><dc:publisher>Gallimard</dc:publisher>
          <dc:date>2007</dc:date><dc:language>fre</dc:language><dc:description>Collection : Folio</dc:description>
          <dc:description>Code à barres commercial : EAN 9782070612758</dc:description></oai_dc:dc></response>';
        $records = Bnf::records($xml);
        $this->assertSame(1, count($records));
        $m = $records[0]['metadata'];
        $this->assertSame('Le petit prince', $m['title']);
        $this->assertSame(['Antoine de Saint-Exupéry'], $m['authors']);
        $this->assertSame('fr', $m['language']);
        $this->assertSame('Folio', $m['seriesName']);
        $this->assertSame(null, $m['description']);
        $this->assertSame('bnf:12148/cb12345x', $records[0]['id']);
    }

    public function testBnfRefusesDoctypesEntitiesAndDiagnostics(): void
    {
        $this->assertThrows(HttpFailure::class, static fn () => Bnf::records('<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]><a>&x;</a>'));
        $this->assertThrows(HttpFailure::class, static fn () => Bnf::records('<r xmlns:d="http://www.loc.gov/zing/srw/diagnostic/"><d:diagnostic/></r>'));
        $this->assertThrows(HttpFailure::class, static fn () => Bnf::records('<not closed'));
    }

    public function testCatalogMarkdownIsReadableWithoutDownloadLinks(): void
    {
        $text = '*A novel* with **bold text**. [Wikipedia](https://en.wikipedia.org/wiki/Example) [**PDF**](https://example.invalid/download)';
        $this->assertSame('A novel with bold text. Wikipedia', Text::display($text));
        $this->assertSame("One\nTwo & three", Text::display('<p>One</p><p>Two &amp; three</p>'));
    }

    public function testMissingOpenLibraryFieldsAreNotFoundData(): void
    {
        $current = array_merge(Fields::emptyMetadata('Dune'), ['description' => 'Local text', 'publisher' => 'Local publisher']);
        $candidate = OpenLibrary::edition(['key' => '/books/OL1M', 'title' => 'Dune'], $current);
        $this->assertSame(null, $candidate['metadata']['description']);
        $this->assertSame(null, $candidate['metadata']['publisher']);
        $this->assertSame([], $candidate['metadata']['authors']);
    }

    // MetadataSelectionTest

    private static function current(): array
    {
        return array_merge(Fields::emptyMetadata('My title'), [
            'authors' => ['My author'], 'subtitle' => 'My subtitle', 'language' => 'pt-BR', 'publisher' => 'My publisher',
            'description' => 'My description', 'isbn' => '9781466853454', 'publishedDate' => '2016-09-20',
            'seriesName' => 'My series', 'seriesIndex' => 3.0, 'identifiers' => ['local' => 'keep'],
        ]);
    }

    public function testTheDefaultSelectionIsEverythingButTheCover(): void
    {
        $this->assertSame(array_values(array_diff(Fields::ALL, ['cover'])), Fields::defaultSelection());
    }

    public function testUntickedFieldsAndMissingValuesKeepTheDraft(): void
    {
        $current = self::current();
        $incoming = array_merge(Fields::emptyMetadata('Another title'), ['description' => 'New description', 'identifiers' => ['archive' => 'remote']]);
        $selected = array_values(array_diff(Fields::defaultSelection(), ['title', 'identifiers']));
        $this->assertSame(array_merge($current, ['description' => 'New description']), Fields::apply($current, $incoming, $selected));
        $this->assertSame($current, Fields::apply($current, $incoming, []));
    }

    public function testTickedIdentifiersMergeAndDatesKeepTheirPrecision(): void
    {
        $result = Fields::apply(self::current(), array_merge(Fields::emptyMetadata('Source title'), ['publishedDate' => '2025-06-23', 'identifiers' => ['remote' => 'new']]),
            ['publishedDate', 'identifiers']);
        $this->assertSame('2025-06-23', $result['publishedDate']);
        $this->assertSame(['local' => 'keep', 'remote' => 'new'], $result['identifiers']);
        $this->assertSame('My title', $result['title']);
    }

    public function testAnUntickedIsbnCannotArriveThroughIdentifiers(): void
    {
        $incoming = array_merge(Fields::emptyMetadata('Source'), ['isbn' => '9780765377104', 'identifiers' => ['bnf_isbn' => '9780765377104', 'bnf' => 'book']]);
        $result = Fields::apply(self::current(), $incoming, array_values(array_diff(Fields::defaultSelection(), ['isbn'])));
        $this->assertSame('9781466853454', $result['isbn']);
        $this->assertFalse(isset($result['identifiers']['bnf_isbn']));
        $this->assertSame('book', $result['identifiers']['bnf']);
    }

    public function testCatalogLanguagesBecomeCodes(): void
    {
        foreach (['Português' => 'pt', 'English' => 'en', '/languages/fre' => 'fr', 'dut' => 'nl', 'zh_Hant' => 'zh-Hant', 'pt-br' => 'pt-BR', 'eng' => 'en'] as $value => $code) {
            $this->assertSame($code, Languages::code($value), $value);
        }
        $this->assertSame(null, Languages::code('Unrecognized'));
    }

    public function testAScanListingSeveralIsbnsCannotMixPublishersOrDates(): void
    {
        $current = self::current();
        $edition = Fields::candidate('ol', 'Open Library', array_merge($current, ['authors' => []]), ['matchedIsbns' => ['9781466853454'], 'sourceLanguage' => 'pt']);
        $scan = array_merge($edition, ['id' => 'ia', 'sourceName' => 'Internet Archive', 'metadata' => array_merge($current, ['publisher' => 'Wrong edition', 'publishedDate' => '1965']),
            'matchedIsbns' => ['9780765377104', '9781466853454']]);
        $result = SearchRules::rank([$scan, $edition], $current, 12);
        $this->assertSame(2, count($result));
        $this->assertSame('ol', $result[0]['id']);
        $this->assertSame('2016-09-20', $result[0]['metadata']['publishedDate']);
    }

    public function testADirectCatalogEditionOutranksAScan(): void
    {
        $current = self::current();
        $edition = Fields::candidate('ol', 'Open Library', array_merge($current, ['authors' => []]),
            ['matchedIsbns' => ['9780765377104', '9781466853454'], 'editionResolved' => true]);
        $scan = array_merge($edition, ['id' => 'ia', 'sourceName' => 'Internet Archive', 'metadata' => $current, 'editionResolved' => false,
            'matchedIsbns' => ['9780441172719', '9780765377104', '9781466853454']]);
        $this->assertSame('ol', SearchRules::rank([$scan, $edition], $current, 12)[0]['id']);
    }

    public function testTheSameEditionFromTwoCatalogsCompletesItself(): void
    {
        $current = self::current();
        $candidate = static fn (string $id, string $isbn, array $metadata): array => Fields::candidate($id, $id, $metadata, ['matchedIsbns' => [$isbn], 'sourceLanguage' => 'pt']);
        $result = SearchRules::rank([
            $candidate('one', '9781466853454', array_merge($current, ['publisher' => null])),
            $candidate('two', '9781466853454', array_merge($current, ['publisher' => 'Source publisher', 'description' => 'Other description'])),
            $candidate('three', '9780765377104', array_merge($current, ['publisher' => 'Different edition'])),
        ], $current, 12);
        $this->assertSame(2, count($result));
        $this->assertSame('Source publisher', $result[0]['metadata']['publisher']);
        $this->assertSame(2, count(explode(' · ', $result[0]['sourceName'])));
        $this->assertSame('Different edition', $result[1]['metadata']['publisher']);
    }

    public function testBrowserResultsAreCutDownToWhatAResultHolds(): void
    {
        $candidate = Lookup::candidateFrom([
            'id' => 'openlibrary:/books/OL1M', 'sourceName' => 'Open Library',
            'metadata' => ['title' => ' Dune ', 'authors' => ['Frank Herbert', 7, ''], 'seriesIndex' => '2', 'identifiers' => ['x' => 'y'], 'extra' => 'no'],
            'editionKey' => '/books/OL1M', 'workKey' => 'https://evil.example/', 'authorKeys' => ['/authors/OL1A', '/../x'],
            'coverUrls' => ['https://covers.openlibrary.org/b/id/1-L.jpg?default=false', 'http://169.254.169.254/latest', 'https://archive.org/services/img/dune01'],
            'sourceUrl' => 'https://evil.example/', 'detailsResolved' => true, 'workEditionCount' => 'many',
        ]);
        $this->assertSame('Dune', $candidate['metadata']['title']);
        $this->assertSame(['Frank Herbert', '7'], $candidate['metadata']['authors']);
        $this->assertSame(2.0, $candidate['metadata']['seriesIndex']);
        $this->assertFalse(isset($candidate['metadata']['extra']));
        $this->assertSame([null, ['/authors/OL1A'], null, false, 0], [$candidate['workKey'], $candidate['authorKeys'], $candidate['sourceUrl'], $candidate['detailsResolved'], $candidate['workEditionCount']]);
        $this->assertSame(['https://covers.openlibrary.org/b/id/1-L.jpg?default=false', 'https://archive.org/services/img/dune01'], $candidate['coverUrls']);
        $this->assertSame(null, Lookup::candidateFrom(['id' => 'file:///etc/passwd', 'sourceName' => 'x', 'metadata' => []]));
    }

    // MetadataSeriesTest

    public function testSeriesNumbersFromCatalogFields(): void
    {
        foreach ([
            'Three-body trilogy -- Book III' => ['Three-body trilogy', 3.0],
            'The Expanse -- 5' => ['The Expanse', 5.0],
            'The Expanse ; 5' => ['The Expanse', 5.0],
            'The Three-Body Problem, book 3' => ['The Three-Body Problem', 3.0],
            'Dungeon Crawler Carl #1' => ['Dungeon Crawler Carl', 1.0],
            'Dungeon Crawler Carl T3' => ['Dungeon Crawler Carl', 3.0],
            'The Expanse, bk. 5' => ['The Expanse', 5.0],
            'Saga ; 0.5' => ['Saga', 0.5],
            'Book Two of Space Odyssey' => ['Space Odyssey', 2.0],
            'odyssey 2' => ['Odyssey', 2.0],
            'Fiction 2000' => ['Fiction 2000', null],
        ] as $text => [$name, $index]) {
            $this->assertSame(['name' => $name, 'index' => $index], Series::parse($text), $text);
        }
    }

    public function testSeriesFromFieldsSubtitlesAndAnnotations(): void
    {
        $this->assertSame(['name' => 'Uma Odisseia no Espaço', 'index' => 2.0], Series::from(['Uma Odisseia no Espaço'], ['2010', 'V.2']));
        $this->assertSame(['name' => 'Dungeon Crawler Carl', 'index' => 3.0], Series::from(['Dungeon Crawler Carl'], ["The Dungeon Anarchist's Cookbook", 'Dungeon Crawler Carl, Book 3']));
        $this->assertSame(['name' => 'The Three-Body Problem Series', 'index' => 3.0], Series::from([], ["Death's End (The Three-Body Problem Series Book 3)"]));
        $this->assertSame(['name' => 'Dungeon Crawler Carl', 'index' => null], Series::from([], [], ['genre:LitRPG', 'series:Dungeon Crawler Carl']));
    }

    public function testYearsAndEditionsAreNotSeriesNumbers(): void
    {
        foreach (['2001', '2010', '2061', '3001', '1984', '2001: A Space Odyssey', 'Apollo 13'] as $title) {
            $this->assertSame(null, Series::from([], [$title]), $title);
        }
        $this->assertSame(null, Series::parse('1st ed.'));
        $this->assertSame(null, Series::from(['Space Odyssey'], ['2001'])['index']);
        $this->assertSame(null, Series::parse('Space Odyssey, books 1-4')['index'] ?? null);
    }

    private function resolveFixture(string $name, string $workKey, ?string $seriesName = null): array
    {
        $candidate = Fields::candidate($name, 'Open Library', array_merge(Fields::emptyMetadata($name), [
            'authors' => ['Known author'], 'language' => 'en', 'publisher' => 'Selected edition', 'publishedDate' => '2024', 'seriesName' => $seriesName,
        ]), ['workKey' => $workKey, 'editionResolved' => true]);
        $urls = new \ArrayObject();
        $result = self::run(Enricher::metadata($candidate, new \stdClass()), static fn (string $url): string => match ($url) {
            "https://openlibrary.org$workKey.json" => self::fixture("$name-work"),
            "https://openlibrary.org$workKey/editions.json?limit=50" => self::fixture("$name-editions"),
            default => throw new \RuntimeException("Unexpected request $url"),
        }, $urls);
        $this->assertSame(2, count($urls));
        $this->assertSame('Selected edition', $result['metadata']['publisher']);
        $this->assertSame('2024', $result['metadata']['publishedDate']);
        return $result['metadata'];
    }

    public function testSeriesCompletedFromWorksAndTheirEditions(): void
    {
        foreach ([
            ['2001', '/works/OL17365W', null, 'Space Odyssey', 1.0],
            ['2010', '/works/OL17391W', null, 'Odyssey', 2.0],
            ['dungeon', '/works/OL24593432W', 'Dungeon Crawler Carl', 'Dungeon Crawler Carl', 1.0],
            ['cookbook', '/works/OL24848242W', 'Dungeon Crawler Carl', 'Dungeon Crawler Carl', 3.0],
            ['2061', '/works/OL17408W', null, 'Odyssey', 3.0],
            ['3001', '/works/OL17409W', null, 'Odyssey', 4.0],
            ['doomsday', '/works/OL24848193W', 'Dungeon Crawler Carl', 'Dungeon Crawler Carl', 2.0],
        ] as [$name, $work, $known, $series, $index]) {
            $m = $this->resolveFixture($name, $work, $known);
            $this->assertSame([$series, $index], [$m['seriesName'], $m['seriesIndex']], $name);
        }
    }

    public function testShortYearTitlesAcceptTheFullSubtitle(): void
    {
        $candidate = Fields::candidate('2001', 'test', array_merge(Fields::emptyMetadata('2001: A Space Odyssey'), ['authors' => ['Arthur C. Clarke']]));
        $ranked = SearchRules::rank([$candidate], array_merge(Fields::emptyMetadata('2001'), ['authors' => ['Arthur C. Clarke']]), 12);
        $this->assertSame(['2001'], self::ids($ranked));
    }

    public function testConflictsAndOtherWorksGiveNoSeriesNumber(): void
    {
        $data = json_decode('{"entries":[
          {"series":["Saga, Book 2"],"works":[{"key":"/works/OL1W"}]},
          {"series":["Saga, Book 3"],"works":[{"key":"/works/OL1W"}]},
          {"series":["Saga, Book 9"],"works":[{"key":"/works/OL2W"}]}]}', true);
        $this->assertSame(null, Series::fromWorkEditions('/works/OL1W', $data, 'Saga', 'en'));
        $this->assertSame(null, Series::fromWorkEditions('/works/OL3W', $data, null, 'en'));
        $current = Fields::candidate('a', 'test', array_merge(Fields::emptyMetadata('Title'), ['seriesName' => 'Story saga']));
        $other = array_merge($current, ['id' => 'b', 'metadata' => array_merge($current['metadata'], ['seriesName' => 'Publisher collection', 'seriesIndex' => 100.0])]);
        $this->assertSame(null, Fields::complement($current, $other)['metadata']['seriesIndex']);
    }

    public function testAFailedSeriesLookupKeepsTheResult(): void
    {
        $candidate = Fields::candidate('missing', 'Open Library', array_merge(Fields::emptyMetadata('Title'), ['seriesName' => 'Saga', 'authors' => ['Author']]),
            ['workKey' => '/works/OL1W', 'editionResolved' => true]);
        $this->assertSame($candidate, self::run(Enricher::metadata($candidate, new \stdClass()), static fn (): string => throw new HttpFailure(0)));
        // Time running out keeps what was found so far.
        $progress = new \stdClass();
        (new Fetcher(self::database()))->run(['task' => Enricher::metadata($candidate, $progress)], 0.0);
        $this->assertSame($candidate, $progress->candidate);
    }

    public function testAnExactEditionBorrowsOnlyTheSeriesOfAnEstablishedWork(): void
    {
        $draft = array_merge(Fields::emptyMetadata('Carl’s Doomsday Scenario'), ['authors' => ['Matt Dinniman'], 'isbn' => '9780241816219', 'language' => 'en']);
        $exact = Fields::candidate('new', 'Open Library', array_merge($draft, ['publisher' => 'Selected publisher', 'publishedDate' => '2025']), [
            'workKey' => '/works/OL999W', 'editionResolved' => true, 'matchedIsbns' => ['9780241816219'], 'workEditionCount' => 1, 'sourceLanguage' => 'en',
        ]);
        $established = array_merge($exact, ['id' => 'established', 'metadata' => array_merge($draft, ['seriesName' => 'Dungeon Crawler Carl']),
            'workKey' => '/works/OL24848193W', 'matchedIsbns' => [], 'workEditionCount' => 8]);
        $ranked = SearchRules::rank([$exact, $established], $draft, 12);
        $this->assertSame('new', $ranked[0]['id']);
        $this->assertSame(['/works/OL24848193W'], $ranked[0]['seriesWorkKeys']);
        $result = self::run(Enricher::metadata($ranked[0], new \stdClass()), static fn (string $url): string => match ($url) {
            'https://openlibrary.org/works/OL999W.json' => '{}',
            'https://openlibrary.org/works/OL999W/editions.json?limit=50' => '{"entries":[]}',
            'https://openlibrary.org/works/OL24848193W.json' => self::fixture('doomsday-work'),
            'https://openlibrary.org/works/OL24848193W/editions.json?limit=50' => self::fixture('doomsday-editions'),
            default => throw new \RuntimeException("Unexpected URL: $url"),
        });
        $this->assertSame(['Dungeon Crawler Carl', 2.0], [$result['metadata']['seriesName'], $result['metadata']['seriesIndex']]);
        $this->assertSame(['Selected publisher', '2025', '9780241816219'], [$result['metadata']['publisher'], $result['metadata']['publishedDate'], $result['metadata']['isbn']]);
        $this->assertSame('Open Library', $result['sourceName']);
        $this->assertSame('established', SearchRules::rank([$exact, $established], array_merge($draft, ['isbn' => null]), 12)[0]['id']);
    }

    public function testOtherAuthorsAndLanguagesGiveNoAlternativeWorks(): void
    {
        $draft = array_merge(Fields::emptyMetadata('2001'), ['authors' => ['Arthur C. Clarke']]);
        $original = Fields::candidate('one', 'test', $draft, ['workKey' => '/works/OL1W', 'sourceLanguage' => 'en']);
        $wrongAuthor = array_merge($original, ['id' => 'wrong', 'workKey' => '/works/OL2W', 'metadata' => array_merge($draft, ['authors' => ['Someone else']])]);
        $otherLanguage = array_merge($original, ['id' => 'translated', 'workKey' => '/works/OL3W', 'sourceLanguage' => 'fr']);
        foreach (SearchRules::rank([$original, $wrongAuthor, $otherLanguage], $draft, 12) as $candidate) {
            if ($candidate['id'] === 'one') {
                $this->assertSame([], $candidate['seriesWorkKeys']);
            }
        }
    }

    public function testAnAuthorBylineCannotHideThe2061Work(): void
    {
        $draft = array_merge(Fields::emptyMetadata('2061: Odyssey Three'), ['authors' => ['Arthur C. Clarke'], 'language' => 'en']);
        $result = self::run(OpenLibrary::search($draft, 12), static fn (): string => self::fixture('2061-search'));
        $this->assertSame('/works/OL17408W', $result['candidates'][0]['workKey']);
        $this->assertSame('2061', $result['candidates'][0]['metadata']['title']);
        $this->assertSame('By the Light of the Moon', Text::withoutAuthorByline('By the Light of the Moon', ['Dean Koontz']));
    }

    // Covers

    public function testOnlyRealCoversAreOffered(): void
    {
        $this->assertSame([300, 450], Enricher::coverSize(self::jpeg(300, 450, [10, 20, 30])));
        $this->assertSame(null, Enricher::coverSize(self::jpeg(100, 150, [10, 20, 30])));
        $this->assertSame(null, Enricher::coverSize(self::jpeg(600, 400, [10, 20, 30])));
        $this->assertSame(null, Enricher::coverSize('<svg/>'));
        $candidate = Fields::candidate('a', 'test', Fields::emptyMetadata('A'), ['coverUrls' => [
            'https://covers.openlibrary.org/b/isbn/9780441172719-L.jpg?default=false',
            'https://archive.org/services/img/dune01',
            'https://archive.org/services/img/third',
        ]]);
        $urls = new \ArrayObject();
        $cover = self::run(Enricher::cover($candidate), static fn (string $url): string => str_contains($url, 'covers.openlibrary.org')
            ? self::jpeg(120, 120, [0, 0, 0]) : self::jpeg(320, 480, [200, 100, 50]), $urls);
        $this->assertSame(['url' => 'https://archive.org/services/img/dune01', 'width' => 320, 'height' => 480], $cover);
        $this->assertSame(2, count($urls));
        $this->assertFalse(Enricher::coverAddress('https://example.com/b/id/1-L.jpg'));
    }

    public function testOnlyCatalogAddressesAreFetched(): void
    {
        foreach (['https://openlibrary.org/isbn/1.json', 'https://covers.openlibrary.org/b/id/1-L.jpg', 'https://ia800100.us.archive.org/x.jpg', 'https://catalogue.bnf.fr/api/SRU'] as $url) {
            $this->assertTrue(Fetcher::allowed($url), $url);
        }
        foreach (['http://openlibrary.org/', 'https://openlibrary.org.evil.example/', 'https://user@openlibrary.org/', 'https://openlibrary.org:8443/',
            'https://evilarchive.org/', 'file:///etc/passwd', 'https://127.0.0.1/'] as $url) {
            $this->assertFalse(Fetcher::allowed($url), $url);
        }
        $asked = [];
        $task = (static function (): \Generator {
            try {
                yield 'https://169.254.169.254/latest/meta-data';
            } catch (HttpFailure $error) {
                return $error->getMessage();
            }
            return 'fetched';
        })();
        $result = (new Fetcher(self::database(), static function (string $url) use (&$asked): string {
            $asked[] = $url;
            return '';
        }))->run(['task' => $task], 5)['task'];
        $this->assertSame(['Metadata address not allowed', []], [$result, $asked]);
    }

    // MetadataHttpClientTest, against a local server

    public function testTheNetworkClient(): void
    {
        if (!extension_loaded('curl') || !function_exists('proc_open')) {
            return;
        }
        $root = $this->temporaryDir();
        file_put_contents("$root/router.php", <<<'PHP'
            <?php
            $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $counter = __DIR__ . '/count-' . trim(str_replace('/', '-', $path), '-');
            $calls = (int) @file_get_contents($counter) + 1;
            file_put_contents($counter, (string) $calls);
            switch ($path) {
                case '/lookup':
                    http_response_code($calls === 1 ? 503 : 200);
                    echo $calls === 1 ? 'unavailable' : '{"docs":[]}';
                    break;
                case '/limited':
                    http_response_code(429);
                    header('Retry-After: 120');
                    break;
                case '/large':
                    echo str_repeat('x', 2 * 1024 * 1024 + 1);
                    break;
                case '/moved':
                    header('Location: /target', true, 302);
                    break;
                case '/target':
                    echo '{"moved":true}';
                    break;
                case '/away':
                    header('Location: http://example.com/target', true, 302);
                    break;
                default:
                    http_response_code(404);
            }
            PHP);
        $port = self::freePort();
        $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes, $root);
        try {
            for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
                usleep(50_000);
            }
            $base = "http://127.0.0.1:$port";
            $fetcher = new Fetcher(self::database(), null, true);
            $calls = static fn (string $name): int => (int) @file_get_contents("$root/count-$name");
            // A 503 is retried once; the answer is then kept, and errors never are.
            $this->assertSame('{"docs":[]}', $fetcher->get("$base/lookup", 8));
            $this->assertSame('{"docs":[]}', $fetcher->get("$base/lookup", 8));
            $this->assertSame(2, $calls('lookup'));
            // A long Retry-After is not waited for, and a too large answer is refused.
            $this->assertSame(429, $this->assertThrows(HttpFailure::class, static fn () => $fetcher->get("$base/limited", 8))->status);
            $this->assertSame(1, $calls('limited'));
            $this->assertThrows(HttpFailure::class, static fn () => $fetcher->get("$base/large", 8));
            // Redirects are followed only to addresses that may be fetched.
            $this->assertSame('{"moved":true}', $fetcher->get("$base/moved", 8));
            $this->assertSame(302, $this->assertThrows(HttpFailure::class, static fn () => $fetcher->get("$base/away", 8))->status);
            // A catalog that never answers cannot hold the others past the deadline.
            $silent = stream_socket_server('tcp://127.0.0.1:0');
            $silentAddress = (string) stream_socket_get_name($silent, false);
            $started = microtime(true);
            $results = $fetcher->run([
                'slow' => (static function () use ($silentAddress): \Generator { return yield "http://$silentAddress/slow"; })(),
                'fast' => (static function () use ($base): \Generator { return yield "$base/target"; })(),
            ], 1.0);
            $this->assertSame('{"moved":true}', $results['fast'] ?? null);
            // The slow one ends with its own timeout, or is left out at the deadline.
            $this->assertTrue(!isset($results['slow']) || $results['slow'] instanceof HttpFailure);
            fclose($silent);
            $this->assertTrue(microtime(true) - $started < 2.0, 'the deadline was not kept');
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }
}

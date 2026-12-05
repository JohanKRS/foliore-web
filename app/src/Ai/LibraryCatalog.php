<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\App;
use Foliore\Library\Books;
use Foliore\Library\Reading;

/**
 * The library as the AI sees it in the conversation about the whole library
 * (LibraryWork): one short line per book, numbered, with what the reader
 * filled in and how they read it. No text of the books goes with it, and no
 * About: the AI asks for a book's whole details (lookup) when it needs them.
 * A book keeps its number for the whole conversation; a new one is numbered
 * after the others, so what was said about a number stays true.
 */
final class LibraryCatalog
{
    /** Books listed at most: a larger library is listed up to here, the most recently imported last. */
    public const MAX_BOOKS = 3000;
    /** Books whose whole details are read in one go, and the longest About sent with each. */
    public const MAX_LOOKUP = 40;
    public const MAX_ABOUT = 2500;

    /** @var array<string, array> every book of the library by id, with its reading */
    private array $books;

    /**
     * @param array<string, int> $numbers the conversation's numbers so far, by book id
     */
    private function __construct(array $books, private array $numbers)
    {
        $this->books = $books;
        $next = $numbers === [] ? 1 : max($numbers) + 1;
        // The books new to the conversation, in the order they came to the library.
        $new = array_values(array_filter(array_keys($books), static fn (string $id): bool => !isset($numbers[$id])));
        usort($new, static fn (string $a, string $b): int => strcmp((string) $books[$a]['book']['importedAt'], (string) $books[$b]['book']['importedAt']) ?: strcmp($a, $b));
        foreach ($new as $id) {
            $this->numbers[$id] = $next++;
        }
    }

    /** @param array<string, int> $numbers */
    public static function load(App $app, array $numbers): self
    {
        $shelf = (new Books($app->pdo()))->shelf(true);
        if (count($shelf) > self::MAX_BOOKS) {
            $shelf = array_slice($shelf, 0, self::MAX_BOOKS);
        }
        $hashes = [];
        $books = [];
        foreach ($shelf as $item) {
            $id = (string) $item['book']['id'];
            $books[$id] = $item;
            $hashes[$id] = (string) $item['book']['originalHashSha256'];
        }
        $deviceId = (string) $app->settings()->get('device_id', 'web');
        $activity = (new Reading($app->pdo(), $deviceId, fn (): int => $app->nowMillis()))->activity($hashes);
        foreach ($books as $id => $item) {
            $books[$id]['reading'] = $activity[$id] ?? null;
        }
        return new self($books, $numbers);
    }

    /** For tests: the books given, as Books::get answers them, with their reading. */
    public static function of(array $books, array $numbers = []): self
    {
        $byId = [];
        foreach ($books as $item) {
            $byId[(string) $item['book']['id']] = $item + ['reading' => null];
        }
        return new self($byId, $numbers);
    }

    /** @return array<string, int> every book's number, the ones of books gone from the library too */
    public function numbers(): array
    {
        return $this->numbers;
    }

    /** The book with this number, if it is still in the library. */
    public function idOf(int $number): ?string
    {
        $id = array_search($number, $this->numbers, true);
        return is_string($id) && isset($this->books[$id]) ? $id : null;
    }

    /** A book of the library, as Books::get answers it. */
    public function book(string $id): ?array
    {
        return $this->books[$id] ?? null;
    }

    public function count(): int
    {
        return count($this->books);
    }

    /** Every book's line, by number. */
    public function text(): string
    {
        $lines = [];
        $order = $this->numbers;
        asort($order);
        foreach ($order as $id => $number) {
            if (isset($this->books[$id])) {
                $lines[] = $this->line($number, $this->books[$id]);
            }
        }
        return implode("\n", $lines);
    }

    /**
     * The whole details of some books, the About included, for the AI that
     * asked for them.
     *
     * @param list<string> $ids
     */
    public function details(array $ids): string
    {
        $parts = [];
        foreach (array_slice($ids, 0, self::MAX_LOOKUP) as $id) {
            $item = $this->books[$id] ?? null;
            if ($item === null) {
                continue;
            }
            $m = $item['metadata'];
            $about = trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) ($m['description'] ?? ''))), ENT_QUOTES | ENT_HTML5));
            if (mb_strlen($about) > self::MAX_ABOUT) {
                $about = mb_substr($about, 0, self::MAX_ABOUT) . '…';
            }
            $fields = [
                'title' => $m['title'], 'subtitle' => $m['subtitle'], 'authors' => $m['authors'], 'sortAuthor' => $m['sortAuthor'],
                'seriesName' => $m['seriesName'], 'seriesIndex' => $m['seriesIndex'], 'language' => $m['language'], 'publisher' => $m['publisher'],
                'publishedDate' => $m['publishedDate'], 'tags' => $m['tags'], 'isbn' => $m['isbn'], 'about' => $about === '' ? null : $about,
            ];
            $parts[] = '#' . $this->numbers[$id] . ' ' . json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        return implode("\n", $parts);
    }

    /** One book's line: what is filled in, and how the reader read and rated it. */
    private function line(int $number, array $item): string
    {
        $m = $item['metadata'];
        $title = '"' . self::flat((string) $m['title']) . '"' . (($m['subtitle'] ?? null) ? ': ' . self::flat((string) $m['subtitle']) : '');
        $parts = ['#' . $number . ' ' . $title . ($m['authors'] !== [] ? ' — ' . self::flat(implode(', ', $m['authors'])) : '')];
        if (($m['seriesName'] ?? null) !== null) {
            $index = $m['seriesIndex'];
            $parts[] = 'series "' . self::flat((string) $m['seriesName']) . '"' . ($index !== null ? ' ' . self::number((float) $index) : '');
        }
        if (($m['publishedDate'] ?? null) !== null) {
            $parts[] = 'year ' . $m['publishedDate'];
        }
        if (($m['publisher'] ?? null) !== null) {
            $parts[] = 'publisher ' . self::flat((string) $m['publisher']);
        }
        if (($m['language'] ?? null) !== null) {
            $parts[] = 'lang ' . $m['language'];
        }
        if ($m['tags'] !== []) {
            $parts[] = 'tags ' . self::flat(implode(', ', $m['tags']));
        }
        if (trim((string) ($m['isbn'] ?? '')) === '') {
            $parts[] = 'no isbn';
        }
        if (trim((string) ($m['description'] ?? '')) === '') {
            $parts[] = 'no about';
        }
        $rating = $item['book']['rating'] ?? null;
        if (is_int($rating)) {
            $parts[] = 'rating ' . $rating;
        }
        $reading = $item['reading'] ?? null;
        if (is_array($reading)) {
            if (($reading['abandonedAt'] ?? null) !== null) {
                $parts[] = 'abandoned' . (is_float($reading['fraction'] ?? null) && $reading['fraction'] > 0 ? ' at ' . (int) floor($reading['fraction'] * 100) . '%' : '')
                    . ($reading['lastReadAt'] > 0 ? ' (last ' . gmdate('Y-m-d', intdiv((int) $reading['lastReadAt'], 1000)) . ')' : '');
            } elseif (($reading['finishedAt'] ?? null) !== null) {
                $on = $reading['readOn'] ?? $reading['finishedAt'];
                $parts[] = 'read ' . gmdate('Y-m-d', intdiv((int) $on, 1000));
            } elseif (is_float($reading['fraction'] ?? null) && $reading['fraction'] > 0) {
                $parts[] = 'reading ' . (int) round($reading['fraction'] * 100) . '%' . ($reading['lastReadAt'] > 0 ? ' (last ' . gmdate('Y-m-d', intdiv((int) $reading['lastReadAt'], 1000)) . ')' : '');
            }
        }
        $added = substr((string) $item['book']['importedAt'], 0, 7);
        if (preg_match('/^\d{4}-\d{2}$/', $added) === 1) {
            $parts[] = 'added ' . $added;
        }
        return implode('; ', $parts);
    }

    private static function flat(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function number(float $value): string
    {
        return floor($value) === $value ? (string) (int) $value : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}

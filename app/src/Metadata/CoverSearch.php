<?php

declare(strict_types=1);

namespace Foliore\Metadata;

use Foliore\Ai\AiService;

/**
 * Published covers of one book from the open catalogs, with no AI: the
 * editions Open Library, Internet Archive and BnF find for it (the exact
 * one by ISBN first), then the other editions of its work in Open Library,
 * those in the book's language first. Each image is downloaded and kept only
 * when it looks like a cover (AiService::usableCover).
 */
final class CoverSearch
{
    public const MAX = 8;
    /** Addresses tried at most: some editions have no cover, and some covers are too small. */
    private const TRIED = 16;
    /** The best works whose other editions are looked at. */
    private const WORKS = 2;
    private const EDITIONS = 50;
    private const EDITIONS_SECONDS = 8.0;
    private const DOWNLOAD_SECONDS = 15.0;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * @return array{status: 'ready'|'empty'|'failed', covers: list<array{bytes: string, label: string, url: string}>}
     */
    public function find(array $draft): array
    {
        $lookup = (new Lookup($this->fetcher))->search($draft, 6);
        /** @var array<string, string> $addresses each cover's address and what it shows */
        $addresses = [];
        $works = [];
        foreach ($lookup['candidates'] as $candidate) {
            $label = self::label($candidate['sourceName'], $candidate['metadata']['publisher'] ?? null, $candidate['metadata']['publishedDate'] ?? null);
            foreach ($candidate['coverUrls'] as $url) {
                $addresses[$url] ??= $label;
            }
            if ($candidate['workKey'] !== null && count($works) < self::WORKS && !in_array($candidate['workKey'], $works, true)) {
                $works[] = $candidate['workKey'];
            }
        }
        $tasks = [];
        foreach ($works as $index => $work) {
            $tasks[$index] = self::editions($work);
        }
        $language = Languages::base($draft['language'] ?? null);
        $same = [];
        $other = [];
        foreach ($tasks === [] ? [] : $this->fetcher->run($tasks, self::EDITIONS_SECONDS) as $editions) {
            foreach (is_array($editions) ? $editions : [] as $edition) {
                if ($language !== null && $edition['language'] === $language) {
                    $same[] = $edition;
                } else {
                    $other[] = $edition;
                }
            }
        }
        foreach ([...$same, ...$other] as $edition) {
            $addresses[$edition['url']] ??= $edition['label'];
        }
        $covers = $this->download(array_slice($addresses, 0, self::TRIED, true));
        if ($covers !== []) {
            return ['status' => 'ready', 'covers' => $covers];
        }
        return ['status' => $lookup['status'] === 'failed' ? 'failed' : 'empty', 'covers' => []];
    }

    /**
     * The images, in the order asked, that look like covers; the same image
     * found twice is kept once.
     *
     * @param array<string, string> $addresses
     * @return list<array{bytes: string, label: string, url: string}>
     */
    private function download(array $addresses): array
    {
        $tasks = [];
        foreach (array_keys($addresses) as $index => $url) {
            $tasks[$index] = (static function () use ($url): \Generator {
                return yield ['url' => $url, 'image' => true];
            })();
        }
        $results = $tasks === [] ? [] : $this->fetcher->run($tasks, self::DOWNLOAD_SECONDS);
        $covers = [];
        $seen = [];
        foreach (array_keys($addresses) as $index => $url) {
            $bytes = $results[$index] ?? null;
            if (!is_string($bytes) || !AiService::usableCover($bytes)) {
                continue;
            }
            $digest = hash('sha256', $bytes);
            if (isset($seen[$digest])) {
                continue;
            }
            $seen[$digest] = true;
            $covers[] = ['bytes' => $bytes, 'label' => $addresses[$url], 'url' => $url];
            if (count($covers) === self::MAX) {
                break;
            }
        }
        return $covers;
    }

    /**
     * The editions of one Open Library work that have a cover.
     *
     * @return \Generator<int, string, string, list<array{url: string, label: string, language: ?string}>>
     */
    private static function editions(string $work): \Generator
    {
        $root = HttpFailure::json(yield 'https://openlibrary.org' . $work . '/editions.json?limit=' . self::EDITIONS);
        $editions = [];
        foreach (Text::objects($root, 'entries') as $entry) {
            $cover = null;
            foreach (Text::items($entry, 'covers') as $id) {
                if (is_int($id) && $id > 0) {
                    $cover = $id;
                    break;
                }
            }
            if ($cover === null) {
                continue;
            }
            $language = null;
            foreach (Text::objects($entry, 'languages') as $item) {
                $language ??= Languages::base(Text::text($item, 'key'));
            }
            $editions[] = [
                'url' => "https://covers.openlibrary.org/b/id/$cover-L.jpg?default=false",
                'label' => self::label(OpenLibrary::NAME, Text::strings($entry, 'publishers')[0] ?? null, Text::text($entry, 'publish_date')),
                'language' => $language,
            ];
        }
        return $editions;
    }

    /** What a cover shows under it: the edition's publisher and year, or the catalog when neither is known. */
    private static function label(string $source, ?string $publisher, ?string $date): string
    {
        $year = $date !== null && preg_match('/\b(1[5-9]\d\d|20\d\d)\b/', $date, $match) === 1 ? $match[1] : null;
        $edition = implode(', ', array_filter([$publisher === null ? null : trim($publisher), $year], static fn (?string $part): bool => $part !== null && $part !== ''));
        return $edition === '' ? $source : mb_substr($edition, 0, 200);
    }
}

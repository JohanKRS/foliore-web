<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/**
 * Online metadata for one book (OpenMetadataLookupService.kt): Open Library,
 * Internet Archive and BnF are searched at once, and a chosen result is then
 * completed with its edition, work, series and cover.
 */
final class Lookup
{
    public const SEARCH_SECONDS = 18.0;
    public const RESOLVE_SECONDS = 10.0;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * collectMetadataResults: a slow or failing catalog never discards the
     * others' results, and "nothing found" is only said when every catalog answered.
     *
     * @return array{status: 'ready'|'empty'|'failed', candidates: list<array>}
     */
    public function search(array $draft, int $limit = 12): array
    {
        return $this->collect([
            'openlibrary' => OpenLibrary::search($draft, 12),
            'archive' => InternetArchive::search($draft, 12),
            'bnf' => Bnf::search($draft, 12),
        ], $draft, $limit);
    }

    /**
     * @param array<string, \Generator> $providers
     * @return array{status: 'ready'|'empty'|'failed', candidates: list<array>}
     */
    public function collect(array $providers, array $draft, int $limit, float $seconds = self::SEARCH_SECONDS): array
    {
        $results = $this->fetcher->run($providers, $seconds);
        $found = [];
        $failed = count($results) < count($providers);
        foreach ($results as $result) {
            if (is_array($result) && ($result['ok'] ?? false) === true) {
                array_push($found, ...$result['candidates']);
            } else {
                $failed = true;
            }
        }
        $ranked = SearchRules::rank($found, $draft, $limit);
        if ($ranked !== []) {
            return ['status' => 'ready', 'candidates' => $ranked];
        }
        return ['status' => $failed ? 'failed' : 'empty', 'candidates' => []];
    }

    /** resolve: any chosen result, with what could be found in the time. */
    public function resolve(array $candidate): array
    {
        if ($candidate['detailsResolved']) {
            return $candidate;
        }
        $progress = new \stdClass();
        $results = $this->fetcher->run([
            'metadata' => Enricher::metadata($candidate, $progress),
            'cover' => Enricher::cover($candidate),
        ], self::RESOLVE_SECONDS);
        $detail = is_array($results['metadata'] ?? null) ? $results['metadata'] : ($progress->candidate ?? $candidate);
        $cover = $results['cover'] ?? null;
        return array_merge($detail, ['cover' => is_array($cover) ? $cover : null, 'detailsResolved' => true]);
    }

    /**
     * A result the browser sends back, cut down to what a result can hold, so
     * only catalog keys and cover addresses reach the network.
     */
    public static function candidateFrom(mixed $value): ?array
    {
        if (!is_array($value) || !is_array($value['metadata'] ?? null)) {
            return null;
        }
        $id = is_string($value['id'] ?? null) ? $value['id'] : '';
        $source = is_string($value['sourceName'] ?? null) ? $value['sourceName'] : '';
        if (preg_match('/^(?:openlibrary|archive|bnf):[A-Za-z0-9\/_.-]{1,220}$/', $id) !== 1 || $source === '' || strlen($source) > 120) {
            return null;
        }
        $strings = static function (mixed $list, int $max, ?callable $keep = null): array {
            $items = [];
            foreach (is_array($list) ? array_values($list) : [] as $item) {
                if (is_string($item) && $item !== '' && strlen($item) <= 512 && ($keep === null || $keep($item))) {
                    $items[] = $item;
                }
            }
            return array_slice(array_values(array_unique($items)), 0, $max);
        };
        $language = is_string($value['sourceLanguage'] ?? null) ? Languages::code($value['sourceLanguage']) : null;
        $sourceUrl = is_string($value['sourceUrl'] ?? null) && Fetcher::allowed($value['sourceUrl']) ? $value['sourceUrl'] : null;
        return Fields::candidate($id, $source, Fields::sanitize($value['metadata']), [
            'sourceUrl' => $sourceUrl,
            'matchedIsbns' => OpenLibrary::isbns($strings($value['matchedIsbns'] ?? [], 24)),
            'coverUrls' => $strings($value['coverUrls'] ?? [], 6, [Enricher::class, 'coverAddress']),
            'editionKey' => Text::editionKey(is_string($value['editionKey'] ?? null) ? $value['editionKey'] : null),
            'workKey' => Text::workKey(is_string($value['workKey'] ?? null) ? $value['workKey'] : null),
            'editionResolved' => ($value['editionResolved'] ?? false) === true,
            'sourceLanguage' => $language,
            'authorKeys' => $strings($value['authorKeys'] ?? [], 8, static fn (string $k): bool => Text::authorKey($k) !== null),
            'workEditionCount' => is_int($value['workEditionCount'] ?? null) ? max(0, min($value['workEditionCount'], 100000)) : 0,
            'seriesWorkKeys' => $strings($value['seriesWorkKeys'] ?? [], 2, static fn (string $k): bool => Text::workKey($k) !== null),
        ]);
    }

    /** A result as JSON for the browser: identifiers stay an object even when empty. */
    public static function export(array $candidate): array
    {
        $candidate['metadata']['identifiers'] = (object) $candidate['metadata']['identifiers'];
        return $candidate;
    }
}

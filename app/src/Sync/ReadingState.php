<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * Reading positions and bookmarks carried in the manifest's readingState
 * (ReadingState.kt, ReadingStateSync.kt): merged across commits and devices
 * like the app does, and dropped for deleted books. The reader keeps its own
 * records in Library\Reading.
 *
 * Records are normalized to what kotlinx would encode with encodeDefaults on.
 */
final class ReadingState
{
    /**
     * @param list<JsonObject> $positions
     * @param list<JsonObject> $bookmarks
     */
    public function __construct(public readonly array $positions = [], public readonly array $bookmarks = [])
    {
    }

    public static function read(JsonObject $manifest): self
    {
        $state = $manifest->object('readingState');
        if ($state === null) {
            return new self();
        }
        $positions = [];
        foreach ($state->list('positions') as $item) {
            $position = $item instanceof JsonObject ? self::position($item) : null;
            if ($position !== null) {
                $positions[] = $position;
            }
        }
        $bookmarks = [];
        foreach ($state->list('bookmarks') as $item) {
            $bookmark = $item instanceof JsonObject ? self::bookmark($item) : null;
            if ($bookmark !== null) {
                $bookmarks[] = $bookmark;
            }
        }
        return new self($positions, $bookmarks);
    }

    /**
     * Records as the app would decode them, from JSON objects; ones that do
     * not decode are left out.
     *
     * @param list<JsonObject> $positions
     * @param list<JsonObject> $bookmarks
     */
    public static function of(array $positions = [], array $bookmarks = []): self
    {
        return self::read(new JsonObject(['readingState' => new JsonObject(['positions' => $positions, 'bookmarks' => $bookmarks])]));
    }

    /** ReadingLocator.valid(), for a locator from of(). */
    public static function isValidLocator(?JsonObject $locator): bool
    {
        return self::validLocator($locator);
    }

    /** ReadingState.nextClock(): later than now and than every record here. */
    public function nextClock(int $nowMillis): int
    {
        $max = 0;
        foreach (array_merge($this->positions, $this->bookmarks) as $record) {
            $max = max($max, (int) $record->int('clock'));
        }
        return max($nowMillis, $max + 1);
    }

    /** @param list<JsonObject> $manifests @param array<string, true> $liveBookIds */
    public static function mergeAll(array $manifests, array $liveBookIds): self
    {
        $state = new self();
        foreach ($manifests as $manifest) {
            $state = $state->merge(self::read($manifest));
        }
        return $state->forBooks($liveBookIds);
    }

    /** ReadingStateSync.covers: the later commit already holds everything the earlier one did. @param array<string, true> $liveBookIds */
    public static function covers(JsonObject $previous, JsonObject $next, array $liveBookIds): bool
    {
        $before = self::read($previous)->forBooks($liveBookIds);
        $after = self::read($next)->forBooks($liveBookIds);
        return $after->merge($before)->equals((new self())->merge($after));
    }

    public function merge(self $other): self
    {
        $positions = [];
        foreach (array_merge($this->positions, $other->positions) as $position) {
            if (!self::validPosition($position)) {
                continue;
            }
            $key = (string) $position->get('bookId');
            if (!isset($positions[$key]) || self::comparePositions($position, $positions[$key]) > 0) {
                $positions[$key] = $position;
            }
        }
        $bookmarks = [];
        foreach (array_merge($this->bookmarks, $other->bookmarks) as $bookmark) {
            if (!self::validBookmark($bookmark)) {
                continue;
            }
            $key = (string) $bookmark->get('id');
            if (!isset($bookmarks[$key]) || self::compareBookmarks($bookmark, $bookmarks[$key]) > 0) {
                $bookmarks[$key] = $bookmark;
            }
        }
        $positions = array_values($positions);
        $bookmarks = array_values($bookmarks);
        usort($positions, static fn (JsonObject $a, JsonObject $b): int => Json::compareText((string) $a->get('bookId'), (string) $b->get('bookId')));
        usort($bookmarks, static fn (JsonObject $a, JsonObject $b): int => Json::compareText((string) $a->get('id'), (string) $b->get('id')));
        return new self($positions, $bookmarks);
    }

    /** @param array<string, true> $ids */
    public function forBooks(array $ids): self
    {
        $keep = static fn (JsonObject $record): bool => isset($ids[(string) $record->get('bookId')]);
        return new self(array_values(array_filter($this->positions, $keep)), array_values(array_filter($this->bookmarks, $keep)));
    }

    public function isEmpty(): bool
    {
        return $this->positions === [] && $this->bookmarks === [];
    }

    public function equals(self $other): bool
    {
        return Json::equals($this->positions, $other->positions) && Json::equals($this->bookmarks, $other->bookmarks);
    }

    /** ReadingStateSync.encode: encodeDefaults on. */
    public function encode(): JsonObject
    {
        return new JsonObject(['positions' => $this->positions, 'bookmarks' => $this->bookmarks]);
    }

    /** As part of the library index, which the app writes with encodeDefaults off. */
    public function encodeCompact(): JsonObject
    {
        $state = new JsonObject();
        $compactLocator = static function (JsonObject $record): JsonObject {
            $locator = $record->object('locator');
            if ($locator === null) {
                return $record;
            }
            $compact = new JsonObject(['href' => $locator->get('href')]);
            if ($locator->get('progression') instanceof JsonNumber && $locator->get('progression')->toFloat() !== 0.0) {
                $compact->set('progression', $locator->get('progression'));
            }
            if ((int) $locator->int('textOffset') !== 0) {
                $compact->set('textOffset', $locator->get('textOffset'));
            }
            if ($locator->get('quote') !== '') {
                $compact->set('quote', $locator->get('quote'));
            }
            return $record->with(['locator' => $compact]);
        };
        if ($this->positions !== []) {
            $state->set('positions', array_map($compactLocator, $this->positions));
        }
        if ($this->bookmarks !== []) {
            $state->set('bookmarks', array_map(static function (JsonObject $bookmark) use ($compactLocator): JsonObject {
                $bookmark = $compactLocator($bookmark);
                return $bookmark->get('deleted') === true ? $bookmark : $bookmark->without('deleted');
            }, $this->bookmarks));
        }
        return $state;
    }

    private static function position(JsonObject $item): ?JsonObject
    {
        $locator = $item->object('locator');
        $clock = $item->int('clock');
        if ($locator === null || $clock === null || !is_string($item->get('bookId')) || !is_string($item->get('contentHash'))
            || !is_string($item->get('deviceId'))) {
            return null;
        }
        $locator = self::locator($locator);
        if ($locator === null) {
            return null;
        }
        return new JsonObject([
            'bookId' => $item->get('bookId'),
            'contentHash' => $item->get('contentHash'),
            'locator' => $locator,
            'clock' => new JsonNumber((string) $clock),
            'deviceId' => $item->get('deviceId'),
        ]);
    }

    private static function bookmark(JsonObject $item): ?JsonObject
    {
        $locator = $item->object('locator');
        $clock = $item->int('clock');
        foreach (['id', 'bookId', 'contentHash', 'title', 'deviceId'] as $field) {
            if (!is_string($item->get($field))) {
                return null;
            }
        }
        if ($locator === null || $clock === null || ($item->has('deleted') && !is_bool($item->get('deleted')))) {
            return null;
        }
        $locator = self::locator($locator);
        if ($locator === null) {
            return null;
        }
        return new JsonObject([
            'id' => $item->get('id'),
            'bookId' => $item->get('bookId'),
            'contentHash' => $item->get('contentHash'),
            'locator' => $locator,
            'title' => $item->get('title'),
            'clock' => new JsonNumber((string) $clock),
            'deviceId' => $item->get('deviceId'),
            'deleted' => $item->get('deleted') === true,
        ]);
    }

    private static function locator(JsonObject $item): ?JsonObject
    {
        $href = $item->get('href');
        $progression = $item->has('progression') ? $item->get('progression') : new JsonNumber('0.0');
        $offset = $item->has('textOffset') ? $item->int('textOffset') : 0;
        $quote = $item->has('quote') ? $item->get('quote') : '';
        if (!is_string($href) || !$progression instanceof JsonNumber || $offset === null || !is_string($quote)) {
            return null;
        }
        return new JsonObject([
            'href' => $href,
            'progression' => JsonNumber::double($progression->toFloat()),
            'textOffset' => new JsonNumber((string) $offset),
            'quote' => $quote,
        ]);
    }

    private static function validPosition(JsonObject $position): bool
    {
        return self::validId((string) $position->get('bookId')) && self::validHash((string) $position->get('contentHash'))
            && self::validLocator($position->object('locator')) && (int) $position->int('clock') > 0
            && self::length((string) $position->get('deviceId')) <= 128;
    }

    private static function validBookmark(JsonObject $bookmark): bool
    {
        return self::validId((string) $bookmark->get('id')) && self::validId((string) $bookmark->get('bookId'))
            && self::validHash((string) $bookmark->get('contentHash')) && self::validLocator($bookmark->object('locator'))
            && self::length((string) $bookmark->get('title')) <= 240 && (int) $bookmark->int('clock') > 0
            && self::length((string) $bookmark->get('deviceId')) <= 128;
    }

    private static function validLocator(?JsonObject $locator): bool
    {
        if ($locator === null) {
            return false;
        }
        $href = (string) $locator->get('href');
        $progression = $locator->get('progression') instanceof JsonNumber ? $locator->get('progression')->toFloat() : -1.0;
        $offset = (int) $locator->int('textOffset');
        $length = self::length($href);
        return $length >= 1 && $length <= 2048 && !str_contains($href, '\\') && !str_starts_with($href, '/') && !str_contains($href, ':')
            && !in_array('..', explode('/', $href), true) && is_finite($progression) && $progression >= 0.0 && $progression <= 1.0
            && $offset >= 0 && $offset <= 32_000_000 && self::length((string) $locator->get('quote')) <= 200;
    }

    private static function comparePositions(JsonObject $a, JsonObject $b): int
    {
        return ((int) $a->int('clock') <=> (int) $b->int('clock'))
            ?: Json::compareText((string) $a->get('deviceId'), (string) $b->get('deviceId'))
            ?: Json::compareText(self::positionText($a), self::positionText($b));
    }

    private static function compareBookmarks(JsonObject $a, JsonObject $b): int
    {
        return ((int) $a->int('clock') <=> (int) $b->int('clock'))
            ?: Json::compareText((string) $a->get('deviceId'), (string) $b->get('deviceId'))
            ?: ((int) ($a->get('deleted') === true) <=> (int) ($b->get('deleted') === true))
            ?: Json::compareText(self::bookmarkText($a), self::bookmarkText($b));
    }

    /** The data class toString() the app uses as the last tie-breaker. */
    private static function positionText(JsonObject $p): string
    {
        return 'ReadingPosition(bookId=' . $p->get('bookId') . ', contentHash=' . $p->get('contentHash') . ', locator='
            . self::locatorText($p->object('locator')) . ', clock=' . $p->int('clock') . ', deviceId=' . $p->get('deviceId') . ')';
    }

    private static function bookmarkText(JsonObject $b): string
    {
        return 'ReadingBookmark(id=' . $b->get('id') . ', bookId=' . $b->get('bookId') . ', contentHash=' . $b->get('contentHash')
            . ', locator=' . self::locatorText($b->object('locator')) . ', title=' . $b->get('title') . ', clock=' . $b->int('clock')
            . ', deviceId=' . $b->get('deviceId') . ', deleted=' . ($b->get('deleted') === true ? 'true' : 'false') . ')';
    }

    private static function locatorText(?JsonObject $l): string
    {
        return 'ReadingLocator(href=' . $l?->get('href') . ', progression=' . ($l?->get('progression')?->literal ?? '0.0')
            . ', textOffset=' . $l?->int('textOffset') . ', quote=' . $l?->get('quote') . ')';
    }

    private static function validId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    private static function validHash(string $value): bool
    {
        return preg_match('/^[a-fA-F0-9]{64}$/D', $value) === 1;
    }

    /** Kotlin String.length: UTF-16 code units. */
    private static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}

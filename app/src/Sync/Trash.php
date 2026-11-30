<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * The Trash of sync format v5 (docs/trash.md), as the app's SyncTrash.kt:
 * a book's trashedAt is a state next to its content, decided on its own.
 */
final class Trash
{
    /** A book left in the Trash this long is deleted permanently. */
    public const RETENTION_SECONDS = 30 * 24 * 60 * 60;

    private const TIMESTAMP = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?(Z|[+-]\d{2}:\d{2})$/D';

    /** Epoch milliseconds of an ISO-8601 timestamp, or null when it is not one. */
    public static function millis(string $value): ?int
    {
        if (preg_match(self::TIMESTAMP, $value, $m) !== 1) {
            return null;
        }
        [$year, $month, $day, $hour, $minute] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5]];
        $second = (int) ($m[6] ?? 0);
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }
        $offset = 0;
        if ($m[8] !== 'Z') {
            [$offsetHours, $offsetMinutes] = [(int) substr($m[8], 1, 2), (int) substr($m[8], 4, 2)];
            if ($offsetMinutes > 59 || $offsetHours * 60 + $offsetMinutes > 18 * 60) {
                return null;
            }
            $offset = ($m[8][0] === '-' ? -1 : 1) * ($offsetHours * 3600 + $offsetMinutes * 60);
        }
        $fraction = (int) substr(str_pad($m[7] ?? '', 3, '0'), 0, 3);
        return (gmmktime($hour, $minute, $second, $month, $day, $year) - $offset) * 1000 + $fraction;
    }

    /** a < b, a = b or a > b: by instant in whole milliseconds, then as text. */
    public static function compare(string $a, string $b): int
    {
        return ((self::millis($a) ?? 0) <=> (self::millis($b) ?? 0)) ?: Json::compareText($a, $b);
    }

    /** The latest of some trashedAt values; null when none is set. @param list<mixed> $values */
    public static function latest(array $values): ?string
    {
        $latest = null;
        foreach ($values as $value) {
            if (is_string($value) && ($latest === null || self::compare($value, $latest) > 0)) {
                $latest = $value;
            }
        }
        return $latest;
    }

    /**
     * A book's Trash state after a sync, from its value at the last sync
     * ($hasBase false when there is none), here and in the index.
     */
    public static function resolve(bool $hasBase, ?string $base, ?string $local, ?string $remote): ?string
    {
        if ($local === $remote) {
            return $local;
        }
        if ($hasBase && $local === $base) {
            return $remote;
        }
        if ($hasBase && $remote === $base) {
            return $local;
        }
        return self::latest([$local, $remote]);
    }

    /** Whether a book trashed at $trashedAt is due for permanent deletion. Never for a timestamp that is not one. */
    public static function expired(?string $trashedAt, int $now): bool
    {
        $millis = $trashedAt === null ? null : self::millis($trashedAt);
        return $millis !== null && $now * 1000 - $millis >= self::RETENTION_SECONDS * 1000;
    }

    /** A book entry with this Trash state. */
    public static function withState(JsonObject $book, ?string $trashedAt): JsonObject
    {
        $book = $book->without('trashedAt');
        return $trashedAt === null ? $book : $book->with(['trashedAt' => $trashedAt]);
    }

    /** An entry's trashedAt; anything but text counts as none. */
    public static function of(?JsonObject $book): ?string
    {
        $value = $book?->get('trashedAt');
        return is_string($value) ? $value : null;
    }
}

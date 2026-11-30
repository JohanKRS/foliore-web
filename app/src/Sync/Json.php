<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * JSON exactly as the app's kotlinx.serialization tree sees it. The sync
 * journal compares, sorts and hashes book entries by their JSON text
 * (RemoteManifestJournal.kt), so both sides must read the same records the
 * same way: objects keep their key order, numbers keep their literal text
 * ("1.0" is not "1"), and toString() prints what JsonElement.toString()
 * prints.
 *
 * Values: JsonObject, list (array), JsonNumber, string, bool, null.
 */
final class Json
{
    private const NUMBER = "\0#n:";

    /** Parses JSON text. Throws \JsonException on invalid input. */
    public static function decode(string $text): mixed
    {
        // Keep every number's literal: wrap numbers outside strings in a
        // marked string before PHP's parser can turn them into floats.
        $marked = preg_replace_callback(
            '/"(?:[^"\\\\]++|\\\\.)*+"|(-?(?:0|[1-9]\d*+)(?:\.\d++)?(?:[eE][+-]?\d++)?)/',
            static fn (array $m): string => isset($m[1]) && $m[1] !== '' ? '"\u0000#n:' . $m[1] . '"' : $m[0],
            $text,
        );
        if ($marked === null) {
            throw new \JsonException('Invalid JSON');
        }
        return self::wrap(json_decode($marked, false, 512, JSON_THROW_ON_ERROR));
    }

    /** decode() that must yield an object. */
    public static function decodeObject(string $text): JsonObject
    {
        $value = self::decode($text);
        if (!$value instanceof JsonObject) {
            throw new \JsonException('Expected a JSON object');
        }
        return $value;
    }

    /** Converts plain PHP values (assoc arrays become objects) to JSON values. */
    public static function from(mixed $value): mixed
    {
        if ($value instanceof JsonObject || $value instanceof JsonNumber || $value === null || is_string($value) || is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return new JsonNumber((string) $value);
        }
        if (is_float($value)) {
            return JsonNumber::double($value);
        }
        if ($value instanceof \stdClass) {
            return self::from(get_object_vars($value) ?: new JsonObject());
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map([self::class, 'from'], $value);
            }
            $object = new JsonObject();
            foreach ($value as $key => $item) {
                $object->set((string) $key, self::from($item));
            }
            return $object;
        }
        throw new \InvalidArgumentException('Cannot convert ' . get_debug_type($value) . ' to JSON');
    }

    /** JsonElement.toString(): compact, keys in order, numbers as written. */
    public static function encode(mixed $value): string
    {
        if ($value instanceof JsonObject) {
            $parts = [];
            foreach ($value->fields as $key => $item) {
                $parts[] = self::quote((string) $key) . ':' . self::encode($item);
            }
            return '{' . implode(',', $parts) . '}';
        }
        if (is_array($value)) {
            return '[' . implode(',', array_map([self::class, 'encode'], $value)) . ']';
        }
        if ($value instanceof JsonNumber) {
            return $value->literal;
        }
        if (is_string($value)) {
            return self::quote($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        throw new \InvalidArgumentException('Not a JSON value: ' . get_debug_type($value));
    }

    /** kotlinx prettyPrint: four spaces, "key": value, empty containers as {} and []. */
    public static function pretty(mixed $value, string $indent = ''): string
    {
        $inner = $indent . '    ';
        if ($value instanceof JsonObject) {
            if ($value->fields === []) {
                return '{}';
            }
            $parts = [];
            foreach ($value->fields as $key => $item) {
                $parts[] = $inner . self::quote((string) $key) . ': ' . self::pretty($item, $inner);
            }
            return "{\n" . implode(",\n", $parts) . "\n" . $indent . '}';
        }
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            return "[\n" . implode(",\n", array_map(static fn ($item): string => $inner . self::pretty($item, $inner), $value)) . "\n" . $indent . ']';
        }
        return self::encode($value);
    }

    /** JsonElement.equals: objects ignore key order, numbers compare their literal. */
    public static function equals(mixed $a, mixed $b): bool
    {
        if ($a instanceof JsonObject) {
            if (!$b instanceof JsonObject || count($a->fields) !== count($b->fields)) {
                return false;
            }
            foreach ($a->fields as $key => $item) {
                if (!array_key_exists($key, $b->fields) || !self::equals($item, $b->fields[$key])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($a)) {
            if (!is_array($b) || count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $index => $item) {
                if (!self::equals($item, $b[$index])) {
                    return false;
                }
            }
            return true;
        }
        if ($a instanceof JsonNumber || is_bool($a)) {
            // kotlinx keeps numbers and booleans as unquoted literals.
            return ($b instanceof JsonNumber || is_bool($b)) && self::encode($a) === self::encode($b);
        }
        return $a === $b;
    }

    /** Kotlin's String.compareTo: UTF-16 code units, not bytes. */
    public static function compareText(string $a, string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $a . $b) === 1) {
            return strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8')) <=> 0;
        }
        return strcmp($a, $b) <=> 0;
    }

    /** list.distinct(): first occurrence of each equal value, in order. @param list<mixed> $values @return list<mixed> */
    public static function distinct(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            foreach ($result as $kept) {
                if (self::equals($kept, $value)) {
                    continue 2;
                }
            }
            $result[] = $value;
        }
        return $result;
    }

    private static function quote(string $text): string
    {
        return json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
    }

    private static function wrap(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $object = new JsonObject();
            foreach ($value as $key => $item) {
                $object->set((string) $key, self::wrap($item));
            }
            return $object;
        }
        if (is_array($value)) {
            return array_map([self::class, 'wrap'], $value);
        }
        if (is_string($value) && str_starts_with($value, self::NUMBER)) {
            return new JsonNumber(substr($value, strlen(self::NUMBER)));
        }
        return $value;
    }
}

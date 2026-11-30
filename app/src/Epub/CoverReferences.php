<?php

declare(strict_types=1);

namespace Foliore\Epub;

/** Points the book's documents at a replaced cover image (EpubCoverReferences.kt). */
final class CoverReferences
{
    /** The path of $target relative to the folder of the document $from. */
    public static function relative(string $from, string $target): string
    {
        $slash = strrpos($from, '/');
        $base = $slash === false ? [] : self::segments(substr($from, 0, $slash));
        $parts = self::segments($target);
        $common = 0;
        while ($common < count($base) && $common < count($parts) && $base[$common] === $parts[$common]) {
            $common++;
        }
        $relative = array_merge(array_fill(0, count($base) - $common, '..'), array_slice($parts, $common));
        return implode('/', $relative);
    }

    public static function rewrite(string $text, string $documentPath, string $oldCover, string $newCover): string
    {
        $replacement = static function (string $value) use ($documentPath, $oldCover, $newCover): ?string {
            $value = str_replace(' ', '%20', $value);
            if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $value) === 1 || str_starts_with($value, '//')) {
                return null;
            }
            $fragment = null;
            $hash = strpos($value, '#');
            if ($hash !== false) {
                $fragment = substr($value, $hash + 1);
                $value = substr($value, 0, $hash);
            }
            $query = strpos($value, '?');
            if ($query !== false) {
                $value = substr($value, 0, $query);
            }
            $path = rawurldecode($value);
            $slash = strrpos($documentPath, '/');
            $parent = $slash === false ? '' : substr($documentPath, 0, $slash);
            $resolved = str_starts_with($path, '/') ? self::normalize($path) : self::normalize(($parent === '' ? '' : $parent . '/') . $path);
            if ($resolved !== $oldCover) {
                return null;
            }
            return self::relative($documentPath, $newCover) . ($fragment !== null ? '#' . $fragment : '');
        };

        $updated = (string) preg_replace_callback(
            '/((?:[A-Za-z_][\w.-]*:)?(?:href|src)\s*=\s*)(["\'])(.*?)(\2)/i',
            static function (array $match) use ($replacement): string {
                $new = $replacement($match[3]);
                return $new === null ? $match[0] : $match[1] . $match[2] . $new . $match[2];
            },
            $text,
        );
        $updated = (string) preg_replace_callback(
            '/url\(\s*(["\']?)([^)"\']+)\1\s*\)/i',
            static function (array $match) use ($replacement): string {
                $new = $replacement(trim($match[2]));
                return $new === null ? $match[0] : 'url("' . $new . '")';
            },
            $updated,
        );
        if (str_ends_with(strtolower($documentPath), '.opf')) {
            $newHref = self::relative($documentPath, $newCover);
            $updated = (string) preg_replace_callback('/<item\b[^>]*>/i', static function (array $match) use ($newHref): string {
                if (preg_match('/\bhref\s*=\s*(["\'])(.*?)\1/i', $match[0], $href) !== 1 || $href[2] !== $newHref) {
                    return $match[0];
                }
                if (preg_match('/\bmedia-type\s*=\s*(["\']).*?\1/i', $match[0]) === 1) {
                    return (string) preg_replace('/\bmedia-type\s*=\s*(["\']).*?\1/i', 'media-type="image/jpeg"', $match[0]);
                }
                return (string) preg_replace('/<item/i', '<item media-type="image/jpeg"', $match[0], 1);
            }, $updated);
        }
        return $updated;
    }

    /** @return list<string> */
    private static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $part): bool => $part !== '' && $part !== '.'));
    }

    /** Collapses "." and "name/.." like java.nio's normalize(); leading ".." stay. */
    private static function normalize(string $path): string
    {
        $absolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..' && $parts !== [] && end($parts) !== '..') {
                array_pop($parts);
                continue;
            }
            if ($part === '..' && $absolute) {
                continue;
            }
            $parts[] = $part;
        }
        return ($absolute ? '/' : '') . implode('/', $parts);
    }
}

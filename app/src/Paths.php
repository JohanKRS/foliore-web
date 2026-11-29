<?php

declare(strict_types=1);

namespace Foliore;

final class Paths
{
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
    }

    /** Resolves "." and ".." without touching the filesystem (the path may not exist yet). */
    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        if (preg_match('~^([A-Za-z]:)?/~', $path, $match) === 1) {
            $prefix = $match[0];
            $path = substr($path, strlen($prefix));
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return $prefix . implode('/', $parts);
    }

    public static function isInside(string $child, string $parent): bool
    {
        $child = rtrim(self::normalize($child), '/') . '/';
        $parent = rtrim(self::normalize($parent), '/') . '/';
        return str_starts_with($child, $parent);
    }

    /** Writes a file through a temporary name and a rename, so readers never see half a file. */
    public static function writeAtomic(string $path, string $contents, int $mode = 0640): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot write $path");
        }
        @chmod($temporary, $mode);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot write $path");
        }
    }
}

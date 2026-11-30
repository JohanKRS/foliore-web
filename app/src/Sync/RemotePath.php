<?php

declare(strict_types=1);

namespace Foliore\Sync;

/** normalizedRemotePath(), parentRemotePath() and remoteName() from RemoteLibraryStore.kt. */
final class RemotePath
{
    public static function normalize(string $path): string
    {
        if ($path === '') {
            return '';
        }
        if (str_starts_with($path, '/') || str_contains($path, '\\') || preg_match('/[\x00-\x1f]/', $path) === 1) {
            throw new \InvalidArgumentException('Invalid remote path');
        }
        foreach (explode('/', $path) as $part) {
            if (trim($part) === '' || $part !== trim($part) || $part === '.' || $part === '..') {
                throw new \InvalidArgumentException('Invalid remote path');
            }
        }
        return $path;
    }

    public static function parent(string $path): string
    {
        $normalized = self::normalize($path);
        $slash = strrpos($normalized, '/');
        return $slash === false ? '' : substr($normalized, 0, $slash);
    }

    public static function name(string $path): string
    {
        $normalized = self::normalize($path);
        $slash = strrpos($normalized, '/');
        return $slash === false ? $normalized : substr($normalized, $slash + 1);
    }

    /** requireSafeBookId(): ids used in names and paths. */
    public static function isSafeId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1;
    }
}

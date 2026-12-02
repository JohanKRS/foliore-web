<?php

declare(strict_types=1);

namespace Foliore\Update;

/** Folders as a whole: their size, a copy, and removing them. Symbolic links are never followed. */
final class Tree
{
    public static function size(string $path): int
    {
        if (is_link($path)) {
            return 0;
        }
        if (is_file($path)) {
            return (int) filesize($path);
        }
        $total = 0;
        foreach (self::entries($path) as $entry) {
            $total += self::size($path . '/' . $entry);
        }
        return $total;
    }

    /** Copies a file or a folder; a copied file is written under a temporary name first. */
    public static function copy(string $from, string $to, ?int $fileMode = null, ?int $folderMode = null): void
    {
        if (is_link($from)) {
            return;
        }
        if (is_file($from)) {
            $temporary = $to . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (!@copy($from, $temporary) || !@rename($temporary, $to)) {
                @unlink($temporary);
                throw new UpdateError('update_cannot_write', "Cannot copy $from to $to");
            }
            @chmod($to, $fileMode ?? (fileperms($from) & 0777));
            return;
        }
        if (!is_dir($to) && !@mkdir($to, $folderMode ?? 0755, true) && !is_dir($to)) {
            throw new UpdateError('update_cannot_write', "Cannot create $to");
        }
        foreach (self::entries($from) as $entry) {
            self::copy($from . '/' . $entry, $to . '/' . $entry, $fileMode, $folderMode);
        }
    }

    /** Deletes a file or a folder with everything in it. Returns false when something stayed. */
    public static function remove(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }
        if (!is_dir($path)) {
            return true;
        }
        $ok = true;
        foreach (self::entries($path) as $entry) {
            $ok = self::remove($path . '/' . $entry) && $ok;
        }
        return @rmdir($path) && $ok;
    }

    /** @return list<string> */
    public static function entries(string $dir): array
    {
        $entries = @scandir($dir);
        return $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
    }
}

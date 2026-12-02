<?php

declare(strict_types=1);

namespace Foliore\Update;

/**
 * A downloaded foliore-web-<version>.zip: checked entry by entry before
 * anything is written, then unpacked into the updater's work folder.
 *
 * Every entry must be a plain file or folder under foliore-web/, with no
 * "..", absolute path or link; config.php and the library can never come
 * from a release, and in data/ only the three files that protect it.
 */
final class ReleaseArchive
{
    private const PREFIX = 'foliore-web/';
    private const MAX_ENTRIES = 5000;
    private const MAX_BYTES = 200 * 1024 * 1024;
    private const REQUIRED = ['index.php', 'app/bootstrap.php', 'app/src/Version.php', 'assets/js/main.js'];
    private const DATA_FILES = ['data/.htaccess', 'data/index.html', 'data/web.config'];

    public function __construct(private readonly string $path)
    {
    }

    /**
     * The release's files, relative to its folder, after checking them.
     *
     * @return list<string>
     */
    public function files(string $expectedVersion): array
    {
        $zip = $this->open();
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw self::damaged('too many entries');
            }
            $files = [];
            $total = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw self::damaged('an unreadable entry');
                }
                $name = (string) $stat['name'];
                if (!str_starts_with($name, self::PREFIX)) {
                    throw self::damaged("$name is outside foliore-web/");
                }
                $relative = substr($name, strlen(self::PREFIX));
                if ($relative === '' || str_ends_with($relative, '/')) {
                    continue; // a folder
                }
                if (!self::safe($relative)) {
                    throw self::damaged("$name is not a safe path");
                }
                if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === \ZipArchive::OPSYS_UNIX
                    && (($attributes >> 16) & 0170000) === 0120000) {
                    throw self::damaged("$name is a link");
                }
                $total += (int) $stat['size'];
                if ($total > self::MAX_BYTES) {
                    throw self::damaged('too large');
                }
                $files[] = $relative;
            }
            foreach (self::REQUIRED as $required) {
                if (!in_array($required, $files, true)) {
                    throw self::damaged("$required is missing");
                }
            }
            $version = self::versionOf((string) $zip->getFromName(self::PREFIX . 'app/src/Version.php'));
            if ($version !== $expectedVersion) {
                throw new UpdateError('release_wrong_version', "The ZIP holds version $version, not $expectedVersion.");
            }
            return $files;
        } finally {
            $zip->close();
        }
    }

    /** Unpacks the checked files into $target, as foliore-web/ would be. */
    public function extract(string $target, int $fileMode, int $folderMode, string $expectedVersion): void
    {
        $files = $this->files($expectedVersion);
        $zip = $this->open();
        try {
            foreach ($files as $relative) {
                $destination = $target . '/' . $relative;
                $folder = dirname($destination);
                if (!is_dir($folder) && !@mkdir($folder, $folderMode, true) && !is_dir($folder)) {
                    throw new UpdateError('update_cannot_write', "Cannot create $folder");
                }
                $input = $zip->getStream(self::PREFIX . $relative);
                $output = @fopen($destination, 'xb');
                if ($input === false || $output === false) {
                    throw new UpdateError('update_cannot_write', "Cannot unpack $relative");
                }
                try {
                    if (stream_copy_to_stream($input, $output) === false) {
                        throw new UpdateError('update_cannot_write', "Cannot unpack $relative");
                    }
                } finally {
                    fclose($input);
                    fclose($output);
                }
                @chmod($destination, $fileMode);
            }
            self::chmodFolders($target, $folderMode);
        } finally {
            $zip->close();
        }
    }

    /** The version in a Version.php's text. */
    public static function versionOf(string $source): ?string
    {
        return preg_match("/public const VERSION = '([^']+)';/", $source, $match) === 1 ? $match[1] : null;
    }

    public static function safe(string $relative): bool
    {
        if ($relative === '' || str_contains($relative, '\\') || str_contains($relative, "\0") || str_starts_with($relative, '/')
            || preg_match('~^[A-Za-z]:~', $relative) === 1) {
            return false;
        }
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        if (in_array($relative, ['config.php', '.install.lock'], true) || str_contains($relative, '.sqlite')) {
            return false;
        }
        return !str_starts_with($relative, 'data/') || in_array($relative, self::DATA_FILES, true);
    }

    private function open(): \ZipArchive
    {
        $zip = new \ZipArchive();
        if ($zip->open($this->path, \ZipArchive::RDONLY) !== true) {
            throw self::damaged('not a ZIP file');
        }
        return $zip;
    }

    private static function chmodFolders(string $dir, int $mode): void
    {
        foreach (Tree::entries($dir) as $entry) {
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                @chmod($path, $mode);
                self::chmodFolders($path, $mode);
            }
        }
    }

    private static function damaged(string $why): UpdateError
    {
        return new UpdateError('release_damaged', 'The release ZIP is damaged or unexpected: ' . $why . '.');
    }
}

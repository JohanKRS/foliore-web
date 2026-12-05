<?php

declare(strict_types=1);

namespace Foliore\Install;

use Foliore\Config;

use Foliore\Paths;

/**
 * The data folder holds the database and the encrypted book files. It is
 * blocked for web visitors in three ways: an .htaccess file for Apache, an
 * empty index file, and the installer's own check from the browser, which
 * catches servers that ignore .htaccess (Nginx, AllowOverride None).
 */
final class DataFolder
{
    public const PROBE_FILE = 'probe.txt';
    public const PROBE_TEXT = 'foliore-data-folder-is-public';

    /** Names the installer may find in a folder it is asked to use. Anything else means "someone else's folder". */
    private const KNOWN_ENTRIES = [
        '.htaccess', 'index.html', 'web.config', self::PROBE_FILE, 'foliore.sqlite', 'foliore.sqlite-wal',
        'foliore.sqlite-shm', 'foliore.sqlite-journal', 'blobs', 'books', 'originals', 'tmp', 'backups', 'cache', 'sync', 'users',
        'shares', \Foliore\Dictionary\Dictionaries::FOLDER, \Foliore\Background\Spawn::FAILED_FILE,
    ];

    public const HTACCESS = <<<'TXT'
        # Foliore Web data: never served to visitors.
        <IfModule mod_authz_core.c>
            Require all denied
        </IfModule>
        <IfModule !mod_authz_core.c>
            Order deny,allow
            Deny from all
        </IfModule>
        Options -Indexes

        TXT;

    public const WEB_CONFIG = <<<'TXT'
        <?xml version="1.0" encoding="UTF-8"?>
        <configuration>
          <system.webServer>
            <authorization>
              <deny users="*" />
            </authorization>
          </system.webServer>
        </configuration>

        TXT;

    /** Resolves what the person typed (blank = the default: "data" next to index.php, or in the config folder). */
    public static function resolve(string $root, string $requested): string
    {
        $requested = trim($requested);
        if ($requested === '') {
            $requested = Config::defaultDataDir($root);
        }
        $path = Paths::isAbsolute($requested) ? $requested : $root . '/' . $requested;
        return Paths::normalize($path);
    }

    /** @return string|null an error code when the folder cannot be used */
    public static function problem(string $root, string $dir): ?string
    {
        $root = Paths::normalize($root);
        $dir = Paths::normalize($dir);
        if ($dir === $root || Paths::isInside($root, $dir)) {
            return 'data_dir_contains_app';
        }
        foreach (['app', 'assets', 'tools', 'tests', '.git'] as $protected) {
            if (Paths::isInside($dir, $root . '/' . $protected)) {
                return 'data_dir_inside_app';
            }
        }
        if (file_exists($dir) && !is_dir($dir)) {
            return 'data_dir_not_folder';
        }
        if (is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && !in_array($entry, self::KNOWN_ENTRIES, true)) {
                    return 'data_dir_not_empty';
                }
            }
        }
        return null;
    }

    public static function prepare(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('data_dir_not_writable');
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException('data_dir_not_writable');
        }
        foreach (['blobs', 'tmp', 'backups'] as $child) {
            if (!is_dir("$dir/$child") && !@mkdir("$dir/$child", 0750) && !is_dir("$dir/$child")) {
                throw new \RuntimeException('data_dir_not_writable');
            }
        }
        self::writeIfChanged("$dir/.htaccess", self::HTACCESS);
        self::writeIfChanged("$dir/web.config", self::WEB_CONFIG);
        self::writeIfChanged("$dir/index.html", "<!doctype html><title>Foliore</title>\n");
        self::writeIfChanged("$dir/" . self::PROBE_FILE, self::PROBE_TEXT . "\n");
    }

    public static function isUnderWebRoot(string $root, string $dir): bool
    {
        return Paths::isInside($dir, $root);
    }

    /** The URL path a browser would use to reach the probe, relative to index.php. */
    public static function probeUrl(string $root, string $dir): ?string
    {
        if (!self::isUnderWebRoot($root, $dir)) {
            return null;
        }
        $relative = ltrim(substr(Paths::normalize($dir), strlen(rtrim(Paths::normalize($root), '/'))), '/');
        $segments = array_map('rawurlencode', explode('/', $relative));
        return implode('/', $segments) . '/' . self::PROBE_FILE;
    }

    private static function writeIfChanged(string $path, string $contents): void
    {
        if (is_file($path) && file_get_contents($path) === $contents) {
            return;
        }
        if (@file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new \RuntimeException('data_dir_not_writable');
        }
    }
}

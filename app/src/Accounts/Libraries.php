<?php

declare(strict_types=1);

namespace Foliore\Accounts;

use Foliore\Install\Installer;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;
use Foliore\Version;
use PDO;

/**
 * Where each account's library lives in the data folder, and how one is made,
 * opened, emptied or removed. A library is a database (foliore.sqlite) next to
 * its encrypted files (blobs/), short-lived files (tmp/) and the copies taken
 * before a schema update (backups/).
 */
final class Libraries
{
    public const FOLDER = 'users';
    /** Tables of the main database that belong to the installation, not to the first account's library. */
    private const INSTANCE_TABLES = ['settings', 'sessions', 'login_attempts', 'users', 'sqlite_sequence'];
    /** Settings of the main database that the sign-in page uses; they stay when that library starts over. */
    private const KEPT_SETTINGS = ['language', 'theme', 'installed_version'];

    public function __construct(private readonly string $root, private readonly string $dataDir)
    {
    }

    public static function isValidDir(string $libraryDir): bool
    {
        return $libraryDir === '' || preg_match('~^' . self::FOLDER . '/[a-f0-9]{32}$~', $libraryDir) === 1;
    }

    /** The absolute folder of a library. */
    public function path(string $libraryDir): string
    {
        if (!self::isValidDir($libraryDir)) {
            throw new \RuntimeException('An account names a library folder Foliore did not make.');
        }
        return $libraryDir === '' ? $this->dataDir : $this->dataDir . '/' . $libraryDir;
    }

    /** Opens a library's database, bringing its schema up to date. */
    public function open(string $libraryDir): PDO
    {
        $dir = $this->path($libraryDir);
        $path = $dir . '/foliore.sqlite';
        if (!is_file($path)) {
            throw new \RuntimeException('This account\'s library was not found in the data folder.');
        }
        $pdo = Database::open($path);
        (new Migrator($pdo, $this->root . '/app/migrations', $dir . '/backups'))->migrate();
        return $pdo;
    }

    /**
     * Makes an empty library in a new folder and returns its name (users/<id>).
     * The library key is made later, with the password its person chooses.
     */
    public function create(string $language, string $theme): string
    {
        $parent = $this->dataDir . '/' . self::FOLDER;
        if (!is_dir($parent) && !@mkdir($parent, 0750, true) && !is_dir($parent)) {
            throw new \RuntimeException('Cannot create the folder for accounts in the data folder.');
        }
        do {
            $libraryDir = self::FOLDER . '/' . bin2hex(random_bytes(16));
        } while (file_exists($this->dataDir . '/' . $libraryDir));
        $this->initialize($libraryDir, $language, $theme);
        return $libraryDir;
    }

    /**
     * Empties a library whose key is lost: its books cannot be opened any more.
     * Nothing is deleted on Google Drive; the emptied library is a new device
     * there, which brings the books back at its first sync.
     */
    public function startOver(string $libraryDir, PDO $main): void
    {
        if ($libraryDir === '') {
            $this->emptyMainLibrary($main);
            return;
        }
        $dir = $this->path($libraryDir);
        $settings = (new Settings($this->open($libraryDir)));
        $language = $settings->get('language', 'en') ?? 'en';
        $theme = $settings->get('theme', 'system') ?? 'system';
        self::removeTree($dir);
        $this->initialize($libraryDir, $language, $theme);
    }

    /** Deletes a library folder and everything in it. The main database's library is never removed this way. */
    public function remove(string $libraryDir): void
    {
        if ($libraryDir === '') {
            throw new \LogicException('The first account\'s library lives in the main database.');
        }
        self::removeTree($this->path($libraryDir));
    }

    /** Runs $work on every library's database, the main one included. */
    public function each(PDO $main, callable $work): void
    {
        foreach ($main->query('SELECT library_dir FROM users')->fetchAll(PDO::FETCH_COLUMN) as $libraryDir) {
            $libraryDir = (string) $libraryDir;
            if ($libraryDir === '') {
                $work($main);
            } elseif (self::isValidDir($libraryDir) && is_file($this->path($libraryDir) . '/foliore.sqlite')) {
                $work($this->open($libraryDir));
            }
        }
    }

    private function initialize(string $libraryDir, string $language, string $theme): void
    {
        $dir = $this->path($libraryDir);
        foreach (['', '/blobs', '/tmp', '/backups'] as $child) {
            if (!is_dir($dir . $child) && !@mkdir($dir . $child, 0750, true) && !is_dir($dir . $child)) {
                throw new \RuntimeException('Cannot create the account\'s library folder.');
            }
        }
        $pdo = Database::open($dir . '/foliore.sqlite');
        @chmod($dir . '/foliore.sqlite', 0640);
        (new Migrator($pdo, $this->root . '/app/migrations'))->migrate();
        $settings = new Settings($pdo);
        $settings->set('device_id', 'web-' . Installer::uuid());
        $settings->set('language', in_array($language, Installer::LANGUAGES, true) ? $language : 'en');
        $settings->set('theme', in_array($theme, Installer::THEMES, true) ? $theme : 'system');
        $settings->set('installed_version', Version::VERSION);
    }

    /**
     * Empties the first account's library in place: every table that is not the
     * installation's, the files, and the settings other than the sign-in page's.
     */
    private function emptyMainLibrary(PDO $pdo): void
    {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        Database::transaction($pdo, static function (PDO $pdo) use ($tables): void {
            $pdo->exec('PRAGMA defer_foreign_keys = ON');
            foreach ($tables as $table) {
                if (!in_array($table, self::INSTANCE_TABLES, true)) {
                    $pdo->exec('DELETE FROM "' . str_replace('"', '""', (string) $table) . '"');
                }
            }
            $keep = implode(', ', array_map(static fn (string $key): string => $pdo->quote($key), self::KEPT_SETTINGS));
            $pdo->exec("DELETE FROM settings WHERE key NOT IN ($keep)");
            (new Settings($pdo))->set('device_id', 'web-' . Installer::uuid());
        });
        foreach (['blobs', 'tmp'] as $child) {
            self::removeTree($this->dataDir . '/' . $child);
            @mkdir($this->dataDir . '/' . $child, 0750);
        }
    }

    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}

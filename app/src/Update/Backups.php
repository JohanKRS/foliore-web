<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Config;
use PDO;

/**
 * The copies taken before each update and before going back, in
 * data/updates/backups/<id>/:
 *
 *   backup.json   what the copy holds, written last (a folder without it is unfinished)
 *   code/         app/, assets/ and the release's other files, as they were
 *   config.php    the configuration
 *   db/<key>.sqlite  every library's database, copied by SQLite (VACUUM INTO)
 *   blobs/<key>/  the libraries' encrypted files, as hard links: no extra space,
 *                 and they stay even if the library deletes a file later
 *
 * <key> is "main" for the main database (accounts and the first library), or
 * the folder name of another account's library. The newest three are kept.
 */
final class Backups
{
    public const KEEP = 3;
    private const ID = '/^\d{8}-\d{6}-\d{1,4}\.\d{1,4}\.\d{1,4}(-[a-f0-9]{4})?$/';

    public function __construct(private readonly Installation $installation)
    {
    }

    /**
     * Takes a copy of the code, the configuration and every library.
     *
     * @param list<array{key: string, dir: string, libraryDir: string}> $libraries
     * @param list<string> $files the files to keep besides app/ and assets/ (relative to the folder)
     * @return array<string, mixed> the new backup
     */
    public function create(string $reason, string $version, string $target, array $libraries, array $files, int $now): array
    {
        $parent = $this->installation->backupsDir();
        if (!is_dir($parent) && !@mkdir($parent, 0750, true) && !is_dir($parent)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $parent);
        }
        $this->assertSpace($libraries);
        $id = gmdate('Ymd-His', $now) . '-' . $version;
        if (file_exists($parent . '/' . $id)) {
            $id .= '-' . bin2hex(random_bytes(2));
        }
        $dir = $parent . '/' . $id;
        try {
            @mkdir($dir . '/code', 0750, true);
            @mkdir($dir . '/db', 0750, true);
            $root = $this->installation->root;
            $kept = [];
            foreach (Installation::FOLDERS as $folder) {
                if (is_dir($root . '/' . $folder)) {
                    Tree::copy($root . '/' . $folder, $dir . '/code/' . $folder);
                    $kept[] = $folder;
                }
            }
            $copied = [];
            foreach (array_unique([...Installation::FILES, ...$files]) as $file) {
                if (ReleaseArchive::safe($file) && is_file($root . '/' . $file)) {
                    @mkdir(dirname($dir . '/code/' . $file), 0750, true);
                    Tree::copy($root . '/' . $file, $dir . '/code/' . $file);
                    $copied[] = $file;
                }
            }
            $config = Config::path($root);
            if (is_file($config)) {
                Tree::copy($config, $dir . '/config.php', 0640);
            }
            $databases = [];
            $blobs = true;
            $size = Tree::size($dir);
            foreach ($libraries as $library) {
                $database = $library['dir'] . '/foliore.sqlite';
                if (!is_file($database)) {
                    continue;
                }
                $copy = $dir . '/db/' . $library['key'] . '.sqlite';
                $pdo = self::connect($database);
                $schema = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
                $pdo->exec('VACUUM INTO ' . $pdo->quote($copy));
                $pdo = null;
                $size += (int) filesize($copy);
                $linked = self::linkBlobs($library['dir'] . '/blobs', $dir . '/blobs/' . $library['key']);
                $blobs = $blobs && $linked;
                $databases[] = ['key' => $library['key'], 'libraryDir' => $library['libraryDir'], 'schema' => $schema];
            }
            $backup = [
                'id' => $id,
                'version' => $version,
                'reason' => $reason,
                'target' => $target,
                'createdAt' => $now,
                'size' => $size,
                'folders' => $kept,
                'files' => $copied,
                'databases' => $databases,
                'blobs' => $blobs,
            ];
            \Foliore\Paths::writeAtomic($dir . '/backup.json', json_encode($backup, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), 0640);
            return $backup;
        } catch (\Throwable $error) {
            Tree::remove($dir);
            if ($error instanceof UpdateError) {
                throw $error;
            }
            throw new UpdateError('backup_failed', 'The backup could not be made: ' . $error->getMessage());
        }
    }

    /** @return list<array<string, mixed>> newest first */
    public function list(): array
    {
        $list = [];
        foreach (Tree::entries($this->installation->backupsDir()) as $id) {
            $backup = $this->find($id);
            if ($backup !== null) {
                $list[] = $backup;
            }
        }
        usort($list, static fn (array $a, array $b): int => $b['createdAt'] <=> $a['createdAt'] ?: strcmp($b['id'], $a['id']));
        return $list;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1) {
            return null;
        }
        $json = @file_get_contents($this->dir($id) . '/backup.json');
        $backup = $json === false ? null : json_decode($json, true);
        return is_array($backup) && ($backup['id'] ?? null) === $id ? $backup : null;
    }

    public function dir(string $id): string
    {
        return $this->installation->backupsDir() . '/' . $id;
    }

    public function delete(string $id): void
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new UpdateError('backup_not_found', 'No such backup.', [], 404);
        }
        Tree::remove($this->dir($id));
    }

    /**
     * Keeps the newest copies (and the ones named), deleting the others and
     * any unfinished copy.
     *
     * @param list<string> $alsoKeep
     */
    public function prune(array $alsoKeep = []): void
    {
        $kept = array_slice(array_column($this->list(), 'id'), 0, self::KEEP);
        foreach (Tree::entries($this->installation->backupsDir()) as $id) {
            if (!in_array($id, $kept, true) && !in_array($id, $alsoKeep, true)) {
                Tree::remove($this->dir($id));
            }
        }
    }

    /**
     * True when a library's database is not in the format it had in the
     * backup (an update changed it since), or when a library is new.
     *
     * @param array<string, mixed> $backup
     * @param list<array{key: string, dir: string, libraryDir: string}> $libraries
     */
    public function schemaChanged(array $backup, array $libraries): bool
    {
        $schemas = array_column($backup['databases'], 'schema', 'key');
        foreach ($libraries as $library) {
            $database = $library['dir'] . '/foliore.sqlite';
            if (!is_file($database)) {
                continue;
            }
            $current = (int) self::connect($database)->query('PRAGMA user_version')->fetchColumn();
            if (!array_key_exists($library['key'], $schemas) || (int) $schemas[$library['key']] !== $current) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the libraries did after the backup, all accounts together: books
     * imported, books edited, books whose reading moved on, and accounts
     * made. Going back to the backup's databases would undo it (the copy
     * taken first keeps it).
     *
     * @param array<string, mixed> $backup
     * @param list<array{key: string, dir: string, libraryDir: string}> $libraries
     * @return array{books: int, edits: int, positions: int, accounts: int}
     */
    public static function since(array $backup, array $libraries): array
    {
        $at = gmdate('Y-m-d\TH:i:s\Z', (int) $backup['createdAt']);
        $counts = ['books' => 0, 'edits' => 0, 'positions' => 0, 'accounts' => 0];
        foreach ($libraries as $library) {
            $database = $library['dir'] . '/foliore.sqlite';
            if (!is_file($database)) {
                continue;
            }
            $pdo = self::connect($database);
            $count = static function (string $sql, array $values) use ($pdo): int {
                try {
                    $statement = $pdo->prepare($sql);
                    $statement->execute($values);
                    return (int) $statement->fetchColumn();
                } catch (\PDOException) {
                    return 0; // a table this version does not have
                }
            };
            $counts['books'] += $count('SELECT count(*) FROM book WHERE imported_at > ?', [$at]);
            $counts['edits'] += $count('SELECT count(*) FROM book WHERE imported_at <= ? AND updated_at > ?', [$at, $at]);
            $counts['positions'] += $count('SELECT count(*) FROM reading_progress WHERE read_at > ?', [(int) $backup['createdAt'] * 1000]);
            if ($library['key'] === 'main') {
                $counts['accounts'] += $count('SELECT count(*) FROM users WHERE created_at > ?', [(int) $backup['createdAt']]);
            }
        }
        return $counts;
    }

    /**
     * Puts the backup's databases back, and the encrypted files they name that
     * are gone since. The databases replaced go to $trash. If one cannot come
     * back, the ones already back are put out again and the replaced ones
     * return: all or nothing.
     *
     * @param array<string, mixed> $backup
     * @param list<array{key: string, dir: string, libraryDir: string}> $libraries the libraries now, by key
     */
    public function restoreDatabases(array $backup, array $libraries, string $trash): void
    {
        $byKey = array_column($libraries, null, 'key');
        $dir = $this->dir($backup['id']);
        if (!is_dir($trash) && !@mkdir($trash, 0750, true)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $trash);
        }
        $moved = [];   // [live, trash] of each file moved out
        $placed = [];  // live databases now holding the backup's copy
        $incoming = null;
        try {
            foreach ($backup['databases'] as $database) {
                $key = $database['key'];
                $libraryDir = $byKey[$key]['dir'] ?? $this->installation->dataDir . ($database['libraryDir'] === '' ? '' : '/' . $database['libraryDir']);
                if (!is_dir($libraryDir) && !@mkdir($libraryDir, 0750, true)) {
                    throw new UpdateError('update_cannot_write', 'Cannot create ' . $libraryDir);
                }
                $live = $libraryDir . '/foliore.sqlite';
                $incoming = $live . '.' . bin2hex(random_bytes(4)) . '.restore';
                if (!@copy($dir . '/db/' . $key . '.sqlite', $incoming)) {
                    throw new UpdateError('update_cannot_write', 'Cannot copy the database back to ' . $live);
                }
                @chmod($incoming, is_file($live) ? (fileperms($live) & 0777) : 0640);
                $stamp = bin2hex(random_bytes(4));
                foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                    if (file_exists($live . $suffix)) {
                        $out = $trash . '/' . $key . '-' . $stamp . '.sqlite' . $suffix;
                        if (!@rename($live . $suffix, $out)) {
                            throw new UpdateError('update_cannot_write', 'Cannot move ' . $live . $suffix);
                        }
                        $moved[] = [$live . $suffix, $out];
                    }
                }
                if (!@rename($incoming, $live)) {
                    throw new UpdateError('update_cannot_write', 'Cannot put the database back in ' . $live);
                }
                $incoming = null;
                $placed[] = $live;
                $blobs = $dir . '/blobs/' . $key;
                foreach (Tree::entries($blobs) as $blob) {
                    // Files the backup's database names and the library deleted since. Adding them back harms nothing.
                    $target = $libraryDir . '/blobs/' . $blob;
                    if (!file_exists($target)) {
                        @mkdir($libraryDir . '/blobs', 0750, true);
                        if (!function_exists('link') || !@link($blobs . '/' . $blob, $target)) {
                            @copy($blobs . '/' . $blob, $target);
                        }
                    }
                }
            }
        } catch (\Throwable $error) {
            if ($incoming !== null) {
                @unlink($incoming);
            }
            foreach ($placed as $live) {
                @unlink($live);
            }
            foreach (array_reverse($moved) as [$live, $out]) {
                @rename($out, $live);
            }
            throw $error instanceof UpdateError ? $error : new UpdateError('update_cannot_write', $error->getMessage());
        }
    }

    public static function connect(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
        $pdo->exec('PRAGMA busy_timeout = 15000');
        return $pdo;
    }

    /**
     * Links every encrypted file into the backup. False when this disk can't
     * link, or the host turned PHP's link() off (nothing is copied then: an
     * update never changes the books).
     */
    private static function linkBlobs(string $from, string $to): bool
    {
        $entries = Tree::entries($from);
        if ($entries === []) {
            return true;
        }
        if (!function_exists('link')) {
            return false;
        }
        @mkdir($to, 0750, true);
        foreach ($entries as $entry) {
            if (is_file($from . '/' . $entry) && !@link($from . '/' . $entry, $to . '/' . $entry)) {
                Tree::remove($to);
                return false;
            }
        }
        return true;
    }

    /** @param list<array{key: string, dir: string, libraryDir: string}> $libraries */
    private function assertSpace(array $libraries): void
    {
        $free = $this->installation->freeSpace();
        if ($free === null) {
            return;
        }
        $needed = $this->estimate($libraries);
        if ($free < $needed + 20 * 1024 * 1024) {
            throw new UpdateError('update_no_space', 'Not enough free space for the backup.', ['needed' => $needed, 'free' => $free]);
        }
    }

    /** @param list<array{key: string, dir: string, libraryDir: string}> $libraries */
    public function estimate(array $libraries): int
    {
        $total = $this->installation->codeSize();
        foreach ($libraries as $library) {
            $total += is_file($library['dir'] . '/foliore.sqlite') ? (int) filesize($library['dir'] . '/foliore.sqlite') : 0;
        }
        return $total;
    }
}

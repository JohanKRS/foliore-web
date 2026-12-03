<?php

declare(strict_types=1);

namespace Foliore\Storage;

use PDO;

final class Database
{
    /** @var \WeakMap<PDO, int>|null */
    private static ?\WeakMap $depth = null;

    public static function open(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 15,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 15000');
        // WAL lets the reader keep working while another request writes. Some network
        // filesystems refuse it; SQLite then stays in its default journal mode. The
        // mode stays with the file, so only the first request ever has to set it.
        try {
            if (strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()) !== 'wal') {
                $pdo->query('PRAGMA journal_mode = WAL')->fetchAll();
            }
        } catch (\PDOException) {
        }
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA temp_store = MEMORY');
        $pdo->exec('PRAGMA cache_size = -16000');
        return $pdo;
    }

    /** Runs $work inside a write transaction that takes the lock up front (re-entrant via SAVEPOINT). */
    public static function transaction(PDO $pdo, callable $work): mixed
    {
        self::$depth ??= new \WeakMap();
        $level = self::$depth[$pdo] ?? 0;
        if ($level === 0) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $savepoint = 'foliore_sp_' . $level;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        self::$depth[$pdo] = $level + 1;
        try {
            $result = $work($pdo);
            if ($level === 0) {
                $pdo->exec('COMMIT');
            } else {
                $pdo->exec('RELEASE SAVEPOINT foliore_sp_' . $level);
            }
            return $result;
        } catch (\Throwable $error) {
            try {
                if ($level === 0) {
                    $pdo->exec('ROLLBACK');
                } else {
                    $pdo->exec('ROLLBACK TO SAVEPOINT foliore_sp_' . $level);
                    $pdo->exec('RELEASE SAVEPOINT foliore_sp_' . $level);
                }
            } catch (\Throwable) {
            }
            throw $error;
        } finally {
            if ($level === 0) {
                unset(self::$depth[$pdo]);
            } else {
                self::$depth[$pdo] = $level;
            }
        }
    }
}

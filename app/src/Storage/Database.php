<?php

declare(strict_types=1);

namespace Foliore\Storage;

use PDO;

final class Database
{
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
        return $pdo;
    }

    /** Runs $work inside a write transaction that takes the lock up front. */
    public static function transaction(PDO $pdo, callable $work): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $result = $work($pdo);
            $pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }
}

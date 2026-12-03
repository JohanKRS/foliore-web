<?php

declare(strict_types=1);

namespace Foliore\Storage;

use PDO;

/**
 * Applies app/migrations/NNN_name.sql in order. The schema version lives in
 * SQLite's user_version, so an update only has to replace the files: the next
 * request brings the database up to date, after a backup copy.
 */
final class Migrator
{
    public const LATEST_VERSION = 19;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationsDir,
        private readonly ?string $backupDir = null,
    ) {
    }

    public function currentVersion(): int
    {
        return (int) $this->pdo->query('PRAGMA user_version')->fetchColumn();
    }

    /** @return array<int, string> version => file */
    public function available(): array
    {
        $files = [];
        foreach (glob($this->migrationsDir . '/*.sql') ?: [] as $file) {
            if (preg_match('/^(\d{3})_[a-z0-9_]+\.sql$/', basename($file), $match) === 1) {
                $files[(int) $match[1]] = $file;
            }
        }
        ksort($files);
        return $files;
    }

    public function latestVersion(): int
    {
        $versions = array_keys($this->available());
        return $versions === [] ? 0 : max($versions);
    }

    /** @return int number of migrations applied */
    public function migrate(): int
    {
        $current = $this->currentVersion();
        if ($current === self::LATEST_VERSION && $this->isDefaultDir()) {
            return 0;
        }
        $pending = array_filter($this->available(), static fn (int $version): bool => $version > $current, ARRAY_FILTER_USE_KEY);
        if ($pending === []) {
            return 0;
        }
        if ($current > 0) {
            $this->backup($current);
        }
        $applied = 0;
        foreach ($pending as $version => $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException("Cannot read migration $file");
            }
            Database::transaction($this->pdo, function (PDO $pdo) use ($version, $sql, &$applied): void {
                // Another request may have migrated while this one waited for the lock.
                if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= $version) {
                    return;
                }
                $pdo->exec($sql);
                $pdo->exec('PRAGMA user_version = ' . $version);
                $applied++;
            });
        }
        return $applied;
    }

    private function isDefaultDir(): bool
    {
        $default = dirname(__DIR__, 2) . '/migrations';
        if ($this->migrationsDir === $default) {
            return true;
        }
        $realDir = realpath($this->migrationsDir);
        $realDefault = realpath($default);
        return $realDir !== false && $realDir === $realDefault;
    }

    private function backup(int $fromVersion): void
    {
        if ($this->backupDir === null) {
            return;
        }
        if (!is_dir($this->backupDir) && !@mkdir($this->backupDir, 0750, true) && !is_dir($this->backupDir)) {
            throw new \RuntimeException('Cannot create the backup folder before updating the database.');
        }
        $target = sprintf('%s/foliore-v%03d-%s.sqlite', $this->backupDir, $fromVersion, gmdate('Ymd-His'));
        if (is_file($target)) {
            return;
        }
        // Write to a unique temp name then atomically rename so concurrent first requests do not collide in VACUUM INTO.
        $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        try {
            $this->pdo->exec('VACUUM INTO ' . $this->pdo->quote($temp));
            if (is_file($target) || !@rename($temp, $target)) {
                @unlink($temp);
            }
        } catch (\Throwable $error) {
            @unlink($temp);
            throw $error;
        }
    }
}

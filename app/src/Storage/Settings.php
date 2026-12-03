<?php

declare(strict_types=1);

namespace Foliore\Storage;

use PDO;

final class Settings
{
    /** @var array<string, ?string> */
    private array $cache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key] ?? $default;
        }
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        $this->cache[$key] = $value === false ? null : (string) $value;
        return $this->cache[$key] ?? $default;
    }

    public function set(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
            ->execute([$key, $value]);
        $this->cache[$key] = $value;
    }

    public function delete(string $key): void
    {
        $this->pdo->prepare('DELETE FROM settings WHERE key = ?')->execute([$key]);
        $this->cache[$key] = null;
    }
}

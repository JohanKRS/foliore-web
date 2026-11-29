<?php

declare(strict_types=1);

namespace Foliore\Install;

/** What the server needs, checked before installing and shown in the installer. */
final class Requirements
{
    public const MIN_PHP = '8.1.0';
    public const MIN_SQLITE = '3.27.0';

    /** Needed now: without them Foliore Web cannot store or read books. */
    private const REQUIRED_EXTENSIONS = ['pdo_sqlite', 'sodium', 'zip', 'dom', 'mbstring', 'json'];
    /** Needed for a feature: Drive sync and online lookups (curl, openssl), cover thumbnails (gd). */
    private const RECOMMENDED_EXTENSIONS = ['curl', 'openssl', 'gd', 'fileinfo', 'intl'];

    /** @return list<array{id: string, ok: bool, required: bool, value: string}> */
    public static function check(string $root): array
    {
        $items = [];
        $items[] = [
            'id' => 'php',
            'ok' => version_compare(PHP_VERSION, self::MIN_PHP, '>='),
            'required' => true,
            'value' => PHP_VERSION,
        ];
        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $items[] = ['id' => 'ext_' . $extension, 'ok' => extension_loaded($extension), 'required' => true, 'value' => $extension];
        }
        $sqlite = self::sqliteVersion();
        $items[] = [
            'id' => 'sqlite',
            'ok' => $sqlite !== null && version_compare($sqlite, self::MIN_SQLITE, '>='),
            'required' => true,
            'value' => $sqlite ?? '',
        ];
        $items[] = ['id' => 'root_writable', 'ok' => is_writable($root), 'required' => true, 'value' => $root];
        foreach (self::RECOMMENDED_EXTENSIONS as $extension) {
            $items[] = ['id' => 'ext_' . $extension, 'ok' => extension_loaded($extension), 'required' => false, 'value' => $extension];
        }
        // A book is sent in one request, so both limits count.
        $upload = self::smallestLimit(self::bytes((string) ini_get('upload_max_filesize')), self::bytes((string) ini_get('post_max_size')));
        $items[] = ['id' => 'upload_size', 'ok' => $upload <= 0 || $upload >= 50 * 1024 * 1024, 'required' => false, 'value' => (string) ini_get('upload_max_filesize')];
        $memory = self::bytes((string) ini_get('memory_limit'));
        $items[] = ['id' => 'memory', 'ok' => $memory <= 0 || $memory >= 128 * 1024 * 1024, 'required' => false, 'value' => $memory <= 0 ? '∞' : (string) ini_get('memory_limit')];
        return $items;
    }

    /** @param list<array{ok: bool, required: bool}> $items */
    public static function allRequiredMet(array $items): bool
    {
        foreach ($items as $item) {
            if ($item['required'] && !$item['ok']) {
                return false;
            }
        }
        return true;
    }

    private static function sqliteVersion(): ?string
    {
        if (!extension_loaded('pdo_sqlite')) {
            return null;
        }
        try {
            return (string) (new \PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Smallest of two limits, where 0 or less means "no limit". */
    private static function smallestLimit(int $a, int $b): int
    {
        if ($a <= 0) {
            return $b;
        }
        return $b <= 0 ? $a : min($a, $b);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}

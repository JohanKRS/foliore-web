<?php

declare(strict_types=1);

namespace Foliore\Install;

use Foliore\Config;

/** What the server needs, checked before installing and shown in the installer. */
final class Requirements
{
    public const MIN_PHP = '8.1.0';
    public const MIN_SQLITE = '3.27.0';

    /** Needed now: without them Foliore Web cannot store or read books. */
    public const REQUIRED_EXTENSIONS = ['pdo_sqlite', 'sodium', 'zip', 'dom', 'mbstring', 'json'];
    /** Needed for a feature: online lookups, AI and Kindle (curl, openssl), cover thumbnails (gd). */
    public const RECOMMENDED_EXTENSIONS = ['curl', 'openssl', 'gd', 'fileinfo', 'intl'];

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
        // config.php is written there: next to index.php, or in FOLIORE_CONFIG_DIR.
        $configDir = Config::directory($root);
        $items[] = ['id' => 'root_writable', 'ok' => is_writable($configDir), 'required' => true, 'value' => $configDir];
        foreach (self::RECOMMENDED_EXTENSIONS as $extension) {
            $items[] = ['id' => 'ext_' . $extension, 'ok' => extension_loaded($extension), 'required' => false, 'value' => $extension];
        }
        // A book is sent in one request, so both limits count.
        // Books arrive in parts of up to 8 MB (half of post_max_size when that is smaller),
        // so upload_max_filesize does not matter; a tiny post_max_size only makes uploads slower.
        $post = self::bytes((string) ini_get('post_max_size'));
        $items[] = ['id' => 'upload_size', 'ok' => $post <= 0 || $post >= 2 * 1024 * 1024, 'required' => false, 'value' => $post <= 0 ? '∞' : (string) ini_get('post_max_size')];
        $memory = self::bytes((string) ini_get('memory_limit'));
        $items[] = ['id' => 'memory', 'ok' => $memory <= 0 || $memory >= 128 * 1024 * 1024, 'required' => false, 'value' => $memory <= 0 ? '∞' : (string) ini_get('memory_limit')];
        // Preparing a large book takes a while; Foliore asks for more time when the host lets it.
        $time = (int) ini_get('max_execution_time');
        $items[] = ['id' => 'time', 'ok' => $time <= 0 || $time >= 60 || function_exists('set_time_limit'), 'required' => false, 'value' => $time <= 0 ? '∞' : $time . ' s'];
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

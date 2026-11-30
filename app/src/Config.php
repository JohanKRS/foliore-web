<?php

declare(strict_types=1);

namespace Foliore;

/**
 * config.php is written by the installer and marks the installation as done.
 * It returns an array; keeping it a PHP file means a web server that serves
 * the folder as static files still never shows its contents.
 */
final class Config
{
    public const FILE = 'config.php';
    /** Names another folder for config.php; the Docker image points it at its volume. */
    public const DIRECTORY_VARIABLE = 'FOLIORE_CONFIG_DIR';

    /** @param array<string, mixed>|null $values */
    private function __construct(
        public readonly string $root,
        private readonly ?array $values,
    ) {
    }

    /** The folder that holds config.php: next to index.php, unless FOLIORE_CONFIG_DIR names another. */
    public static function directory(string $root): string
    {
        $dir = getenv(self::DIRECTORY_VARIABLE);
        return is_string($dir) && trim($dir) !== '' ? Paths::normalize(trim($dir)) : $root;
    }

    public static function path(string $root): string
    {
        return self::directory($root) . '/' . self::FILE;
    }

    /** What the installer offers for the data folder: "data" next to index.php, or inside the config folder. */
    public static function defaultDataDir(string $root): string
    {
        return self::directory($root) === $root ? 'data' : self::directory($root) . '/data';
    }

    public static function load(string $root): self
    {
        $file = self::path($root);
        if (!is_file($file)) {
            return new self($root, null);
        }
        $values = (static fn (string $path): mixed => require $path)($file);
        if (!is_array($values) || !isset($values['data_dir'], $values['secret_key'])) {
            throw new \RuntimeException('config.php is damaged. Restore it from a backup or delete it to run the installer again.');
        }
        return new self($root, $values);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(string $root, array $values): self
    {
        return new self($root, $values);
    }

    public function installed(): bool
    {
        return $this->values !== null;
    }

    public function dataDir(): string
    {
        $dir = (string) $this->require('data_dir');
        return Paths::isAbsolute($dir) ? rtrim($dir, '/\\') : $this->root . '/' . trim($dir, '/\\');
    }

    public function databasePath(): string
    {
        return $this->dataDir() . '/foliore.sqlite';
    }

    /** The 32-byte key used to seal stored secrets (tokens, API keys, SMTP password). */
    public function secretKey(): string
    {
        $key = base64_decode((string) $this->require('secret_key'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('config.php has an invalid secret_key.');
        }
        return $key;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    private function require(string $key): mixed
    {
        if ($this->values === null || !array_key_exists($key, $this->values)) {
            throw new \LogicException("Foliore Web is not installed ($key missing).");
        }
        return $this->values[$key];
    }

    /**
     * Renders config.php. var_export keeps every value a literal, so nothing in
     * the values can become code.
     *
     * @param array<string, mixed> $values
     */
    public static function render(array $values): string
    {
        $lines = [
            '<?php',
            '',
            '// Foliore Web configuration, written by the installer.',
            '// Keep this file private: it holds the key that encrypts stored passwords and tokens.',
            '// Deleting it reopens the installer; the library in the data folder is kept.',
            '',
            'return ' . var_export($values, true) . ';',
            '',
        ];
        return implode("\n", $lines);
    }
}

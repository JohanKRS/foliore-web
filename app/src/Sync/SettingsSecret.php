<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * A password or key in the settings channel (docs/settings-sync.md),
 * encrypted with the person's settings passphrase: PBKDF2-HMAC-SHA256 makes
 * the key, AES-256-GCM encrypts, and the field's name is the associated data.
 */
final class SettingsSecret
{
    public const KDF = 'pbkdf2-sha256';
    public const CIPHER = 'aes-256-gcm';
    public const ITERATIONS = 600_000;
    public const MIN_ITERATIONS = 100_000;
    public const MAX_ITERATIONS = 10_000_000;

    /** @var array<string, string> derived keys by salt, for this request */
    private array $keys = [];

    /**
     * @param array<string, string> $knownKeys keys derived before, by base64 salt
     */
    public function __construct(private readonly string $passphrase, array $knownKeys = [])
    {
        $this->keys = $knownKeys;
    }

    public static function available(): bool
    {
        return function_exists('openssl_encrypt') && in_array(self::CIPHER, openssl_get_cipher_methods(), true);
    }

    public static function associatedData(string $group, string $field): string
    {
        return 'foliore-settings:1:' . $group . '.' . $field;
    }

    /** The passphrase as both sides read it: trimmed, otherwise as typed. */
    public static function normalize(string $passphrase): string
    {
        return trim($passphrase);
    }

    /** @return array{kdf: string, iterations: int, salt: string, cipher: string, nonce: string, data: string} */
    public function encrypt(string $plaintext, string $group, string $field, string $salt, ?string $nonce = null): array
    {
        $nonce ??= random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->key($salt, self::ITERATIONS), OPENSSL_RAW_DATA, $nonce, $tag, self::associatedData($group, $field), 16);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return [
            'kdf' => self::KDF,
            'iterations' => self::ITERATIONS,
            'salt' => base64_encode($salt),
            'cipher' => self::CIPHER,
            'nonce' => base64_encode($nonce),
            'data' => base64_encode($ciphertext . $tag),
        ];
    }

    /** The plaintext, or null when this passphrase does not open it. */
    public function decrypt(array $secret, string $group, string $field): ?string
    {
        if (!self::valid($secret)) {
            return null;
        }
        $data = (string) base64_decode($secret['data'], true);
        $plaintext = openssl_decrypt(
            substr($data, 0, -16),
            self::CIPHER,
            $this->key((string) base64_decode($secret['salt'], true), (int) $secret['iterations']),
            OPENSSL_RAW_DATA,
            (string) base64_decode($secret['nonce'], true),
            substr($data, -16),
            self::associatedData($group, $field),
        );
        return $plaintext === false ? null : $plaintext;
    }

    /** Whether a value has a secret's shape (it may still not open). */
    public static function valid(mixed $secret): bool
    {
        if (!is_array($secret) || ($secret['kdf'] ?? null) !== self::KDF || ($secret['cipher'] ?? null) !== self::CIPHER) {
            return false;
        }
        $iterations = $secret['iterations'] ?? null;
        if (!is_int($iterations) || $iterations < self::MIN_ITERATIONS || $iterations > self::MAX_ITERATIONS) {
            return false;
        }
        $salt = is_string($secret['salt'] ?? null) ? base64_decode($secret['salt'], true) : false;
        $nonce = is_string($secret['nonce'] ?? null) ? base64_decode($secret['nonce'], true) : false;
        $data = is_string($secret['data'] ?? null) ? base64_decode($secret['data'], true) : false;
        return is_string($salt) && strlen($salt) === 16 && is_string($nonce) && strlen($nonce) === 12
            && is_string($data) && strlen($data) > 16 && strlen($data) <= 8192;
    }

    /** Keys derived so far, by base64 salt, for keeping between requests. @return array<string, string> */
    public function keys(): array
    {
        return $this->keys;
    }

    private function key(string $salt, int $iterations): string
    {
        $id = base64_encode($salt) . ':' . $iterations;
        return $this->keys[$id] ??= hash_pbkdf2('sha256', $this->passphrase, $salt, $iterations, 32, true);
    }

    public function __debugInfo(): array
    {
        return ['keys' => count($this->keys)];
    }
}

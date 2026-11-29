<?php

declare(strict_types=1);

namespace Foliore\Security;

/**
 * Encrypts secrets kept in the database (Drive refresh token, OpenAI key, SMTP
 * password) with libsodium. The key lives in config.php, outside the database,
 * so a copy of the database alone does not reveal them.
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('Invalid secret key length');
        }
    }

    public static function generateKey(): string
    {
        return sodium_crypto_secretbox_keygen();
    }

    public function seal(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->key));
    }

    public function open(string $sealed): string
    {
        if (!str_starts_with($sealed, self::PREFIX)) {
            throw new \RuntimeException('Unknown secret format');
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \RuntimeException('Damaged secret');
        }
        $plaintext = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if ($plaintext === false) {
            throw new \RuntimeException('Secret cannot be opened with this key');
        }
        return $plaintext;
    }
}

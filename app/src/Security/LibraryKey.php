<?php

declare(strict_types=1);

namespace Foliore\Security;

/**
 * The library's X25519 key pair, unlocked for one request. Files are sealed to
 * the public key; opening them needs the secret key, which only the password,
 * the recovery key or a signed-in session can unlock (see Vault).
 */
final class LibraryKey
{
    public function __construct(
        public readonly string $publicKey,
        private readonly string $secretKey,
    ) {
        if (strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES || strlen($secretKey) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Invalid library key');
        }
    }

    public static function generate(): self
    {
        $pair = sodium_crypto_box_keypair();
        return new self(sodium_crypto_box_publickey($pair), sodium_crypto_box_secretkey($pair));
    }

    public function keypair(): string
    {
        return sodium_crypto_box_keypair_from_secretkey_and_publickey($this->secretKey, $this->publicKey);
    }

    public function secretKey(): string
    {
        return $this->secretKey;
    }

    public function __debugInfo(): array
    {
        return ['publicKey' => base64_encode($this->publicKey)];
    }
}

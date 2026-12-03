<?php

declare(strict_types=1);

namespace Foliore\Security;

use Foliore\Storage\Settings;

/**
 * Keeps the library key locked at rest. The secret key is stored three ways,
 * each encrypted:
 *
 * - with a key derived from the password (Argon2id), for signing in;
 * - with the recovery key shown once at installation, for a forgotten password;
 * - per session, with a key derived from the session cookie, which the server
 *   never stores, so a signed-in browser can open files on each request.
 *
 * Nothing kept on the server (config.php, database, files) opens the books
 * without the password, the recovery key or a live session cookie.
 */
final class Vault
{
    private const PUBLIC_KEY = 'vault.public_key';
    private const PASSWORD_WRAP = 'vault.password';
    private const RECOVERY_WRAP = 'vault.recovery';
    private const RECOVERY_BYTES = 20;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PASSWORD_OPS = 3;
    private const PASSWORD_MEMORY = 64 * 1024 * 1024;

    public static function exists(Settings $settings): bool
    {
        return $settings->get(self::PUBLIC_KEY) !== null;
    }

    public static function publicKey(Settings $settings): string
    {
        $key = base64_decode((string) $settings->get(self::PUBLIC_KEY, ''), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new VaultError('vault_missing');
        }
        return $key;
    }

    /**
     * Creates a new library key, locked with the password and a new recovery key.
     *
     * @return array{key: LibraryKey, recoveryKey: string}
     */
    public static function create(Settings $settings, string $password): array
    {
        $key = LibraryKey::generate();
        $settings->set(self::PUBLIC_KEY, base64_encode($key->publicKey));
        self::setPassword($settings, $key, $password);
        $recoveryKey = self::newRecoveryKey($settings, $key);
        return ['key' => $key, 'recoveryKey' => $recoveryKey];
    }

    public static function unlockWithPassword(Settings $settings, string $password): LibraryKey
    {
        $wrap = self::wrap($settings, self::PASSWORD_WRAP);
        $salt = self::decode($wrap, 'salt', SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $ops = (int) ($wrap['ops'] ?? 0);
        $memory = (int) ($wrap['mem'] ?? 0);
        if ($ops < SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE || $memory < 8 * 1024 * 1024 || $memory > 1024 * 1024 * 1024) {
            throw new VaultError('vault_damaged');
        }
        $kek = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $salt, $ops, $memory, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        return self::open($settings, $wrap, $kek, 'wrong_password');
    }

    public static function unlockWithRecovery(Settings $settings, string $recoveryKey): LibraryKey
    {
        $bytes = self::parseRecoveryKey($recoveryKey);
        if ($bytes === null) {
            throw new VaultError('wrong_recovery_key');
        }
        return self::open($settings, self::wrap($settings, self::RECOVERY_WRAP), self::recoveryKek($bytes), 'wrong_recovery_key');
    }

    public static function setPassword(Settings $settings, LibraryKey $key, string $password): void
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $kek = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $salt, self::PASSWORD_OPS, self::PASSWORD_MEMORY, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $settings->set(self::PASSWORD_WRAP, self::seal($key, $kek, [
            'kdf' => 'argon2id13',
            'ops' => self::PASSWORD_OPS,
            'mem' => self::PASSWORD_MEMORY,
            'salt' => base64_encode($salt),
        ]));
    }

    /** Replaces the recovery key; the previous one stops working. */
    public static function newRecoveryKey(Settings $settings, LibraryKey $key): string
    {
        $bytes = random_bytes(self::RECOVERY_BYTES);
        $settings->set(self::RECOVERY_WRAP, self::seal($key, self::recoveryKek($bytes), ['kdf' => 'blake2b']));
        return self::formatRecoveryKey($bytes);
    }

    /** Seals the secret key with a key derived from the session cookie token. */
    public static function sealForSession(LibraryKey $key, string $token): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($key->secretKey(), $nonce, self::sessionKek($token)));
    }

    public static function openFromSession(Settings $settings, ?string $sealed, string $token): ?LibraryKey
    {
        if ($sealed === null) {
            return null;
        }
        $publicRaw = $settings->get(self::PUBLIC_KEY);
        if ($publicRaw === null) {
            return null;
        }
        $publicKey = base64_decode($publicRaw, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new VaultError('vault_missing');
        }
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $secret = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            self::sessionKek($token),
        );
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            return null;
        }
        return new LibraryKey($publicKey, $secret);
    }

    /** Groups of four letters and digits, such as ABCD-EFGH-... (32 characters). */
    public static function formatRecoveryKey(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $text = '';
        foreach (str_split($bits, 5) as $group) {
            $text .= self::BASE32[bindec(str_pad($group, 5, '0'))];
        }
        return implode('-', str_split($text, 4));
    }

    /** Accepts the key with or without dashes and spaces, in any case. */
    public static function parseRecoveryKey(string $text): ?string
    {
        $clean = strtoupper((string) preg_replace('/[\s\-]+/', '', $text));
        // Letters often misread when copied by hand.
        $clean = strtr($clean, ['0' => 'O', '1' => 'I', '8' => 'B']);
        if (strlen($clean) !== intdiv(self::RECOVERY_BYTES * 8, 5) || strspn($clean, self::BASE32) !== strlen($clean)) {
            return null;
        }
        $bits = '';
        foreach (str_split($clean) as $char) {
            $bits .= str_pad(decbin(strpos(self::BASE32, $char)), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $byte) {
            $bytes .= chr(bindec($byte));
        }
        return $bytes;
    }

    private static function recoveryKek(string $bytes): string
    {
        return sodium_crypto_generichash('foliore-recovery-v1:' . $bytes, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    private static function sessionKek(string $token): string
    {
        $raw = preg_match('/^[a-f0-9]{64}$/', $token) === 1 ? hex2bin($token) : hash('sha256', $token, true);
        return sodium_crypto_generichash('foliore-session-vault-v1', $raw, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /** @param array<string, mixed> $extra */
    private static function seal(LibraryKey $key, string $kek, array $extra): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return json_encode(['v' => 1] + $extra + [
            'nonce' => base64_encode($nonce),
            'box' => base64_encode(sodium_crypto_secretbox($key->secretKey(), $nonce, $kek)),
        ], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $wrap */
    private static function open(Settings $settings, array $wrap, string $kek, string $failure): LibraryKey
    {
        $nonce = self::decode($wrap, 'nonce', SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = base64_decode((string) ($wrap['box'] ?? ''), true);
        if ($box === false) {
            throw new VaultError('vault_damaged');
        }
        $secret = sodium_crypto_secretbox_open($box, $nonce, $kek);
        if ($secret === false) {
            throw new VaultError($failure);
        }
        return new LibraryKey(self::publicKey($settings), $secret);
    }

    /** @return array<string, mixed> */
    private static function wrap(Settings $settings, string $name): array
    {
        $value = $settings->get($name);
        if ($value === null) {
            throw new VaultError('vault_missing');
        }
        $wrap = json_decode($value, true);
        if (!is_array($wrap) || ($wrap['v'] ?? null) !== 1) {
            throw new VaultError('vault_damaged');
        }
        return $wrap;
    }

    /** @param array<string, mixed> $wrap */
    private static function decode(array $wrap, string $field, int $length): string
    {
        $value = base64_decode((string) ($wrap[$field] ?? ''), true);
        if ($value === false || strlen($value) !== $length) {
            throw new VaultError('vault_damaged');
        }
        return $value;
    }
}

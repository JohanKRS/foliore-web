<?php

declare(strict_types=1);

namespace Foliore\Security;

use Foliore\Storage\Database;
use PDO;

/**
 * The short code Settings › Devices shows for a device (Foliore for Kindle)
 * to sign in with, in place of typing the password on its keyboard: six
 * digits, good for ten minutes and once, one per account at most.
 *
 * Settings has the library key when it makes the code, and the device needs
 * it to read the books, so the key waits here sealed with a secret that only
 * the code gives. Neither the code nor that secret is kept: both are HMACs of
 * the code with the key in config.php, so the database alone gives neither
 * away. Each wrong code typed while one is valid counts against it, wherever
 * it was typed: after MAX_FAILURES it stops working, so guessing the code is
 * out of reach even from many addresses.
 */
final class DeviceCodes
{
    public const DIGITS = 6;
    public const LIFETIME = 600;
    public const MAX_FAILURES = 10;

    public function __construct(private readonly PDO $pdo, private readonly string $serverKey)
    {
    }

    /**
     * A new code for the account, in place of the one it had.
     *
     * @return array{code: string, expiresAt: int}
     */
    public function issue(string $userId, LibraryKey $key, int $now): array
    {
        return Database::transaction($this->pdo, function () use ($userId, $key, $now): array {
            $this->purge($now);
            $this->pdo->prepare('DELETE FROM device_code WHERE user_id = ?')->execute([$userId]);
            $taken = $this->pdo->prepare('SELECT 1 FROM device_code WHERE code_hash = ?');
            do {
                $code = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);
                $taken->execute([$this->lookup($code)]);
            } while ($taken->fetchColumn() !== false);
            $this->pdo->prepare('INSERT INTO device_code (user_id, code_hash, vault_key, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$userId, $this->lookup($code), Vault::sealForSession($key, $this->secret($code)), $now, $now + self::LIFETIME]);
            return ['code' => $code, 'expiresAt' => $now + self::LIFETIME];
        });
    }

    /** When the account's code stops working, or null when it has none. */
    public function pending(string $userId, int $now): ?int
    {
        $statement = $this->pdo->prepare('SELECT expires_at FROM device_code WHERE user_id = ? AND expires_at > ? AND failures < ?');
        $statement->execute([$userId, $now, self::MAX_FAILURES]);
        $expires = $statement->fetchColumn();
        return $expires === false ? null : (int) $expires;
    }

    public function cancel(string $userId): void
    {
        $this->pdo->prepare('DELETE FROM device_code WHERE user_id = ?')->execute([$userId]);
    }

    /**
     * Uses a code typed on a device: the account it belongs to, with the
     * library key sealed for $secret's holder (Vault::openFromSession opens
     * it), or null when it is no valid code. A code works once.
     *
     * @return array{userId: string, vault: string, secret: string}|null
     */
    public function redeem(string $typed, int $now): ?array
    {
        $code = self::normalize($typed);
        return Database::transaction($this->pdo, function () use ($code, $now): ?array {
            $this->purge($now);
            $row = false;
            if ($code !== null) {
                $statement = $this->pdo->prepare('SELECT user_id, vault_key FROM device_code WHERE code_hash = ? AND expires_at > ? AND failures < ?');
                $statement->execute([$this->lookup($code), $now, self::MAX_FAILURES]);
                $row = $statement->fetch();
            }
            if ($row === false) {
                // A wrong code counts against every code still valid.
                $this->pdo->prepare('UPDATE device_code SET failures = failures + 1 WHERE expires_at > ?')->execute([$now]);
                return null;
            }
            $this->pdo->prepare('DELETE FROM device_code WHERE user_id = ?')->execute([(string) $row['user_id']]);
            return ['userId' => (string) $row['user_id'], 'vault' => (string) $row['vault_key'], 'secret' => $this->secret((string) $code)];
        });
    }

    /** The code's digits, from what was typed with spaces or dashes, or null when it is not a code. */
    public static function normalize(string $typed): ?string
    {
        $digits = (string) preg_replace('/[\s\-.]+/u', '', $typed);
        return preg_match('/^[0-9]{' . self::DIGITS . '}$/D', $digits) === 1 ? $digits : null;
    }

    private function purge(int $now): void
    {
        $this->pdo->prepare('DELETE FROM device_code WHERE expires_at <= ? OR failures >= ?')->execute([$now, self::MAX_FAILURES]);
    }

    /** What the database keeps to find a code. */
    private function lookup(string $code): string
    {
        return hash_hmac('sha256', 'foliore-device-code-id:' . $code, $this->serverKey);
    }

    /** What seals the library key for the code's device: never kept. */
    private function secret(string $code): string
    {
        return hash_hmac('sha256', 'foliore-device-code-key:' . $code, $this->serverKey);
    }
}

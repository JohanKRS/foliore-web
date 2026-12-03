<?php

declare(strict_types=1);

namespace Foliore\Security;

use PDO;

/**
 * Sign-in sessions kept in the database rather than PHP's session files, which
 * shared hosts often keep in a folder other accounts can read. The cookie holds
 * a random token; only its SHA-256 is stored.
 */
final class Sessions
{
    public const COOKIE = 'foliore_session';
    public const LIFETIME = 30 * 24 * 3600;
    private const TOUCH_INTERVAL = 300;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{token: string, csrf: string, idHash: string} */
    public function create(string $userId, string $ip, string $userAgent, int $now): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $idHash = hash('sha256', $token);
        $this->pdo->prepare('INSERT INTO sessions (id_hash, user_id, csrf_token, created_at, last_seen_at, expires_at, user_agent, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$idHash, $userId, $csrf, $now, $now, $now + self::LIFETIME, $userAgent, $ip]);
        return ['token' => $token, 'csrf' => $csrf, 'idHash' => $idHash];
    }

    /** Stores the library key sealed for this session (see Vault::sealForSession). */
    public function setVault(string $idHash, string $sealed): void
    {
        $this->pdo->prepare('UPDATE sessions SET vault_key = ? WHERE id_hash = ?')->execute([$sealed, $idHash]);
    }

    /** @return array{idHash: string, userId: string, csrf: string, token: string, vault: ?string}|null */
    public function find(?string $token, int $now): ?array
    {
        if ($token === null || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $idHash = hash('sha256', $token);
        $statement = $this->pdo->prepare('SELECT user_id, csrf_token, last_seen_at, expires_at, vault_key FROM sessions WHERE id_hash = ?');
        $statement->execute([$idHash]);
        $row = $statement->fetch();
        if ($row === false || (int) $row['expires_at'] <= $now || $row['user_id'] === null) {
            return null;
        }
        if ($now - (int) $row['last_seen_at'] >= self::TOUCH_INTERVAL) {
            // Sliding expiry: a session in use stays signed in. Guard on last_seen_at and ignore busy locks so
            // concurrent cover/asset bursts do not contend for a write lock every five minutes.
            try {
                $this->pdo->prepare('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id_hash = ? AND last_seen_at <= ?')
                    ->execute([$now, $now + self::LIFETIME, $idHash, $now - self::TOUCH_INTERVAL]);
            } catch (\PDOException $error) {
                if (!in_array((int) ($error->errorInfo[1] ?? 0), [5, 6], true)) {
                    throw $error;
                }
            }
        }
        return [
            'idHash' => $idHash,
            'userId' => (string) $row['user_id'],
            'csrf' => (string) $row['csrf_token'],
            'token' => $token,
            'vault' => $row['vault_key'] === null ? null : (string) $row['vault_key'],
        ];
    }

    public function destroy(string $idHash): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE id_hash = ?')->execute([$idHash]);
    }

    /** Signs out the account's other browsers. */
    public function destroyOthers(string $keepIdHash, string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND id_hash <> ?');
        $statement->execute([$userId, $keepIdHash]);
        return $statement->rowCount();
    }

    /** Signs out every browser of the account. */
    public function destroyForUser(string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ?');
        $statement->execute([$userId]);
        return $statement->rowCount();
    }

    public function count(string $userId, int $now): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND expires_at > ?');
        $statement->execute([$userId, $now]);
        return (int) $statement->fetchColumn();
    }

    public function purgeExpired(int $now): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$now]);
    }
}

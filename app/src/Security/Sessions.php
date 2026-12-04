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
    /** A browser's session, signed in with the password. */
    public const BROWSER = 'browser';
    /**
     * An assistant's access to the account (Mcp\Server): made in Settings,
     * one per account, and good until it is revoked. Only the server's own
     * requests use it, never a browser (see Api\Guard::currentSession).
     */
    public const MCP = 'mcp';
    /** An assistant's access does not run out by itself. */
    private const MCP_LIFETIME = 100 * 365 * 24 * 3600;
    private const TOUCH_INTERVAL = 300;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{token: string, csrf: string, idHash: string} */
    public function create(string $userId, string $ip, string $userAgent, int $now, string $kind = self::BROWSER): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $idHash = hash('sha256', $token);
        $this->pdo->prepare('INSERT INTO sessions (id_hash, user_id, csrf_token, created_at, last_seen_at, expires_at, user_agent, ip, kind) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$idHash, $userId, $csrf, $now, $now, $now + ($kind === self::MCP ? self::MCP_LIFETIME : self::LIFETIME), $userAgent, $ip, $kind]);
        return ['token' => $token, 'csrf' => $csrf, 'idHash' => $idHash];
    }

    /** Stores the library key sealed for this session (see Vault::sealForSession). */
    public function setVault(string $idHash, string $sealed): void
    {
        $this->pdo->prepare('UPDATE sessions SET vault_key = ? WHERE id_hash = ?')->execute([$sealed, $idHash]);
    }

    /** @return array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, kind: string}|null */
    public function find(?string $token, int $now): ?array
    {
        if ($token === null || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $idHash = hash('sha256', $token);
        $statement = $this->pdo->prepare('SELECT user_id, csrf_token, created_at, last_seen_at, expires_at, vault_key, kind FROM sessions WHERE id_hash = ?');
        $statement->execute([$idHash]);
        $row = $statement->fetch();
        if ($row === false || (int) $row['expires_at'] <= $now || $row['user_id'] === null) {
            return null;
        }
        $kind = (string) $row['kind'] === self::MCP ? self::MCP : self::BROWSER;
        $seen = (int) $row['last_seen_at'];
        // An assistant's access notes its first use at once, for Settings to say it was used.
        $first = $kind === self::MCP && $seen === (int) $row['created_at'] && $now > $seen;
        if ($now - $seen >= self::TOUCH_INTERVAL || $first) {
            // Sliding expiry: a session in use stays signed in. Guard on last_seen_at and ignore busy locks so
            // concurrent cover/asset bursts do not contend for a write lock every five minutes. An assistant's
            // access keeps its own end: only when it was last used changes.
            try {
                $this->pdo->prepare('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id_hash = ? AND last_seen_at <= ?')
                    ->execute([$now, $kind === self::MCP ? (int) $row['expires_at'] : $now + self::LIFETIME, $idHash, $first ? $seen : $now - self::TOUCH_INTERVAL]);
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
            'kind' => $kind,
        ];
    }

    public function destroy(string $idHash): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE id_hash = ?')->execute([$idHash]);
    }

    /** Signs out the account's other browsers. An assistant's access is not a browser: it stays until it is revoked. */
    public function destroyOthers(string $keepIdHash, string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND id_hash <> ? AND kind <> ?');
        $statement->execute([$userId, $keepIdHash, self::MCP]);
        return $statement->rowCount();
    }

    /** Signs out every browser of the account. */
    public function destroyForUser(string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ?');
        $statement->execute([$userId]);
        return $statement->rowCount();
    }

    /** The account's signed-in browsers. */
    public function count(string $userId, int $now): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND expires_at > ? AND kind <> ?');
        $statement->execute([$userId, $now, self::MCP]);
        return (int) $statement->fetchColumn();
    }

    /**
     * The account's access for an assistant (one at most): when it was made
     * and last used.
     *
     * @return array{idHash: string, createdAt: int, lastUsedAt: ?int}|null
     */
    public function mcp(string $userId): ?array
    {
        $statement = $this->pdo->prepare('SELECT id_hash, created_at, last_seen_at FROM sessions WHERE user_id = ? AND kind = ? ORDER BY created_at DESC LIMIT 1');
        $statement->execute([$userId, self::MCP]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }
        $used = (int) $row['last_seen_at'];
        return ['idHash' => (string) $row['id_hash'], 'createdAt' => (int) $row['created_at'], 'lastUsedAt' => $used > (int) $row['created_at'] ? $used : null];
    }

    /** Ends the account's access for an assistant; its token stops working at once. */
    public function revokeMcp(string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND kind = ?');
        $statement->execute([$userId, self::MCP]);
        return $statement->rowCount();
    }

    public function purgeExpired(int $now): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$now]);
    }
}

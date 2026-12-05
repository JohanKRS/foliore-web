<?php

declare(strict_types=1);

namespace Foliore\Security;

use Foliore\Storage\Database;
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
    /**
     * A reading device signed in to the account (Foliore for Kindle), with
     * the name it gave: listed in Settings › Devices, and good until it is
     * signed out there. Its token comes in a header, never in a cookie (see
     * Api\Guard::currentSession).
     */
    public const DEVICE = 'device';
    /** An assistant's access and a device's do not run out by themselves. */
    private const KEPT_LIFETIME = 100 * 365 * 24 * 3600;
    private const TOUCH_INTERVAL = 300;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{token: string, csrf: string, idHash: string} */
    public function create(string $userId, string $ip, string $userAgent, int $now, string $kind = self::BROWSER, ?string $name = null): array
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $idHash = hash('sha256', $token);
        $this->pdo->prepare('INSERT INTO sessions (id_hash, user_id, csrf_token, created_at, last_seen_at, expires_at, user_agent, ip, kind, name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$idHash, $userId, $csrf, $now, $now, $now + (self::kept($kind) ? self::KEPT_LIFETIME : self::LIFETIME), $userAgent, $ip, $kind, $name]);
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
        $kind = in_array((string) $row['kind'], [self::MCP, self::DEVICE], true) ? (string) $row['kind'] : self::BROWSER;
        $seen = (int) $row['last_seen_at'];
        // An assistant's access and a device note their first use at once, for Settings to say it was used.
        $first = self::kept($kind) && $seen === (int) $row['created_at'] && $now > $seen;
        if ($now - $seen >= self::TOUCH_INTERVAL || $first) {
            // Sliding expiry: a session in use stays signed in. Guard on last_seen_at and ignore busy locks so
            // concurrent cover/asset bursts do not contend for a write lock every five minutes. An assistant's
            // access and a device keep their own end: only when they were last used changes.
            try {
                $this->pdo->prepare('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id_hash = ? AND last_seen_at <= ?')
                    ->execute([$now, self::kept($kind) ? (int) $row['expires_at'] : $now + self::LIFETIME, $idHash, $first ? $seen : $now - self::TOUCH_INTERVAL]);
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

    /**
     * Signs out the account's other browsers. An assistant's access and a
     * device are not browsers: they stay until they are revoked or signed out.
     */
    public function destroyOthers(string $keepIdHash, string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND id_hash <> ? AND kind NOT IN (?, ?)');
        $statement->execute([$userId, $keepIdHash, self::MCP, self::DEVICE]);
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
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM sessions WHERE user_id = ? AND expires_at > ? AND kind NOT IN (?, ?)');
        $statement->execute([$userId, $now, self::MCP, self::DEVICE]);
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

    /**
     * The devices signed in to the account, the latest first: an id for
     * Settings (the start of the session's hash), the name each gave, when it
     * signed in and when it was last used.
     *
     * @return list<array{id: string, name: string, createdAt: int, lastUsedAt: ?int}>
     */
    public function devices(string $userId): array
    {
        $statement = $this->pdo->prepare('SELECT id_hash, name, created_at, last_seen_at FROM sessions WHERE user_id = ? AND kind = ? ORDER BY created_at DESC, id_hash');
        $statement->execute([$userId, self::DEVICE]);
        $devices = [];
        foreach ($statement->fetchAll() as $row) {
            $used = (int) $row['last_seen_at'];
            $devices[] = [
                'id' => self::deviceId((string) $row['id_hash']),
                'name' => (string) ($row['name'] ?? ''),
                'createdAt' => (int) $row['created_at'],
                'lastUsedAt' => $used > (int) $row['created_at'] ? $used : null,
            ];
        }
        return $devices;
    }

    /** How Settings names a device: the first 16 characters of its session's hash. */
    public static function deviceId(string $idHash): string
    {
        return substr($idHash, 0, 16);
    }

    /** Signs a device out of the account; its token stops working at once. */
    public function signOutDevice(string $userId, string $deviceId): bool
    {
        if (preg_match('/^[a-f0-9]{16}$/D', $deviceId) !== 1) {
            return false;
        }
        return Database::transaction($this->pdo, function () use ($userId, $deviceId): bool {
            $bindings = [$userId, self::DEVICE, $deviceId];
            $filter = ' FROM sessions WHERE user_id = ? AND kind = ? AND substr(id_hash, 1, 16) = ?';
            $this->pdo->prepare('INSERT INTO revoked_device (id_hash, user_id) SELECT id_hash, user_id' . $filter)->execute($bindings);
            $remove = $this->pdo->prepare('DELETE' . $filter);
            $remove->execute($bindings);
            return $remove->rowCount() > 0;
        });
    }

    /** Gives a device of the account another name; false when there is no such device. */
    public function renameDevice(string $userId, string $deviceId, string $name): bool
    {
        if (preg_match('/^[a-f0-9]{16}$/D', $deviceId) !== 1) {
            return false;
        }
        $find = $this->pdo->prepare('SELECT 1 FROM sessions WHERE user_id = ? AND kind = ? AND substr(id_hash, 1, 16) = ?');
        $find->execute([$userId, self::DEVICE, $deviceId]);
        if ($find->fetchColumn() === false) {
            return false;
        }
        $this->pdo->prepare('UPDATE sessions SET name = ? WHERE user_id = ? AND kind = ? AND substr(id_hash, 1, 16) = ?')
            ->execute([$name, $userId, self::DEVICE, $deviceId]);
        return true;
    }

    public function deviceWasRevoked(string $token): bool
    {
        $find = $this->pdo->prepare('SELECT 1 FROM revoked_device WHERE id_hash = ?');
        $find->execute([hash('sha256', $token)]);
        return $find->fetchColumn() !== false;
    }

    public function purgeExpired(int $now): void
    {
        $this->pdo->prepare('DELETE FROM sessions WHERE expires_at <= ?')->execute([$now]);
    }

    /** Kinds that last until they are revoked, and keep their end when used. */
    private static function kept(string $kind): bool
    {
        return $kind === self::MCP || $kind === self::DEVICE;
    }
}

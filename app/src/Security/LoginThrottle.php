<?php

declare(strict_types=1);

namespace Foliore\Security;

use PDO;

/**
 * Slows down password guessing. Each address gets a few free tries; after that
 * every failure doubles the wait, up to 15 minutes. A burst of failures from
 * many addresses also slows everyone down a little.
 */
final class LoginThrottle
{
    public const WINDOW = 3600;
    public const FREE_FAILURES = 5;
    public const BASE_DELAY = 30;
    public const MAX_DELAY = 900;
    public const GLOBAL_FAILURES = 100;
    public const GLOBAL_DELAY = 10;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Seconds to wait before the next attempt from this address (0 = allowed now). */
    public function retryAfter(string $ip, int $now): int
    {
        $since = $now - self::WINDOW;
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) AS failures, MAX(attempted_at) AS last_failure FROM login_attempts
             WHERE ip = ? AND succeeded = 0 AND attempted_at > MAX(?, COALESCE((SELECT MAX(attempted_at) FROM login_attempts WHERE ip = ? AND succeeded = 1), 0))',
        );
        $statement->execute([$ip, $since, $ip]);
        $row = $statement->fetch();
        $failures = (int) ($row['failures'] ?? 0);
        $wait = 0;
        if ($failures >= self::FREE_FAILURES) {
            $delay = min(self::MAX_DELAY, self::BASE_DELAY * (2 ** min(10, $failures - self::FREE_FAILURES)));
            $wait = max(0, (int) $row['last_failure'] + $delay - $now);
        }
        $global = $this->pdo->prepare('SELECT COUNT(*) AS failures, MAX(attempted_at) AS last_failure FROM login_attempts WHERE succeeded = 0 AND attempted_at > ?');
        $global->execute([$since]);
        $all = $global->fetch();
        if ((int) ($all['failures'] ?? 0) >= self::GLOBAL_FAILURES) {
            $wait = max($wait, (int) $all['last_failure'] + self::GLOBAL_DELAY - $now);
        }
        return $wait;
    }

    public function record(string $ip, bool $succeeded, int $now): void
    {
        $this->pdo->prepare('INSERT INTO login_attempts (ip, attempted_at, succeeded) VALUES (?, ?, ?)')
            ->execute([$ip, $now, $succeeded ? 1 : 0]);
    }

    public function purge(int $now): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$now - 7 * 24 * 3600]);
    }
}

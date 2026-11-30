<?php

declare(strict_types=1);

namespace Foliore\Metadata;

use Foliore\Storage\Database;
use Foliore\Version;
use PDO;

/**
 * Runs the catalog lookups (MetadataHttpClient.kt): every provider is a
 * generator that yields the address it needs next, and this class answers
 * them all at once with curl_multi, under one deadline.
 *
 * A yielded address is a string (catalog text, at most 2 MB) or
 * ['url' => string, 'image' => true] (a cover, at most 8 MB). Only https
 * addresses of the catalogs are fetched, redirects included. Successful
 * answers are kept for 15 minutes; errors never are. 429 and 50x are retried
 * once when the catalog asks for at most two seconds. Open Library requests
 * stay at least 1.05 seconds apart, across PHP requests too.
 */
final class Fetcher
{
    public const TEXT_BYTES = 2 * 1024 * 1024;
    public const IMAGE_BYTES = 8 * 1024 * 1024;
    private const CACHE_SECONDS = 900;
    private const CACHE_ROWS = 48;
    private const OPEN_LIBRARY_GAP = 1.05;
    private const MAX_REDIRECTS = 4;

    /** @var array<array-key, \Generator> */
    private array $tasks = [];
    /** @var array<array-key, mixed> */
    private array $results = [];
    /** @var list<array{key: array-key, url: string, original: string, bytes: int, attempt: int, redirects: int, at: float}> */
    private array $queue = [];
    private float $deadline = 0.0;

    /**
     * @param (\Closure(string): string)|null $fake tests answer each address
     *   here (throwing HttpFailure for an error) instead of the network
     * @param bool $loopback tests also reach http://127.0.0.1, for a local fixture server
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?\Closure $fake = null,
        private readonly bool $loopback = false,
    ) {
    }

    /** Catalog and cover addresses this server may ask for. */
    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        return in_array($host, ['openlibrary.org', 'covers.openlibrary.org', 'archive.org', 'catalogue.bnf.fr'], true)
            || preg_match('/^(?:[a-z0-9-]+\.)+archive\.org$/', $host) === 1;
    }

    public static function userAgent(): string
    {
        return 'FolioreWeb/' . Version::VERSION . ' (+https://github.com/JohanKRS/foliore-web)';
    }

    /**
     * One address, outside a provider: a cover to show or apply.
     *
     * @throws HttpFailure
     */
    public function get(string $url, float $seconds, bool $image = false): string
    {
        $task = (static function () use ($url, $image): \Generator {
            return yield $image ? ['url' => $url, 'image' => true] : $url;
        })();
        $result = $this->run(['get' => $task], $seconds)['get'] ?? new HttpFailure(0);
        if ($result instanceof HttpFailure) {
            throw $result;
        }
        return (string) $result;
    }

    /**
     * Drives every task to its end, or until the time is up.
     *
     * @param array<array-key, \Generator> $tasks
     * @return array<array-key, mixed> each finished task's return value, or the
     *   HttpFailure it let through; tasks that ran out of time are left out
     */
    public function run(array $tasks, float $seconds): array
    {
        $this->tasks = $tasks;
        $this->results = [];
        $this->queue = [];
        $this->deadline = microtime(true) + $seconds;
        try {
            foreach (array_keys($tasks) as $key) {
                $this->advance($key);
            }
            if ($this->queue !== []) {
                $this->network();
            }
            return $this->results;
        } finally {
            $this->tasks = [];
            $this->queue = [];
        }
    }

    /** Gives a task its answer and lets it go on until it needs an address that is not cached, or ends. */
    private function advance(int|string $key, ?string $text = null, ?HttpFailure $failure = null): void
    {
        $task = $this->tasks[$key];
        try {
            if ($failure !== null) {
                $task->throw($failure);
            } elseif ($text !== null) {
                $task->send($text);
            }
            while ($task->valid()) {
                $request = $task->current();
                $url = is_array($request) ? (string) ($request['url'] ?? '') : (string) $request;
                $bytes = is_array($request) && ($request['image'] ?? false) === true ? self::IMAGE_BYTES : self::TEXT_BYTES;
                if (!$this->permits($url)) {
                    $task->throw(new HttpFailure(0, 'Metadata address not allowed'));
                    continue;
                }
                $cached = $this->cached($url);
                if ($cached !== null) {
                    $task->send($cached);
                    continue;
                }
                if ($this->fake !== null) {
                    try {
                        $body = ($this->fake)($url);
                        if (strlen($body) > $bytes) {
                            throw new HttpFailure(0, 'Metadata answer too large');
                        }
                    } catch (HttpFailure $error) {
                        $task->throw($error);
                        continue;
                    }
                    $this->remember($url, $body);
                    $task->send($body);
                    continue;
                }
                $this->enqueue(['key' => $key, 'url' => $url, 'original' => $url, 'bytes' => $bytes, 'attempt' => 0, 'redirects' => 0], microtime(true));
                return;
            }
            $this->results[$key] = $task->getReturn();
        } catch (HttpFailure $error) {
            $this->results[$key] = $error;
        } catch (\Throwable $error) {
            error_log('[Foliore] metadata lookup: ' . $error);
            $this->results[$key] = new HttpFailure(0);
        }
    }

    /** @param array{key: array-key, url: string, original: string, bytes: int, attempt: int, redirects: int} $request */
    private function enqueue(array $request, float $notBefore): void
    {
        $at = $notBefore;
        if (strtolower((string) parse_url($request['url'], PHP_URL_HOST)) === 'openlibrary.org') {
            $at = $this->reserveOpenLibrary($notBefore);
            if ($at === null) {
                $this->advance($request['key'], null, new HttpFailure(0, 'Metadata lookup timed out'));
                return;
            }
        }
        $this->queue[] = $request + ['at' => $at];
    }

    /** The time this request may start, taken from the shared Open Library schedule; null past the deadline. */
    private function reserveOpenLibrary(float $notBefore): ?float
    {
        try {
            return Database::transaction($this->pdo, function (PDO $pdo) use ($notBefore): ?float {
                $statement = $pdo->prepare("SELECT next_at FROM metadata_throttle WHERE host = 'openlibrary.org'");
                $statement->execute();
                $next = $statement->fetchColumn();
                $next = $next === false ? 0.0 : (float) $next;
                // A clock set back must not hold every lookup for hours.
                $slot = max($notBefore, $next > $notBefore + 60 ? 0.0 : $next);
                if ($slot >= $this->deadline - 0.5) {
                    return null;
                }
                $pdo->prepare("INSERT OR REPLACE INTO metadata_throttle (host, next_at) VALUES ('openlibrary.org', ?)")
                    ->execute([$slot + self::OPEN_LIBRARY_GAP]);
                return $slot;
            });
        } catch (\PDOException) {
            return $notBefore;
        }
    }

    private function network(): void
    {
        $multi = curl_multi_init();
        /** @var array<int, array{0: array, 1: \CurlHandle, 2: \stdClass}> $active */
        $active = [];
        try {
            while ($this->queue !== [] || $active !== []) {
                $now = microtime(true);
                if ($now >= $this->deadline) {
                    break;
                }
                foreach ($this->queue as $index => $request) {
                    if ($request['at'] <= $now) {
                        unset($this->queue[$index]);
                        [$handle, $state] = $this->open($request, $this->deadline - $now);
                        curl_multi_add_handle($multi, $handle);
                        $active[spl_object_id($handle)] = [$request, $handle, $state];
                    }
                }
                do {
                    $status = curl_multi_exec($multi, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);
                while (($info = curl_multi_info_read($multi)) !== false) {
                    $id = spl_object_id($info['handle']);
                    if (!isset($active[$id])) {
                        continue;
                    }
                    [$request, $handle, $state] = $active[$id];
                    unset($active[$id]);
                    $code = $info['result'] === CURLE_OK ? (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0;
                    if ($code === 0) {
                        $state->error = curl_strerror($info['result']);
                    }
                    curl_multi_remove_handle($multi, $handle);
                    $this->finish($request, $code, $state);
                }
                if ($this->queue === [] && $active === []) {
                    break;
                }
                $wake = $this->deadline;
                foreach ($this->queue as $request) {
                    $wake = min($wake, $request['at']);
                }
                $wait = max(0.0, min($wake - microtime(true), 0.25));
                if ($active !== []) {
                    if (curl_multi_select($multi, $wait) === -1) {
                        usleep(10000);
                    }
                } elseif ($wait > 0) {
                    usleep((int) ($wait * 1_000_000));
                }
            }
        } finally {
            foreach ($active as [, $handle]) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
        }
    }

    /**
     * @param array{url: string, bytes: int} $request
     * @return array{0: \CurlHandle, 1: \stdClass}
     */
    private function open(array $request, float $remaining): array
    {
        $state = new \stdClass();
        $state->body = '';
        $state->tooLarge = false;
        $state->retryAfter = null;
        $state->location = null;
        $state->error = '';
        $limit = $request['bytes'];
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $request['url'],
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $this->loopback ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) min(6000, $remaining * 1000)),
            CURLOPT_TIMEOUT_MS => max(1, (int) min(16000, $remaining * 1000)),
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'User-Agent: ' . self::userAgent(),
                'Accept: ' . ($limit === self::IMAGE_BYTES ? 'image/*' : 'application/json, application/xml;q=0.9'),
            ],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use ($state): int {
                if (str_starts_with($line, 'HTTP/')) {
                    // A proxy's own answer comes first; only the catalog's headers count.
                    $state->retryAfter = null;
                    $state->location = null;
                }
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    if ($name === 'retry-after') {
                        $state->retryAfter = trim($parts[1]);
                    } elseif ($name === 'location') {
                        $state->location = trim($parts[1]);
                    }
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use ($state, $limit): int {
                if (strlen($state->body) + strlen($data) > $limit) {
                    $state->tooLarge = true;
                    return 0;
                }
                $state->body .= $data;
                return strlen($data);
            },
        ]);
        if ($this->loopback) {
            curl_setopt($handle, CURLOPT_NOPROXY, '127.0.0.1');
        }
        return [$handle, $state];
    }

    /** @param array{key: array-key, url: string, original: string, bytes: int, attempt: int, redirects: int, at: float} $request */
    private function finish(array $request, int $code, \stdClass $state): void
    {
        $key = $request['key'];
        unset($request['at']);
        if ($code >= 200 && $code <= 299 && !$state->tooLarge) {
            $this->remember($request['original'], $state->body);
            $this->advance($key, $state->body);
            return;
        }
        if (in_array($code, [301, 302, 303, 307, 308], true) && is_string($state->location) && $request['redirects'] < self::MAX_REDIRECTS) {
            $target = self::resolve($request['url'], $state->location);
            if ($target !== null && $this->permits($target)) {
                $this->enqueue(['url' => $target, 'redirects' => $request['redirects'] + 1] + $request, microtime(true));
                return;
            }
        }
        $retryAfter = is_string($state->retryAfter) && ctype_digit($state->retryAfter) ? (int) $state->retryAfter : null;
        if ($request['attempt'] === 0 && in_array($code, [429, 502, 503, 504], true) && ($retryAfter === null || $retryAfter <= 2)) {
            $delay = max(1, $retryAfter ?? 1);
            $now = microtime(true);
            if ($this->deadline - $now > $delay + 1) {
                $this->enqueue(['attempt' => 1] + $request, $now + $delay);
                return;
            }
        }
        $this->advance($key, null, new HttpFailure($state->tooLarge ? 0 : $code, $state->tooLarge ? 'Metadata answer too large' : $state->error));
    }

    private function permits(string $url): bool
    {
        return self::allowed($url) || ($this->loopback && preg_match('~^http://127\.0\.0\.1:[0-9]+/~', $url) === 1);
    }

    /** A redirect's target as an absolute address, or null. */
    private static function resolve(string $from, string $location): ?string
    {
        if (preg_match('~^https?://~i', $location) === 1) {
            return $location;
        }
        if (str_starts_with($location, '/') && !str_starts_with($location, '//')
            && preg_match('~^(https?://[^/?#]+)~i', $from, $origin) === 1) {
            return $origin[1] . $location;
        }
        return null;
    }

    private function cached(string $url): ?string
    {
        try {
            $statement = $this->pdo->prepare('SELECT body FROM metadata_cache WHERE url = ? AND expires_at > ?');
            $statement->execute([$url, time()]);
            $body = $statement->fetchColumn();
            return $body === false || $body === null ? null : (string) $body;
        } catch (\PDOException) {
            return null;
        }
    }

    private function remember(string $url, string $body): void
    {
        try {
            $now = time();
            $insert = $this->pdo->prepare('INSERT OR REPLACE INTO metadata_cache (url, body, expires_at) VALUES (?, ?, ?)');
            $insert->bindValue(1, $url);
            $insert->bindValue(2, $body, PDO::PARAM_LOB);
            $insert->bindValue(3, $now + self::CACHE_SECONDS, PDO::PARAM_INT);
            $insert->execute();
            $this->pdo->prepare('DELETE FROM metadata_cache WHERE expires_at <= ? OR url NOT IN '
                . '(SELECT url FROM metadata_cache ORDER BY expires_at DESC LIMIT ' . self::CACHE_ROWS . ')')->execute([$now]);
        } catch (\PDOException) {
            // A busy database only means this answer is asked for again.
        }
    }
}

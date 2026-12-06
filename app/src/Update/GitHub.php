<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Version;

/**
 * The few addresses the updater asks for: the latest release's
 * releases.json and a release's ZIP, which github.com redirects to its file
 * storage, and the repository's list of releases on api.github.com when
 * releases.json can't be had. Only https addresses of GitHub are fetched,
 * redirects included, and every answer has a size limit.
 */
final class GitHub
{
    private const HOSTS = ['api.github.com', 'github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'];
    private const MAX_REDIRECTS = 5;

    /**
     * @param (\Closure(string, ?string): array{status: int, body?: string, headers?: array<string, string>})|null $fake
     *   tests answer each address here; with a path, the answer's body is written to that file
     */
    public function __construct(private readonly ?\Closure $fake = null)
    {
    }

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port']) && in_array(strtolower((string) ($parts['host'] ?? '')), self::HOSTS, true);
    }

    /**
     * A JSON or text answer.
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function get(string $url, int $maxBytes, int $seconds = 20): array
    {
        if ($this->fake !== null) {
            $answer = ($this->fake)($url, null);
            return ['status' => $answer['status'], 'body' => $answer['body'] ?? '', 'headers' => $answer['headers'] ?? []];
        }
        $body = '';
        $result = $this->fetch($url, $seconds, $maxBytes, static function (string $part) use (&$body): void {
            $body .= $part;
        });
        return $result + ['body' => $body];
    }

    /** Saves an answer to a file and returns its HTTP status. */
    public function download(string $url, string $path, int $maxBytes, int $seconds = 240): int
    {
        if ($this->fake !== null) {
            $answer = ($this->fake)($url, $path);
            return $answer['status'];
        }
        $file = @fopen($path, 'wb');
        if ($file === false) {
            throw new UpdateError('update_cannot_write', "Cannot write $path");
        }
        try {
            $result = $this->fetch($url, $seconds, $maxBytes, static function (string $part) use ($file, $path): void {
                if (fwrite($file, $part) !== strlen($part)) {
                    throw new UpdateError('update_cannot_write', "Cannot write $path");
                }
            });
        } finally {
            fclose($file);
        }
        return $result['status'];
    }

    /**
     * @param callable(string): void $write
     * @return array{status: int, headers: array<string, string>}
     */
    private function fetch(string $url, int $seconds, int $maxBytes, callable $write): array
    {
        if (!extension_loaded('curl')) {
            throw new UpdateError('update_needs_curl', 'Updating needs PHP\'s curl extension.', [], 503);
        }
        $deadline = microtime(true) + $seconds;
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            if (!self::allowed($url)) {
                throw new UpdateError('github_unreachable', 'An address outside GitHub was refused: ' . $url, [], 502);
            }
            $headers = [];
            $received = 0;
            $status = 0;
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => max(5, (int) ceil($deadline - microtime(true))),
                CURLOPT_USERAGENT => 'FolioreWeb/' . Version::VERSION . ' (+https://github.com/JohanKRS/foliore-web)',
                CURLOPT_HTTPHEADER => str_starts_with($url, 'https://api.github.com/')
                    ? ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']
                    : ['Accept: application/octet-stream'],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $data) use (&$received, &$status, $maxBytes, $write): int {
                    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                    if ($status >= 300 && $status < 400) {
                        return strlen($data); // a redirect's own body is not the answer
                    }
                    $received += strlen($data);
                    if ($received > $maxBytes) {
                        return 0; // stops the transfer
                    }
                    $write($data);
                    return strlen($data);
                },
            ]);
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($received > $maxBytes) {
                throw new UpdateError('release_damaged', 'The answer from GitHub is larger than expected.', [], 502);
            }
            if ($ok === false) {
                throw new UpdateError('github_unreachable', 'GitHub could not be reached: ' . $error, [], 502);
            }
            if ($status >= 300 && $status < 400 && isset($headers['location'])) {
                $url = $headers['location'];
                continue;
            }
            return ['status' => $status, 'headers' => $headers];
        }
        throw new UpdateError('github_unreachable', 'Too many redirects from GitHub.', [], 502);
    }
}

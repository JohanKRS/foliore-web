<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Metadata\Fetcher;

/**
 * Downloads a cover that a web search found (or, with a larger limit, a
 * book's file for replace_file in the MCP). The address came from a web
 * page, so unlike the app on a phone, this server only goes to public
 * addresses: HTTPS on port 443, a host that resolves to a public IPv4
 * address (pinned for the connection), each redirect checked again.
 */
final class CoverDownload
{
    public const MAX_BYTES = 12 * 1024 * 1024;
    private const ACCEPT = 'image/jpeg,image/png,image/webp;q=0.9,image/*;q=0.5';
    private const MAX_REDIRECTS = 4;

    /**
     * @param (\Closure(string): ?string)|null $fake tests answer each address here
     * @param int $maxBytes the largest file taken (a book's EPUB is larger than a cover)
     * @param string $accept what is asked for
     */
    public function __construct(
        private readonly ?\Closure $fake = null,
        private readonly int $maxBytes = self::MAX_BYTES,
        private readonly string $accept = self::ACCEPT,
        private readonly int $timeout = 20,
    ) {
    }

    /** The image's bytes, or null when the address is not allowed or the download failed. */
    public function get(string $url): ?string
    {
        if (!self::allowedAddress($url)) {
            return null;
        }
        if ($this->fake !== null) {
            return ($this->fake)($url);
        }
        if (!extension_loaded('curl')) {
            return null;
        }
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $ip = self::publicAddress($host);
            if ($ip === null) {
                return null;
            }
            [$status, $location, $bytes] = $this->request($url, $host, $ip);
            if ($status >= 300 && $status < 400 && $location !== null) {
                $url = self::resolve($url, $location);
                if ($url === null || !self::allowedAddress($url)) {
                    return null;
                }
                continue;
            }
            return $status >= 200 && $status < 300 && $bytes !== null && $bytes !== '' ? $bytes : null;
        }
        return null;
    }

    /** HTTPS, no user, no port other than 443, a host name or a public IPv4 address. */
    public static function allowedAddress(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443) || strlen($url) > 2048) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || str_starts_with($host, '[') || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublic($host);
        }
        return str_contains($host, '.') && !str_ends_with($host, '.localhost') && $host !== 'localhost';
    }

    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip) !== 1; // shared address space, 100.64.0.0/10
    }

    /** The first address of the host, only when every address it has is public. */
    private static function publicAddress(string $host): ?string
    {
        $host = strtolower($host);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublic($host) ? $host : null;
        }
        $addresses = @gethostbynamel($host);
        if (!is_array($addresses) || $addresses === []) {
            return null;
        }
        foreach ($addresses as $address) {
            if (!self::isPublic($address)) {
                return null;
            }
        }
        return $addresses[0];
    }

    /** @return array{0: int, 1: ?string, 2: ?string} status, Location, body */
    private function request(string $url, string $host, string $ip): array
    {
        $body = '';
        $tooLarge = false;
        $maxBytes = $this->maxBytes;
        $location = null;
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: ' . $this->accept],
            CURLOPT_USERAGENT => Fetcher::userAgent(),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE => [$host . ':443:' . $ip],
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($tooLarge || ($ok === false && ($status < 300 || $status >= 400))) {
            return [0, null, null];
        }
        return [$status, $location, $body];
    }

    private static function resolve(string $base, string $location): ?string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }
        if (str_starts_with($location, '/')) {
            return 'https://' . $parts['host'] . $location;
        }
        $path = (string) ($parts['path'] ?? '/');
        return 'https://' . $parts['host'] . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Http;

final class Request
{
    public const MAX_JSON_BYTES = 1_048_576;
    public const MAX_BINARY_BYTES = 8 * 1_048_576;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $server
     * @param array<string, string> $cookies
     * @param bool $internal made by the server itself (a background job, an assistant's tool), never by a browser:
     *   only such a request may use an assistant's access (see Api\Guard::currentSession)
     */
    public function __construct(
        public readonly string $method,
        public readonly array $query,
        public readonly array $server,
        public readonly array $cookies,
        private readonly string $body = '',
        private readonly bool $oversized = false,
        public readonly bool $internal = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $body = '';
        $oversized = false;
        if ($method === 'POST') {
            $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
            $binary = str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'application/octet-stream');
            $limit = $binary ? self::MAX_BINARY_BYTES : self::MAX_JSON_BYTES;
            if ($length > $limit) {
                $oversized = true;
            } else {
                $body = (string) file_get_contents('php://input', false, null, 0, $limit + 1);
            }
        }
        return new self($method, $_GET, $_SERVER, array_map('strval', $_COOKIE), $body, $oversized);
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if ($name === 'Content-Type') {
            $key = 'CONTENT_TYPE';
        }
        $value = $this->server[$key] ?? null;
        return $value === null ? null : (string) $value;
    }

    /** The body as it came, for a request that runs again in the background (see Background\Jobs). */
    public function rawBody(): string
    {
        return $this->body;
    }

    /** The raw body of a file upload. */
    public function binary(): string
    {
        if ($this->oversized || strlen($this->body) > self::MAX_BINARY_BYTES) {
            throw new HttpError(413, 'payload_too_large');
        }
        return $this->body;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        if ($this->oversized || strlen($this->body) > self::MAX_JSON_BYTES) {
            throw new HttpError(413, 'payload_too_large');
        }
        if ($this->body === '') {
            return [];
        }
        try {
            $data = json_decode($this->body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpError(400, 'invalid_json');
        }
        if (!is_array($data)) {
            throw new HttpError(400, 'invalid_json');
        }
        return $data;
    }

    public function route(): ?string
    {
        $route = $this->query['api'] ?? null;
        return is_string($route) ? $route : null;
    }

    /** The visitor's address as the web server saw it. Proxy headers are not trusted. */
    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string
    {
        return mb_substr((string) ($this->server['HTTP_USER_AGENT'] ?? ''), 0, 255);
    }

    public function isHttps(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        // Common on shared hosting behind a TLS proxy. Used only to mark cookies Secure.
        return strtolower((string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public function host(): string
    {
        return strtolower((string) ($this->server['HTTP_HOST'] ?? ''));
    }

    /** The URL path of the folder Foliore is installed in, always ending in "/". */
    public function basePath(): string
    {
        $script = str_replace('\\', '/', (string) ($this->server['SCRIPT_NAME'] ?? '/index.php'));
        $directory = rtrim(dirname($script), '/');
        return $directory . '/';
    }

    /** True when the address is a loopback or private network one (used to soften the HTTPS warning). */
    public function isLocalNetwork(): bool
    {
        $host = preg_replace('/:\d+$/', '', trim($this->host(), '[]')) ?? '';
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.localhost') || str_ends_with($host, '.lan')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}

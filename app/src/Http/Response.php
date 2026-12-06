<?php

declare(strict_types=1);

namespace Foliore\Http;

final class Response
{
    /** The version this server runs, on every JSON answer. */
    public const VERSION_HEADER = 'X-Foliore-Version';

    /** @var array<string, string> */
    public array $headers = [];
    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public array $cookies = [];
    /** @var (\Closure(callable(string): void): void)|null writes the body in parts, for large files */
    public ?\Closure $stream = null;
    /** @var (\Closure(): void)|null work that goes on once the answer is sent (see Background\Jobs) */
    public ?\Closure $after = null;

    public function __construct(
        public int $status = 200,
        public string $body = '',
        string $contentType = 'text/plain; charset=utf-8',
    ) {
        $this->headers['Content-Type'] = $contentType;
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $response = new self(
            $status,
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'application/json; charset=utf-8',
        );
        $response->headers['Cache-Control'] = 'no-store';
        // A page opened before an update learns from any answer that the server runs another version (assets/js/version.js).
        $response->headers[self::VERSION_HEADER] = \Foliore\Version::VERSION;
        return $response;
    }

    public static function error(HttpError $error): self
    {
        $payload = ['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()] + $error->details];
        $response = self::json($payload, $error->status);
        if (isset($error->details['retryAfter'])) {
            $response->headers['Retry-After'] = (string) $error->details['retryAfter'];
        }
        return $response;
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, 'text/html; charset=utf-8');
    }

    /**
     * A file sent in parts as $write produces them, so a large book is never
     * held in memory. $download names the file the browser saves.
     *
     * @param \Closure(callable(string): void): void $write
     */
    public static function stream(\Closure $write, string $contentType, ?string $download = null, ?int $length = null): self
    {
        $response = new self(200, '', $contentType);
        $response->stream = $write;
        if ($length !== null) {
            $response->headers['Content-Length'] = (string) $length;
        }
        if ($download !== null) {
            $fallback = preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $download) ?? 'book.epub';
            $response->headers['Content-Disposition'] = 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($download);
        }
        return $response;
    }

    /** The whole body, running the stream if there is one (for tests). */
    public function output(): string
    {
        if ($this->stream === null) {
            return $this->body;
        }
        $body = '';
        ($this->stream)(static function (string $part) use (&$body): void {
            $body .= $part;
        });
        return $body;
    }

    /** @param array<string, mixed> $options */
    public function cookie(string $name, string $value, array $options): self
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
        return $this;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            header_remove('X-Powered-By');
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            foreach ($this->cookies as $cookie) {
                setcookie($cookie['name'], $cookie['value'], $cookie['options']);
            }
        }
        if ($this->stream === null) {
            echo $this->body;
            if ($this->after !== null) {
                ($this->after)();
            }
            return;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ($this->stream)(static function (string $part): void {
            echo $part;
            flush();
        });
    }
}

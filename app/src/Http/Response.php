<?php

declare(strict_types=1);

namespace Foliore\Http;

final class Response
{
    /** @var array<string, string> */
    public array $headers = [];
    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public array $cookies = [];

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
        echo $this->body;
    }
}

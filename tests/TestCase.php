<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Http\Request;
use Foliore\Http\Response;

abstract class TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    public function setUp(): void
    {
    }

    public function tearDown(): void
    {
        foreach ($this->temporary as $dir) {
            self::removeTree($dir);
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(($message !== '' ? "$message: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertTrue(bool $condition, string $message = 'expected true'): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    protected function assertFalse(bool $condition, string $message = 'expected false'): void
    {
        $this->assertTrue(!$condition, $message);
    }

    /** @param class-string<\Throwable> $class */
    protected function assertThrows(string $class, callable $work, ?string $message = null): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $error) {
            if (!$error instanceof $class) {
                throw new \RuntimeException("expected $class, got " . get_class($error) . ': ' . $error->getMessage());
            }
            if ($message !== null && $error->getMessage() !== $message) {
                throw new \RuntimeException("expected message '$message', got '" . $error->getMessage() . "'");
            }
            return $error;
        }
        throw new \RuntimeException("expected $class to be thrown");
    }

    protected function temporaryDir(): string
    {
        $dir = sys_get_temp_dir() . '/foliore-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->temporary[] = $dir;
        return $dir;
    }

    /**
     * A throwaway copy of the site: its own config.php and data folder, with
     * the real code linked in.
     */
    protected function temporarySite(): string
    {
        $root = $this->temporaryDir();
        symlink(dirname(__DIR__) . '/app', $root . '/app');
        return $root;
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     */
    protected function request(App $app, string $method, string $route, ?array $json = null, array $cookies = [], array $headers = [], string $ip = '203.0.113.7'): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REMOTE_ADDR' => $ip,
            'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/library/index.php',
            'HTTPS' => 'on',
            'HTTP_USER_AGENT' => 'FolioreTest',
        ];
        if ($method === 'POST') {
            $server['CONTENT_TYPE'] = 'application/json';
            $server['HTTP_X_FOLIORE_REQUEST'] = '1';
        }
        foreach ($headers as $name => $value) {
            $key = $name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            if ($value === '') {
                unset($server[$key]);
            } else {
                $server[$key] = $value;
            }
        }
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        return $app->handle(new Request($method, ['api' => $route], $server, $cookies, $body));
    }

    /** @return array<string, mixed> */
    protected static function body(Response $response): array
    {
        return json_decode($response->body, true, 32, JSON_THROW_ON_ERROR);
    }

    protected static function errorCode(Response $response): ?string
    {
        return self::body($response)['error']['code'] ?? null;
    }

    protected static function cookieValue(Response $response, string $name): ?string
    {
        foreach ($response->cookies as $cookie) {
            if ($cookie['name'] === $name) {
                return $cookie['value'];
            }
        }
        return null;
    }

    public static function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}

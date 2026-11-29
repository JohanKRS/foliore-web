<?php

declare(strict_types=1);

namespace Foliore\Tests;

/**
 * Runs a copy of the site under PHP's built-in server with tools/dev-router.php
 * and checks it over real HTTP: headers, cookies and the files that must
 * never be served.
 */
final class ServerTest extends TestCase
{
    /** @var resource|null */
    private $process = null;
    private string $base = '';

    public function setUp(): void
    {
        if (!function_exists('proc_open')) {
            throw new \RuntimeException('proc_open is disabled; cannot run the server test');
        }
        $root = $this->temporaryDir();
        $source = dirname(__DIR__);
        foreach (['app', 'assets', 'tools', 'data'] as $dir) {
            self::copyTree("$source/$dir", "$root/$dir");
        }
        copy("$source/index.php", "$root/index.php");
        $port = self::freePort();
        $this->base = "http://127.0.0.1:$port";
        $command = [PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tools/dev-router.php"];
        $this->process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('The built-in server did not start');
    }

    public function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        parent::tearDown();
    }

    public function testServesThePageWithSecurityHeaders(): void
    {
        [$status, $headers, $body] = $this->fetch('GET', '/');
        $this->assertSame(200, $status);
        $this->assertTrue(str_contains($headers['content-security-policy'] ?? '', "frame-ancestors 'none'"));
        $this->assertSame('nosniff', $headers['x-content-type-options'] ?? null);
        $this->assertFalse(isset($headers['x-powered-by']));
        $this->assertTrue(str_contains($body, '<div id="app"'));

        [$status, $headers] = $this->fetch('GET', '/assets/js/main.js');
        $this->assertSame(200, $status);
        $this->assertTrue(str_starts_with($headers['content-type'] ?? '', 'text/javascript'));
    }

    public function testPrivateFilesAreNeverServed(): void
    {
        $this->install();
        foreach (['/data/probe.txt', '/data/foliore.sqlite', '/data/', '/app/src/App.php', '/app/migrations/001_initial.sql', '/config.php', '/tools/dev-router.php', '/assets/../config.php'] as $path) {
            [$status, , $body] = $this->fetch('GET', $path);
            $this->assertTrue($status === 403 || $status === 404, "$path answered $status");
            $this->assertFalse(str_contains($body, 'secret_key'), "$path leaked config.php");
            $this->assertFalse(str_contains($body, 'SQLite format'), "$path leaked the database");
        }
    }

    public function testInstallSetsAStrictCookie(): void
    {
        [$status, $headers] = $this->install();
        $this->assertSame(200, $status);
        $cookie = $headers['set-cookie'] ?? '';
        $this->assertTrue(str_starts_with($cookie, 'foliore_session='));
        $this->assertTrue(stripos($cookie, 'HttpOnly') !== false, $cookie);
        $this->assertTrue(stripos($cookie, 'SameSite=Strict') !== false, $cookie);
        [$status, , $body] = $this->fetch('GET', '/index.php?api=state');
        $this->assertSame(200, $status);
        $this->assertTrue(json_decode($body, true)['installed']);
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private function install(): array
    {
        return $this->fetch('POST', '/index.php?api=install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function fetch(string $method, string $path, ?array $json = null): array
    {
        $headers = "Accept: */*\r\n";
        $content = '';
        if ($json !== null) {
            $content = json_encode($json, JSON_THROW_ON_ERROR);
            $headers .= "Content-Type: application/json\r\nX-Foliore-Request: 1\r\n";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $content,
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $body = (string) file_get_contents($this->base . $path, false, $context);
        /** @var list<string> $http_response_header */
        $status = (int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0);
        $parsed = [];
        foreach (array_slice($http_response_header, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower(trim($name))] = trim($value);
        }
        return [$status, $parsed, $body];
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No free port');
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }

    private static function copyTree(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            is_dir("$from/$entry") ? self::copyTree("$from/$entry", "$to/$entry") : copy("$from/$entry", "$to/$entry");
        }
    }
}

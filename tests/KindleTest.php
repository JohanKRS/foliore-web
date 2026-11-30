<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Kindle\Credentials;
use Foliore\Kindle\KindleSettings;
use Foliore\Kindle\MessageLimits;
use Foliore\Kindle\MimeMessage;
use Foliore\Kindle\SendResult;
use Foliore\Kindle\SmtpClient;
use Foliore\Security\LibraryKey;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;
use Foliore\Storage\Settings;

final class KindleTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';
    /** @var array{pem: string, cert: string}|null */
    private static ?array $certificate = null;

    public function testMessageCarriesTheFilesIntact(): void
    {
        $dir = $this->temporaryDir();
        $first = $dir . '/first.epub';
        $second = $dir . '/second.epub';
        file_put_contents($first, random_bytes(57 * 1024 * 2 + 31));
        file_put_contents($second, ".starts with a dot\n" . random_bytes(1000));
        $longName = str_repeat('Memórias Póstumas de Brás Cubas ', 12) . '.epub';
        $message = '';
        MimeMessage::write(static function (string $part) use (&$message): void {
            $message .= $part;
        }, 'me@example.org', 'reader@kindle.com', "Send to Kindle: Dom\r\nCasmurro", 'EPUB prepared by Foliore.', [
            ['path' => $first, 'name' => 'Machado de Assis - Dom Casmurro.epub'],
            ['path' => $second, 'name' => $longName],
        ], $this->now);

        $this->assertTrue(str_contains($message, "From: <me@example.org>\r\nTo: <reader@kindle.com>\r\n"));
        $this->assertTrue(str_contains($message, 'Date: Fri, 15 Jan 2027 08:00:00 +0000'));
        preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/', $message, $words);
        $this->assertSame('Send to Kindle: Dom Casmurro', implode('', array_map('base64_decode', $words[1])));
        foreach (explode("\r\n", $message) as $line) {
            $this->assertTrue(strlen($line) <= 998, 'a line is longer than SMTP allows');
        }
        $this->assertTrue(str_contains($message, "filename*=UTF-8''Machado%20de%20Assis%20-%20Dom%20Casmurro.epub"));
        $this->assertTrue(str_contains($message, "filename*0*=UTF-8''"), 'long names use RFC 2231 continuations');

        preg_match('/boundary="([^"]+)"/', $message, $boundary);
        $parts = explode('--' . $boundary[1], $message);
        $this->assertSame(5, count($parts), 'preamble, text, two files and the end');
        $decoded = [];
        foreach ([2, 3] as $index) {
            [, $body] = explode("\r\n\r\n", $parts[$index], 2);
            $decoded[] = base64_decode(str_replace("\r\n", '', $body), true);
        }
        $this->assertSame(file_get_contents($first), $decoded[0]);
        $this->assertSame(file_get_contents($second), $decoded[1]);
        $this->assertFalse(MimeMessage::validAddress('a@b@c'));
        $this->assertFalse(MimeMessage::validAddress("me@example.org>\r\nRCPT TO:<x@y"));
    }

    public function testLimits(): void
    {
        $limits = MessageLimits::smtp();
        $this->assertTrue($limits->accepts([10_000_000]));
        $this->assertFalse($limits->accepts([18_000_000]), 'base64 makes it larger than 24 MB');
        $this->assertTrue($limits->accepts([6_000_000, 6_000_000]));
        $this->assertFalse($limits->accepts([9_000_000, 9_000_000]));
        $this->assertFalse($limits->accepts([]));
        $this->assertFalse($limits->accepts(array_fill(0, 26, 1000)));
        $this->assertFalse($limits->accepts([0]));
    }

    public function testSettingsSealThePassword(): void
    {
        [$app] = $this->installed();
        $key = LibraryKey::generate();
        $settings = new KindleSettings($app->settings());
        $this->assertFalse($settings->status()['ready']);
        $this->assertFalse($settings->saveEmail('not an address'));
        $this->assertTrue($settings->saveEmail(' reader@kindle.com '));
        $this->assertFalse($settings->saveSmtp('me@example.org', 'smtp.example.org/x', 587, 'me', 'secret', $key->publicKey));
        $this->assertFalse($settings->saveSmtp('me@example.org', 'smtp.example.org', 70000, 'me', 'secret', $key->publicKey));
        $this->assertFalse($settings->saveSmtp('me@example.org', 'smtp.example.org', 587, 'me', '', $key->publicKey), 'a first save needs a password');
        $this->assertTrue($settings->saveSmtp('me@example.org', 'SMTP.Example.org', 587, 'me', 'app password 123', $key->publicKey));
        $status = $settings->status();
        $this->assertSame('smtp.example.org', $status['smtpHost']);
        $this->assertTrue($status['ready']);
        $stored = (string) (new Settings($app->pdo()))->get('kindle.smtp.password');
        $this->assertFalse(str_contains($stored, 'app password'));
        $this->assertSame('app password 123', $settings->credentials($key)?->smtpPassword);
        $this->assertSame(null, $settings->credentials(LibraryKey::generate()), 'another key cannot open it');

        $this->assertTrue($settings->saveSmtp('me@example.org', 'smtp.example.org', 465, 'me', '', $key->publicKey), 'an empty password keeps the saved one');
        $this->assertSame('app password 123', $settings->credentials($key)?->smtpPassword);
        $this->assertSame(465, $settings->credentials($key)?->smtpPort);
        $settings->clearSmtp();
        $this->assertFalse($settings->status()['hasSmtpPassword']);
        $this->assertSame(null, $settings->credentials($key));
    }

    public function testSendsThroughTheApi(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Dom Casmurro', 'authors' => ['Machado de Assis']]));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Iracema', 'authors' => ['José de Alencar'], 'text' => 'Verdes mares bravios', 'identifier' => 'urn:uuid:22222222-1234-4123-8123-123456789abc']));

        $missing = $this->request($app, 'POST', 'kindle/send', ['ids' => [$first]], $cookies, $csrf);
        $this->assertSame(409, $missing->status, $missing->body);
        $this->assertSame(400, $this->request($app, 'POST', 'kindle/email', ['email' => 'nope'], $cookies, $csrf)->status);
        $this->assertSame(200, $this->request($app, 'POST', 'kindle/email', ['email' => 'reader@kindle.com'], $cookies, $csrf)->status);

        $server = $this->startServer('ok');
        $saved = $this->request($app, 'POST', 'kindle/smtp', [
            'sender' => 'me@example.org', 'host' => '127.0.0.1', 'port' => (string) $server['port'], 'username' => 'me@example.org', 'password' => 'app-password',
        ], $cookies, $csrf);
        $this->assertSame(200, $saved->status, $saved->body);
        $status = self::body($saved)['kindle'];
        $this->assertTrue($status['ready']);
        $this->assertFalse(array_key_exists('smtpPassword', $status));
        $this->assertFalse(str_contains($saved->body, 'app-password'));

        $prepared = self::body($this->request($app, 'POST', 'kindle/prepare', ['id' => $first, 'pending' => []], $cookies, $csrf));
        $this->assertSame(['outcome' => 'ready', 'flushFirst' => false], $prepared);
        $prepared = self::body($this->request($app, 'POST', 'kindle/prepare', ['id' => $second, 'pending' => [$first]], $cookies, $csrf));
        $this->assertSame(['outcome' => 'ready', 'flushFirst' => false], $prepared);

        $app->smtpClient = $this->client();
        $sent = $this->request($app, 'POST', 'kindle/send', ['ids' => [$first, $second]], $cookies, $csrf);
        $this->assertSame(200, $sent->status, $sent->body);
        $this->assertSame('sent', self::body($sent)['result']['result'], $sent->body);
        $record = $this->finish($server);
        $this->assertTrue($record['tls'], 'the password goes after STARTTLS');
        $this->assertSame('me@example.org', $record['username']);
        $this->assertSame('app-password', $record['password']);
        $this->assertTrue(str_contains((string) $record['message'], 'Machado de Assis - Dom Casmurro.epub'));
        $this->assertTrue(str_contains((string) $record['message'], 'Jos%C3%A9%20de%20Alencar%20-%20Iracema.epub'));
        preg_match_all('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/', (string) $record['message'], $words);
        $this->assertSame('Foliore: 2 books', implode('', array_map('base64_decode', $words[1])));

        $book = self::body($this->request($app, 'GET', 'books/get', null, $cookies, [], '203.0.113.7', ['id' => $first]))['book'];
        $this->assertTrue($book['lastExportedAt'] !== null, 'sending exports the book, as in the app');
    }

    public function testFailuresSayWhere(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $book = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'Hamlet', 'authors' => ['William Shakespeare']]));
        $this->request($app, 'POST', 'kindle/email', ['email' => 'reader@kindle.com'], $cookies, $csrf);
        $this->request($app, 'POST', 'kindle/prepare', ['id' => $book, 'pending' => []], $cookies, $csrf);

        foreach ([
            ['auth-fail', 'failed', 'auth', true],
            ['no-starttls', 'failed', 'tls', true],
            ['drop-during-data', 'unknown', 'connect', true],
            ['reject-message', 'failed', 'rejected', true],
            ['ok', 'failed', 'tls', false],
        ] as [$mode, $result, $reason, $trusted]) {
            $server = $this->startServer($mode);
            $this->request($app, 'POST', 'kindle/smtp', [
                'sender' => 'me@example.org', 'host' => '127.0.0.1', 'port' => $server['port'], 'username' => 'me', 'password' => 'secret',
            ], $cookies, $csrf);
            $app->smtpClient = $trusted ? $this->client() : new SmtpClient(['peer_name' => 'localhost'], 5);
            $response = self::body($this->request($app, 'POST', 'kindle/send', ['ids' => [$book]], $cookies, $csrf))['result'];
            $record = $this->finish($server);
            $this->assertSame($result, $response['result'], $mode);
            $this->assertSame($reason, $response['reason'], $mode);
            if ($mode === 'auth-fail') {
                $this->assertTrue(str_contains((string) $response['detail'], 'not accepted'));
            }
            if ($mode === 'no-starttls' || !$trusted) {
                $this->assertSame(null, $record['password'], "$mode: no password without verified TLS");
            }
        }
    }

    public function testOnlyStartTlsOrImplicitTls(): void
    {
        $server = $this->startServer('no-starttls');
        $result = $this->client()->send(new Credentials('reader@kindle.com', 'me@example.org', '127.0.0.1', $server['port'], 'me', 'secret'), 'Subject', 'Body', [
            ['path' => $this->makeEpub(), 'name' => 'book.epub'],
        ], $this->now);
        $record = $this->finish($server);
        $this->assertSame(SendResult::FAILED, $result->result);
        $this->assertSame(['EHLO'], $record['commands']);
    }

    private function client(): SmtpClient
    {
        return new SmtpClient(['cafile' => self::certificate()['cert'], 'peer_name' => 'localhost'], 5);
    }

    /** @return array{port: int, process: resource, record: string, pipes: array<int, resource>} */
    private function startServer(string $mode): array
    {
        $record = $this->temporaryDir() . '/record.json';
        $process = proc_open([PHP_BINARY, __DIR__ . '/fake-smtp.php', $mode, self::certificate()['pem'], $record], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'the fake SMTP server starts');
        $port = (int) fgets($pipes[1]);
        if ($port === 0) {
            throw new \RuntimeException('The fake SMTP server did not start: ' . stream_get_contents($pipes[2]));
        }
        return ['port' => $port, 'process' => $process, 'record' => $record, 'pipes' => $pipes];
    }

    /** @return array{commands: list<string>, username: ?string, password: ?string, tls: bool, message: ?string} */
    private function finish(array $server): array
    {
        fclose($server['pipes'][1]);
        fclose($server['pipes'][2]);
        proc_close($server['process']);
        return json_decode((string) file_get_contents($server['record']), true);
    }

    /** A self-signed certificate for "localhost", made once. @return array{pem: string, cert: string} */
    private static function certificate(): array
    {
        if (self::$certificate === null) {
            $dir = sys_get_temp_dir() . '/foliore-smtp-' . bin2hex(random_bytes(6));
            mkdir($dir);
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $request = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
            $certificate = openssl_csr_sign($request, null, $key, 2, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
            openssl_x509_export($certificate, $certPem);
            openssl_pkey_export($key, $keyPem);
            file_put_contents($dir . '/cert.pem', $certPem);
            file_put_contents($dir . '/server.pem', $certPem . $keyPem);
            register_shutdown_function(static function () use ($dir): void {
                @unlink($dir . '/cert.pem');
                @unlink($dir . '/server.pem');
                @rmdir($dir);
            });
            self::$certificate = ['pem' => $dir . '/server.pem', 'cert' => $dir . '/cert.pem'];
        }
        return self::$certificate;
    }

    private function app(): App
    {
        return new App($this->root, fn (): int => $this->now);
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>} */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        @mkdir($this->root . '/assets');
        symlink(dirname(__DIR__) . '/assets/i18n', $this->root . '/assets/i18n');
        $app = $this->app();
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [$app, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    private function upload(App $app, array $cookies, array $csrf, string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $id = self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result']['bookId'];
    }
}

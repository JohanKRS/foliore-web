<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Http\Response;
use Foliore\Security\DeviceCodes;
use Foliore\Security\LoginThrottle;
use Foliore\Security\Sessions;
use Foliore\Storage\Database;

/**
 * Reading devices (Foliore for Kindle, docs/devices.md): signing in with the
 * code Settings shows or with the password, the list in Settings, what a
 * device's token may do, and the library a device keeps a copy of.
 */
final class DevicesTest extends TestCase
{
    private int $now = 1_800_000_000;

    public function testACodeFromSettingsSignsInADevice(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $this->assertSame(['devices' => [], 'code' => null, 'address' => 'books.example.org/library'], self::body($call('GET', 'devices')));

        $made = self::body($call('POST', 'devices/code', []))['code'];
        $code = $made['value'];
        $this->assertTrue(preg_match('/^[0-9]{6}$/', $code) === 1, $code);
        $this->assertSame(($this->now + DeviceCodes::LIFETIME) * 1000, $made['expiresAt']);
        // Settings shows it again only as a code still waiting, without its digits.
        $this->assertSame(['expiresAt' => $made['expiresAt']], self::body($call('GET', 'devices'))['code']);
        // Neither the code nor the key it opens is kept as it is.
        $stored = (string) Database::open($app->config()->databasePath())->query('SELECT code_hash || vault_key FROM device_code')->fetchColumn();
        $this->assertFalse(str_contains($stored, $code));

        // The device types it (spaces are fine) and gets a token of its own; the password never goes there.
        $this->now += 40;
        $signedIn = $this->request($app, 'POST', 'auth/device', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3), 'name' => "  Kindle\nColorsoft "], [], [], '198.51.100.20');
        $this->assertSame(200, $signedIn->status, $signedIn->body);
        $device = self::body($signedIn);
        $token = $device['token'];
        $this->assertTrue(preg_match('/^fdev_[a-f0-9]{64}$/', $token) === 1, $token);
        $this->assertSame(['Kindle Colorsoft', 'admin'], [$device['device']['name'], $device['account']['username']]);
        $this->assertSame(null, self::body($call('GET', 'devices'))['code'], 'a code works once');
        $this->assertSame('wrong_device_code', self::errorCode($this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Other'], [], [], '198.51.100.21')));
        $stored = (string) Database::open($app->config()->databasePath())->query("SELECT id_hash || vault_key FROM sessions WHERE kind = 'device'")->fetchColumn();
        $this->assertFalse(str_contains($stored, substr($token, 5)));

        // In the header, it reads the library and keeps the reading in step, without a CSRF token.
        $this->now += 30;
        $this->assertSame(200, $this->device($app, $token, 'GET', 'device/library')->status);
        $this->assertSame(200, $this->device($app, $token, 'GET', 'books', null, [], true)->status, 'or in X-Foliore-Device');
        $listed = self::body($call('GET', 'devices'))['devices'];
        $this->assertSame([[$device['device']['id'], 'Kindle Colorsoft', ($this->now - 30) * 1000, $this->now * 1000]],
            array_map(static fn (array $d): array => [$d['id'], $d['name'], $d['createdAt'], $d['lastUsedAt']], $listed));

        // Settings can give it a name of its own, to tell two of the same model apart.
        $renamed = self::body($call('POST', 'devices/rename', ['id' => $device['device']['id'], 'name' => "  Kindle\n da sala "]))['devices'];
        $this->assertSame('Kindle da sala', $renamed[0]['name']);
        $this->assertSame('invalid_field', self::errorCode($call('POST', 'devices/rename', ['id' => $device['device']['id'], 'name' => ' '])));
        $this->assertSame('device_not_found', self::errorCode($call('POST', 'devices/rename', ['id' => 'ffffffffffffffff', 'name' => 'Other'])));
        $this->assertSame(200, $this->device($app, $token, 'GET', 'device/library')->status, 'and it stays signed in');

        // It changes no book and no setting, and makes no codes.
        foreach ([['POST', 'books/update'], ['POST', 'books/trash'], ['GET', 'settings'], ['POST', 'devices/code'], ['GET', 'devices'], ['POST', 'devices/rename'], ['POST', 'mcp/token'], ['POST', 'ai/key']] as [$method, $route]) {
            $refused = $this->device($app, $token, $method, $route, $method === 'POST' ? [] : null);
            $this->assertSame([403, 'not_for_devices'], [$refused->status, self::errorCode($refused)], $route);
        }

        // A device's token signs in no browser, and a browser's token is no device's.
        $this->assertSame(401, $this->request($app, 'GET', 'books', null, [Sessions::COOKIE => substr($token, 5)])->status);
        $this->assertSame(401, $this->device($app, 'fdev_' . $cookies[Sessions::COOKIE], 'GET', 'books')->status);
        $this->assertFalse(self::body($this->request($app, 'GET', 'state', null, [Sessions::COOKIE => substr($token, 5)]))['authenticated']);

        // Browsers don't count it, and signing them out leaves it.
        $this->assertSame(1, self::body($call('GET', 'settings'))['sessions']);
        $this->assertSame(200, $call('POST', 'auth/logout-others', [])->status);
        $this->assertSame(200, $this->device($app, $token, 'GET', 'books')->status);

        // Signed out in Settings, it stops at once.
        $this->assertSame('device_not_found', self::errorCode($call('POST', 'devices/sign-out', ['id' => 'ffffffffffffffff'])));
        $this->assertSame([], self::body($call('POST', 'devices/sign-out', ['id' => $device['device']['id']]))['devices']);
        $this->assertSame('device_revoked', self::errorCode($this->device($app, $token, 'GET', 'device/library')));
        $this->assertSame('not_signed_in', self::errorCode($this->device($app, 'fdev_' . str_repeat('0', 64), 'GET', 'device/library')));
        $this->assertSame(401, $this->device($app, $token, 'GET', 'books')->status);
    }

    public function testACodeStopsAfterWrongGuessesOrTenMinutes(): void
    {
        [$app, , , $call] = $this->installed();
        $code = self::body($call('POST', 'devices/code', []))['code']['value'];
        $wrong = $code === '000000' ? '111111' : '000000';
        // From many addresses, so that no address waits: the code counts them all.
        for ($i = 0; $i < DeviceCodes::MAX_FAILURES; $i++) {
            $this->assertSame('wrong_device_code', self::errorCode($this->request($app, 'POST', 'auth/device', ['code' => $wrong, 'name' => 'Kindle'], [], [], '198.51.100.' . (50 + $i))));
        }
        $this->assertSame('wrong_device_code', self::errorCode($this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Kindle'], [], [], '198.51.100.99')));
        $this->assertSame(null, self::body($call('GET', 'devices'))['code']);

        // A new code replaces it; it works for ten minutes.
        $code = self::body($call('POST', 'devices/code', []))['code']['value'];
        $this->now += DeviceCodes::LIFETIME;
        $this->assertSame('wrong_device_code', self::errorCode($this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Kindle'], [], [], '198.51.100.98')));

        // One address that keeps guessing waits, as on the sign-in page.
        $code = self::body($call('POST', 'devices/code', []))['code']['value'];
        for ($i = 0; $i < LoginThrottle::FREE_FAILURES; $i++) {
            $this->request($app, 'POST', 'auth/device', ['code' => 'nope', 'name' => 'Kindle'], [], [], '198.51.100.7');
        }
        $blocked = $this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Kindle'], [], [], '198.51.100.7');
        $this->assertSame(429, $blocked->status);
        // Closing the code in Settings ends it.
        $this->assertSame(null, self::body($call('POST', 'devices/code-cancel', []))['code']);
        $this->assertSame('wrong_device_code', self::errorCode($this->request($app, 'POST', 'auth/device', ['code' => $code, 'name' => 'Kindle'], [], [], '198.51.100.97')));
    }

    public function testThePasswordSignsInADeviceToo(): void
    {
        [$app, , , $call] = $this->installed();
        $this->assertSame('wrong_password', self::errorCode($this->request($app, 'POST', 'auth/device', ['username' => 'admin', 'password' => 'wrong', 'name' => 'Kindle'])));
        $this->assertSame('device_sign_in_required', self::errorCode($this->request($app, 'POST', 'auth/device', ['name' => 'Kindle'])));
        $device = self::body($this->request($app, 'POST', 'auth/device', ['username' => 'Admin', 'password' => 'correct horse battery', 'name' => str_repeat('K', 80)]));
        $this->assertSame(str_repeat('K', 64), $device['device']['name']);
        $this->assertSame(200, $this->device($app, $device['token'], 'GET', 'device/library')->status);
        $this->assertSame(1, count(self::body($call('GET', 'devices'))['devices']));
    }

    public function testTheLibraryOfADevice(): void
    {
        [$app, $cookies, $csrf, $call] = $this->installed();
        $first = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'O Mapa', 'authors' => ['Ada Lovelace'], 'description' => 'Um mapa.', 'text' => str_repeat('Era uma vez um mapa. ', 40)]));
        $second = $this->upload($app, $cookies, $csrf, $this->makeEpub(['title' => 'A Bússola', 'identifier' => 'urn:uuid:22222222-1234-4123-8123-123456789abc', 'cover' => false]));
        $token = self::body($this->request($app, 'POST', 'auth/device', ['username' => 'admin', 'password' => 'correct horse battery', 'name' => 'Kindle']))['token'];

        $answer = $this->device($app, $token, 'GET', 'device/library');
        $library = self::body($answer);
        $this->assertSame('admin', $library['account']['username']);
        $books = array_column($library['books'], null, 'id');
        $this->assertSame([$second, $first], array_keys($books));
        $this->assertSame(['O Mapa', 'Um mapa.', null, null], [$books[$first]['title'], $books[$first]['description'], $books[$first]['reading'], $books[$first]['position']]);
        $this->assertTrue(preg_match('/^[a-f0-9]{24}$/', $books[$first]['file']) === 1);
        $this->assertTrue($books[$first]['coverFull'] !== null && $books[$second]['coverFull'] === null);
        $etag = $answer->headers['ETag'];
        $this->assertSame(304, $this->device($app, $token, 'GET', 'device/library', null, ['If-None-Match' => $etag])->status, 'nothing changed');

        // Where the Kindle left the book comes back in the list, for the web and for another device.
        $locator = ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.5, 'textOffset' => 33, 'quote' => 'Hello'];
        $saved = self::body($this->device($app, $token, 'POST', 'reading/position', ['id' => $first, 'locator' => $locator, 'fraction' => 0.25, 'seconds' => 120]));
        $this->assertTrue($saved['saved']);
        $again = $this->device($app, $token, 'GET', 'device/library', null, ['If-None-Match' => $etag]);
        $this->assertSame(200, $again->status);
        $book = array_column(self::body($again)['books'], null, 'id')[$first];
        $this->assertSame([$locator, 0.25], [$book['position']['locator'], $book['reading']['fraction']]);
        // Named as a Kindle's, for a reader elsewhere that asks before going back to it.
        $this->assertSame('kindle', $book['position']['from']);
        $this->assertSame(4, self::body($this->device($app, $token, 'POST', 'books/rating', ['ids' => [$first], 'rating' => 4]))['ratings'][$first]);

        // The file is the prepared EPUB, with its version as ETag.
        $file = $this->device($app, $token, 'GET', 'device/file', null, [], false, ['id' => $first]);
        $bytes = $file->output();
        $this->assertSame([200, 'application/epub+zip', '"' . $book['file'] . '"'], [$file->status, $file->headers['Content-Type'] ?? $file->contentType ?? null, $file->headers['ETag']]);
        $this->assertSame('PK', substr($bytes, 0, 2));
        $this->assertTrue(str_contains($bytes, 'foliore'), 'the prepared copy, not the imported file');
        $this->assertSame(304, $this->device($app, $token, 'GET', 'device/file', null, ['If-None-Match' => $file->headers['ETag']], false, ['id' => $first])->status);

        // Details edited: the list changes, the file does not. A new cover changes the file.
        $this->assertSame(200, $call('POST', 'books/update', ['id' => $first, 'metadata' => ['title' => 'O Mapa Secreto', 'authors' => ['Ada Lovelace']]])->status);
        $book = array_column(self::body($this->device($app, $token, 'GET', 'device/library'))['books'], null, 'id')[$first];
        $this->assertSame('O Mapa Secreto', $book['title']);
        $this->assertSame(304, $this->device($app, $token, 'GET', 'device/file', null, ['If-None-Match' => $file->headers['ETag']], false, ['id' => $first])->status);
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'books/cover', 'id' => $first], self::jpeg(600, 900, [20, 90, 60]), $cookies, $csrf)->status);
        $book = array_column(self::body($this->device($app, $token, 'GET', 'device/library'))['books'], null, 'id')[$first];
        $this->assertFalse('"' . $book['file'] . '"' === $file->headers['ETag']);
        $this->assertSame(200, $this->device($app, $token, 'GET', 'device/file', null, ['If-None-Match' => $file->headers['ETag']], false, ['id' => $first])->status);

        // A book in the Trash leaves the device's library.
        $this->assertSame(200, $call('POST', 'books/trash', ['ids' => [$second]])->status);
        $this->assertSame([$first], array_column(self::body($this->device($app, $token, 'GET', 'device/library'))['books'], 'id'));
        $this->assertSame(404, $this->device($app, $token, 'GET', 'device/file', null, [], false, ['id' => $second])->status);
        // Its cover still comes the way the web's does.
        $this->assertSame(200, $this->device($app, $token, 'GET', 'books/cover', null, [], false, ['id' => $first, 'size' => 'full'])->status);
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>, 3: \Closure} */
    private function installed(): array
    {
        $root = $this->temporarySite();
        $app = new App($root, fn (): int => $this->now);
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'system',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($response)['csrf']];
        $call = fn (string $method, string $route, ?array $body = null) => $this->request($app, $method, $route, $body, $cookies, $method === 'POST' ? $csrf : []);
        return [$app, $cookies, $csrf, $call];
    }

    /**
     * A request from a device: its token in the Authorization header (or in
     * X-Foliore-Device), no cookie and no CSRF token.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     */
    private function device(App $app, string $token, string $method, string $route, ?array $body = null, array $headers = [], bool $ownHeader = false, array $query = []): Response
    {
        $headers += $ownHeader ? ['X-Foliore-Device' => $token] : ['Authorization' => 'Bearer ' . $token];
        return $this->request($app, $method, $route, $body, [], $headers, '198.51.100.30', $query);
    }

    private function upload(App $app, array $cookies, array $csrf, string $path): string
    {
        $bytes = (string) file_get_contents($path);
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $id = self::body($start)['id'];
        $this->assertSame(200, $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf)->status);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $this->now += 1;
        return self::body($finish)['result']['bookId'];
    }
}

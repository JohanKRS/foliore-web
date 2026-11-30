<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Library\Books;
use Foliore\Library\Importer;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;
use Foliore\Storage\BlobStore;
use Foliore\Sync\DriveClient;
use Foliore\Sync\DriveStore;
use Foliore\Sync\GoogleAuth;
use Foliore\Sync\Journal;
use Foliore\Sync\RecordCache;
use Foliore\Sync\SyncError;

require_once __DIR__ . '/SyncDevice.php';

/**
 * The sync over HTTP against tests/fake-drive.php: DriveClient and DriveStore
 * (paging, uploads, retries, errors), and the whole flow through the API, from
 * Google sign-in to the removal guard.
 */
final class DriveSyncTest extends TestCase
{
    /** @var resource|null */
    private $process = null;
    private string $base = '';
    private string $drive = '';

    public function setUp(): void
    {
        $this->drive = $this->temporaryDir();
        $port = self::freePort();
        $this->base = "http://127.0.0.1:$port";
        $env = ['FAKE_DRIVE_DIR' => $this->drive, 'FAKE_DRIVE_PAGE' => '3', 'PATH' => (string) getenv('PATH')];
        $this->process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake-drive.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        for ($i = 0; $i < 100; $i++) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('The fake Drive did not start');
    }

    public function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        parent::tearDown();
    }

    private function device(string $name, string $token = 'good-token'): SyncDevice
    {
        return new SyncDevice($this->temporaryDir(), '', "web-$name", fn (SyncDevice $device): DriveStore => new DriveStore(
            new DriveClient($token, $this->base, static function (float $seconds): void {
            }),
            'drive:reader@example.com',
            new RecordCache($device->pdo),
        ), 'drive:reader@example.com');
    }

    /** @return list<string> */
    private function requests(): array
    {
        return file($this->drive . '/requests.log', FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function testLibrariesSyncThroughDriveWithPagingAndLargeFiles(): void
    {
        $a = $this->device('a');
        $b = $this->device('b');
        foreach (['Um', 'Dois', 'Três', 'Quatro'] as $title) {
            $a->import($this->makeEpub(['title' => $title, 'identifier' => "urn:x:$title", 'text' => "Texto $title", 'file' => "$title.epub"]));
        }
        // Above 5 MB the upload is resumable.
        $big = $a->import($this->makeEpub(['title' => 'Grande', 'identifier' => 'urn:x:big', 'text' => base64_encode(random_bytes(7_500_000)), 'file' => 'big.epub']));
        $this->assertTrue($a->books->get($big)['book']['fileSizeBytes'] > 5 * 1024 * 1024);
        $this->assertSame(['uploaded' => 5, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertTrue(in_array('POST /upload/drive/v3/files resumable', $this->requests(), true));

        $this->assertSame(['uploaded' => 0, 'downloaded' => 5, 'conflicted' => 0], $b->sync());
        $this->assertSame(['Dois', 'Grande', 'Quatro', 'Três', 'Um'], $b->titles());
        $this->assertSame($a->books->get($big)['book']['originalHashSha256'], $b->books->get($big)['book']['originalHashSha256']);

        // Records already read come from the cache: an unchanged sync downloads none again.
        file_put_contents($this->drive . '/requests.log', '');
        $this->assertSame(['uploaded' => 0, 'downloaded' => 0, 'conflicted' => 0], $b->sync());
        $this->assertSame([], array_values(array_filter($this->requests(), static fn (string $r): bool => str_starts_with($r, 'GET /drive/v3/files/'))));
    }

    public function testBusyDriveIsRetried(): void
    {
        $a = $this->device('a');
        $a->import($this->makeEpub(['title' => 'Paciência']));
        file_put_contents($this->drive . '/faults.json', json_encode([503, 403]));
        $this->assertSame(['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0], $a->sync());
        $this->assertSame('[]', file_get_contents($this->drive . '/faults.json'));
    }

    public function testRejectedTokenAsksToSignInAgain(): void
    {
        $a = $this->device('a', 'expired-token');
        $a->import($this->makeEpub(['title' => 'Senha']));
        $error = $this->assertThrows(\Throwable::class, fn () => $a->sync());
        $this->assertSame('authorization', \Foliore\Sync\SyncEngine::syncError($error)->reason);
    }

    public function testSignInSyncAndRemovalGuardThroughTheApi(): void
    {
        $now = 1_800_000_000;
        $root = $this->temporarySite();
        $posts = [];
        $app = new App($root, function () use (&$now): int {
            return $now;
        });
        $app->googleClient = ['id' => 'client-id.apps.googleusercontent.com', 'secret' => 'not-a-real-secret'];
        $app->driveClient = fn (string $token): DriveClient => new DriveClient($token, $this->base, static function (float $s): void {
        });
        $tokens = 0;
        $app->googlePost = function (string $url, array $form) use (&$posts, &$tokens): array {
            $posts[] = $form;
            $tokens++;
            return ['status' => 200, 'body' => json_encode(['access_token' => 'good-token', 'expires_in' => 3599, 'scope' => GoogleAuth::SCOPE]
                + ($form['grant_type'] === 'authorization_code' ? ['refresh_token' => 'refresh-1'] : []))];
        };
        $install = $this->request($app, 'POST', 'install/finish', ['password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system']);
        $this->assertSame(200, $install->status, $install->body);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($install, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($install)['csrf']];
        $pdo = $app->pdo();
        $blobs = new BlobStore($pdo, $root . '/data');
        (new Importer($pdo, $blobs, new Books($pdo), 'web-api', $now))->import($this->makeEpub(['title' => 'Pela API']), 'api.epub', Vault::publicKey($app->settings()));

        $status = self::body($this->request($app, 'GET', 'sync', null, $cookies));
        $this->assertSame(true, $status['available']);
        $this->assertSame(false, $status['connected']);
        $this->assertSame(1, $status['unsynced']);
        $this->assertSame('google_not_connected', self::errorCode($this->request($app, 'POST', 'sync/start', [], $cookies, $csrf)));

        $start = self::body($this->request($app, 'POST', 'sync/google/start', [], $cookies, $csrf));
        parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
        $this->assertSame('client-id.apps.googleusercontent.com', $query['client_id']);
        $this->assertSame(GoogleAuth::REDIRECT_URI, $query['redirect_uri']);
        $this->assertSame(GoogleAuth::SCOPE, $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('google_state_mismatch', self::errorCode($this->request($app, 'POST', 'sync/google/finish',
            ['url' => 'http://127.0.0.1:8765/?state=wrong&code=4/abc'], $cookies, $csrf)));
        $finish = $this->request($app, 'POST', 'sync/google/finish',
            ['url' => 'http://127.0.0.1:8765/?state=' . $query['state'] . '&code=4/0Abc-def&scope=' . rawurlencode(GoogleAuth::SCOPE)], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $this->assertSame('reader@example.com', self::body($finish)['account']);
        $this->assertSame('4/0Abc-def', $posts[0]['code']);
        $this->assertSame(hash('sha256', $posts[0]['code_verifier'], true), base64_decode(strtr($query['code_challenge'], '-_', '+/') . '='));
        $this->assertFalse(str_contains(json_encode($app->settings()->get('sync.google.refresh')), 'refresh-1'), 'the refresh token is stored sealed');

        $sync = self::body($this->request($app, 'POST', 'sync/start', [], $cookies, $csrf));
        $this->assertSame(['state' => 'done', 'result' => ['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0], 'settings' => 'done'], $sync);
        $status = self::body($this->request($app, 'GET', 'sync', null, $cookies));
        $this->assertSame('synced', $status['last']['outcome']);
        $this->assertSame(0, $status['unsynced']);

        // The Drive library is deleted elsewhere: wait for the person before recreating it.
        file_put_contents($this->drive . '/files.json', '{}');
        $drive = new DriveClient('good-token', $this->base);
        $drive->uploadText(DriveClient::APP_DATA_ROOT, Journal::DELETION_MARKER, 'application/json', '{"deletedAt":"2026-11-22T10:00:00Z","deletedByDeviceId":"phone"}');
        $now += 7200; // the access token expired meanwhile
        $paused = self::body($this->request($app, 'POST', 'sync/start', [], $cookies, $csrf));
        $this->assertSame('remote_removed', $paused['state']);
        $this->assertSame('refresh_token', end($posts)['grant_type']);
        $this->assertSame('refresh-1', end($posts)['refresh_token']);
        $this->assertSame('remote_removed', self::body($this->request($app, 'GET', 'sync', null, $cookies))['last']['outcome']);
        $recreated = self::body($this->request($app, 'POST', 'sync/start', ['recreate' => true], $cookies, $csrf));
        $this->assertSame(['state' => 'done', 'result' => ['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0], 'settings' => 'done'], $recreated);

        $disconnected = self::body($this->request($app, 'POST', 'sync/google/disconnect', [], $cookies, $csrf));
        $this->assertSame(false, $disconnected['connected']);
        foreach ($posts as $post) {
            $this->assertFalse(isset($post['token']), 'never revoke');
        }
    }

    public function testReadingChannelThroughTheApi(): void
    {
        $now = 1_800_000_000;
        [$app, $cookies, $csrf] = $this->connectedApp($now);
        $id = self::body($this->request($app, 'GET', 'books', null, $cookies))['books'][0]['id'];
        $deviceId = (string) $app->settings()->get('device_id');
        $libraryId = (string) $app->settings()->get('sync.libraryId');
        $own = "foliore-reading-$deviceId.json";
        $drive = new DriveClient('good-token', $this->base);
        $file = function (string $name) use ($drive): ?array {
            foreach ($drive->listChildren(DriveClient::APP_DATA_ROOT) as $child) {
                if ($child['name'] === $name) {
                    return $child + ['json' => json_decode($drive->readTexts([$child['id']])[$child['id']], true)];
                }
            }
            return null;
        };
        $count = fn (string $prefix): int => count(array_filter($this->requests(), static fn (string $line): bool => str_starts_with($line, $prefix)));
        $leave = fn (array $locator): array => self::body($this->request($app, 'POST', 'reading/leave', ['id' => $id, 'locator' => $locator], $cookies, $csrf));
        $here = ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.25, 'textOffset' => 12, 'quote' => 'Era uma vez'];

        // Leaving the book sends this library's file, once.
        $this->assertSame(['saved' => true, 'channel' => 'sent'], $leave($here));
        $sent = $file($own);
        $this->assertSame('foliore-reading', $sent['json']['format']);
        $this->assertSame(1, $sent['json']['version']);
        $this->assertSame($libraryId, $sent['json']['libraryId']);
        $this->assertSame($deviceId, $sent['json']['deviceId']);
        $this->assertSame('Foliore Web', $sent['json']['deviceName']);
        $this->assertSame(12, $sent['json']['positions'][0]['locator']['textOffset']);
        $this->assertSame(['saved' => false, 'channel' => 'unchanged'], $leave($here), 'nothing new, nothing sent');
        $this->assertSame(0, $count('PATCH '));

        // A new place replaces the file's content in place.
        $now += 60;
        $this->assertSame(['saved' => true, 'channel' => 'sent'], $leave(['textOffset' => 40] + $here));
        $this->assertSame(1, $count('PATCH /upload/drive/v3/files/' . $sent['id']));
        $this->assertSame(40, $file($own)['json']['positions'][0]['locator']['textOffset']);
        $this->assertSame($sent['id'], $file($own)['id']);

        // The phone's file brings a newer position, named after the phone; a second pull downloads nothing.
        $hash = self::body($this->request($app, 'GET', 'reading', null, $cookies, [], '203.0.113.7', ['id' => $id]))['contentHash'];
        $phone = static fn (string $library, int $clock, int $offset, string $device = 'android-1'): string => json_encode([
            'format' => 'foliore-reading', 'version' => 1, 'libraryId' => $library, 'deviceId' => $device, 'deviceName' => 'Pixel 8', 'updatedAt' => $clock,
            'positions' => [['bookId' => $id, 'contentHash' => $hash, 'locator' => ['href' => 'OEBPS/text/chapter.xhtml', 'progression' => 0.5, 'textOffset' => $offset, 'quote' => 'Noite'], 'clock' => $clock, 'deviceId' => $device]],
            'bookmarks' => [],
        ]);
        $drive->uploadText(DriveClient::APP_DATA_ROOT, 'foliore-reading-android-1.json', 'application/json', $phone($libraryId, $now * 1000 + 5000, 77));
        $pulled = self::body($this->request($app, 'POST', 'reading/pull', ['id' => $id], $cookies, $csrf));
        $this->assertSame('done', $pulled['channel']);
        $this->assertSame(77, $pulled['position']['locator']['textOffset']);
        $this->assertSame(false, $pulled['position']['own']);
        $this->assertSame('Pixel 8', $pulled['position']['deviceName']);
        $downloads = $count('GET /drive/v3/files/f');
        $this->assertSame('done', self::body($this->request($app, 'POST', 'reading/pull', ['id' => $id], $cookies, $csrf))['channel']);
        $this->assertSame($downloads, $count('GET /drive/v3/files/f'), 'files not changed since the last pull are not downloaded again');

        // A file from another library is not read.
        $drive->uploadText(DriveClient::APP_DATA_ROOT, 'foliore-reading-android-2.json', 'application/json', $phone('another-library', $now * 1000 + 9000, 99, 'android-2'));
        $this->assertSame(77, self::body($this->request($app, 'POST', 'reading/pull', ['id' => $id], $cookies, $csrf))['position']['locator']['textOffset']);

        // The library is deleted elsewhere: nothing is written next to the marker, and a stray reading file does not count as a library.
        file_put_contents($this->drive . '/files.json', '{}');
        $drive->uploadText(DriveClient::APP_DATA_ROOT, Journal::DELETION_MARKER, 'application/json', '{"deletedAt":"2026-11-22T10:00:00Z","deletedByDeviceId":"phone"}');
        $drive->uploadText(DriveClient::APP_DATA_ROOT, 'foliore-reading-android-1.json', 'application/json', $phone($libraryId, $now * 1000 + 9000, 88));
        $now += 60;
        $this->assertSame(['saved' => true, 'channel' => 'unchanged'], $leave(['textOffset' => 120] + $here));
        $this->assertSame(null, $file($own));
        $downloads = $count('GET /drive/v3/files/f');
        $this->assertSame(120, self::body($this->request($app, 'POST', 'reading/pull', ['id' => $id], $cookies, $csrf))['position']['locator']['textOffset']);
        $this->assertSame($downloads, $count('GET /drive/v3/files/f'), 'nothing is read without a library');
        $paused = self::body($this->request($app, 'POST', 'sync/start', [], $cookies, $csrf));
        $this->assertSame('remote_removed', $paused['state']);
        $this->assertSame(0, $paused['files'], 'the reading file is not counted as a library file');

        // Recreated (its commits are newer than the marker): the file is written again.
        $index = json_decode((string) file_get_contents($this->drive . '/files.json'), true);
        foreach ($index as $fileId => $entry) {
            if ($entry['name'] === Journal::DELETION_MARKER) {
                $index[$fileId]['modifiedTime'] = '2026-11-22T10:00:00.000Z';
            }
        }
        file_put_contents($this->drive . '/files.json', json_encode($index));
        $this->assertSame('done', self::body($this->request($app, 'POST', 'sync/start', ['recreate' => true], $cookies, $csrf))['state']);
        $this->assertSame(['saved' => true, 'channel' => 'sent'], $leave(['textOffset' => 130] + $here));
        $this->assertSame(130, $file($own)['json']['positions'][0]['locator']['textOffset']);
    }

    public function testSettingsTravelBetweenInstallations(): void
    {
        $now = 1_800_000_000;
        [$first, $firstCookies, $firstCsrf] = $this->connectedApp($now);
        [$second, $secondCookies, $secondCsrf] = $this->connectedApp($now);
        $one = fn (string $method, string $route, ?array $body = null): array => self::body($this->request($first, $method, $route, $body, $firstCookies, $method === 'POST' ? $firstCsrf : []));
        $two = fn (string $method, string $route, ?array $body = null): \Foliore\Http\Response => $this->request($second, $method, $route, $body, $secondCookies, $method === 'POST' ? $secondCsrf : []);
        $drive = new DriveClient('good-token', $this->base);
        $files = function () use ($drive): array {
            $texts = [];
            foreach ($drive->listChildren(DriveClient::APP_DATA_ROOT) as $child) {
                if (\Foliore\Sync\SettingsChannel::isSettingsFile($child['name'])) {
                    $texts[$child['name']] = $drive->readTexts([$child['id']])[$child['id']];
                }
            }
            return $texts;
        };
        $smtp = ['sender' => 'me@example.org', 'host' => 'smtp.example.org', 'port' => 587, 'username' => 'me@example.org', 'password' => 'app-password-123'];

        // Without a passphrase, the address travels and the SMTP sender waits.
        $this->assertSame('done', $one('POST', 'kindle/email', ['email' => 'leitor@kindle.com'])['settingsSync']);
        $one('POST', 'kindle/smtp', $smtp);
        $status = $one('GET', 'settings-sync')['settingsSync'];
        $this->assertSame(['smtp'], $status['pending']);
        $this->assertSame(['kindleEmail'], $status['synced']);
        $this->assertSame(400, $this->request($first, 'POST', 'settings-sync/passphrase', ['passphrase' => 'short'], $firstCookies, $firstCsrf)->status);
        $status = $one('POST', 'settings-sync/passphrase', ['passphrase' => 'livros no drive'])['settingsSync'];
        $this->assertSame([], $status['pending']);
        $this->assertSame(['kindleEmail', 'smtp'], $status['synced']);
        $texts = $files();
        $this->assertSame(1, count($texts));
        $this->assertFalse(str_contains((string) reset($texts), 'app-password-123'), 'the password is never in Drive as it is');
        $this->assertTrue(str_contains((string) reset($texts), '"kdf":"pbkdf2-sha256"'));

        // The other installation gets the address at once and the sender once it has the passphrase.
        $now += 60;
        $run = self::body($two('POST', 'settings-sync/run', []));
        $this->assertSame('done', $run['settingsSync']['outcome']);
        $this->assertSame('leitor@kindle.com', $run['kindle']['kindleEmail']);
        $this->assertSame(null, $run['kindle']['senderEmail']);
        $this->assertSame(['smtp'], $run['settingsSync']['locked']);
        $wrong = $two('POST', 'settings-sync/passphrase', ['passphrase' => 'outra frase qualquer']);
        $this->assertSame(400, $wrong->status);
        $this->assertSame('passphrase_mismatch', self::body($wrong)['error']['code']);
        $right = self::body($two('POST', 'settings-sync/passphrase', ['passphrase' => ' livros no drive ']));
        $this->assertSame([], $right['settingsSync']['locked']);
        $this->assertSame('smtp.example.org', $right['kindle']['smtpHost']);
        $this->assertTrue($right['kindle']['ready']);
        $secondKey = \Foliore\Security\Vault::unlockWithPassword($second->settings(), 'correct horse battery');
        $this->assertSame('app-password-123', (new \Foliore\Kindle\KindleSettings($second->settings()))->password($secondKey));
        $this->assertSame(2, count($files()), 'each installation writes its own file');

        // Clearing travels too, and a full sync brings it.
        $now += 60;
        $this->assertSame(200, $two('POST', 'kindle/email-clear', [])->status);
        $synced = $one('POST', 'sync/start', []);
        $this->assertSame('done', $synced['settings']);
        $this->assertSame(null, $one('GET', 'kindle')['kindle']['kindleEmail']);

        // The app's OpenAI key arrives too, and its record is written back as it is.
        $now += 60;
        $libraryId = (string) $first->settings()->get('sync.libraryId');
        $openai = ['updatedAt' => $now * 1000, 'deviceId' => 'android-1', 'deleted' => false, 'value' => [
            'apiKey' => (new \Foliore\Sync\SettingsSecret('livros no drive'))->encrypt('sk-test-0123456789', 'openai', 'apiKey', random_bytes(16)),
        ]];
        $drive->uploadText(DriveClient::APP_DATA_ROOT, 'foliore-settings-android-1.json', 'application/json',
            \Foliore\Sync\SettingsChannel::encodeFile($libraryId, 'android-1', $now * 1000, ['openai' => $openai]));
        $this->assertSame(['openai', 'smtp'], $one('POST', 'settings-sync/run', [])['settingsSync']['synced']);
        $own = json_decode($files()['foliore-settings-' . $first->settings()->get('device_id') . '.json'], true);
        $this->assertSame($openai, $own['groups']['openai']);
        $this->assertSame(true, $own['groups']['kindleEmail']['deleted']);
        $firstKey = \Foliore\Security\Vault::unlockWithPassword($first->settings(), 'correct horse battery');
        $this->assertSame('sk-test-0123456789', (new \Foliore\Ai\AiSettings($first->settings()))->apiKey($firstKey));

        // A new passphrase for every installation: this one seals its password again, the others ask for it.
        $now += 60;
        $this->assertSame(400, $two('POST', 'settings-sync/passphrase', ['passphrase' => 'uma frase nova'])->status);
        $this->assertSame([], self::body($two('POST', 'settings-sync/passphrase', ['passphrase' => 'uma frase nova', 'replace' => true]))['settingsSync']['locked']);
        $this->assertSame(['smtp', 'openai'], $one('POST', 'settings-sync/run', [])['settingsSync']['locked']);
        $this->assertSame('smtp.example.org', $one('GET', 'kindle')['kindle']['smtpHost'], 'the old values stay until then');
        $this->assertSame(400, $this->request($first, 'POST', 'settings-sync/passphrase', ['passphrase' => 'livros no drive'], $firstCookies, $firstCsrf)->status);
        $this->assertSame([], $one('POST', 'settings-sync/passphrase', ['passphrase' => 'uma frase nova'])['settingsSync']['locked']);
        $own = json_decode($files()['foliore-settings-' . $first->settings()->get('device_id') . '.json'], true);
        $this->assertSame($second->settings()->get('device_id'), $own['groups']['smtp']['deviceId']);
        $this->assertSame($second->settings()->get('device_id'), $own['groups']['openai']['deviceId'], 'sealed again with the new passphrase');
        $this->assertSame('sk-test-0123456789', (new \Foliore\Ai\AiSettings($first->settings()))->apiKey($firstKey));
    }

    public function testChangeWaitingForThePassphraseGivesWayToANewerOne(): void
    {
        $now = 1_800_000_000;
        [$first, $firstCookies, $firstCsrf] = $this->connectedApp($now);
        [$second, $secondCookies, $secondCsrf] = $this->connectedApp($now);
        $one = fn (string $route, array $body): array => self::body($this->request($first, 'POST', $route, $body, $firstCookies, $firstCsrf));
        $two = fn (string $route, array $body): array => self::body($this->request($second, 'POST', $route, $body, $secondCookies, $secondCsrf));
        $smtp = static fn (string $host): array => ['sender' => 'me@example.org', 'host' => $host, 'port' => 587, 'username' => 'me@example.org', 'password' => 'app-password-123'];

        $one('settings-sync/passphrase', ['passphrase' => 'livros no drive']);
        $one('kindle/smtp', $smtp('smtp.first.example'));
        // The second installation saves its own sender before it has the passphrase: it waits.
        $now += 60;
        $two('kindle/smtp', $smtp('smtp.second.example'));
        $this->assertSame(['smtp'], self::body($this->request($second, 'GET', 'settings-sync', null, $secondCookies))['settingsSync']['pending']);
        // Meanwhile the first one saves a newer sender.
        $now += 60;
        $one('kindle/smtp', $smtp('smtp.newest.example'));
        $now += 60;
        $done = $two('settings-sync/passphrase', ['passphrase' => 'livros no drive']);
        $this->assertSame([], $done['settingsSync']['pending']);
        $this->assertSame('smtp.newest.example', $done['kindle']['smtpHost'], 'the newer change wins, as in the app');
        $this->assertSame('smtp.newest.example', $one('settings-sync/run', [])['kindle']['smtpHost']);

        // A change that waited and is still the newest goes out with the time it was made.
        $now += 60;
        $this->request($second, 'POST', 'settings-sync/forget', [], $secondCookies, $secondCsrf);
        $two('kindle/smtp', $smtp('smtp.waited.example'));
        $now += 60;
        $done = $two('settings-sync/passphrase', ['passphrase' => 'livros no drive']);
        $this->assertSame('smtp.waited.example', $done['kindle']['smtpHost']);
        $this->assertSame('smtp.waited.example', $one('settings-sync/run', [])['kindle']['smtpHost']);
    }

    /**
     * A site with one book, signed in to the fake Google and synced once.
     *
     * @return array{0: App, 1: array<string, string>, 2: array<string, string>}
     */
    private function connectedApp(int &$now): array
    {
        $root = $this->temporarySite();
        $app = new App($root, function () use (&$now): int {
            return $now;
        });
        $app->googleClient = ['id' => 'client-id.apps.googleusercontent.com', 'secret' => 'not-a-real-secret'];
        $app->driveClient = fn (string $token): DriveClient => new DriveClient($token, $this->base, static function (float $s): void {
        });
        $app->googlePost = static fn (string $url, array $form): array => ['status' => 200, 'body' => json_encode(
            ['access_token' => 'good-token', 'expires_in' => 3599, 'scope' => GoogleAuth::SCOPE] + ($form['grant_type'] === 'authorization_code' ? ['refresh_token' => 'refresh-1'] : []),
        )];
        $install = $this->request($app, 'POST', 'install/finish', ['password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system']);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($install, Sessions::COOKIE)];
        $csrf = ['X-Foliore-CSRF' => self::body($install)['csrf']];
        $pdo = $app->pdo();
        (new Importer($pdo, new BlobStore($pdo, $root . '/data'), new Books($pdo), 'web-api', $now))->import($this->makeEpub(['title' => 'Lido']), 'lido.epub', Vault::publicKey($app->settings()));
        $start = self::body($this->request($app, 'POST', 'sync/google/start', [], $cookies, $csrf));
        parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
        $this->request($app, 'POST', 'sync/google/finish', ['url' => 'http://127.0.0.1:8765/?state=' . $query['state'] . '&code=4/0Abc&scope=' . rawurlencode(GoogleAuth::SCOPE)], $cookies, $csrf);
        $this->assertSame('done', self::body($this->request($app, 'POST', 'sync/start', [], $cookies, $csrf))['state']);
        return [$app, $cookies, $csrf];
    }

    public function testGoogleClientComesFromConfigOrTheReleaseFile(): void
    {
        $root = $this->temporaryDir();
        mkdir($root . '/app');
        $this->assertSame(null, GoogleAuth::client(\Foliore\Config::fromArray($root, [])));
        file_put_contents($root . GoogleAuth::CLIENT_FILE, "<?php\nreturn ['client_id' => 'release.apps.googleusercontent.com', 'client_secret' => 'release-secret'];\n");
        $this->assertSame(['id' => 'release.apps.googleusercontent.com', 'secret' => 'release-secret'], GoogleAuth::client(\Foliore\Config::fromArray($root, [])));
        $own = \Foliore\Config::fromArray($root, ['google_client_id' => 'own.apps.googleusercontent.com', 'google_client_secret' => 'own-secret']);
        $this->assertSame(['id' => 'own.apps.googleusercontent.com', 'secret' => 'own-secret'], GoogleAuth::client($own));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }
}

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
        $this->assertSame(['state' => 'done', 'result' => ['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0]], $sync);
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
        $this->assertSame(['state' => 'done', 'result' => ['uploaded' => 1, 'downloaded' => 0, 'conflicted' => 0]], $recreated);

        $disconnected = self::body($this->request($app, 'POST', 'sync/google/disconnect', [], $cookies, $csrf));
        $this->assertSame(false, $disconnected['connected']);
        foreach ($posts as $post) {
            $this->assertFalse(isset($post['token']), 'never revoke');
        }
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

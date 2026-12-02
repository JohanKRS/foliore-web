<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Security\Sessions;
use Foliore\Update\Maintenance;
use Foliore\Update\ReleaseArchive;
use Foliore\Update\UpdateError;
use Foliore\Version;

/**
 * Settings › Updates on a real copy of the site: a release ZIP built from this
 * code with a new version and a new migration, served by a fake GitHub.
 */
final class UpdateTest extends TestCase
{
    private const NEW = '0.99.0';
    private const RELEASES = 'https://api.github.com/repos/JohanKRS/foliore-web/releases?per_page=100';
    private const ZIP_URL = 'https://github.com/JohanKRS/foliore-web/releases/download/v0.99.0/foliore-web-0.99.0.zip';
    private const TABLE = 'update_test_marker';

    private int $now = 1_800_000_000;
    private string $root = '';
    private string $zip = '';
    private ?string $digest = null;
    private ?string $running = null;
    /** @var list<string> */
    private array $asked = [];

    public function tearDown(): void
    {
        putenv('FOLIORE_DOCKER');
        if ($this->root !== '' && is_dir($this->root)) {
            @chmod($this->root, 0755);
        }
        parent::tearDown();
    }

    private function app(): App
    {
        $app = new App($this->root, fn (): int => $this->now);
        $app->updateFetch = function (string $url, ?string $saveTo): array {
            $this->asked[] = $url;
            if ($url === self::RELEASES) {
                return ['status' => 200, 'body' => json_encode([$this->release()], JSON_THROW_ON_ERROR)];
            }
            if ($url === self::ZIP_URL && $saveTo !== null) {
                copy($this->zip, $saveTo);
                return ['status' => 200];
            }
            return ['status' => 404, 'body' => ''];
        };
        $app->versionForTests = $this->running;
        return $app;
    }

    /** GitHub's description of the release. */
    private function release(): array
    {
        return [
            'tag_name' => 'v' . self::NEW,
            'draft' => false,
            'prerelease' => false,
            'html_url' => 'https://github.com/JohanKRS/foliore-web/releases/tag/v' . self::NEW,
            'published_at' => '2027-01-15T12:00:00Z',
            'body' => "### Added\n\n- A test.\n\n<!-- foliore-web: php>=8.1 -->\n",
            'assets' => [[
                'name' => 'foliore-web-' . self::NEW . '.zip',
                'browser_download_url' => self::ZIP_URL,
                'size' => filesize($this->zip),
                'digest' => 'sha256:' . ($this->digest ?? hash_file('sha256', $this->zip)),
            ]],
        ];
    }

    /** A copy of what a release puts on a server, at $version, as the folder foliore-web/ inside $dir. */
    private static function releaseFolder(string $dir, string $version): string
    {
        $source = dirname(__DIR__);
        $out = $dir . '/foliore-web';
        foreach (['index.php', '.htaccess', '.user.ini', 'LICENSE', 'app', 'assets', 'data/.htaccess', 'data/index.html', 'data/web.config',
            'third-party/libmobi/INTEGRATION.txt'] as $path) {
            self::copyPath($source . '/' . $path, $out . '/' . $path);
        }
        @unlink($out . '/app/release.json');
        file_put_contents($out . '/app/src/Version.php', str_replace("'" . Version::VERSION . "'", "'$version'", (string) file_get_contents($source . '/app/src/Version.php')));
        return $out;
    }

    private static function manifest(string $folder, string $version): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/release-manifest.php') . ' ' . escapeshellarg($folder)
            . ' ' . escapeshellarg($version) . ' 8.1', $output, $status);
        if ($status !== 0) {
            throw new \RuntimeException('release-manifest.php failed');
        }
    }

    private static function copyPath(string $from, string $to): void
    {
        if (is_dir($from)) {
            @mkdir($to, 0755, true);
            foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) {
                if (!str_ends_with($entry, '.sqlite')) {
                    self::copyPath($from . '/' . $entry, $to . '/' . $entry);
                }
            }
            return;
        }
        @mkdir(dirname($to), 0755, true);
        copy($from, $to);
    }

    /**
     * The release ZIP: this code at version 0.99.0, with a migration that adds
     * a table (or fails, to test undoing).
     */
    private function buildZip(string $migration = 'CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY);', ?callable $change = null): void
    {
        $dir = $this->temporaryDir();
        $folder = self::releaseFolder($dir, self::NEW);
        file_put_contents($folder . '/app/migrations/900_update_test.sql', $migration . "\n");
        if ($change !== null) {
            $change($folder);
        }
        self::manifest($folder, self::NEW);
        $this->zip = $dir . '/release.zip';
        $zip = new \ZipArchive();
        $zip->open($this->zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $zip->addFile($file->getPathname(), 'foliore-web/' . substr($file->getPathname(), strlen($dir) + 1 + strlen('foliore-web/')));
            }
        }
        $zip->close();
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} the administrator's cookies and CSRF header */
    private function installedSite(): array
    {
        $dir = $this->temporaryDir();
        $this->root = self::releaseFolder($dir, Version::VERSION);
        self::manifest($this->root, Version::VERSION);
        $this->buildZip();
        $response = $this->request($this->app(), 'POST', 'install/finish', [
            'username' => 'Johan', 'password' => 'admin password', 'passwordConfirm' => 'admin password',
            'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'dark',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [[Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    private function upload(array $cookies, array $csrf, string $title): void
    {
        $app = $this->app();
        $bytes = (string) file_get_contents($this->makeEpub(['title' => $title, 'authors' => ["Author of $title"], 'text' => "The text of $title.",
            'identifier' => 'urn:uuid:' . md5($title), 'cover' => self::jpeg(60, 90, [crc32($title) % 256, 90, 160])]));
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        $this->assertSame('imported', self::body($finish)['result']['status'] ?? null, $finish->body);
    }

    /** @return list<string> */
    private function titles(array $cookies): array
    {
        $response = $this->request($this->app(), 'GET', 'books', null, $cookies, [Maintenance::HEADER => '']);
        $this->assertSame(200, $response->status, $response->body);
        $titles = array_map(static fn (array $book): string => $book['title'], self::body($response)['books']);
        sort($titles);
        return $titles;
    }

    private function status(array $cookies): array
    {
        $response = $this->request($this->app(), 'GET', 'updates', null, $cookies);
        $this->assertSame(200, $response->status, $response->body);
        return self::body($response);
    }

    private function check(array $cookies, array $csrf): array
    {
        $response = $this->request($this->app(), 'POST', 'updates/check', [], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        return self::body($response);
    }

    /** One step of the update, as the page asks for it: only the update's token. */
    private function step(string $token): \Foliore\Http\Response
    {
        return $this->request($this->app(), 'POST', 'updates/step', [], [], [Maintenance::HEADER => $token]);
    }

    /**
     * Runs the update's steps up to (not including) $stop, or to the end.
     * After the swap the "new version" answers: the steps after it run as 0.99.0.
     *
     * @return array<string, mixed> the last answer's job
     */
    private function runSteps(string $token, ?string $stop = null): array
    {
        for ($i = 0; $i < 12; $i++) {
            $response = $this->step($token);
            $this->assertSame(200, $response->status, $response->body);
            $job = self::body($response)['job'];
            if (($job['done'] ?? false) || $job['error'] !== null) {
                return $job;
            }
            if ($job['kind'] === 'update' && in_array($job['step'], ['migrate', 'check'], true)) {
                $this->running = self::NEW;
            }
            if ($job['step'] === $stop) {
                return $job;
            }
        }
        throw new \RuntimeException('The update did not end.');
    }

    private function start(array $cookies, array $csrf): string
    {
        $response = $this->request($this->app(), 'POST', 'updates/start', ['version' => self::NEW], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        return self::body($response)['token'];
    }

    private function versionOnDisk(): ?string
    {
        return ReleaseArchive::versionOf((string) file_get_contents($this->root . '/app/src/Version.php'));
    }

    private function hasTestTable(string $database): bool
    {
        $pdo = new \PDO('sqlite:' . $database);
        return (bool) $pdo->query("SELECT count(*) FROM sqlite_master WHERE name = '" . self::TABLE . "'")->fetchColumn();
    }

    /** Folders the update works in, left behind. @return list<string> */
    private function leftovers(): array
    {
        $left = [];
        foreach (scandir($this->root . '/data/updates') ?: [] as $entry) {
            if (str_starts_with($entry, 'work-') || $entry === 'job.json') {
                $left[] = $entry;
            }
        }
        foreach (scandir($this->root) ?: [] as $entry) {
            if (str_starts_with($entry, '.foliore-update-') || str_starts_with($entry, 'foliore-rescue-') || $entry === Maintenance::FILE) {
                $left[] = $entry;
            }
        }
        return $left;
    }

    public function testTheListComesFromGitHubAndShowsWhatTheUpdateNeeds(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $status = $this->status($cookies);
        $this->assertSame([], $status['releases'], 'nothing is asked before the administrator says so');
        $this->assertSame([], $this->asked);
        $this->assertSame('files', $status['mode']);

        $state = self::body($this->request($this->app(), 'GET', 'state', null, $cookies));
        $this->assertSame(null, $state['update']);
        $this->assertTrue($state['updateCheckDue'], 'the daily check is due on a new site');
        $daily = $this->request($this->app(), 'POST', 'updates/daily', [], $cookies, $csrf);
        $this->assertSame(['version' => self::NEW], self::body($daily)['update']);
        $state = self::body($this->request($this->app(), 'GET', 'state', null, $cookies));
        $this->assertSame(['version' => self::NEW], $state['update'], 'the dot on Settings');
        $this->assertFalse($state['updateCheckDue']);

        $status = $this->check($cookies, $csrf);
        $release = $status['releases'][0];
        $this->assertSame([self::NEW, true, '8.1'], [$release['version'], $release['newer'], $release['php']]);
        $this->assertSame("### Added\n\n- A test.", $release['notes'], 'the notes, without the hidden line');
        $this->assertTrue($status['ready']['ok'], json_encode($status['ready']));
        $this->assertSame(1, $status['ready']['accounts']);

        // Members see none of it.
        $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $member = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $memberCookies = [Sessions::COOKIE => (string) self::cookieValue($member, Sessions::COOKIE)];
        $this->assertSame(403, $this->request($this->app(), 'GET', 'updates', null, $memberCookies)->status);
        $this->assertFalse(array_key_exists('update', self::body($this->request($this->app(), 'GET', 'state', null, $memberCookies))));
    }

    public function testAnUpdateReplacesTheCodeAndKeepsEveryLibrary(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'Before the update');
        $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $member = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $memberCookies = [Sessions::COOKIE => (string) self::cookieValue($member, Sessions::COOKIE)];
        $memberCsrf = ['X-Foliore-CSRF' => self::body($member)['csrf']];
        $this->upload($memberCookies, $memberCsrf, 'Ana\'s book');
        $memberLibrary = glob($this->root . '/data/users/*/foliore.sqlite')[0];

        // A file that a person edited is kept; a file the new release no longer has goes.
        file_put_contents($this->root . '/.htaccess', "# my own rules\n", FILE_APPEND);
        $edited = file_get_contents($this->root . '/.htaccess');
        $this->buildZip(change: static function (string $folder): void {
            unlink($folder . '/third-party/libmobi/INTEGRATION.txt');
            file_put_contents($folder . '/NEW-FILE.txt', 'new');
        });
        $this->check($cookies, $csrf);
        $token = $this->start($cookies, $csrf);
        $this->assertSame(409, $this->request($this->app(), 'POST', 'updates/start', ['version' => self::NEW], $cookies, $csrf)->status, 'one at a time');

        $job = $this->runSteps($token, 'swap');
        $this->assertSame('swap', $job['step']);
        // From the backup on, everyone else waits.
        $blocked = $this->request($this->app(), 'GET', 'books', null, $memberCookies);
        $this->assertSame([503, 'updating'], [$blocked->status, self::errorCode($blocked)]);
        $page = $this->app()->handle(new \Foliore\Http\Request('GET', [], ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'books.example.org',
            'SCRIPT_NAME' => '/index.php', 'HTTP_ACCEPT_LANGUAGE' => 'pt-BR,pt;q=0.9'], [], ''));
        $this->assertSame(503, $page->status);
        $this->assertTrue(str_contains($page->body, 'Atualizando'), 'the waiting page in the visitor\'s language');
        $this->assertTrue(str_contains($page->headers['Content-Security-Policy'], "style-src 'sha256-"), 'its own style is allowed');

        $job = $this->runSteps($token);
        $this->assertTrue($job['done'], json_encode($job));
        $this->assertSame(self::NEW, $this->versionOnDisk());
        $this->assertTrue($this->hasTestTable($this->root . '/data/foliore.sqlite'), 'the main library is in the new format');
        $this->assertTrue($this->hasTestTable($memberLibrary), 'so is every other account\'s, without waiting for it to sign in');
        $this->assertSame($edited, file_get_contents($this->root . '/.htaccess'));
        $this->assertFalse(is_file($this->root . '/third-party/libmobi/INTEGRATION.txt'));
        $this->assertSame('new', file_get_contents($this->root . '/NEW-FILE.txt'));
        $this->assertSame([], $this->leftovers());

        $this->assertSame(['Before the update'], $this->titles($cookies));
        $this->assertSame(['Ana\'s book'], $this->titles($memberCookies));
        $status = $this->status($cookies);
        $this->assertSame(self::NEW, $status['version']);
        $this->assertSame(['update', Version::VERSION, self::NEW, 2, ['.htaccess']],
            [$status['last']['kind'], $status['last']['from'], $status['last']['to'], $status['last']['accounts'], $status['last']['kept']]);
        $this->assertSame([['update', Version::VERSION]], array_map(static fn (array $b): array => [$b['reason'], $b['version']], $status['backups']));
        $this->assertSame([], $status['releases'][0]['newer'] ? ['still newer'] : []);
        $this->assertSame(null, $status['ready'], 'nothing newer to get ready for');
    }

    public function testGoingBackPutsTheCodeAndTheDatabasesBackAndKeepsACopyOfThePresent(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'Before the update');
        $this->check($cookies, $csrf);
        $this->assertTrue($this->runSteps($this->start($cookies, $csrf))['done']);
        $this->now += 3600;
        $this->upload($cookies, $csrf, 'After the update');
        $backup = $this->status($cookies)['backups'][0];

        $what = self::body($this->request($this->app(), 'GET', 'updates/backup', null, $cookies, [], query: ['id' => $backup['id']]));
        $this->assertTrue($what['schemaChanged'], 'the update changed the database');
        $this->assertSame(['books' => 1, 'edits' => 0, 'positions' => 0, 'accounts' => 0], $what['since']);

        $response = $this->request($this->app(), 'POST', 'updates/restore', ['id' => $backup['id']], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        $token = self::body($response)['token'];
        $this->running = Version::VERSION; // the page still runs on 0.99.0 until the swap; the steps don't care
        $job = $this->runSteps($token);
        $this->assertTrue($job['done'], json_encode($job));
        $this->assertSame(Version::VERSION, $this->versionOnDisk());
        $this->assertFalse($this->hasTestTable($this->root . '/data/foliore.sqlite'), 'the database of before the update');
        $this->assertSame([], $this->leftovers());
        $this->assertSame(['Before the update'], $this->titles($cookies));

        $status = $this->status($cookies);
        $this->assertSame(['restore', true], [$status['last']['kind'], $status['last']['databases']]);
        $reasons = array_map(static fn (array $b): string => $b['reason'] . ' ' . $b['version'], $status['backups']);
        $this->assertSame(['restore ' . self::NEW, 'update ' . Version::VERSION], $reasons, 'the present was kept before going back');

        // ...and that copy brings "After the update" back.
        $this->running = self::NEW;
        $forward = $this->request($this->app(), 'POST', 'updates/restore', ['id' => $status['backups'][0]['id']], $cookies, $csrf);
        $this->assertTrue($this->runSteps(self::body($forward)['token'])['done']);
        $this->assertSame(self::NEW, $this->versionOnDisk());
        $this->assertSame(['After the update', 'Before the update'], $this->titles($cookies));
    }

    public function testAFailedMigrationUndoesTheUpdateByItself(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'Kept');
        $this->buildZip('CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY); THIS IS NOT SQL;');
        $this->check($cookies, $csrf);
        $job = $this->runSteps($this->start($cookies, $csrf));
        $this->assertTrue($job['done'], json_encode($job));
        $this->assertTrue($job['undoing']);
        $this->assertSame('update_failed', $job['undone']['code']);
        $this->running = null;
        $this->assertSame(Version::VERSION, $this->versionOnDisk());
        $this->assertFalse($this->hasTestTable($this->root . '/data/foliore.sqlite'));
        $this->assertSame([], $this->leftovers());
        $this->assertSame(['Kept'], $this->titles($cookies));
        $last = $this->status($cookies)['last'];
        $this->assertSame(['undone', 'update_failed'], [$last['kind'], $last['error']['code']]);
    }

    public function testTheRescueScriptPutsTheOldVersionBackWhenTheNewOneDoesNotStart(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'Kept');
        $this->check($cookies, $csrf);
        $token = $this->start($cookies, $csrf);
        $job = $this->runSteps($token, 'migrate');
        $this->assertSame(self::NEW, $this->versionOnDisk());
        $rescue = $this->root . '/' . $job['rescue'];
        $this->assertTrue(is_file($rescue));
        // The new version migrated part of the libraries and then died.
        (new \PDO('sqlite:' . $this->root . '/data/foliore.sqlite'))->exec('CREATE TABLE ' . self::TABLE . ' (id INTEGER)');

        $run = static function (string $script, string $method, string $token): array {
            $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
                ['REQUEST_METHOD' => $method, 'HTTP_X_FOLIORE_UPDATE' => $token, 'PATH' => (string) getenv('PATH')]);
            $output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($process);
            return json_decode((string) $output, true) ?? ['raw' => $output];
        };
        $this->assertSame(['error' => ['code' => 'not_found']], $run($rescue, 'POST', str_repeat('0', 64)), 'nothing without the token');
        $this->assertSame(['error' => ['code' => 'not_found']], $run($rescue, 'GET', $token));
        $this->assertSame(['ok' => true, 'version' => Version::VERSION], $run($rescue, 'POST', $token));

        $this->running = null;
        clearstatcache();
        $this->assertFalse(is_file($rescue), 'the script deletes itself');
        $this->assertSame(Version::VERSION, $this->versionOnDisk());
        $this->assertFalse($this->hasTestTable($this->root . '/data/foliore.sqlite'));
        $this->assertSame(['Kept'], $this->titles($cookies), 'the site opens again');
        $status = $this->status($cookies);
        $this->assertSame(['rescued', self::NEW, Version::VERSION, true],
            [$status['last']['kind'], $status['last']['from'], $status['last']['to'], $status['last']['complete']]);
        $this->assertSame(null, $status['job']);
        $this->assertSame([], $this->leftovers(), 'what the update left is cleaned up');
    }

    public function testADamagedDownloadChangesNothing(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->digest = str_repeat('a', 64);
        $this->check($cookies, $csrf);
        $token = $this->start($cookies, $csrf);
        $job = $this->runSteps($token);
        $this->assertSame(['verify', 'release_damaged'], [$job['step'], $job['error']['code']]);
        $this->assertFalse(is_file(Maintenance::path($this->root)), 'the site stays open');
        $this->assertSame(Version::VERSION, $this->versionOnDisk());

        $this->assertSame(403, $this->request($this->app(), 'POST', 'updates/cancel', [], [], [Maintenance::HEADER => str_repeat('b', 64)])->status);
        $cancel = $this->request($this->app(), 'POST', 'updates/cancel', [], [], [Maintenance::HEADER => $token]);
        $this->assertSame(['job' => null], self::body($cancel));
        $this->assertSame([], $this->leftovers());
        $this->assertSame([], $this->status($cookies)['backups']);
    }

    public function testAPageThatLostItsTokenCanCarryOn(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->check($cookies, $csrf);
        $token = $this->start($cookies, $csrf);
        $this->runSteps($token, 'backup');
        $resumed = $this->request($this->app(), 'POST', 'updates/resume', [], $cookies, $csrf);
        $this->assertSame(200, $resumed->status, $resumed->body);
        $this->assertSame(403, $this->step($token)->status, 'the old token no longer works');
        $this->assertTrue($this->runSteps(self::body($resumed)['token'])['done']);
    }

    public function testAZipWithAPathOutsideItsFolderIsRefused(): void
    {
        foreach (['foliore-web/../evil.php', 'foliore-web/config.php', 'foliore-web/data/foliore.sqlite', 'evil/index.php'] as $name) {
            $path = $this->temporaryDir() . '/bad.zip';
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::CREATE);
            foreach (['index.php', 'app/bootstrap.php', 'app/src/Version.php', 'assets/js/main.js'] as $file) {
                $zip->addFromString('foliore-web/' . $file, $file === 'app/src/Version.php' ? "public const VERSION = '0.99.0';" : '');
            }
            $zip->addFromString($name, '<?php');
            $zip->close();
            $error = $this->assertThrows(UpdateError::class, static fn () => (new ReleaseArchive($path))->files('0.99.0'));
            $this->assertSame('release_damaged', $error->errorCode, $name);
        }
    }

    public function testDockerAndReadOnlyServersAreToldWhatToDoInstead(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->check($cookies, $csrf);
        putenv('FOLIORE_DOCKER=1');
        $status = $this->status($cookies);
        $this->assertSame('docker', $status['mode']);
        $this->assertFalse($status['ready']['ok']);
        $start = $this->request($this->app(), 'POST', 'updates/start', ['version' => self::NEW], $cookies, $csrf);
        $this->assertSame([409, 'update_mode_docker'], [$start->status, self::errorCode($start)]);
        putenv('FOLIORE_DOCKER');

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return; // root may write anywhere
        }
        chmod($this->root, 0555);
        $status = $this->status($cookies);
        $this->assertSame(['readonly', ['./']], [$status['mode'], $status['notWritable']]);
        chmod($this->root, 0755);
    }
}

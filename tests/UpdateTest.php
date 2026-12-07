<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Security\Sessions;
use Foliore\Update\Maintenance;
use Foliore\Update\ReleaseArchive;
use Foliore\Update\Tree;
use Foliore\Update\UpdateError;
use Foliore\Version;

/**
 * Settings › Updates on a real copy of the site: a release ZIP built from this
 * code with a new version and a new migration, served by a fake GitHub.
 */
final class UpdateTest extends TestCase
{
    private const NEW = '99.0.0';
    private const RELEASES = 'https://api.github.com/repos/JohanKRS/foliore-web/releases?per_page=100';
    private const MANIFEST = 'https://github.com/JohanKRS/foliore-web/releases/latest/download/releases.json';
    private const TABLE = 'update_test_marker';

    private int $now = 1_800_000_000;
    private string $root = '';
    private string $zip = '';
    private ?string $digest = null;
    private ?string $running = null;
    /** The version the fake GitHub offers. */
    private string $offered = self::NEW;
    /** @var list<string> */
    private array $asked = [];
    /** What the fake GitHub answers for releases.json: a status and a body (null: the list of releases.json). */
    private int $manifestStatus = 200;
    private ?string $manifestBody = null;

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
            if ($url === self::MANIFEST) {
                return ['status' => $this->manifestStatus, 'body' => $this->manifestBody
                    ?? json_encode(['format' => 1, 'repository' => 'JohanKRS/foliore-web', 'releases' => [$this->release()]], JSON_THROW_ON_ERROR)];
            }
            if ($url === self::RELEASES) {
                return ['status' => 200, 'body' => json_encode([$this->release()], JSON_THROW_ON_ERROR)];
            }
            if ($url === $this->zipUrl() && $saveTo !== null) {
                copy($this->zip, $saveTo);
                return ['status' => 200];
            }
            return ['status' => 404, 'body' => ''];
        };
        $app->versionForTests = $this->running;
        return $app;
    }

    private function zipUrl(): string
    {
        return "https://github.com/JohanKRS/foliore-web/releases/download/v{$this->offered}/foliore-web-{$this->offered}.zip";
    }

    /** GitHub's description of the release. */
    private function release(): array
    {
        return [
            'tag_name' => 'v' . $this->offered,
            'draft' => false,
            'prerelease' => false,
            'html_url' => 'https://github.com/JohanKRS/foliore-web/releases/tag/v' . $this->offered,
            'published_at' => '2027-01-15T12:00:00Z',
            'body' => "### Added\n\n- A test.\n\n<!-- foliore-web: php>=8.1 -->\n",
            'assets' => [[
                'name' => 'foliore-web-' . $this->offered . '.zip',
                'browser_download_url' => $this->zipUrl(),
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
     * The release ZIP: this code at version 99.0.0, with a migration that adds
     * a table (or fails, to test undoing).
     */
    private function buildZip(string $migration = 'CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY);', ?callable $change = null,
        string $version = self::NEW): void
    {
        $dir = $this->temporaryDir();
        $folder = self::releaseFolder($dir, $version);
        if ($migration !== '') {
            file_put_contents($folder . '/app/migrations/900_update_test.sql', $migration . "\n");
        }
        if ($change !== null) {
            $change($folder);
        }
        self::manifest($folder, $version);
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
     * After the swap the "new version" answers: the steps after it run as 99.0.0.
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
        $this->assertSame([self::MANIFEST, self::MANIFEST], $this->asked, 'releases.json, never the API and its 60 requests an hour');
        $this->assertTrue($status['ready']['ok'], json_encode($status['ready']));
        $this->assertSame(1, $status['ready']['accounts']);

        // Members see none of it.
        $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $member = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $memberCookies = [Sessions::COOKIE => (string) self::cookieValue($member, Sessions::COOKIE)];
        $this->assertSame(403, $this->request($this->app(), 'GET', 'updates', null, $memberCookies)->status);
        $this->assertFalse(array_key_exists('update', self::body($this->request($this->app(), 'GET', 'state', null, $memberCookies))));
    }

    public function testWithoutReleasesJsonTheListComesFromGitHubsApi(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        // A latest release made before releases.json, or by hand; then a file of a format this version doesn't know;
        // then one that lists nothing it can show.
        foreach ([[404, ''], [200, '{"format": 2, "releases": []}'], [200, '{"format": 1, "releases": [{"tag_name": "dictionaries"}]}'],
            [200, 'not JSON']] as [$this->manifestStatus, $this->manifestBody]) {
            $this->asked = [];
            $status = $this->check($cookies, $csrf);
            $this->assertSame([self::NEW, true], [$status['releases'][0]['version'], $status['releases'][0]['newer']]);
            $this->assertSame([self::MANIFEST, self::RELEASES], $this->asked, (string) $this->manifestBody);
        }

        // The API's own limit still says when to try again.
        $app = $this->app();
        $app->updateFetch = static fn (string $url, ?string $saveTo): array => $url === self::MANIFEST ? ['status' => 404]
            : ['status' => 403, 'body' => '{}', 'headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1800003600']];
        $limited = $this->request($app, 'POST', 'updates/check', [], $cookies, $csrf);
        $this->assertSame(503, $limited->status, $limited->body);
        $this->assertSame('github_rate_limited', self::body($limited)['error']['code'] ?? null, $limited->body);
    }

    /** tools/releases-json.php, as the release workflow runs it: the list GitHub's API gives, plus the release being made. */
    public function testReleasesJsonListsWhatGitHubsApiListsWithTheNewRelease(): void
    {
        $dir = $this->temporaryDir();
        mkdir("$dir/dist");
        foreach (['foliore-web-99.0.0.zip', 'foliore-web-docker-99.0.0.zip'] as $zip) {
            file_put_contents("$dir/dist/$zip", "bytes of $zip");
            file_put_contents("$dir/dist/$zip.sha256", hash('sha256', "bytes of $zip") . "  $zip\n");
        }
        file_put_contents("$dir/dist/notes.md", "### Fixed\n\n- Something.\n\n<!-- foliore-web: php>=8.2 -->\n");
        $old = static fn (string $version, array $extra = []): array => $extra + [
            'tag_name' => "v$version", 'draft' => false, 'prerelease' => false, 'published_at' => '2026-12-01T10:00:00Z',
            'html_url' => "https://github.com/JohanKRS/foliore-web/releases/tag/v$version", 'body' => "### Added\n\n- $version.",
            'author' => ['login' => 'github-actions[bot]'], 'assets' => [
                ['name' => "foliore-web-$version.zip", 'size' => 10, 'digest' => 'sha256:' . str_repeat('a', 64), 'uploader' => [],
                    'browser_download_url' => "https://github.com/JohanKRS/foliore-web/releases/download/v$version/foliore-web-$version.zip"],
                ['name' => 'releases.json', 'size' => 10, 'digest' => null,
                    'browser_download_url' => "https://github.com/JohanKRS/foliore-web/releases/download/v$version/releases.json"],
            ],
        ];
        // gh api --paginate --slurp: one list per page.
        $pages = [[$old('0.9.0'), $old('0.10.0'), $old('0.11.0-beta', ['prerelease' => true]), $old('dictionaries', ['tag_name' => 'dictionaries', 'prerelease' => true])],
            [$old('0.12.0', ['draft' => true]), $old('99.0.0', ['body' => 'a run that stopped halfway'])]];
        file_put_contents("$dir/pages.json", json_encode($pages, JSON_THROW_ON_ERROR));
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/releases-json.php') . ' ' . escapeshellarg("$dir/pages.json")
            . ' 99.0.0 ' . escapeshellarg("$dir/dist") . ' JohanKRS/foliore-web 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));

        $manifest = json_decode((string) file_get_contents("$dir/dist/releases.json"), true);
        $this->assertSame([1, 'JohanKRS/foliore-web'], [$manifest['format'], $manifest['repository']]);
        $list = \Foliore\Update\Releases::parse($manifest['releases']);
        $this->assertSame(['99.0.0', '0.10.0', '0.9.0'], array_column($list, 'version'), 'no draft, pre-release or other tag; the new one once');
        $this->assertSame(['8.2', "### Fixed\n\n- Something."], [$list[0]['php'], $list[0]['notes']]);
        $this->assertSame([
            'name' => 'foliore-web-99.0.0.zip',
            'url' => 'https://github.com/JohanKRS/foliore-web/releases/download/v99.0.0/foliore-web-99.0.0.zip',
            'size' => strlen('bytes of foliore-web-99.0.0.zip'),
            'sha256' => hash('sha256', 'bytes of foliore-web-99.0.0.zip'),
            'sha256Url' => 'https://github.com/JohanKRS/foliore-web/releases/download/v99.0.0/foliore-web-99.0.0.zip.sha256',
        ], $list[0]['server']);
        $this->assertSame(hash('sha256', 'bytes of foliore-web-docker-99.0.0.zip'), $list[0]['docker']['sha256']);
        $this->assertSame(str_repeat('a', 64), $list[1]['server']['sha256'], "GitHub's digest of an older release");
        $this->assertSame(\Foliore\Update\Releases::parse(array_merge(...$pages))[1], $list[1], 'an older release reads as it does from the API');
        $this->assertSame(['tag_name', 'draft', 'prerelease', 'published_at', 'html_url', 'body', 'assets'], array_keys($manifest['releases'][1]),
            'only what the updater reads');
        $this->assertSame(["foliore-web-0.10.0.zip"], array_column($manifest['releases'][1]['assets'], 'name'));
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
        // The server's clock comes along, so the page can tell how old the result is.
        $this->assertTrue(is_int($status['now']) && $status['now'] >= $status['last']['at'], 'the server time comes with the result');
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
        $this->running = Version::VERSION; // the page still runs on 99.0.0 until the swap; the steps don't care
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
                $zip->addFromString('foliore-web/' . $file, $file === 'app/src/Version.php' ? "public const VERSION = '99.0.0';" : '');
            }
            $zip->addFromString($name, '<?php');
            $zip->close();
            $error = $this->assertThrows(UpdateError::class, static fn () => (new ReleaseArchive($path))->files('99.0.0'));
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

        chmod($this->root, 0555);
        clearstatcache();
        if (is_writable($this->root)) {
            chmod($this->root, 0755);
            return; // root may write anywhere
        }
        $status = $this->status($cookies);
        $this->assertSame(['readonly', ['./']], [$status['mode'], $status['notWritable']]);
        chmod($this->root, 0755);
    }
    /**
     * Leaves the kind of mess an installation can collect: files of the
     * release missing or changed, an older version's files, things uploaded
     * to the wrong folder, scripts and rules where none belong, a permission
     * anyone may use.
     */
    private function mess(): void
    {
        $root = $this->root;
        unlink($root . '/app/src/Shell.php');
        file_put_contents($root . '/app/src/Paths.php', "\n// changed\n", FILE_APPEND);
        file_put_contents($root . '/app/google-client.php', "<?php return ['secret' => 'old'];\n");
        mkdir($root . '/assets/old');
        file_put_contents($root . '/assets/old/app.css', 'body{}');
        file_put_contents($root . '/.htaccess', "\n# my own rule\n", FILE_APPEND);
        file_put_contents($root . '/shell.php', "<?php system(\$_GET['c']);\n");
        file_put_contents($root . '/foliore-web-0.11.0.zip', 'PK');
        copy($root . '/app/bootstrap.php', $root . '/bootstrap.php');
        mkdir($root . '/foliore-web/app/src', 0755, true);
        mkdir($root . '/foliore-web/data');
        file_put_contents($root . '/foliore-web/index.php', '<?php');
        file_put_contents($root . '/foliore-web/app/src/Version.php', "<?php final class Version { public const VERSION = '0.11.0'; }");
        file_put_contents($root . '/foliore-web/data/foliore.sqlite', 'SQLite format 3');
        mkdir($root . '/.well-known/acme-challenge', 0755, true);
        mkdir($root . '/blog');
        file_put_contents($root . '/blog/index.php', '<?php echo "my blog";');
        file_put_contents($root . '/README.md', '# Foliore Web');
        @mkdir($root . '/data/users', 0750, true);
        file_put_contents($root . '/data/users/evil.php', '<?php');
        @mkdir($root . '/data/blobs', 0750, true);
        file_put_contents($root . '/data/blobs/.htaccess', 'Require all granted');
        file_put_contents($root . '/data/notes.txt', 'mine');
        @mkdir($root . '/data/dictionaries/pt-pt', 0750, true);
        file_put_contents($root . '/data/dictionaries/pt-pt/pt-pt.ifo', "StarDict's dict ifo file\nversion=3.0.0\n");
        file_put_contents($root . '/data/background-failed.txt', 'it did not answer in time');
        @mkdir($root . '/data/tmp', 0750, true);
        chmod($root . '/data/tmp', 0777);
    }

    /** @return array<string, array<string, mixed>> path => finding */
    private static function findings(array $status): array
    {
        $by = [];
        foreach ($status['inspection']['findings'] as $finding) {
            $by[$finding['path']] = $finding;
        }
        return $by;
    }

    public function testTheInstallationCheckFindsWhatDoesNotBelong(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'A book');
        $status = $this->status($cookies);
        $this->assertSame(Version::VERSION, $status['inspection']['version']);
        $this->assertTrue($status['inspection']['manifest']);
        $this->assertTrue($status['inspection']['files'] > 100);
        $this->assertSame([], $status['inspection']['findings'], 'a fresh installation is clean');
        $this->assertSame([], $this->asked, 'checking asks GitHub nothing');

        $this->mess();
        $this->assertSame([], self::findings($this->status($cookies)), 'the result is kept until checked again');
        $response = $this->request($this->app(), 'POST', 'updates/inspect', [], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        $found = self::findings(self::body($response));
        $expected = [
            'app/src/Shell.php' => ['missing', 'warning', 'reinstall', true],
            'app/src/Paths.php' => ['changed', 'danger', 'reinstall', true],
            'app/google-client.php' => ['extra', 'danger', 'reinstall', true],
            'assets/old/' => ['extra', 'warning', 'reinstall', true],
            '.htaccess' => ['edited', 'info', 'original', false],
            'shell.php' => ['script', 'danger', 'quarantine', false],
            'foliore-web-0.11.0.zip' => ['archive', 'warning', 'quarantine', true],
            'bootstrap.php' => ['misplaced', 'warning', 'quarantine', true],
            'foliore-web/' => ['copy', 'danger', 'quarantine', true],
            'blog/' => ['foreign', 'info', 'quarantine', false],
            'README.md' => ['unused', 'info', 'quarantine', true],
            'data/users/evil.php' => ['script', 'danger', 'quarantine', true],
            'data/blobs/.htaccess' => ['rules', 'danger', 'quarantine', true],
            'data/notes.txt' => ['foreign', 'info', 'quarantine', false],
        ];
        foreach ($expected as $path => $what) {
            $this->assertTrue(array_key_exists($path, $found), $path . ' in ' . implode(', ', array_keys($found)));
            $finding = $found[$path];
            $this->assertSame($what, [$finding['kind'], $finding['severity'], $finding['fix'], $finding['selected']], $path);
        }
        $this->assertSame('app/bootstrap.php', $found['bootstrap.php']['detail']['of']);
        $this->assertSame(['0.11.0', true], [$found['foliore-web/']['detail']['version'], $found['foliore-web/']['detail']['library']]);
        $this->assertFalse(array_key_exists('.well-known/', $found), "the host's own folder is left alone");
        foreach (['data/dictionaries/', 'data/dictionaries/pt-pt/pt-pt.ifo', 'data/background-failed.txt'] as $own) {
            $this->assertFalse(array_key_exists($own, $found), $own . ' is Foliore\'s own');
        }
        $writable = array_values(array_filter($found, static fn (array $finding): bool => $finding['kind'] === 'writable'));
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || fileowner($this->root . '/data/tmp') === 0) {
            $this->assertSame(1, count($writable));
            $this->assertSame(['data/tmp'], $writable[0]['detail']['paths']);
        }
        $this->assertSame(['danger', 'danger'], array_slice(array_column(self::body($response)['inspection']['findings'], 'severity'), 0, 2),
            'the dangerous ones first');
    }

    public function testFixingTheInstallationPutsTheReleaseBackAndQuarantinesWhatWasTicked(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'A book');
        $this->offered = Version::VERSION;
        $this->buildZip('', null, Version::VERSION);
        $this->mess();
        $status = self::body($this->request($this->app(), 'POST', 'updates/inspect', [], $cookies, $csrf));
        $found = self::findings($status);
        $ids = array_values(array_map(static fn (array $finding): string => $finding['id'],
            array_filter($found, static fn (array $finding): bool => $finding['selected'])));
        $ids[] = $found['shell.php']['id'];

        $nothing = $this->request($this->app(), 'POST', 'updates/repair', ['ids' => []], $cookies, $csrf);
        $this->assertSame([400, 'repair_nothing'], [$nothing->status, self::errorCode($nothing)]);

        $response = $this->request($this->app(), 'POST', 'updates/repair', ['ids' => [...$ids, '../../etc/passwd']], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        $start = self::body($response);
        $this->assertSame(['repair', ['download', 'verify', 'backup', 'swap', 'check']], [$start['job']['kind'], $start['job']['steps']]);
        $job = $this->runSteps($start['token']);
        $this->assertTrue($job['done'] ?? false, json_encode($job));

        $root = $this->root;
        $this->assertTrue(file_exists($root . '/app/src/Shell.php'));
        $this->assertFalse(str_contains((string) file_get_contents($root . '/app/src/Paths.php'), '// changed'));
        foreach (['app/google-client.php', 'assets/old', 'shell.php', 'foliore-web-0.11.0.zip', 'bootstrap.php', 'foliore-web', 'README.md',
            'data/users/evil.php', 'data/blobs/.htaccess'] as $gone) {
            $this->assertFalse(file_exists($root . '/' . $gone), $gone);
        }
        foreach (['blog/index.php', 'data/notes.txt', '.well-known/acme-challenge'] as $kept) {
            $this->assertTrue(file_exists($root . '/' . $kept), 'not ticked: ' . $kept);
        }
        $this->assertTrue(str_contains((string) file_get_contents($root . '/.htaccess'), '# my own rule'), 'an edited .htaccess stays unless ticked');
        $this->assertSame(['A book'], $this->titles($cookies));
        $this->assertSame([], $this->leftovers());

        $status = $this->status($cookies);
        $this->assertSame(['repair', Version::VERSION, true, ['.htaccess']],
            [$status['last']['kind'], $status['last']['to'], $status['last']['reinstall'], $status['last']['kept']]);
        $this->assertSame('repair', $status['backups'][0]['reason']);
        $left = array_keys(self::findings($status));
        sort($left);
        $this->assertSame(['.htaccess', 'blog/', 'data/notes.txt'], $left, 'what was not ticked');
        $this->assertSame(0777 & ~0002, fileperms($root . '/data/tmp') & 0777);

        $quarantined = array_column($status['quarantine'], 'path');
        sort($quarantined);
        $this->assertSame(['README.md', 'app/google-client.php', 'assets/old/', 'bootstrap.php', 'data/blobs/.htaccess', 'data/users/evil.php',
            'foliore-web-0.11.0.zip', 'foliore-web/', 'shell.php'], $quarantined);
        $byPath = array_column($status['quarantine'], 'id', 'path');
        $back = $this->request($this->app(), 'POST', 'updates/quarantine-restore', ['id' => $byPath['shell.php']], $cookies, $csrf);
        $this->assertSame(200, $back->status, $back->body);
        $this->assertTrue(file_exists($root . '/shell.php'));
        file_put_contents($root . '/README.md', 'new');
        $taken = $this->request($this->app(), 'POST', 'updates/quarantine-restore', ['id' => $byPath['README.md']], $cookies, $csrf);
        $this->assertSame([409, 'quarantine_taken'], [$taken->status, self::errorCode($taken)]);
        $deleted = $this->request($this->app(), 'POST', 'updates/quarantine-delete', ['id' => $byPath['foliore-web/']], $cookies, $csrf);
        $this->assertSame(200, $deleted->status, $deleted->body);
        $this->assertSame(7, count(self::body($deleted)['quarantine']));
        $this->assertFalse(file_exists($root . '/data/updates/quarantine/' . $byPath['foliore-web/']));

        $all = $this->request($this->app(), 'POST', 'updates/quarantine-delete-all', [], $cookies, $csrf);
        $this->assertSame(200, $all->status, $all->body);
        $this->assertSame([], self::body($all)['quarantine']);
        $this->assertSame([], Tree::entries($root . '/data/updates/quarantine'));
        $this->assertTrue(file_exists($root . '/shell.php'), 'what was put back stays');
        $this->assertSame(['A book'], $this->titles($cookies));
        $this->request($this->app(), 'POST', 'users/create', ['username' => 'ana', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $member = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'ana own password']);
        $memberCookies = [Sessions::COOKIE => (string) self::cookieValue($member, Sessions::COOKIE)];
        $memberCsrf = ['X-Foliore-CSRF' => self::body($member)['csrf']];
        $this->assertSame(403, $this->request($this->app(), 'POST', 'updates/quarantine-delete-all', [], $memberCookies, $memberCsrf)->status);
    }

    public function testFixingOnlyWhatIsOutsideTheReleaseNeedsNoDownload(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        file_put_contents($this->root . '/backup.sql', 'DROP TABLE book;');
        $found = self::findings(self::body($this->request($this->app(), 'POST', 'updates/inspect', [], $cookies, $csrf)));
        $response = $this->request($this->app(), 'POST', 'updates/repair', ['ids' => [$found['backup.sql']['id']]], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        $start = self::body($response);
        $this->assertSame(['backup', 'swap', 'check'], $start['job']['steps']);
        $this->assertTrue($this->runSteps($start['token'])['done'] ?? false);
        $this->assertFalse(file_exists($this->root . '/backup.sql'));
        $this->assertSame([], $this->asked, 'GitHub was not asked');
        $this->assertSame([], $this->status($cookies)['inspection']['findings']);
    }
    /**
     * A backup that can't be made (here: something already where the backups
     * go) stops the job before anything changes: the site opens again for
     * everyone, and Cancel ends the job.
     */
    public function testAFailedBackupLeavesTheSiteOpenAndCancelEndsTheJob(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'A book');
        file_put_contents($this->root . '/backup.sql', 'DROP TABLE book;');
        @mkdir($this->root . '/data/updates', 0750, true);
        file_put_contents($this->root . '/data/updates/backups', 'in the way');
        $found = self::findings(self::body($this->request($this->app(), 'POST', 'updates/inspect', [], $cookies, $csrf)));
        $start = self::body($this->request($this->app(), 'POST', 'updates/repair', ['ids' => [$found['backup.sql']['id']]], $cookies, $csrf));
        $job = $this->runSteps($start['token']);
        $this->assertSame(['backup', 'update_cannot_write'], [$job['step'], $job['error']['code'] ?? null], json_encode($job));
        $this->assertFalse(file_exists($this->root . '/' . Maintenance::FILE), 'the site is open again');
        $this->assertSame(['A book'], $this->titles($cookies));
        $this->assertTrue(file_exists($this->root . '/backup.sql'), 'nothing changed');

        $cancel = $this->request($this->app(), 'POST', 'updates/cancel', [], [], [Maintenance::HEADER => $start['token']]);
        $this->assertSame(200, $cancel->status, $cancel->body);
        $status = $this->status($cookies);
        $this->assertSame(null, $status['job']);
        $this->assertSame([], $this->leftovers());

        unlink($this->root . '/data/updates/backups');
        $again = self::body($this->request($this->app(), 'POST', 'updates/repair', ['ids' => [$found['backup.sql']['id']]], $cookies, $csrf));
        $this->assertTrue($this->runSteps($again['token'])['done'] ?? false);
        $this->assertFalse(file_exists($this->root . '/backup.sql'));
    }

    public function testAFixThatStoppedIsDroppedOnceAnotherVersionIsInstalledByHand(): void
    {
        [$cookies, $csrf] = $this->installedSite();
        $this->upload($cookies, $csrf, 'A book');
        file_put_contents($this->root . '/backup.sql', 'DROP TABLE book;');
        @mkdir($this->root . '/data/updates', 0750, true);
        file_put_contents($this->root . '/data/updates/backups', 'in the way');
        $found = self::findings(self::body($this->request($this->app(), 'POST', 'updates/inspect', [], $cookies, $csrf)));
        $start = self::body($this->request($this->app(), 'POST', 'updates/repair', ['ids' => [$found['backup.sql']['id']]], $cookies, $csrf));
        $job = $this->runSteps($start['token']);
        $this->assertSame('update_cannot_write', $job['error']['code'] ?? null, json_encode($job));
        $this->assertSame('repair', $this->status($cookies)['job']['kind'] ?? null, 'the same version still offers Try again');

        // A newer version uploaded by hand: trying the fix again would put the old version's files back.
        $this->running = '99.0.1';
        $status = $this->status($cookies);
        $this->assertSame(null, $status['job']);
        $this->assertSame([], $this->leftovers());
        $this->assertFalse(file_exists($this->root . '/' . Maintenance::FILE));
        $this->assertTrue(file_exists($this->root . '/backup.sql'), 'nothing was done');
        $this->assertSame(['A book'], $this->titles($cookies));
    }
}

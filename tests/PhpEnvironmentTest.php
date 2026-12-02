<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Install\PhpEnvironment;
use Foliore\Security\Sessions;

/**
 * A host can change PHP after Foliore is installed (a new version from the
 * control panel often comes with fewer extensions). Errors then name the
 * extension instead of "Something went wrong", the page warns, and Settings
 * › Updates › Installation shows PHP and what changed in it.
 */
final class PhpEnvironmentTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';
    /** @var list<string> extensions the tests pretend are off */
    private array $off = [];

    public function setUp(): void
    {
        PhpEnvironment::$loaded = fn (string $extension): bool => !in_array($extension, $this->off, true) && extension_loaded($extension);
    }

    public function tearDown(): void
    {
        PhpEnvironment::$loaded = null;
        parent::tearDown();
    }

    private function app(): App
    {
        $app = new App($this->root, fn (): int => $this->now);
        $app->updateFetch = static fn (string $url, ?string $saveTo): array => ['status' => 200, 'body' => '[]'];
        return $app;
    }

    /** @return array{0: App, 1: array<string, string>, 2: array<string, string>} the administrator's browser */
    private function installed(): array
    {
        $this->root = $this->temporarySite();
        $app = $this->app();
        $response = $this->request($app, 'POST', 'install/finish', [
            'username' => 'Johan', 'password' => 'admin password', 'passwordConfirm' => 'admin password',
            'dataDir' => '', 'language' => 'pt-BR', 'theme' => 'dark',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        return [$app, [Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
    }

    public function testAnErrorNamesTheExtensionPhpDidNotKnow(): void
    {
        $this->off = ['sodium'];
        // In a namespace, PHP names the function and the constant with it.
        $this->assertSame(['sodium'], PhpEnvironment::forError(new \Error('Call to undefined function Foliore\Storage\sodium_crypto_box_seal_open()')));
        $this->assertSame(['sodium'], PhpEnvironment::forError(new \Error('Undefined constant "Foliore\Storage\SODIUM_CRYPTO_BOX_SEALBYTES"')));

        $this->off = ['zip'];
        $this->assertSame(['zip'], PhpEnvironment::forError(new \Error('Class "ZipArchive" not found')));
        $this->off = ['gd'];
        $this->assertSame(['gd'], PhpEnvironment::forError(new \Error('Call to undefined function Foliore\Epub\imagecreatetruecolor()')));
        $this->off = ['curl'];
        $this->assertSame(['curl'], PhpEnvironment::forError(new \Error('Undefined constant "Foliore\Ai\CURLOPT_URL"')));
        $this->off = ['pdo_sqlite'];
        $this->assertSame(['pdo_sqlite'], PhpEnvironment::forError(new \PDOException('could not find driver')));
        // Wrapped in another error, the cause still counts.
        $this->off = ['mbstring'];
        $this->assertSame(['mbstring'], PhpEnvironment::forError(new \RuntimeException('Import failed', 0, new \Error('Call to undefined function mb_substr()'))));
    }

    public function testAnyOtherErrorIsLeftAloneUnlessANeededExtensionIsOff(): void
    {
        $this->assertSame([], PhpEnvironment::forError(new \RuntimeException('Cannot write a book file')));
        $this->assertSame([], PhpEnvironment::forError(new \Error('Call to undefined function Foliore\Library\nothing_like_this()')));
        // A function of an extension that is on is a bug, not a setting.
        $this->assertSame([], PhpEnvironment::forError(new \Error('Call to undefined function sodium_not_a_function()')));
        // With one Foliore needs turned off, that is the likely cause of whatever went wrong.
        $this->off = ['sodium'];
        $this->assertSame(['sodium'], PhpEnvironment::forError(new \RuntimeException('Cannot write a book file')));
        $this->off = ['gd', 'sodium'];
        $this->assertSame(['gd', 'sodium'], PhpEnvironment::forError(new \Error('Call to undefined function imagesx()')));
        $this->assertSame(null, PhpEnvironment::error(new \Foliore\Http\HttpError(404, 'book_not_found')), 'an answer the page already explains stays as it is');
    }

    public function testTheAnswerSaysWhatToTurnOnInsteadOfServerError(): void
    {
        $this->off = ['sodium'];
        $error = new \Error('Undefined constant "Foliore\Storage\SODIUM_CRYPTO_BOX_SEALBYTES"');
        $api = App::failure($error, false);
        $this->assertSame(503, $api->status);
        $body = self::body($api);
        $this->assertSame('php_extension_missing', $body['error']['code']);
        $this->assertSame(['sodium'], $body['error']['extensions']);
        $this->assertSame('sodium', $body['error']['list']);
        $this->assertSame(1, $body['error']['count']);
        $this->assertTrue(str_contains($body['error']['message'], 'sodium extension'), $body['error']['message']);

        $page = App::failure($error, true);
        $this->assertSame(503, $page->status);
        $this->assertTrue(str_contains($page->body, 'missing its sodium extension'), 'the page names it too');

        $this->off = [];
        $other = App::failure(new \RuntimeException('boom'), false);
        $this->assertSame(500, $other->status);
        $this->assertSame('server_error', self::body($other)['error']['code']);
    }

    public function testThePageWarnsEveryoneWhenFolioreLacksAnExtension(): void
    {
        [$app, $cookies] = $this->installed();
        $this->assertSame([], self::body($this->request($app, 'GET', 'state', null, $cookies))['phpMissing']);

        $this->off = ['sodium'];
        $this->assertSame(['sodium'], self::body($this->request($app, 'GET', 'state', null, $cookies))['phpMissing']);
        // Before signing in too: signing in needs it.
        $this->assertSame(['sodium'], self::body($this->request($app, 'GET', 'state'))['phpMissing']);
    }

    public function testAChangeOfPhpShowsToAdministratorsUntilOneOpensUpdates(): void
    {
        [$app, $cookies] = $this->installed();
        // The first look only remembers what is there.
        $state = self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->assertSame([], $state['phpTurnedOff']);
        $this->assertSame(null, self::body($this->request($app, 'GET', 'updates', null, $cookies))['php']['change']);

        // The host turns gd off.
        $this->off = ['gd'];
        $this->now += 3600;
        $state = self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->assertSame(['gd'], $state['phpTurnedOff']);
        $this->assertSame([], $state['phpMissing'], 'gd is not one Foliore needs to open books');

        $status = self::body($this->request($app, 'GET', 'updates', null, $cookies));
        $php = $status['php'];
        $this->assertSame(PHP_VERSION, $php['version']);
        $this->assertSame(['gd'], $php['change']['off']);
        $this->assertSame([], $php['change']['on']);
        $this->assertSame($this->now, $php['change']['at']);
        $gd = array_values(array_filter($php['items'], static fn (array $item): bool => $item['id'] === 'ext_gd'))[0];
        $this->assertFalse($gd['ok']);
        $ids = array_column($php['items'], 'id');
        foreach (['php', 'ext_sodium', 'ext_zip', 'sqlite', 'memory', 'time', 'upload_size'] as $id) {
            $this->assertTrue(in_array($id, $ids, true), "Installation shows $id");
        }
        $this->assertFalse(in_array('root_writable', $ids, true), 'the installer\'s folder check stays in the installer');

        // Seen: the banner goes away, the change stays in Installation.
        $this->assertSame([], self::body($this->request($app, 'GET', 'state', null, $cookies))['phpTurnedOff']);
        $this->assertSame(['gd'], self::body($this->request($app, 'GET', 'updates', null, $cookies))['php']['change']['off']);

        // Turned on again: that is the change now.
        $this->off = [];
        $this->assertSame([], self::body($this->request($app, 'GET', 'state', null, $cookies))['phpTurnedOff']);
        $change = self::body($this->request($app, 'GET', 'updates', null, $cookies))['php']['change'];
        $this->assertSame([], $change['off']);
        $this->assertSame(['gd'], $change['on']);
    }

    public function testOffAndOnAgainBeforeAnyoneLookedShowsWhatIsStillOff(): void
    {
        [$app, $cookies] = $this->installed();
        self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->off = ['gd', 'intl'];
        self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->off = ['intl'];
        $this->assertSame(['intl'], self::body($this->request($app, 'GET', 'state', null, $cookies))['phpTurnedOff']);
        $change = self::body($this->request($app, 'GET', 'updates', null, $cookies))['php']['change'];
        $this->assertSame(['intl'], $change['off']);
        $this->assertSame([], $change['on'], 'gd went off and back on: nothing to say about it');
    }

    public function testAnUpdateWaitsForTheExtensionsFolioreNeeds(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $app->updateFetch = static fn (string $url, ?string $saveTo): array => ['status' => 200, 'body' => json_encode([[
            'tag_name' => 'v99.0.0', 'draft' => false, 'prerelease' => false,
            'html_url' => 'https://github.com/JohanKRS/foliore-web/releases/tag/v99.0.0', 'published_at' => '2027-01-15T12:00:00Z',
            'body' => "### Added\n\n- A test.\n\n<!-- foliore-web: php>=8.1 -->\n",
            'assets' => [['name' => 'foliore-web-99.0.0.zip', 'browser_download_url' => 'https://github.com/x.zip', 'size' => 1000, 'digest' => 'sha256:' . str_repeat('a', 64)]],
        ]], JSON_THROW_ON_ERROR)];
        $checked = $this->request($app, 'POST', 'updates/check', [], $cookies, $csrf);
        $this->assertSame(200, $checked->status, $checked->body);
        $this->assertSame([], self::body($checked)['ready']['missing']);

        $this->off = ['sodium'];
        $ready = self::body($this->request($app, 'GET', 'updates', null, $cookies))['ready'];
        $this->assertSame(['sodium'], $ready['missing']);
        $this->assertFalse($ready['ok']);
    }

    public function testMembersDoNotSeeTheAdministratorsBanner(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $created = $this->request($app, 'POST', 'users/create', ['username' => 'reader', 'password' => 'temporary pass', 'role' => 'member'], $cookies, $csrf);
        $this->assertSame(200, $created->status, $created->body);
        $login = $this->request($app, 'POST', 'auth/login', ['username' => 'reader', 'password' => 'temporary pass', 'newPassword' => 'my own password']);
        $this->assertSame(200, $login->status, $login->body);
        $member = [Sessions::COOKIE => (string) self::cookieValue($login, Sessions::COOKIE)];
        self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->off = ['gd'];
        $state = self::body($this->request($app, 'GET', 'state', null, $member));
        $this->assertFalse(array_key_exists('phpTurnedOff', $state));
        $this->assertSame([], $state['phpMissing']);
    }
}

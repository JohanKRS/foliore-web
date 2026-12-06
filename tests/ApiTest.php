<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\App;
use Foliore\Http\Request;
use Foliore\Security\LoginThrottle;
use Foliore\Security\Sessions;

final class ApiTest extends TestCase
{
    private int $now = 1_800_000_000;

    private function app(string $root): App
    {
        return new App($root, fn (): int => $this->now);
    }

    /** @return array{0: App, 1: array<string, string>, 2: string} app, cookies, csrf */
    private function installed(): array
    {
        $root = $this->temporarySite();
        $app = $this->app($root);
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'correct horse battery',
            'passwordConfirm' => 'correct horse battery',
            'dataDir' => '',
            'language' => 'pt-BR',
            'theme' => 'dark',
        ]);
        $this->assertSame(200, $response->status, $response->body);
        $token = self::cookieValue($response, Sessions::COOKIE);
        $this->assertTrue($token !== null && strlen($token) === 64);
        return [$app, [Sessions::COOKIE => $token], self::body($response)['csrf']];
    }

    public function testStateBeforeInstall(): void
    {
        $app = $this->app($this->temporarySite());
        $response = $this->request($app, 'GET', 'state', null, [], ['Accept-Language' => 'pt-BR,pt;q=0.9,en;q=0.8']);
        $state = self::body($response);
        $this->assertFalse($state['installed']);
        $this->assertSame('pt-BR', $state['language']);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
        $this->assertTrue(str_contains($response->headers['Content-Security-Policy'], "script-src 'self'"));
        $this->assertSame('DENY', $response->headers['X-Frame-Options']);
    }

    public function testRequirementsOnlyBeforeInstall(): void
    {
        $root = $this->temporarySite();
        $app = $this->app($root);
        $body = self::body($this->request($app, 'GET', 'install/requirements'));
        $this->assertTrue($body['ok']);
        [$installedApp] = $this->installed();
        $this->assertSame('already_installed', self::errorCode($this->request($installedApp, 'GET', 'install/requirements')));
    }

    public function testInstallFlowSignsIn(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $cookie = $this->request($app, 'GET', 'state')->cookies;
        $this->assertSame([], $cookie);
        $state = self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->assertTrue($state['installed']);
        $this->assertTrue($state['authenticated']);
        $this->assertSame($csrf, $state['csrf']);
        $this->assertSame('pt-BR', $state['language']);
        $this->assertSame('dark', $state['theme']);
        $this->assertSame('standard', $state['darkBackground']);
        $this->assertSame('data/probe.txt', $state['dataProbeUrl']);

        $anonymous = self::body($this->request($app, 'GET', 'state'));
        $this->assertFalse($anonymous['authenticated']);
        $this->assertFalse(isset($anonymous['csrf']));
    }

    public function testSessionCookieIsLockedDown(): void
    {
        $root = $this->temporarySite();
        $response = $this->request($this->app($root), 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse battery', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $options = $response->cookies[0]['options'];
        $this->assertTrue($options['httponly']);
        $this->assertTrue($options['secure']);
        $this->assertSame('Strict', $options['samesite']);
        $this->assertSame('/library/', $options['path']);
    }

    public function testInstallRejectsMismatchedPasswords(): void
    {
        $root = $this->temporarySite();
        $response = $this->request($this->app($root), 'POST', 'install/finish', [
            'password' => 'correct horse battery', 'passwordConfirm' => 'correct horse', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame('passwords_do_not_match', self::errorCode($response));
        $this->assertFalse(is_file("$root/config.php"));
    }

    public function testInstallCannotRunTwice(): void
    {
        [$app] = $this->installed();
        $response = $this->request($app, 'POST', 'install/finish', [
            'password' => 'attacker password', 'passwordConfirm' => 'attacker password', 'dataDir' => '', 'language' => 'en', 'theme' => 'system',
        ]);
        $this->assertSame(409, $response->status);
        $this->assertSame('already_installed', self::errorCode($response));
        $this->assertSame('already_installed', self::errorCode($this->request($app, 'POST', 'install/prepare', ['dataDir' => 'other'])));
    }

    public function testPostsNeedTheRequestHeaderJsonAndSameOrigin(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $headers = ['X-Foliore-CSRF' => $csrf];
        $this->assertSame('missing_request_header', self::errorCode(
            $this->request($app, 'POST', 'auth/logout', [], $cookies, $headers + ['X-Foliore-Request' => ''])));
        $this->assertSame('json_required', self::errorCode(
            $this->request($app, 'POST', 'auth/logout', [], $cookies, $headers + ['Content-Type' => 'text/plain'])));
        $this->assertSame('cross_origin', self::errorCode(
            $this->request($app, 'POST', 'auth/logout', [], $cookies, $headers + ['Origin' => 'https://evil.example'])));
        $this->assertSame('bad_csrf_token', self::errorCode(
            $this->request($app, 'POST', 'auth/logout', [], $cookies)));
        $this->assertSame('bad_csrf_token', self::errorCode(
            $this->request($app, 'POST', 'auth/logout', [], $cookies, ['X-Foliore-CSRF' => str_repeat('0', 64)])));
        $ok = $this->request($app, 'POST', 'auth/logout', [], $cookies, $headers + ['Origin' => 'https://books.example.org']);
        $this->assertSame(200, $ok->status, $ok->body);
    }

    public function testSignedInRoutesNeedASession(): void
    {
        [$app] = $this->installed();
        $this->assertSame(401, $this->request($app, 'GET', 'settings')->status);
        $this->assertSame(401, $this->request($app, 'GET', 'settings', null, [Sessions::COOKIE => str_repeat('a', 64)])->status);
        $this->assertSame(404, $this->request($app, 'GET', 'nope')->status);
        $this->assertSame(405, $this->request($app, 'PUT', 'state')->status);
    }

    public function testLoginLogoutAndThrottle(): void
    {
        [$app] = $this->installed();
        $wrong = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'wrong password']);
        $this->assertSame(401, $wrong->status);
        $this->assertSame('wrong_password', self::errorCode($wrong));
        $this->assertSame([], $wrong->cookies);

        $login = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery']);
        $this->assertSame(200, $login->status);
        $cookies = [Sessions::COOKIE => (string) self::cookieValue($login, Sessions::COOKIE)];
        $csrf = self::body($login)['csrf'];
        $this->assertTrue(self::body($this->request($app, 'GET', 'state', null, $cookies))['authenticated']);

        $logout = $this->request($app, 'POST', 'auth/logout', [], $cookies, ['X-Foliore-CSRF' => $csrf]);
        $this->assertSame('', self::cookieValue($logout, Sessions::COOKIE));
        $this->assertFalse(self::body($this->request($app, 'GET', 'state', null, $cookies))['authenticated']);

        for ($i = 0; $i < LoginThrottle::FREE_FAILURES; $i++) {
            $last = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'guess ' . $i]);
        }
        $this->assertSame(30, self::body($last)['error']['retryAfter']);
        $blocked = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery']);
        $this->assertSame(429, $blocked->status, 'even the right password waits');
        $this->assertSame('30', $blocked->headers['Retry-After']);
        $this->assertSame(200, $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery'], [], [], '203.0.113.99')->status);
        $this->now += 31;
        $this->assertSame(200, $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery'])->status);
    }

    public function testPreferences(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $headers = ['X-Foliore-CSRF' => $csrf];
        $saved = self::body($this->request($app, 'POST', 'settings/preferences', ['theme' => 'light', 'language' => 'ja'], $cookies, $headers));
        $this->assertSame(['language' => 'ja', 'theme' => 'light', 'darkBackground' => 'standard'], $saved);
        $darker = self::body($this->request($app, 'POST', 'settings/preferences', ['darkBackground' => 'darker'], $cookies, $headers));
        $this->assertSame(['language' => 'ja', 'theme' => 'light', 'darkBackground' => 'darker'], $darker);
        $this->assertSame('invalid_dark_background', self::errorCode($this->request($app, 'POST', 'settings/preferences', ['darkBackground' => 'black'], $cookies, $headers)));
        $this->assertSame('invalid_theme', self::errorCode($this->request($app, 'POST', 'settings/preferences', ['theme' => 'neon'], $cookies, $headers)));
        $this->assertSame('invalid_language', self::errorCode($this->request($app, 'POST', 'settings/preferences', ['language' => '../../etc'], $cookies, $headers)));
        $this->assertSame('invalid_field', self::errorCode($this->request($app, 'POST', 'settings/preferences', ['theme' => ['dark']], $cookies, $headers)));
        $settings = self::body($this->request($app, 'GET', 'settings', null, $cookies));
        $this->assertSame('ja', $settings['language']);
        $this->assertSame('darker', $settings['darkBackground']);
        $this->assertSame(1, $settings['sessions']);
        $this->assertTrue($settings['dataInsideWebFolder']);
        $shell = $this->request($app, 'GET', '');
        $this->assertSame(404, $shell->status, 'an empty api route is not the page');
    }

    public function testShellUsesSavedLanguageAndTheme(): void
    {
        [$app] = $this->installed();
        $page = $app->handle(new Request('GET', [], ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'], []));
        $this->assertSame(200, $page->status);
        $this->assertSame(1, preg_match('/<html lang="pt-BR" data-theme="dark" data-dark="standard" data-assets="[0-9a-f]{12}" data-version="[^"]+" data-page="app">/', $page->body));
        $this->assertTrue(str_contains($page->body, 'assets/js/main.js?v='));
        // A dark theme chosen in Settings: one colour for the browser's bar, whatever the system's.
        $this->assertTrue(str_contains($page->body, '<meta name="theme-color" content="#111411">'));
        $this->assertTrue(str_contains($page->body, '<link rel="manifest" href="index.php?pwa=manifest" crossorigin="use-credentials">'));
        $this->assertFalse(str_contains($page->body, '<script>'), 'no inline scripts');
        // The page and every JSON answer name the version, so a page opened before an update can tell.
        $this->assertTrue(str_contains($page->body, 'data-version="' . \Foliore\Version::VERSION . '"'));
        $this->assertSame(\Foliore\Version::VERSION, $this->request($app, 'GET', 'state')->headers['X-Foliore-Version'] ?? null);
    }

    public function testInstalledAppOpensInTheAccountsTheme(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $opening = function (array $with) use ($app): string {
            $response = $app->handle(new Request('GET', ['pwa' => 'manifest'], ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'], $with));
            $this->assertSame(200, $response->status);
            return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR)['background_color'];
        };
        $choose = fn (array $preferences) => $this->request($app, 'POST', 'settings/preferences', $preferences, $cookies, ['X-Foliore-CSRF' => $csrf]);
        // The dark theme, signed in or not (the sign-in page uses the first account's choices).
        $this->assertSame('#111411', $opening($cookies));
        $this->assertSame('#111411', $opening([]));
        $choose(['darkBackground' => 'darker']);
        $this->assertSame('#0B0C0B', $opening($cookies));
        $choose(['theme' => 'light']);
        $this->assertSame('#F8F3EA', $opening($cookies));
        // One colour is kept with the installed app, so "follow the system" opens dark.
        $choose(['theme' => 'system']);
        $this->assertSame('#0B0C0B', $opening($cookies));
    }

    public function testShellUsesTheDarkerBackground(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $this->request($app, 'POST', 'settings/preferences', ['darkBackground' => 'darker'], $cookies, ['X-Foliore-CSRF' => $csrf]);
        $page = $app->handle(new Request('GET', [], ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php'], []));
        $this->assertSame(1, preg_match('/<html lang="pt-BR" data-theme="dark" data-dark="darker" /', $page->body));
        $this->assertTrue(str_contains($page->body, '<meta name="theme-color" content="#0B0C0B">'));
        $state = self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->assertSame('darker', $state['darkBackground']);
    }

    public function testChangePasswordSignsOutOtherBrowsers(): void
    {
        [$app, $cookies, $csrf] = $this->installed();
        $other = $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery'], [], [], '203.0.113.50');
        $otherCookies = [Sessions::COOKIE => (string) self::cookieValue($other, Sessions::COOKIE)];
        $headers = ['X-Foliore-CSRF' => $csrf];

        $wrong = $this->request($app, 'POST', 'settings/password', ['current' => 'nope', 'new' => 'brand new password', 'confirm' => 'brand new password'], $cookies, $headers);
        $this->assertSame('wrong_current_password', self::errorCode($wrong));
        $short = $this->request($app, 'POST', 'settings/password', ['current' => 'correct horse battery', 'new' => 'short', 'confirm' => 'short'], $cookies, $headers);
        $this->assertSame('password_too_short', self::errorCode($short));

        $changed = $this->request($app, 'POST', 'settings/password', ['current' => 'correct horse battery', 'new' => 'brand new password', 'confirm' => 'brand new password'], $cookies, $headers);
        $this->assertSame(['changed' => true, 'signedOutOthers' => 1], self::body($changed));
        $this->assertTrue(self::body($this->request($app, 'GET', 'state', null, $cookies))['authenticated']);
        $this->assertFalse(self::body($this->request($app, 'GET', 'state', null, $otherCookies))['authenticated']);
        $this->assertSame(401, $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'correct horse battery'])->status);
        $this->assertSame(200, $this->request($app, 'POST', 'auth/login', ['username' => 'admin', 'password' => 'brand new password'])->status);
    }

    public function testMissingDatabaseIsReportedNotRecreated(): void
    {
        [$app] = $this->installed();
        $root = $app->root;
        foreach (glob("$root/data/foliore.sqlite*") ?: [] as $file) {
            unlink($file);
        }
        $fresh = $this->app($root);
        $response = $this->request($fresh, 'GET', 'state');
        $this->assertSame('database_missing', self::errorCode($response));
        $this->assertFalse(is_file("$root/data/foliore.sqlite"));
    }

    public function testPreferredLanguage(): void
    {
        $cases = [
            'pt-BR,pt;q=0.9' => 'pt-BR',
            'pt-PT' => 'pt-BR',
            'zh-TW,zh;q=0.8' => 'zh-CN',
            'de-AT' => 'de',
            'ko,ja;q=0.5' => 'ja',
            '' => 'en',
            'xx' => 'en',
        ];
        foreach ($cases as $header => $expected) {
            $request = new Request('GET', [], ['HTTP_ACCEPT_LANGUAGE' => $header], []);
            $this->assertSame($expected, \Foliore\Api\AuthController::preferredLanguage($request), $header);
        }
    }

    /** A database another request holds for too long answers 503 server_busy, which the page asks again for, not a server error. */
    public function testBusyDatabaseIsATemporaryAnswer(): void
    {
        $busy = new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
        $busy->errorInfo = ['HY000', 5, 'database is locked'];
        $other = new \PDOException('SQLSTATE[HY000]: General error: 1 no such table: book');
        $other->errorInfo = ['HY000', 1, 'no such table: book'];
        $check = \Closure::bind(static fn (\Throwable $error): bool => App::busy($error), null, App::class);
        $this->assertTrue($check($busy));
        $this->assertFalse($check($other));
        $this->assertFalse($check(new \RuntimeException('database is locked')));
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Accounts\Accounts;
use Foliore\App;
use Foliore\Config;
use Foliore\Security\SecretBox;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;
use Foliore\Storage\Database;
use Foliore\Storage\Migrator;
use Foliore\Storage\Settings;

final class AccountsTest extends TestCase
{
    private int $now = 1_800_000_000;
    private string $root = '';

    private function app(): App
    {
        return new App($this->root, fn (): int => $this->now);
    }

    /** A browser signed in: its cookies and its CSRF header. */
    private function browser(\Foliore\Http\Response $response): array
    {
        $this->assertSame(200, $response->status, $response->body);
        return [[Sessions::COOKIE => (string) self::cookieValue($response, Sessions::COOKIE)], ['X-Foliore-CSRF' => self::body($response)['csrf']]];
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
        [$cookies, $csrf] = $this->browser($response);
        return [$app, $cookies, $csrf];
    }

    private function createUser(App $app, array $cookies, array $csrf, string $username, string $password = 'temporary pass', string $role = 'member'): array
    {
        $response = $this->request($app, 'POST', 'users/create', ['username' => $username, 'password' => $password, 'role' => $role], $cookies, $csrf);
        $this->assertSame(200, $response->status, $response->body);
        return self::body($response)['user'];
    }

    /** Signs in for the first time with the password an administrator chose, choosing $own. */
    private function firstSignIn(App $app, string $username, string $temporary, string $own): array
    {
        $response = $this->request($app, 'POST', 'auth/login', ['username' => $username, 'password' => $temporary, 'newPassword' => $own]);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertTrue(Vault::parseRecoveryKey((string) self::body($response)['recoveryKey']) !== null, 'the person gets their own recovery key');
        return [...$this->browser($response), self::body($response)['recoveryKey']];
    }

    private function upload(App $app, array $cookies, array $csrf, string $title): string
    {
        $bytes = (string) file_get_contents($this->makeEpub(['title' => $title]));
        $start = $this->request($app, 'POST', 'uploads/start', ['name' => 'book.epub', 'size' => strlen($bytes)], $cookies, $csrf);
        $this->assertSame(200, $start->status, $start->body);
        $id = self::body($start)['id'];
        $part = $this->rawRequest($app, 'POST', ['api' => 'uploads/part', 'id' => $id, 'offset' => '0'], $bytes, $cookies, $csrf);
        $this->assertSame(200, $part->status, $part->body);
        $finish = $this->request($app, 'POST', 'uploads/finish', ['id' => $id], $cookies, $csrf);
        $this->assertSame(200, $finish->status, $finish->body);
        return self::body($finish)['result']['bookId'];
    }

    /** @return list<string> */
    private function titles(App $app, array $cookies): array
    {
        $response = $this->request($app, 'GET', 'books', null, $cookies);
        $this->assertSame(200, $response->status, $response->body);
        return array_map(static fn (array $book): string => (string) $book['title'], self::body($response)['books']);
    }

    public function testInstallerMakesTheFirstAdministrator(): void
    {
        [$app, $cookies] = $this->installed();
        $state = self::body($this->request($app, 'GET', 'state', null, $cookies));
        $this->assertSame('Johan', $state['account']['username']);
        $this->assertSame('admin', $state['account']['role']);
        $users = self::body($this->request($app, 'GET', 'users', null, $cookies))['users'];
        $this->assertTrue(is_int($users[0]['lastSignInAt']), 'installing counts as the first sign-in');
        $anonymous = self::body($this->request($this->app(), 'GET', 'state'));
        $this->assertFalse(array_key_exists('askUsername', $anonymous));
        $this->assertSame('pt-BR', $anonymous['language']);
        $this->assertSame('username_required', self::errorCode($this->request($this->app(), 'POST', 'auth/login', ['password' => 'admin password'])),
            'even the only account signs in with its name');
        $this->assertSame(200, $this->request($this->app(), 'POST', 'auth/login', ['username' => 'JOHAN', 'password' => 'admin password'])->status,
            'names match whatever their case');
    }

    public function testNewAccountChoosesItsOwnPasswordAndHasItsOwnLibrary(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $this->upload($app, $admin, $adminCsrf, 'Admin book');
        $user = $this->createUser($app, $admin, $adminCsrf, 'ana');
        $this->assertSame('new', $user['passwordState']);
        $this->assertSame('username_taken', self::errorCode(
            $this->request($app, 'POST', 'users/create', ['username' => 'ANA', 'password' => 'another pass', 'role' => 'member'], $admin, $adminCsrf)));

        $this->assertSame('username_required', self::errorCode($this->request($this->app(), 'POST', 'auth/login', ['password' => 'temporary pass'])));
        $this->assertSame('wrong_password', self::errorCode($this->request($this->app(), 'POST', 'auth/login', ['username' => 'nobody', 'password' => 'temporary pass'])));
        $required = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass']);
        $this->assertSame(409, $required->status);
        $this->assertSame('password_change_required', self::errorCode($required));
        $this->assertSame('new', self::body($required)['error']['reason']);
        $this->assertSame([], $required->cookies, 'no session before the person chooses a password');
        $this->assertSame('password_unchanged', self::errorCode($this->request($this->app(), 'POST', 'auth/login',
            ['username' => 'ana', 'password' => 'temporary pass', 'newPassword' => 'temporary pass'])));

        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $this->assertSame([], $this->titles($this->app(), $ana), 'a new account starts with an empty library');
        $this->upload($this->app(), $ana, $anaCsrf, 'Ana book');
        $this->assertSame(['Ana book'], $this->titles($this->app(), $ana));
        $this->assertSame(['Admin book'], $this->titles($this->app(), $admin));
        $state = self::body($this->request($this->app(), 'GET', 'state', null, $ana));
        $this->assertSame('member', $state['account']['role']);
        $this->assertSame('pt-BR', $state['language'], 'the library starts in the language of the administrator who made it');

        // The temporary password no longer works; the person's own does.
        $this->assertSame('wrong_password', self::errorCode($this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'temporary pass'])));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'ana own password'])->status);

        // The library is a folder of its own, locked with the person's password, not the administrator's.
        $accounts = new Accounts(Database::open($this->root . '/data/foliore.sqlite'));
        $libraryDir = $accounts->findByUsername('ana')->libraryDir;
        $this->assertTrue(preg_match('~^users/[a-f0-9]{32}$~', $libraryDir) === 1);
        $settings = new Settings(Database::open($this->root . '/data/' . $libraryDir . '/foliore.sqlite'));
        $this->assertTrue(Vault::exists($settings));
        Vault::unlockWithPassword($settings, 'ana own password');
        $this->assertThrows(\Foliore\Security\VaultError::class, static fn () => Vault::unlockWithPassword($settings, 'temporary pass'));
    }

    public function testOnlyAdministratorsManageAccounts(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $user = $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $this->assertSame('admin_only', self::errorCode($this->request($this->app(), 'GET', 'users', null, $ana)));
        $this->assertSame('admin_only', self::errorCode($this->request($this->app(), 'POST', 'users/create',
            ['username' => 'eve', 'password' => 'temporary pass', 'role' => 'admin'], $ana, $anaCsrf)));

        $list = self::body($this->request($this->app(), 'GET', 'users', null, $admin))['users'];
        $this->assertSame(['ana', 'Johan'], array_column($list, 'username'));
        $this->assertSame([false, true], array_column($list, 'you'));
        $this->assertSame([1, 1], array_column($list, 'sessions'));

        // There is always an administrator, and nobody demotes or deletes themselves.
        $johanId = $list[1]['id'];
        $this->assertSame('cannot_demote_self', self::errorCode($this->request($this->app(), 'POST', 'users/role', ['id' => $johanId, 'role' => 'member'], $admin, $adminCsrf)));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/role', ['id' => $user['id'], 'role' => 'admin'], $admin, $adminCsrf)->status);
        $this->assertSame(200, $this->request($this->app(), 'GET', 'users', null, $ana)->status, 'a promotion counts at once');
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/role', ['id' => $johanId, 'role' => 'member'], $ana, $anaCsrf)->status);
        $this->assertSame('cannot_demote_self', self::errorCode($this->request($this->app(), 'POST', 'users/role', ['id' => $user['id'], 'role' => 'member'], $ana, $anaCsrf)));
        $this->assertSame('admin_only', self::errorCode($this->request($this->app(), 'GET', 'users', null, $admin)));

        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/rename', ['id' => $johanId, 'username' => 'johan.k'], $ana, $anaCsrf)->status);
        $this->assertSame('username_invalid', self::errorCode($this->request($this->app(), 'POST', 'users/rename', ['id' => $johanId, 'username' => 'no spaces'], $ana, $anaCsrf)));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'auth/login', ['username' => 'johan.k', 'password' => 'admin password'])->status);
    }

    public function testResetPasswordKeepsTheLibraryWithTheRecoveryKey(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $user = $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf, $recoveryKey] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $book = $this->upload($this->app(), $ana, $anaCsrf, 'Ana book');

        $this->assertSame('use_change_password', self::errorCode($this->request($this->app(), 'POST', 'users/reset-password',
            ['id' => self::body($this->request($this->app(), 'GET', 'state', null, $admin))['account']['id'], 'password' => 'whatever pass'], $admin, $adminCsrf)));
        $reset = $this->request($this->app(), 'POST', 'users/reset-password', ['id' => $user['id'], 'password' => 'given by admin'], $admin, $adminCsrf);
        $this->assertSame('reset', self::body($reset)['user']['passwordState']);
        $this->assertSame('not_signed_in', self::errorCode($this->request($this->app(), 'GET', 'books', null, $ana)), 'a reset signs the account out everywhere');

        $required = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'given by admin']);
        $this->assertSame('password_change_required', self::errorCode($required));
        $this->assertSame('reset', self::body($required)['error']['reason']);
        $this->assertTrue(self::body($required)['error']['libraryLocked']);
        $login = ['username' => 'ana', 'password' => 'given by admin', 'newPassword' => 'ana second password'];
        $this->assertSame('recovery_key_required', self::errorCode($this->request($this->app(), 'POST', 'auth/login', $login)));
        $this->assertSame('wrong_recovery_key', self::errorCode($this->request($this->app(), 'POST', 'auth/login',
            $login + ['recoveryKey' => 'AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AAAA'])));

        $response = $this->request($this->app(), 'POST', 'auth/login', $login + ['recoveryKey' => strtolower($recoveryKey)]);
        [$ana, $anaCsrf] = $this->browser($response);
        $this->assertSame(null, self::body($response)['recoveryKey'], 'the recovery key keeps working');
        $this->assertSame(['Ana book'], $this->titles($this->app(), $ana));
        $prepared = $this->request($this->app(), 'POST', 'books/prepare', ['id' => $book], $ana, $anaCsrf);
        $this->assertSame(200, $prepared->status, $prepared->body);
        $file = $this->rawRequest($this->app(), 'GET', ['api' => 'books/file', 'id' => $book], '', $ana);
        $this->assertSame(200, $file->status, 'the books open again');
    }

    public function testResetWithoutTheRecoveryKeyStartsOver(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $this->upload($app, $admin, $adminCsrf, 'Admin book');
        $user = $this->createUser($app, $admin, $adminCsrf, 'ana', 'temporary pass', 'admin');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $this->upload($this->app(), $ana, $anaCsrf, 'Ana book');
        $this->request($this->app(), 'POST', 'users/reset-password', ['id' => $user['id'], 'password' => 'given by admin'], $admin, $adminCsrf);

        $response = $this->request($this->app(), 'POST', 'auth/login',
            ['username' => 'ana', 'password' => 'given by admin', 'newPassword' => 'ana second password', 'startOver' => true]);
        [$ana, $anaCsrf] = $this->browser($response);
        $this->assertTrue(is_string(self::body($response)['recoveryKey']), 'a new library key, a new recovery key');
        $this->assertSame([], $this->titles($this->app(), $ana));
        $this->upload($this->app(), $ana, $anaCsrf, 'Ana second book');
        $this->assertSame(['Ana second book'], $this->titles($this->app(), $ana), 'the new library key works');
        $this->assertSame(['Admin book'], $this->titles($this->app(), $admin), 'other libraries are not touched');

        // The first account's library lives in the main database: it empties in place, keeping the accounts.
        $johanId = self::body($this->request($this->app(), 'GET', 'state', null, $admin))['account']['id'];
        $this->request($this->app(), 'POST', 'users/reset-password', ['id' => $johanId, 'password' => 'given by ana'], $ana, $anaCsrf);
        $required = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'johan', 'password' => 'given by ana']);
        $this->assertTrue(self::body($required)['error']['mainLibrary']);
        [$admin, $adminCsrf] = $this->browser($this->request($this->app(), 'POST', 'auth/login',
            ['username' => 'johan', 'password' => 'given by ana', 'newPassword' => 'admin new password', 'startOver' => true]));
        $this->assertSame([], $this->titles($this->app(), $admin));
        $this->upload($this->app(), $admin, $adminCsrf, 'Admin second book');
        $this->assertSame(['Admin second book'], $this->titles($this->app(), $admin));
        $this->assertSame(['Ana second book'], $this->titles($this->app(), $ana), 'still signed in, with its own library');
        $this->assertSame(2, count(self::body($this->request($this->app(), 'GET', 'users', null, $admin))['users']));
        $state = self::body($this->request($this->app(), 'GET', 'state', null, $admin));
        $this->assertSame('pt-BR', $state['language'], 'the sign-in page keeps its language');
    }

    public function testDeleteRemovesTheAccountAndItsLibrary(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $user = $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $this->upload($this->app(), $ana, $anaCsrf, 'Ana book');
        $folder = $this->root . '/data/' . (new Accounts(Database::open($this->root . '/data/foliore.sqlite')))->findByUsername('ana')->libraryDir;
        $this->assertTrue(is_dir($folder));

        $this->assertSame('confirm_username', self::errorCode($this->request($this->app(), 'POST', 'users/delete', ['id' => $user['id'], 'confirm' => 'an'], $admin, $adminCsrf)));
        $johanId = self::body($this->request($this->app(), 'GET', 'state', null, $admin))['account']['id'];
        $this->assertSame('cannot_delete_self', self::errorCode($this->request($this->app(), 'POST', 'users/delete', ['id' => $johanId, 'confirm' => 'Johan'], $admin, $adminCsrf)));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/delete', ['id' => $user['id'], 'confirm' => 'ana'], $admin, $adminCsrf)->status);
        $this->assertFalse(is_dir($folder));
        $this->assertSame('not_signed_in', self::errorCode($this->request($this->app(), 'GET', 'books', null, $ana)));
        $this->assertSame('wrong_password', self::errorCode($this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'ana own password'])));

        // The first account cannot be deleted: its library is the main database.
        $other = $this->createUser($this->app(), $admin, $adminCsrf, 'bia', 'temporary pass', 'admin');
        [$bia, $biaCsrf] = $this->firstSignIn($this->app(), 'bia', 'temporary pass', 'bia own password');
        $this->assertSame('cannot_delete_first_account', self::errorCode($this->request($this->app(), 'POST', 'users/delete', ['id' => $johanId, 'confirm' => 'Johan'], $bia, $biaCsrf)));
        $this->assertSame('bia', $other['username']);
    }

    public function testChangingThePasswordStaysWithinTheAccount(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        // A second browser for each account.
        [$ana2] = $this->browser($this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'ana own password']));
        $settings = self::body($this->request($this->app(), 'GET', 'settings', null, $ana));
        $this->assertSame('ana', $settings['account']['username']);
        $this->assertSame(2, $settings['sessions'], 'only this account\'s browsers count');

        $changed = $this->request($this->app(), 'POST', 'settings/password', ['current' => 'ana own password', 'new' => 'ana newer password', 'confirm' => 'ana newer password'], $ana, $anaCsrf);
        $this->assertSame(1, self::body($changed)['signedOutOthers']);
        $this->assertSame('not_signed_in', self::errorCode($this->request($this->app(), 'GET', 'books', null, $ana2)));
        $this->assertSame(200, $this->request($this->app(), 'GET', 'books', null, $admin)->status, 'other accounts stay signed in');
        $this->assertSame(200, $this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'ana newer password'])->status);
        $this->assertSame('wrong_current_password', self::errorCode($this->request($this->app(), 'POST', 'settings/recovery-key', ['password' => 'admin password'], $ana, $anaCsrf)));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'settings/recovery-key', ['password' => 'ana newer password'], $ana, $anaCsrf)->status);
    }

    /** An installation from before accounts becomes the administrator "admin", signed in and with its library. */
    public function testSingleUserInstallationMigrates(): void
    {
        $this->root = $this->temporarySite();
        $older = $this->temporaryDir();
        foreach (glob(dirname(__DIR__) . '/app/migrations/00[1-8]_*.sql') ?: [] as $file) {
            copy($file, $older . '/' . basename($file));
        }
        mkdir($this->root . '/data/blobs', 0777, true);
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        (new Migrator($pdo, $older))->migrate();
        $settings = new Settings($pdo);
        $settings->set('password_hash', \Foliore\Security\Passwords::hash('old password'));
        $settings->set('language', 'pt-BR');
        $settings->set('device_id', 'web-old');
        $key = Vault::create($settings, 'old password')['key'];
        $sessions = new Sessions($pdo);
        $token = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO sessions (id_hash, csrf_token, created_at, last_seen_at, expires_at, vault_key) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([hash('sha256', $token), 'csrf', $this->now, $this->now, $this->now + 3600, Vault::sealForSession($key, $token)]);
        unset($pdo, $settings, $sessions);
        file_put_contents($this->root . '/config.php', Config::render(['data_dir' => 'data', 'secret_key' => base64_encode(SecretBox::generateKey())]));

        $state = self::body($this->request($this->app(), 'GET', 'state', null, [Sessions::COOKIE => $token]));
        $this->assertTrue($state['authenticated'], 'browsers stay signed in across the update');
        $this->assertSame('admin', $state['account']['username']);
        $this->assertSame('admin', $state['account']['role']);
        $this->assertSame(200, $this->request($this->app(), 'GET', 'books', null, [Sessions::COOKIE => $token])->status);
        $response = $this->request($this->app(), 'POST', 'auth/login', ['username' => 'admin', 'password' => 'old password']);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(null, self::body($response)['recoveryKey'], 'the library key and its recovery key are kept');
        $pdo = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertSame(null, (new Settings($pdo))->get('password_hash'));
        $this->assertSame('web-old', (new Settings($pdo))->get('device_id'));
        $this->assertSame(1, count(glob($this->root . '/data/backups/*.sqlite') ?: []), 'a copy is taken before the update');
    }

    public function testReinstallKeepsTheOtherAccounts(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $recoveryKey = null;
        $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $this->upload($this->app(), $ana, $anaCsrf, 'Ana book');
        $folder = $this->root . '/data/' . (new Accounts(Database::open($this->root . '/data/foliore.sqlite')))->findByUsername('ana')->libraryDir;
        (new Settings(Database::open($folder . '/foliore.sqlite')))->set('secret.smtp_password', 'v1:sealed');

        unlink($this->root . '/config.php');
        $this->assertSame('username_taken', self::errorCode($this->request($this->app(), 'POST', 'install/finish',
            ['username' => 'ana', 'password' => 'admin second', 'passwordConfirm' => 'admin second', 'dataDir' => ''])));
        $this->assertSame(200, $this->request($this->app(), 'POST', 'install/finish',
            ['username' => 'Johan', 'password' => 'admin second', 'passwordConfirm' => 'admin second', 'dataDir' => ''])->status);
        $this->assertSame(null, (new Settings(Database::open($folder . '/foliore.sqlite')))->get('secret.smtp_password'));
        [$ana] = $this->browser($this->request($this->app(), 'POST', 'auth/login', ['username' => 'ana', 'password' => 'ana own password']));
        $this->assertSame(['Ana book'], $this->titles($this->app(), $ana));
        $this->assertSame(null, $recoveryKey);
    }

    public function testAccountPhoto(): void
    {
        [$app, $admin, $adminCsrf] = $this->installed();
        $this->createUser($app, $admin, $adminCsrf, 'ana');
        [$ana, $anaCsrf] = $this->firstSignIn($this->app(), 'ana', 'temporary pass', 'ana own password');
        $state = fn (array $cookies): array => self::body($this->request($this->app(), 'GET', 'state', null, $cookies))['account'];
        $this->assertSame(null, $state($ana)['avatar'], 'no photo to begin with');
        $anaId = $state($ana)['id'];

        // A wide photo becomes the square JPEG that is kept.
        $upload = $this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], self::jpeg(900, 400, [200, 60, 40]), $ana, $anaCsrf);
        $this->assertSame(200, $upload->status, $upload->body);
        $url = self::body($upload)['avatar'];
        $this->assertSame($url, $state($ana)['avatar']);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['api' => 'profile/avatar', 'id' => $anaId], ['api' => $query['api'], 'id' => $query['id']]);
        $photo = $this->rawRequest($this->app(), 'GET', $query, '', $ana);
        $this->assertSame(200, $photo->status);
        $this->assertSame('image/jpeg', $photo->headers['Content-Type']);
        $this->assertSame('private, max-age=31536000, immutable', $photo->headers['Cache-Control']);
        $size = getimagesizefromstring($photo->body);
        $this->assertSame([256, 256], [$size[0], $size[1]]);

        // The administrator sees it in the list of accounts; nobody else does.
        $listed = array_column(self::body($this->request($this->app(), 'GET', 'users', null, $admin))['users'], 'avatar', 'username');
        $this->assertSame(['ana' => $url, 'Johan' => null], $listed);
        $this->assertSame(200, $this->rawRequest($this->app(), 'GET', $query, '', $admin)->status);
        $this->createUser($this->app(), $admin, $adminCsrf, 'rui');
        [$rui, $ruiCsrf] = $this->firstSignIn($this->app(), 'rui', 'temporary pass', 'rui own password');
        $this->assertSame(404, $this->rawRequest($this->app(), 'GET', $query, '', $rui)->status, 'another member cannot see it');
        $this->assertSame(404, $this->rawRequest($this->app(), 'GET', ['api' => 'profile/avatar'], '', $rui)->status, 'rui has none');
        $this->assertSame('not_signed_in', self::errorCode($this->rawRequest($this->app(), 'GET', $query, '')));

        // A new photo has a new address, even within the same second.
        $again = self::body($this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], self::jpeg(300, 300, [20, 60, 140]), $ana, $anaCsrf))['avatar'];
        $this->assertTrue($again !== $url, 'the address changes with the photo');

        // What is not a picture is refused, and so is a request without the session's token.
        $this->assertSame('unreadable_image', self::errorCode($this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], 'not an image', $ana, $anaCsrf)));
        $this->assertSame('unreadable_image', self::errorCode($this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], '<svg xmlns="http://www.w3.org/2000/svg"/>', $ana, $anaCsrf)));
        $this->assertSame('bad_csrf_token', self::errorCode($this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], self::jpeg(10, 10, [0, 0, 0]), $ana)));
        $this->assertSame($again, $state($ana)['avatar'], 'the photo stays as it was');

        // Removing it, and deleting the account, leave nothing behind.
        $this->assertSame(200, $this->request($this->app(), 'POST', 'profile/avatar-clear', [], $ana, $anaCsrf)->status);
        $this->assertSame(null, $state($ana)['avatar']);
        $this->assertSame(404, $this->rawRequest($this->app(), 'GET', $query, '', $ana)->status);
        $this->rawRequest($this->app(), 'POST', ['api' => 'profile/avatar'], self::jpeg(300, 300, [20, 60, 140]), $ana, $anaCsrf);
        $this->assertSame(200, $this->request($this->app(), 'POST', 'users/delete', ['id' => $anaId, 'confirm' => 'ana'], $admin, $adminCsrf)->status);
        $main = Database::open($this->root . '/data/foliore.sqlite');
        $this->assertSame(0, (int) $main->query('SELECT COUNT(*) FROM user_avatars')->fetchColumn());
    }
}

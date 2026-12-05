<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Account;
use Foliore\Accounts\Accounts;
use Foliore\Accounts\Avatar;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\DeviceCodes;
use Foliore\Security\LibraryKey;
use Foliore\Security\LoginThrottle;
use Foliore\Security\Passwords;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;
use Foliore\Security\VaultError;

/**
 * Reading devices (Foliore for Kindle, docs/devices.md): how one signs in to
 * an account, with the code Settings › Devices shows or with the password,
 * and the list in Settings where each can be signed out.
 *
 * A device's session (Sessions::DEVICE) carries the library key sealed with
 * its token, like a browser's, and lasts until it is signed out. Its token,
 * fdev_ and 64 hex digits, goes in the Authorization header; the password
 * never stays on the device.
 */
final class DevicesController
{
    private const NAME_LENGTH = 64;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * POST auth/device { code, name } or { username, password, name }: a
     * device's token for the account. Wrong codes and passwords count toward
     * the same wait as the sign-in page's.
     */
    public function signIn(Request $request): Response
    {
        Guard::installed($this->app);
        $data = $request->json();
        $name = self::name($data);
        $now = $this->app->now();
        $pdo = $this->app->instancePdo();
        $throttle = new LoginThrottle($pdo);
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong attempts. Wait and try again.', ['retryAfter' => $wait]);
        }
        $accounts = new Accounts($pdo);
        $code = Guard::string($data, 'code', 64);
        if ($code !== '') {
            $found = (new DeviceCodes($pdo, $this->app->config()->secretKey()))->redeem($code, $now);
            $account = $found === null ? null : $accounts->find($found['userId']);
            if ($found === null || $account === null || $account->passwordState !== Account::PASSWORD_SET) {
                $throttle->record($request->ip(), false, $now);
                $wait = $throttle->retryAfter($request->ip(), $now);
                throw new HttpError(401, 'wrong_device_code', 'This code is not valid. Make a new one in Settings › Devices.', $wait > 0 ? ['retryAfter' => $wait] : []);
            }
            $this->app->bindAccount($account);
            $key = Vault::openFromSession($this->app->settings(), $found['vault'], $found['secret'])
                ?? throw new HttpError(401, 'wrong_device_code', 'This code is not valid. Make a new one in Settings › Devices.');
        } else {
            [$account, $key] = $this->withPassword($request, $data, $accounts, $throttle, $now);
        }
        $throttle->record($request->ip(), true, $now);
        $accounts->touchSignIn($account->id, $now);
        $sessions = new Sessions($pdo);
        $sessions->purgeExpired($now);
        $session = $sessions->create($account->id, $request->ip(), $request->userAgent(), $now, Sessions::DEVICE, $name);
        $sessions->setVault($session['idHash'], Vault::sealForSession($key, $session['token']));
        return Response::json([
            'token' => Guard::DEVICE_PREFIX . $session['token'],
            'device' => ['id' => Sessions::deviceId($session['idHash']), 'name' => $name],
            'account' => [
                'id' => $account->id,
                'username' => $account->username,
                'avatar' => Avatar::url($account->id, (new Avatar($pdo))->version($account->id)),
            ],
        ]);
    }

    /**
     * The account and its library key from a user name and password. An
     * account that must still choose its own password, or whose library has
     * no key yet, signs in on the web first.
     *
     * @param array<string, mixed> $data
     * @return array{0: Account, 1: LibraryKey}
     */
    private function withPassword(Request $request, array $data, Accounts $accounts, LoginThrottle $throttle, int $now): array
    {
        $username = Accounts::normalizeUsername(Guard::string($data, 'username', 1024));
        $password = Guard::string($data, 'password', 4096);
        if ($username === '' || $password === '') {
            throw new HttpError(400, 'device_sign_in_required', 'Type the code from Settings › Devices, or your user name and password.');
        }
        $account = $accounts->findByUsername($username);
        // An unknown name costs the same time as a wrong password, so names cannot be probed by timing.
        $verified = Passwords::verify($password, $account?->passwordHash ?? self::dummyHash());
        if ($account === null || !$verified) {
            $throttle->record($request->ip(), false, $now);
            $wait = $throttle->retryAfter($request->ip(), $now);
            throw new HttpError(401, 'wrong_password', 'Wrong name or password.', $wait > 0 ? ['retryAfter' => $wait] : []);
        }
        $this->app->bindAccount($account);
        $settings = $this->app->settings();
        if ($account->passwordState !== Account::PASSWORD_SET || !Vault::exists($settings)) {
            throw new HttpError(409, 'sign_in_on_web_first', 'Sign in on the web first.');
        }
        try {
            return [$account, Vault::unlockWithPassword($settings, $password)];
        } catch (VaultError) {
            throw new HttpError(500, 'vault_damaged', 'The library key does not open with this password. The database may have been changed.');
        }
    }

    /** GET devices: the account's devices, and when the code being shown stops working. */
    public function list(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->view($session['account'], $request));
    }

    /** POST devices/code: a new code for a device to sign in with, in place of the one shown before. */
    public function code(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        if ($session['kind'] !== Sessions::BROWSER) {
            throw new HttpError(403, 'not_for_devices', 'A device cannot do this.');
        }
        $key = Guard::libraryKey($this->app, $session);
        $made = $this->codes()->issue($session['account']->id, $key, $this->app->now());
        // The code itself is in this answer only.
        $view = $this->view($session['account'], $request);
        $view['code'] = ['value' => $made['code'], 'expiresAt' => $made['expiresAt'] * 1000];
        return Response::json($view);
    }

    /** POST devices/code-cancel: the code shown is no longer needed. */
    public function cancelCode(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $this->codes()->cancel($session['account']->id);
        return Response::json($this->view($session['account'], $request));
    }

    /** POST devices/sign-out { id }: signs a device out; its token stops working at once. */
    public function signOut(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        if (!(new Sessions($this->app->instancePdo()))->signOutDevice($session['account']->id, $id)) {
            throw new HttpError(404, 'device_not_found');
        }
        return Response::json($this->view($session['account'], $request));
    }

    /** POST devices/rename { id, name }: the name Settings shows for a device, so two of the same model can be told apart. */
    public function rename(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        if ($session['kind'] !== Sessions::BROWSER) {
            throw new HttpError(403, 'not_for_devices', 'A device cannot do this.');
        }
        $data = $request->json();
        $id = Guard::string($data, 'id', 64);
        $name = self::name($data);
        if ($name === null) {
            throw new HttpError(400, 'invalid_field', 'Type a name.', ['field' => 'name']);
        }
        if (!(new Sessions($this->app->instancePdo()))->renameDevice($session['account']->id, $id, $name)) {
            throw new HttpError(404, 'device_not_found');
        }
        return Response::json($this->view($session['account'], $request));
    }

    /** @return array{devices: list<array>, code: ?array{expiresAt: int}, address: string} */
    private function view(Account $account, Request $request): array
    {
        $expires = $this->codes()->pending($account->id, $this->app->now());
        return [
            'devices' => array_map(static fn (array $device): array => [
                'id' => $device['id'],
                'name' => $device['name'],
                'createdAt' => $device['createdAt'] * 1000,
                'lastUsedAt' => $device['lastUsedAt'] === null ? null : $device['lastUsedAt'] * 1000,
            ], (new Sessions($this->app->instancePdo()))->devices($account->id)),
            'code' => $expires === null ? null : ['expiresAt' => $expires * 1000],
            'address' => self::address($request),
        ];
    }

    /** The address a device types to reach this server: its host and folder, as short as it can be. */
    public static function address(Request $request): string
    {
        return $request->host() . rtrim($request->basePath(), '/');
    }

    private function codes(): DeviceCodes
    {
        return new DeviceCodes($this->app->instancePdo(), $this->app->config()->secretKey());
    }

    /** @param array<string, mixed> $data */
    private static function name(array $data): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', Guard::string($data, 'name', 512)));
        return $name === '' ? null : mb_substr($name, 0, self::NAME_LENGTH);
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= Passwords::hash(bin2hex(random_bytes(16)));
    }
}

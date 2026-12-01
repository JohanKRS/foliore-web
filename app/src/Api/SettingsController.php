<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Account;
use Foliore\Accounts\Accounts;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\DataFolder;
use Foliore\Install\Installer;
use Foliore\Security\LoginThrottle;
use Foliore\Security\Passwords;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;
use Foliore\Storage\Database;
use Foliore\Version;

final class SettingsController
{
    public function __construct(private readonly App $app)
    {
    }

    public function show(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $account = $session['account'];
        $settings = $this->app->settings();
        $config = $this->app->config();
        return Response::json([
            'account' => ['id' => $account->id, 'username' => $account->username, 'role' => $account->role],
            'language' => $settings->get('language', 'en'),
            'theme' => $settings->get('theme', 'system'),
            'languages' => Installer::LANGUAGES,
            'themes' => Installer::THEMES,
            'deviceId' => $settings->get('device_id'),
            'sessions' => (new Sessions($this->app->instancePdo()))->count($account->id, $this->app->now()),
            'version' => Version::VERSION,
            'installedAt' => $config->get('installed_at'),
            'dataInsideWebFolder' => DataFolder::isUnderWebRoot($this->app->root, $config->dataDir()),
            'phpVersion' => PHP_VERSION,
        ]);
    }

    public function preferences(Request $request): Response
    {
        Guard::session($this->app, $request);
        $data = $request->json();
        $settings = $this->app->settings();
        if (array_key_exists('language', $data)) {
            $language = Guard::string($data, 'language', 16);
            if (!in_array($language, Installer::LANGUAGES, true)) {
                throw new HttpError(400, 'invalid_language');
            }
            $settings->set('language', $language);
        }
        if (array_key_exists('theme', $data)) {
            $theme = Guard::string($data, 'theme', 16);
            if (!in_array($theme, Installer::THEMES, true)) {
                throw new HttpError(400, 'invalid_theme');
            }
            $settings->set('theme', $theme);
        }
        return Response::json([
            'language' => $settings->get('language', 'en'),
            'theme' => $settings->get('theme', 'system'),
        ]);
    }

    /** Changing the password signs out every other browser. */
    public function password(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $current = Guard::string($data, 'current', 4096);
        $new = Guard::string($data, 'new', 4096);
        $now = $this->app->now();
        $main = $this->app->instancePdo();
        $throttle = new LoginThrottle($main);
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $account = $session['account'];
        $settings = $this->app->settings();
        if (!Passwords::verify($current, $account->passwordHash)) {
            $throttle->record($request->ip(), false, $now);
            throw new HttpError(400, 'wrong_current_password');
        }
        if (Guard::string($data, 'confirm', 4096) !== $new) {
            throw new HttpError(400, 'passwords_do_not_match');
        }
        $problem = Passwords::problem($new);
        if ($problem !== null) {
            throw new HttpError(400, $problem);
        }
        $key = Guard::libraryKey($this->app, $session);
        $change = static function () use ($main, $settings, $key, $account, $new, $session): int {
            Vault::setPassword($settings, $key, $new);
            (new Accounts($main))->setPassword($account->id, Passwords::hash($new), Account::PASSWORD_SET);
            return (new Sessions($main))->destroyOthers($session['idHash'], $account->id);
        };
        // The library may be in a database of its own: both change together or neither does.
        $library = $this->app->pdo();
        $signedOut = $library === $main
            ? Database::transaction($main, $change)
            : Database::transaction($library, static fn (): int => Database::transaction($main, $change));
        return Response::json(['changed' => true, 'signedOutOthers' => $signedOut]);
    }

    /** Makes a new recovery key after the password is confirmed; the old key stops working. */
    public function recoveryKey(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $password = Guard::string($data, 'password', 4096);
        $now = $this->app->now();
        $throttle = new LoginThrottle($this->app->instancePdo());
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $settings = $this->app->settings();
        if (!Passwords::verify($password, $session['account']->passwordHash)) {
            $throttle->record($request->ip(), false, $now);
            throw new HttpError(400, 'wrong_current_password');
        }
        $key = Guard::libraryKey($this->app, $session);
        return Response::json(['recoveryKey' => Vault::newRecoveryKey($settings, $key)]);
    }
}

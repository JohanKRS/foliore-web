<?php

declare(strict_types=1);

namespace Foliore\Api;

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
        Guard::session($this->app, $request);
        $settings = $this->app->settings();
        $config = $this->app->config();
        return Response::json([
            'language' => $settings->get('language', 'en'),
            'theme' => $settings->get('theme', 'system'),
            'languages' => Installer::LANGUAGES,
            'themes' => Installer::THEMES,
            'deviceId' => $settings->get('device_id'),
            'sessions' => (new Sessions($this->app->pdo()))->count($this->app->now()),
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
        $pdo = $this->app->pdo();
        $throttle = new LoginThrottle($pdo);
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $settings = $this->app->settings();
        if (!Passwords::verify($current, (string) $settings->get('password_hash', ''))) {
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
        $signedOut = Database::transaction($pdo, static function () use ($settings, $key, $new, $pdo, $session): int {
            Vault::setPassword($settings, $key, $new);
            $settings->set('password_hash', Passwords::hash($new));
            return (new Sessions($pdo))->destroyOthers($session['idHash']);
        });
        return Response::json(['changed' => true, 'signedOutOthers' => $signedOut]);
    }

    /** Makes a new recovery key after the password is confirmed; the old key stops working. */
    public function recoveryKey(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $data = $request->json();
        $password = Guard::string($data, 'password', 4096);
        $now = $this->app->now();
        $throttle = new LoginThrottle($this->app->pdo());
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $settings = $this->app->settings();
        if (!Passwords::verify($password, (string) $settings->get('password_hash', ''))) {
            $throttle->record($request->ip(), false, $now);
            throw new HttpError(400, 'wrong_current_password');
        }
        $key = Guard::libraryKey($this->app, $session);
        return Response::json(['recoveryKey' => Vault::newRecoveryKey($settings, $key)]);
    }
}

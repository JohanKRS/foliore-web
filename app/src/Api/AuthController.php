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
use Foliore\Security\VaultError;
use Foliore\Version;

final class AuthController
{
    public function __construct(private readonly App $app)
    {
    }

    /** What the page needs to decide what to show: installer, sign-in or the library. */
    public function state(Request $request): Response
    {
        $base = [
            'version' => Version::VERSION,
            'https' => $request->isHttps(),
            'localNetwork' => $request->isLocalNetwork(),
        ];
        $config = $this->app->config();
        if (!$config->installed()) {
            return Response::json($base + [
                'installed' => false,
                'language' => self::preferredLanguage($request),
                'theme' => 'system',
            ]);
        }
        $settings = $this->app->settings();
        $session = Guard::currentSession($this->app, $request);
        $state = $base + [
            'installed' => true,
            'language' => $settings->get('language', 'en'),
            'theme' => $settings->get('theme', 'system'),
            'authenticated' => $session !== null,
        ];
        if ($session !== null) {
            $state['csrf'] = $session['csrf'];
            // Lets the page check, after every sign-in, that the data folder is still hidden.
            $state['dataProbeUrl'] = DataFolder::probeUrl($this->app->root, $config->dataDir());
        }
        return Response::json($state);
    }

    public function login(Request $request): Response
    {
        Guard::installed($this->app);
        $password = Guard::string($request->json(), 'password', 4096);
        $now = $this->app->now();
        $pdo = $this->app->pdo();
        $throttle = new LoginThrottle($pdo);
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $settings = $this->app->settings();
        $hash = (string) $settings->get('password_hash', '');
        if ($hash === '' || !Passwords::verify($password, $hash)) {
            $throttle->record($request->ip(), false, $now);
            $wait = $throttle->retryAfter($request->ip(), $now);
            throw new HttpError(401, 'wrong_password', 'Wrong password.', $wait > 0 ? ['retryAfter' => $wait] : []);
        }
        $throttle->record($request->ip(), true, $now);
        if (Passwords::needsRehash($hash)) {
            $settings->set('password_hash', Passwords::hash($password));
        }
        $recoveryKey = null;
        if (Vault::exists($settings)) {
            try {
                $key = Vault::unlockWithPassword($settings, $password);
            } catch (VaultError $error) {
                throw new HttpError(500, 'vault_damaged', 'The library key does not open with this password. The database may have been changed.');
            }
        } else {
            // Libraries installed before books were encrypted get their key at the next sign-in.
            ['key' => $key, 'recoveryKey' => $recoveryKey] = Vault::create($settings, $password);
        }
        $sessions = new Sessions($pdo);
        $sessions->purgeExpired($now);
        $throttle->purge($now);
        return Guard::signedIn($this->app, $request, $key, ['recoveryKey' => $recoveryKey]);
    }

    public function logout(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        (new Sessions($this->app->pdo()))->destroy($session['idHash']);
        $response = Response::json(['signedOut' => true]);
        Guard::clearSessionCookie($response, $request);
        return $response;
    }

    public function logoutOthers(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $count = (new Sessions($this->app->pdo()))->destroyOthers($session['idHash']);
        return Response::json(['signedOut' => $count]);
    }

    /** The best match for the browser's languages among those Foliore has, for the installer. */
    public static function preferredLanguage(Request $request): string
    {
        $header = (string) $request->header('Accept-Language');
        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));
            if ($tag === '') {
                continue;
            }
            foreach (Installer::LANGUAGES as $language) {
                if (strtolower($language) === $tag) {
                    return $language;
                }
            }
            $primary = explode('-', $tag)[0];
            foreach (Installer::LANGUAGES as $language) {
                if (strtolower(explode('-', $language)[0]) === $primary) {
                    return $language;
                }
            }
        }
        return 'en';
    }
}

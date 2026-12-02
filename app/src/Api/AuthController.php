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
use Foliore\Install\DataFolder;
use Foliore\Install\Installer;
use Foliore\Install\PhpEnvironment;
use Foliore\Security\LibraryKey;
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
                'darkBackground' => 'standard',
            ]);
        }
        $session = Guard::currentSession($this->app, $request);
        if ($session === null) {
            $settings = $this->app->instanceSettings();
            return Response::json($base + [
                'installed' => true,
                'language' => $settings->get('language', 'en'),
                'theme' => $settings->get('theme', 'system'),
                'darkBackground' => SettingsController::darkBackground($settings),
                'authenticated' => false,
                // Signing in needs sodium: the page says so before anyone tries.
                'phpMissing' => PhpEnvironment::missing(),
            ]);
        }
        $settings = $this->app->settings();
        $account = $session['account'];
        return Response::json($base + [
            'installed' => true,
            'language' => $settings->get('language', 'en'),
            'theme' => $settings->get('theme', 'system'),
            'darkBackground' => SettingsController::darkBackground($settings),
            'authenticated' => true,
            'csrf' => $session['csrf'],
            'account' => [
                'id' => $account->id,
                'username' => $account->username,
                'role' => $account->role,
                'avatar' => Avatar::url($account->id, (new Avatar($this->app->instancePdo()))->version($account->id)),
            ],
            // Lets the page check, after every sign-in, that the data folder is still hidden.
            'dataProbeUrl' => DataFolder::probeUrl($this->app->root, $config->dataDir()),
            // Extensions Foliore can't work without that the server's PHP lacks (a host's new PHP version can turn them off).
            'phpMissing' => PhpEnvironment::missing(),
        ] + ($account->isAdmin() ? [
            // A newer version on GitHub (from the list kept), and whether the daily check is due.
            'update' => UpdatesController::available($this->app),
            'updateCheckDue' => UpdatesController::checkDue($this->app),
            // Extensions a change of PHP turned off, until an administrator opens Settings › Updates.
            'phpTurnedOff' => PhpEnvironment::turnedOff($this->app->instanceSettings(), $this->app->now()),
        ] : []));
    }

    /**
     * Signs in with a user name and password. An account whose password an
     * administrator chose must pick its own first: the answer is 409 password_change_required until the request
     * carries newPassword, and, after a reset, the recovery key or startOver.
     */
    public function login(Request $request): Response
    {
        Guard::installed($this->app);
        $data = $request->json();
        $username = Accounts::normalizeUsername(Guard::string($data, 'username', 1024));
        $password = Guard::string($data, 'password', 4096);
        if ($username === '') {
            throw new HttpError(400, 'username_required', 'Type your user name.');
        }
        $now = $this->app->now();
        $pdo = $this->app->instancePdo();
        $throttle = new LoginThrottle($pdo);
        $wait = $throttle->retryAfter($request->ip(), $now);
        if ($wait > 0) {
            throw new HttpError(429, 'too_many_attempts', 'Too many wrong passwords. Wait and try again.', ['retryAfter' => $wait]);
        }
        $accounts = new Accounts($pdo);
        $account = $accounts->findByUsername($username);
        // An unknown name costs the same time as a wrong password, so names cannot be probed by timing.
        $verified = Passwords::verify($password, $account?->passwordHash ?? self::dummyHash());
        if ($account === null || !$verified) {
            $throttle->record($request->ip(), false, $now);
            $wait = $throttle->retryAfter($request->ip(), $now);
            throw new HttpError(401, 'wrong_password', 'Wrong name or password.', $wait > 0 ? ['retryAfter' => $wait] : []);
        }
        $throttle->record($request->ip(), true, $now);
        $this->app->bindAccount($account);
        $settings = $this->app->settings();
        $recoveryKey = null;
        if ($account->passwordState !== Account::PASSWORD_SET) {
            [$key, $recoveryKey] = $this->choosePassword($account, $password, $data);
            $account = $accounts->find($account->id) ?? throw new HttpError(401, 'not_signed_in');
            $this->app->bindAccount($account);
        } else {
            if (Passwords::needsRehash($account->passwordHash)) {
                $accounts->setPassword($account->id, Passwords::hash($password), Account::PASSWORD_SET);
            }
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
        }
        $accounts->touchSignIn($account->id, $now);
        $sessions = new Sessions($pdo);
        $sessions->purgeExpired($now);
        $throttle->purge($now);
        return Guard::signedIn($this->app, $request, $account, $key, ['recoveryKey' => $recoveryKey]);
    }

    /**
     * The first sign-in after an administrator chose the password: the person
     * picks their own, which locks the library. After a reset, the library opens
     * with the account's recovery key, or starts over empty when asked to.
     *
     * @param array<string, mixed> $data
     * @return array{0: LibraryKey, 1: ?string} the key and, when one was made, the new recovery key
     */
    private function choosePassword(Account $account, string $temporary, array $data): array
    {
        $settings = $this->app->settings();
        // The Kindle password and the OpenAI key are sealed with the library key too, so any key counts.
        $locked = Vault::exists($settings);
        $newPassword = Guard::string($data, 'newPassword', 4096);
        if ($newPassword === '') {
            throw new HttpError(409, 'password_change_required', 'Choose your own password to continue.', [
                'reason' => $account->passwordState,
                'libraryLocked' => $locked,
                'mainLibrary' => $account->ownsMainLibrary(),
            ]);
        }
        $problem = Passwords::problem($newPassword);
        if ($problem !== null) {
            throw new HttpError(400, $problem);
        }
        if (hash_equals($temporary, $newPassword)) {
            throw new HttpError(400, 'password_unchanged', 'Choose a password other than the one you were given.');
        }
        $recovery = trim(Guard::string($data, 'recoveryKey', 256));
        $startOver = ($data['startOver'] ?? false) === true;
        $recoveryKey = null;
        if ($locked && !$startOver) {
            if ($recovery === '') {
                throw new HttpError(400, 'recovery_key_required');
            }
            try {
                $key = Vault::unlockWithRecovery($settings, $recovery);
            } catch (VaultError) {
                throw new HttpError(400, 'wrong_recovery_key');
            }
            Vault::setPassword($settings, $key, $newPassword);
        } else {
            if ($locked) {
                $this->app->closeLibrary();
                $this->app->libraries()->startOver($account->libraryDir, $this->app->instancePdo());
                $settings = $this->app->settings();
            }
            ['key' => $key, 'recoveryKey' => $recoveryKey] = Vault::create($settings, $newPassword);
        }
        (new Accounts($this->app->instancePdo()))->setPassword($account->id, Passwords::hash($newPassword), Account::PASSWORD_SET);
        return [$key, $recoveryKey];
    }

    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= Passwords::hash(bin2hex(random_bytes(16)));
    }

    public function logout(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        (new Sessions($this->app->instancePdo()))->destroy($session['idHash']);
        $response = Response::json(['signedOut' => true]);
        Guard::clearSessionCookie($response, $request);
        return $response;
    }

    public function logoutOthers(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $count = (new Sessions($this->app->instancePdo()))->destroyOthers($session['idHash'], $session['userId']);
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

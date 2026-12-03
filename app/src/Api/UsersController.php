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
use Foliore\Security\Passwords;
use Foliore\Security\Sessions;
use Foliore\Sharing\Shares;
use Foliore\Storage\Database;

/**
 * Accounts, for administrators. An administrator chooses a temporary password
 * for a new account or a forgotten one; the person replaces it at their next
 * sign-in, and only then is their library locked with a password the
 * administrator does not know. No administrator can open another account's
 * books.
 */
final class UsersController
{
    public function __construct(private readonly App $app)
    {
    }

    public function list(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $now = $this->app->now();
        $main = $this->app->instancePdo();
        $sessions = $main->prepare('SELECT user_id, COUNT(*) AS count FROM sessions WHERE expires_at > ? GROUP BY user_id');
        $sessions->execute([$now]);
        $signedIn = [];
        foreach ($sessions->fetchAll() as $row) {
            $signedIn[(string) $row['user_id']] = (int) $row['count'];
        }
        $avatars = (new Avatar($main))->versions();
        $users = array_map(
            fn (Account $account): array => $this->describe($account, $session['account'], $signedIn[$account->id] ?? 0, $avatars[$account->id] ?? null, true),
            (new Accounts($main))->all(),
        );
        return Response::json(['users' => $users]);
    }

    public function create(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $data = $request->json();
        $username = $this->username($data);
        $role = $this->role($data);
        $password = $this->temporaryPassword($data);
        $accounts = new Accounts($this->app->instancePdo());
        if ($accounts->findByUsername($username) !== null) {
            throw new HttpError(409, 'username_taken', 'Another account already uses this name.');
        }
        // The new library starts in the language and theme of the administrator who made it.
        $settings = $this->app->settings();
        $libraries = $this->app->libraries();
        $libraryDir = $libraries->create((string) $settings->get('language', 'en'), (string) $settings->get('theme', 'system'));
        try {
            $account = $accounts->insert(bin2hex(random_bytes(16)), $username, $role, $libraryDir, Passwords::hash($password), Account::PASSWORD_NEW, $this->app->now());
        } catch (\Throwable $error) {
            $libraries->remove($libraryDir);
            throw $error;
        }
        return Response::json(['user' => $this->describe($account, $session['account'], 0)]);
    }

    /**
     * Replaces a forgotten password with a temporary one and signs the account
     * out everywhere. Its library opens again with the account's recovery key.
     */
    public function resetPassword(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $data = $request->json();
        $account = $this->target($data);
        if ($account->id === $session['account']->id) {
            throw new HttpError(400, 'use_change_password', 'Change your own password in Settings.');
        }
        $password = $this->temporaryPassword($data);
        $main = $this->app->instancePdo();
        // An account that never signed in keeps its unlocked state: its library has no key yet.
        $state = $account->passwordState === Account::PASSWORD_NEW ? Account::PASSWORD_NEW : Account::PASSWORD_RESET;
        Database::transaction($main, static function (\PDO $main) use ($account, $password, $state): void {
            (new Accounts($main))->setPassword($account->id, Passwords::hash($password), $state);
            (new Sessions($main))->destroyForUser($account->id);
        });
        return Response::json(['user' => $this->describe($this->reload($account), $session['account'], 0)]);
    }

    public function setRole(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $data = $request->json();
        $account = $this->target($data);
        $role = $this->role($data);
        if ($account->id === $session['account']->id && $role !== Account::ADMIN) {
            throw new HttpError(400, 'cannot_demote_self', 'Another administrator has to change your role.');
        }
        $main = $this->app->instancePdo();
        Database::transaction($main, static function (\PDO $main) use ($account, $role): void {
            $accounts = new Accounts($main);
            if ($account->isAdmin() && $role !== Account::ADMIN && $accounts->adminCount() <= 1) {
                throw new HttpError(400, 'last_admin', 'There must always be an administrator.');
            }
            $accounts->setRole($account->id, $role);
        });
        return Response::json(['user' => $this->describe($this->reload($account), $session['account'], 0)]);
    }

    public function rename(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $data = $request->json();
        $account = $this->target($data);
        $username = $this->username($data);
        (new Accounts($this->app->instancePdo()))->rename($account->id, $username);
        return Response::json(['user' => $this->describe($this->reload($account), $session['account'], 0)]);
    }

    /** Deletes an account, its sessions and its library on this server. */
    public function delete(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $data = $request->json();
        $account = $this->target($data);
        if ($account->id === $session['account']->id) {
            throw new HttpError(400, 'cannot_delete_self', 'Another administrator has to delete your account.');
        }
        if ($account->ownsMainLibrary()) {
            throw new HttpError(400, 'cannot_delete_first_account', 'The first account\'s library is the installation\'s main database.');
        }
        // The name typed again, so a slip of the mouse cannot delete someone's library.
        if (Accounts::normalizeUsername(Guard::string($data, 'confirm', 1024)) !== $account->username) {
            throw new HttpError(400, 'confirm_username', 'Type the account name to confirm.');
        }
        $main = $this->app->instancePdo();
        $shares = new Shares($main, $this->app->config()->dataDir());
        Database::transaction($main, static function (\PDO $main) use ($account, $shares): void {
            $accounts = new Accounts($main);
            if ($account->isAdmin() && $accounts->adminCount() <= 1) {
                throw new HttpError(400, 'last_admin', 'There must always be an administrator.');
            }
            (new Sessions($main))->destroyForUser($account->id);
            // The links the account shared end with it, and their copies are deleted.
            $shares->deleteForUser($account->id);
            $accounts->delete($account->id);
        });
        $this->app->libraries()->remove($account->libraryDir);
        return Response::json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function describe(Account $account, Account $viewer, int $sessions, ?int $avatarVersion = null, bool $avatarLoaded = false): array
    {
        $version = $avatarLoaded ? $avatarVersion : (new Avatar($this->app->instancePdo()))->version($account->id);
        return [
            'id' => $account->id,
            'username' => $account->username,
            'role' => $account->role,
            'passwordState' => $account->passwordState,
            'createdAt' => $account->createdAt,
            'lastSignInAt' => $account->lastSignInAt,
            'sessions' => $sessions,
            'you' => $account->id === $viewer->id,
            'firstAccount' => $account->ownsMainLibrary(),
            'avatar' => Avatar::url($account->id, $version),
        ];
    }

    /** @param array<string, mixed> $data */
    private function target(array $data): Account
    {
        $account = (new Accounts($this->app->instancePdo()))->find(Guard::string($data, 'id', 64));
        if ($account === null) {
            throw new HttpError(404, 'user_not_found', 'This account no longer exists.');
        }
        return $account;
    }

    private function reload(Account $account): Account
    {
        return (new Accounts($this->app->instancePdo()))->find($account->id) ?? throw new HttpError(404, 'user_not_found');
    }

    /** @param array<string, mixed> $data */
    private function username(array $data): string
    {
        $username = Accounts::normalizeUsername(Guard::string($data, 'username', 1024));
        $problem = Accounts::usernameProblem($username);
        if ($problem !== null) {
            throw new HttpError(400, $problem);
        }
        return $username;
    }

    /** @param array<string, mixed> $data */
    private function role(array $data): string
    {
        $role = Guard::string($data, 'role', 16);
        if (!in_array($role, Account::ROLES, true)) {
            throw new HttpError(400, 'invalid_role');
        }
        return $role;
    }

    /** @param array<string, mixed> $data */
    private function temporaryPassword(array $data): string
    {
        $password = Guard::string($data, 'password', 4096);
        $problem = Passwords::problem($password);
        if ($problem !== null) {
            throw new HttpError(400, $problem);
        }
        return $password;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Account;
use Foliore\Accounts\Accounts;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\LibraryKey;
use Foliore\Security\Sessions;
use Foliore\Security\Vault;

/** Checks shared by the API controllers. */
final class Guard
{
    public const REQUEST_HEADER = 'X-Foliore-Request';
    public const CSRF_HEADER = 'X-Foliore-CSRF';

    /** @param bool $binary accept a raw file body (application/octet-stream) instead of JSON */
    public static function sameOrigin(Request $request, bool $binary = false): void
    {
        if ($request->header(self::REQUEST_HEADER) !== '1') {
            throw new HttpError(403, 'missing_request_header');
        }
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if ($type !== ($binary ? 'application/octet-stream' : 'application/json')) {
            throw new HttpError(415, $binary ? 'binary_required' : 'json_required');
        }
        $origin = $request->header('Origin');
        if ($origin !== null && $origin !== 'null') {
            $host = parse_url($origin, PHP_URL_HOST);
            $port = parse_url($origin, PHP_URL_PORT);
            $originHost = strtolower((string) $host) . ($port !== null ? ':' . $port : '');
            if ($originHost !== $request->host() && preg_replace('/:(80|443)$/', '', $request->host()) !== $originHost) {
                throw new HttpError(403, 'cross_origin');
            }
        }
    }

    public static function installed(App $app): void
    {
        if (!$app->config()->installed()) {
            throw new HttpError(409, 'not_installed');
        }
    }

    public static function notInstalled(App $app): void
    {
        if ($app->config()->installed()) {
            throw new HttpError(409, 'already_installed');
        }
    }

    /**
     * The signed-in session, with its account's library bound to the app for
     * the rest of the request.
     *
     * @return array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, kind: string, account: Account}
     */
    public static function session(App $app, Request $request): array
    {
        self::installed($app);
        $session = self::currentSession($app, $request);
        if ($session === null) {
            throw new HttpError(401, 'not_signed_in');
        }
        if ($request->method === 'POST' && !hash_equals($session['csrf'], (string) $request->header(self::CSRF_HEADER))) {
            throw new HttpError(403, 'bad_csrf_token');
        }
        return $session;
    }

    /**
     * The session of an administrator.
     *
     * @return array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, account: Account}
     */
    public static function admin(App $app, Request $request): array
    {
        $session = self::session($app, $request);
        if (!$session['account']->isAdmin()) {
            throw new HttpError(403, 'admin_only', 'Only an administrator can do this.');
        }
        return $session;
    }

    /**
     * The browser's session and its account, bound to the app, or null when it
     * is not signed in. An account that is gone, or whose password an
     * administrator replaced, has no session. An assistant's access (MCP) is
     * a session only for the server's own requests: its token never signs in
     * a browser.
     *
     * @return array{idHash: string, userId: string, csrf: string, token: string, vault: ?string, kind: string, account: Account}|null
     */
    public static function currentSession(App $app, Request $request): ?array
    {
        $session = (new Sessions($app->instancePdo()))->find($request->cookies[Sessions::COOKIE] ?? null, $app->now());
        if ($session === null || ($session['kind'] === Sessions::MCP && !$request->internal)) {
            return null;
        }
        $account = (new Accounts($app->instancePdo()))->find($session['userId']);
        if ($account === null || $account->passwordState !== Account::PASSWORD_SET) {
            return null;
        }
        $app->bindAccount($account);
        return $session + ['account' => $account];
    }

    /**
     * The library key, unlocked with this session's cookie. A session from
     * before the books were encrypted has none: it must sign in again.
     *
     * @param array{idHash: string, csrf: string, token: string, vault: ?string} $session
     */
    public static function libraryKey(App $app, array $session): LibraryKey
    {
        $key = Vault::openFromSession($app->settings(), $session['vault'], $session['token']);
        if ($key === null) {
            (new Sessions($app->instancePdo()))->destroy($session['idHash']);
            throw new HttpError(401, 'not_signed_in');
        }
        return $key;
    }

    /**
     * Signs this browser in to $account: a JSON response with the session's
     * CSRF token and its cookie, for a new session that carries the library key.
     *
     * @param array<string, mixed> $body
     */
    public static function signedIn(App $app, Request $request, Account $account, LibraryKey $key, array $body): Response
    {
        $sessions = new Sessions($app->instancePdo());
        $session = $sessions->create($account->id, $request->ip(), $request->userAgent(), $app->now());
        $sessions->setVault($session['idHash'], Vault::sealForSession($key, $session['token']));
        $response = Response::json($body + ['csrf' => $session['csrf']]);
        self::setSessionCookie($response, $request, $session['token'], $app->now());
        return $response;
    }

    /** @return array<string, mixed> */
    public static function cookieOptions(Request $request, int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => $request->basePath(),
            'secure' => $request->isHttps(),
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }

    public static function setSessionCookie(Response $response, Request $request, string $token, int $now): void
    {
        $response->cookie(Sessions::COOKIE, $token, self::cookieOptions($request, $now + Sessions::LIFETIME));
    }

    public static function clearSessionCookie(Response $response, Request $request): void
    {
        $response->cookie(Sessions::COOKIE, '', self::cookieOptions($request, 1));
    }

    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, int $maxLength = 1024): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value)) {
            throw new HttpError(400, 'invalid_field', "Field $key must be text.", ['field' => $key]);
        }
        if (strlen($value) > $maxLength) {
            throw new HttpError(400, 'field_too_long', "Field $key is too long.", ['field' => $key]);
        }
        return $value;
    }
}

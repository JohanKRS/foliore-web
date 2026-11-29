<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Security\Sessions;

/** Checks shared by the API controllers. */
final class Guard
{
    public const REQUEST_HEADER = 'X-Foliore-Request';
    public const CSRF_HEADER = 'X-Foliore-CSRF';

    public static function sameOrigin(Request $request): void
    {
        if ($request->header(self::REQUEST_HEADER) !== '1') {
            throw new HttpError(403, 'missing_request_header');
        }
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        if ($type !== 'application/json') {
            throw new HttpError(415, 'json_required');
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

    /** @return array{idHash: string, csrf: string} */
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

    /** @return array{idHash: string, csrf: string}|null */
    public static function currentSession(App $app, Request $request): ?array
    {
        return (new Sessions($app->pdo()))->find($request->cookies[Sessions::COOKIE] ?? null, $app->now());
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

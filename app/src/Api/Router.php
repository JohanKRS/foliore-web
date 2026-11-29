<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;

/**
 * The JSON API, reached at index.php?api=<route> so it works without URL
 * rewriting. Every POST must carry the X-Foliore-Request header and a JSON
 * body: a page on another site cannot send either without the browser asking
 * this server first, and this server never says yes. Signed-in POSTs also
 * carry the session's CSRF token.
 */
final class Router
{
    public function __construct(private readonly App $app)
    {
    }

    public function dispatch(Request $request, string $route): Response
    {
        if ($request->method === 'POST') {
            Guard::sameOrigin($request);
        } elseif ($request->method !== 'GET') {
            throw new HttpError(405, 'method_not_allowed');
        }

        $install = new InstallController($this->app);
        $auth = new AuthController($this->app);
        $settings = new SettingsController($this->app);

        return match ($request->method . ' ' . $route) {
            'GET state' => $auth->state($request),
            'GET install/requirements' => $install->requirements($request),
            'POST install/prepare' => $install->prepare($request),
            'POST install/finish' => $install->finish($request),
            'POST auth/login' => $auth->login($request),
            'POST auth/logout' => $auth->logout($request),
            'POST auth/logout-others' => $auth->logoutOthers($request),
            'GET settings' => $settings->show($request),
            'POST settings/preferences' => $settings->preferences($request),
            'POST settings/password' => $settings->password($request),
            default => throw new HttpError(404, 'not_found', 'Unknown API route.'),
        };
    }
}

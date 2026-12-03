<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Accounts;
use Foliore\Accounts\Avatar;
use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;

/**
 * What an account shows of itself: its photo. Each account chooses its own;
 * an administrator sees the others' in Settings > Accounts and cannot change
 * them.
 */
final class ProfileController
{
    public function __construct(private readonly App $app)
    {
    }

    /** The photo of the signed-in account, or of another account for an administrator. */
    public function avatar(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $id = $request->query['id'] ?? $session['account']->id;
        if (!is_string($id) || $id === '' || strlen($id) > 64) {
            throw new HttpError(404, 'not_found');
        }
        if ($id !== $session['account']->id && !$session['account']->isAdmin()) {
            throw new HttpError(404, 'not_found');
        }
        $avatar = (new Avatar($this->app->instancePdo()))->imageWithVersion($id);
        if ($avatar === null) {
            throw new HttpError(404, 'not_found');
        }
        $version = (string) $avatar['version'];
        $etag = '"avatar-' . $id . '-' . $version . '"';
        $cacheControl = (string) ($request->query['v'] ?? '') === $version
            ? 'private, max-age=31536000, immutable'
            : 'private, no-cache';
        $ifNoneMatch = trim((string) $request->header('If-None-Match'));
        if ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag) {
            $response = new Response(304, '', 'image/jpeg');
            $response->headers['ETag'] = $etag;
            $response->headers['Cache-Control'] = $cacheControl;
            return $response;
        }
        $response = new Response(200, $avatar['image'], 'image/jpeg');
        $response->headers['ETag'] = $etag;
        // Immutable only when the address carries the served photo's version.
        $response->headers['Cache-Control'] = $cacheControl;
        return $response;
    }

    public function uploadAvatar(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $jpeg = Avatar::render($request->binary());
        if ($jpeg === null) {
            throw new HttpError(422, 'unreadable_image');
        }
        $account = $session['account'];
        $version = (new Avatar($this->app->instancePdo()))->save($account->id, $jpeg, $this->app->now());
        return Response::json(['avatar' => Avatar::url($account->id, $version)]);
    }

    public function clearAvatar(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        (new Avatar($this->app->instancePdo()))->delete($session['account']->id);
        return Response::json(['avatar' => null]);
    }
}

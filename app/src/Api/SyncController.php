<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Library\Books;
use Foliore\Security\LibraryKey;
use Foliore\Security\SecretBox;
use Foliore\Storage\BlobStore;
use Foliore\Storage\TempFiles;
use Foliore\Sync\DriveClient;
use Foliore\Sync\GoogleAuth;
use Foliore\Sync\SyncEngine;
use Foliore\Sync\SyncService;

/**
 * Sync with Google Drive. The browser drives it: sync/start, then sync/step
 * until the state is no longer "running", each request working for a few
 * seconds, because the books can only be read during a signed-in request.
 */
final class SyncController
{
    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->service(Guard::libraryKey($this->app, $session))->status());
    }

    public function googleStart(Request $request): Response
    {
        Guard::session($this->app, $request);
        return Response::json(['url' => $this->auth()->start(), 'redirect' => GoogleAuth::REDIRECT_URI]);
    }

    public function googleFinish(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $pasted = Guard::string($request->json(), 'url', 4096);
        try {
            $this->auth()->finish($pasted, $key, function (string $token): string {
                $email = $this->drive($token)->about()['emailAddress'];
                if ($email === null || $email === '') {
                    throw new HttpError(502, 'google_unavailable');
                }
                return $email;
            });
        } catch (\Foliore\Sync\DriveError $error) {
            throw new HttpError($error->isAuthorization() ? 400 : 502, $error->isAuthorization() ? 'google_scope_missing' : 'google_unavailable');
        }
        SyncEngine::clear($this->app->pdo());
        return Response::json($this->service($key)->status());
    }

    /** Forgets the Google sign-in here. It is never revoked: that would sign out the app too. */
    public function googleDisconnect(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        SyncEngine::clear($this->app->pdo());
        $this->auth()->disconnect();
        $this->app->settings()->delete(SyncService::RESULT);
        return Response::json($this->service($key)->status());
    }

    public function start(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $recreate = ($request->json()['recreate'] ?? false) === true;
        $service = $this->service($key);
        $this->requireConnected();
        return Response::json($this->withSettings($service->start($recreate, self::budget()), $key));
    }

    public function step(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $this->requireConnected();
        return Response::json($this->withSettings($this->service($key)->step(self::budget()), $key));
    }

    /** A finished sync also brings the settings that travel with the library (docs/settings-sync.md). */
    private function withSettings(array $progress, LibraryKey $key): array
    {
        if (($progress['state'] ?? null) === 'done') {
            $progress['settings'] = SettingsSyncController::sync($this->app, $key);
        }
        return $progress;
    }

    private function requireConnected(): void
    {
        if (!$this->auth()->connected()) {
            throw new HttpError(409, 'google_not_connected');
        }
    }

    /** Seconds of work per request: well inside the host's time limit. */
    private static function budget(): float
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit <= 0 || $limit >= 60) {
            @set_time_limit(0);
            return 20.0;
        }
        return max(3.0, min(20.0, $limit / 3));
    }

    /** Google sign-in for this server. */
    public static function googleAuth(App $app): GoogleAuth
    {
        $config = $app->config();
        return new GoogleAuth($app->settings(), $app->googleClient ?? GoogleAuth::client($config), new SecretBox($config->secretKey()),
            $app->now(), $app->googlePost);
    }

    /** A Drive client for an access token (a fake one in tests). */
    public static function driveClient(App $app, string $token): DriveClient
    {
        return $app->driveClient !== null ? ($app->driveClient)($token) : new DriveClient($token);
    }

    private function auth(): GoogleAuth
    {
        return self::googleAuth($this->app);
    }

    private function drive(string $token): DriveClient
    {
        return self::driveClient($this->app, $token);
    }

    private function service(LibraryKey $key): SyncService
    {
        $pdo = $this->app->pdo();
        $dataDir = $this->app->config()->dataDir();
        return new SyncService(
            $pdo,
            $this->app->settings(),
            new BlobStore($pdo, $dataDir),
            new Books($pdo),
            new TempFiles($dataDir),
            $this->auth(),
            $key,
            (string) $this->app->settings()->get('device_id', 'web'),
            $this->drive(...),
            fn (): int => $this->app->now(),
        );
    }
}

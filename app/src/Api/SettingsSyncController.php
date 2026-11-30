<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Ai\AiSettings;
use Foliore\App;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Kindle\KindleSettings;
use Foliore\Security\LibraryKey;
use Foliore\Sync\SettingsChannel;

/**
 * Settings that travel with the synced library (docs/settings-sync.md): the
 * settings page reads the state, runs the channel and sets the passphrase.
 * A full sync and every Kindle change run it too.
 */
final class SettingsSyncController
{
    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        return Response::json($this->view(Guard::libraryKey($this->app, $session), null));
    }

    /** Reads the other installations' settings and sends this one's. */
    public function run(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        return Response::json($this->view($key, self::sync($this->app, $key)));
    }

    public function passphrase(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        $channel = self::channel($this->app, $key, true);
        $body = $request->json();
        $channel->setPassphrase(Guard::string($body, 'passphrase', 4096), ($body['replace'] ?? false) === true);
        return Response::json($this->view($key, null));
    }

    public function forget(Request $request): Response
    {
        $session = Guard::session($this->app, $request);
        $key = Guard::libraryKey($this->app, $session);
        self::channel($this->app, $key, false)->forgetPassphrase();
        return Response::json($this->view($key, null));
    }

    /**
     * Runs the channel when this server syncs with Drive; never lets it fail
     * the caller. Returns "off", "done" or "failed".
     */
    public static function sync(App $app, LibraryKey $key): string
    {
        if (!self::connected($app)) {
            return 'off';
        }
        try {
            self::channel($app, $key, true)->run();
            return 'done';
        } catch (\Throwable $error) {
            error_log('[Foliore] settings sync: ' . $error->getMessage());
            return 'failed';
        }
    }

    /** Records a change to one group made here, and sends it when Drive is connected. */
    public static function changed(App $app, LibraryKey $key, string $group): string
    {
        self::channel($app, $key, false)->changed($group);
        if (!self::connected($app)) {
            return 'off';
        }
        try {
            self::channel($app, $key, true)->push();
            return 'done';
        } catch (\Throwable $error) {
            error_log('[Foliore] settings push: ' . $error->getMessage());
            return 'failed';
        }
    }

    public static function channel(App $app, LibraryKey $key, bool $withDrive): SettingsChannel
    {
        $settings = $app->settings();
        $drive = null;
        if ($withDrive && self::connected($app)) {
            $drive = SyncController::driveClient($app, SyncController::googleAuth($app)->accessToken($key));
        }
        return new SettingsChannel(
            $settings,
            new KindleSettings($settings),
            $key,
            (string) $settings->get('device_id', 'web'),
            static fn (): int => $app->nowMillis(),
            $drive,
        );
    }

    private static function connected(App $app): bool
    {
        $auth = SyncController::googleAuth($app);
        return $auth->available() && $auth->connected() && $app->settings()->get('sync.libraryId') !== null;
    }

    private function view(LibraryKey $key, ?string $outcome): array
    {
        return [
            'settingsSync' => ['available' => self::connected($this->app)] + self::channel($this->app, $key, false)->status()
                + ($outcome === null ? [] : ['outcome' => $outcome]),
            'kindle' => (new KindleSettings($this->app->settings()))->status(),
            'ai' => (new AiSettings($this->app->settings()))->status(),
        ];
    }
}

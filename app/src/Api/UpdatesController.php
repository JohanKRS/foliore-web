<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\PhpEnvironment;
use Foliore\Update\Backups;
use Foliore\Update\GitHub;
use Foliore\Update\Inspection;
use Foliore\Update\Installation;
use Foliore\Update\Maintenance;
use Foliore\Update\Quarantine;
use Foliore\Update\Releases;
use Foliore\Update\UpdateError;
use Foliore\Update\Updater;

/**
 * Settings › Updates, for administrators: the releases on GitHub, updating to
 * one, the backups and going back to one, and checking and fixing the
 * installation (with its quarantine).
 *
 * The steps of a running update (updates/step, updates/cancel) answer the
 * update's token alone, in X-Foliore-Update, which only the page that started
 * it holds: they must not open a database before the step does (one may be on
 * its way back), and after the swap they run on code that has never seen this
 * browser's session.
 */
final class UpdatesController
{
    private ?Installation $installation = null;

    public function __construct(private readonly App $app)
    {
    }

    public function status(Request $request): Response
    {
        Guard::admin($this->app, $request);
        return Response::json($this->describe());
    }

    /** Asks GitHub for the releases now. */
    public function check(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $this->assertEnabled();
        $this->run(fn () => $this->releases()->refresh($this->app->now()));
        return Response::json($this->describe());
    }

    /** The daily check, which the page asks for in the background: quiet when GitHub does not answer. */
    public function daily(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $now = $this->app->now();
        $releases = $this->releases();
        if (!$this->installation()->disabled() && $releases->due($now)) {
            try {
                $releases->refresh($now);
            } catch (UpdateError $error) {
                $releases->tried($now);
                error_log('[Foliore] The daily check for updates failed: ' . $error->getMessage());
            }
        }
        return Response::json(['update' => self::available($this->app)]);
    }

    public function autoCheck(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $on = $request->json()['on'] ?? null;
        if (!is_bool($on)) {
            throw new HttpError(400, 'invalid_field', 'Field on must be true or false.', ['field' => 'on']);
        }
        $this->releases()->setAutoCheck($on);
        return Response::json(['autoCheck' => $on]);
    }

    public function start(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $version = Guard::string($request->json(), 'version', 20);
        return Response::json($this->run(fn () => $this->updater()->start($version, $session['userId'], $this->app->now())));
    }

    public function restore(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        return Response::json($this->run(fn () => $this->updater()->startRestore($id, $session['userId'], $this->app->now())));
    }

    /** The next step of the update this page started. */
    public function step(Request $request): Response
    {
        $token = $this->token($request);
        return Response::json(['job' => $this->run(fn () => $this->updater()->step($token, $this->app->now()))]);
    }

    public function cancel(Request $request): Response
    {
        $token = $this->token($request);
        return Response::json(['job' => $this->run(fn () => $this->updater()->cancel($token, $this->app->now()))]);
    }

    /** A new token for the update under way, for an administrator whose page lost its own. */
    public function resume(Request $request): Response
    {
        Guard::admin($this->app, $request);
        return Response::json($this->run(fn () => $this->updater()->resume($this->app->now())));
    }

    /** What going back to a backup would do: whether its databases come back, and what that undoes. */
    public function backup(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = (string) ($request->query['id'] ?? '');
        $backups = $this->backups();
        $backup = $backups->find($id) ?? throw new HttpError(404, 'backup_not_found', 'No such backup.');
        $libraries = $this->updater()->libraries();
        $schemaChanged = $backups->schemaChanged($backup, $libraries);
        return Response::json([
            'id' => $backup['id'],
            'version' => $backup['version'],
            'schemaChanged' => $schemaChanged,
            'since' => $schemaChanged ? Backups::since($backup, $libraries) : null,
        ]);
    }

    public function deleteBackup(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        $job = $this->updater()->job();
        if ($job !== null && in_array($id, [$job['backup'] ?? null, $job['restoreFrom'] ?? null], true)) {
            throw new HttpError(409, 'update_running', 'An update under way needs this backup.');
        }
        $this->run(fn () => $this->backups()->delete($id));
        return Response::json($this->describe());
    }

    /** Looks at the installation again now. */
    public function inspect(Request $request): Response
    {
        Guard::admin($this->app, $request);
        if ($this->updater()->job() === null) {
            $inspection = new Inspection($this->installation());
            $inspection->keep($inspection->run($this->app->runningVersion(), $this->app->now()));
        }
        return Response::json($this->describe());
    }

    /** Starts fixing what the administrator ticked: the page then runs its steps like an update's. */
    public function repair(Request $request): Response
    {
        $session = Guard::admin($this->app, $request);
        $ids = $request->json()['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 1000) {
            throw new HttpError(400, 'invalid_field', 'Field ids must be a list.', ['field' => 'ids']);
        }
        $ids = array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && preg_match('/^[a-f0-9]{16}$/', $id) === 1));
        return Response::json($this->run(fn () => $this->updater()->startRepair($ids, $session['userId'], $this->app->now())));
    }

    public function quarantineRestore(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        $this->assertNoJob();
        $this->run(fn () => $this->quarantine()->putBack($id));
        // What came back shows in the list again.
        $inspection = new Inspection($this->installation());
        $inspection->keep($inspection->run($this->app->runningVersion(), $this->app->now()));
        return Response::json($this->describe());
    }

    public function quarantineDelete(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $id = Guard::string($request->json(), 'id', 64);
        $this->run(fn () => $this->quarantine()->delete($id));
        return Response::json($this->describe());
    }

    public function quarantineDeleteAll(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $this->run(fn () => $this->quarantine()->deleteAll());
        return Response::json($this->describe());
    }

    /** Hides what the last update did. */
    public function dismiss(Request $request): Response
    {
        Guard::admin($this->app, $request);
        $this->updater()->forgetLast();
        return Response::json(['ok' => true]);
    }

    /**
     * The newest release this server could move to, from the list kept (no
     * request to GitHub), for the dot on Settings. Null when there is none or
     * the updater is off.
     *
     * @return array{version: string}|null
     */
    public static function available(App $app): ?array
    {
        if ($app->config()->get('updates', true) === false) {
            return null;
        }
        $newest = (new Releases($app->instanceSettings(), new GitHub($app->updateFetch)))->newest($app->runningVersion());
        return $newest === null ? null : ['version' => $newest['version']];
    }

    /** The daily check is due: the page asks for it in the background. */
    public static function checkDue(App $app): bool
    {
        return $app->config()->get('updates', true) !== false
            && (new Releases($app->instanceSettings(), new GitHub($app->updateFetch)))->due($app->now());
    }

    /** @return array<string, mixed> */
    private function describe(): array
    {
        $installation = $this->installation();
        $releases = $this->releases();
        $backups = $this->backups();
        $updater = $this->updater();
        $version = $this->app->runningVersion();
        $mode = $installation->mode();
        $newest = $releases->newest($version);
        $libraries = $updater->libraries();
        $updater->dropOutdated();
        $job = $updater->job();
        if ($job === null) {
            $updater->cleanStale();
        }
        $inspection = new Inspection($installation);
        $checked = $inspection->last();
        if ($job === null && Inspection::stale($checked, $version, $this->app->now())) {
            $checked = $inspection->run($version, $this->app->now());
            $inspection->keep($checked);
        }

        // The server's PHP, and what changed in it: seen now, so the banner about it goes away.
        $instance = $this->app->instanceSettings();
        $php = PhpEnvironment::report($this->app->root, $this->app->config()->dataDir(), $this->app->config()->get('separate_process', true) !== false,
            $instance, $this->app->now());
        PhpEnvironment::seen($instance);

        $list = array_map(static fn (array $release): array => [
            'version' => $release['version'],
            'publishedAt' => $release['publishedAt'],
            'url' => $release['url'],
            'notes' => $release['notes'],
            'php' => $release['php'],
            'newer' => Releases::newer($release['version'], $version),
            'download' => $release['server']['url'] ?? null,
            'size' => $release['server']['size'] ?? null,
            'dockerDownload' => $release['docker']['url'] ?? null,
        ], $releases->list());

        $ready = null;
        if ($newest !== null) {
            $free = $installation->freeSpace();
            $backupSize = $backups->estimate($libraries);
            // The backup, the ZIP, the release unpacked (about twice the ZIP) and the old code set aside.
            $needed = $backupSize + 3 * (int) ($newest['server']['size'] ?? 0) + $installation->codeSize() + 20 * 1024 * 1024;
            $missing = $this->app->updateFetch === null ? Installation::missingExtensions()
                : array_values(array_diff(Installation::missingExtensions(), ['curl']));
            // Nor while Foliore itself lacks one: the copy, the new version's checks and the books need them.
            $missing = array_values(array_unique([...$missing, ...PhpEnvironment::missing()]));
            $ready = [
                'writable' => $mode === 'files',
                'space' => $free === null || $free >= $needed,
                'php' => version_compare(PHP_VERSION, (string) $newest['php'], '>='),
                'phpVersion' => PHP_VERSION,
                'phpNeeds' => $newest['php'],
                'missing' => $missing,
                'freeSpace' => $free,
                'needed' => $needed,
                'backupSize' => $backupSize,
                'accounts' => count($libraries),
            ];
            $ready['ok'] = $ready['writable'] && $ready['space'] && $ready['php'] && $missing === [];
        }

        return [
            'version' => $version,
            'mode' => $mode,
            'autoCheck' => $releases->autoCheck(),
            'checkedAt' => $releases->checkedAt(),
            'repository' => 'https://github.com/' . Releases::REPOSITORY . '/releases',
            'releases' => $list,
            'ready' => $ready,
            'notWritable' => $mode === 'readonly' ? $installation->notWritable() : [],
            'backups' => array_map(static fn (array $backup): array => [
                'id' => $backup['id'],
                'version' => $backup['version'],
                'reason' => $backup['reason'],
                'target' => $backup['target'],
                'createdAt' => $backup['createdAt'],
                'size' => $backup['size'],
            ], $backups->list()),
            'job' => $job === null ? null : Updater::public($job),
            'last' => $updater->last(),
            // The server's clock, so the page can tell how old the last result is whatever its own says.
            'now' => $this->app->now(),
            'inspection' => $checked,
            'php' => $php,
            'quarantine' => array_map(static fn (array $entry): array => [
                'id' => $entry['id'],
                'path' => $entry['path'],
                'kind' => $entry['kind'],
                'size' => $entry['size'],
                'movedAt' => $entry['movedAt'],
            ], $this->quarantine()->list()),
        ];
    }

    private function token(Request $request): string
    {
        Guard::installed($this->app);
        $token = (string) $request->header(Maintenance::HEADER);
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            throw new HttpError(403, 'update_other_page', 'This update was started on another page.');
        }
        return $token;
    }

    private function assertNoJob(): void
    {
        if ($this->updater()->job() !== null) {
            throw new HttpError(409, 'update_running', 'An update is under way.');
        }
    }

    private function quarantine(): Quarantine
    {
        return new Quarantine($this->installation());
    }

    private function assertEnabled(): void
    {
        if ($this->installation()->disabled()) {
            throw new HttpError(409, 'update_mode_disabled', 'config.php turns updates off.');
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function run(callable $work): mixed
    {
        try {
            return $work();
        } catch (UpdateError $error) {
            throw new HttpError($error->status, $error->errorCode, $error->getMessage(), $error->details);
        }
    }

    private function installation(): Installation
    {
        return $this->installation ??= new Installation($this->app->root, $this->app->config()->dataDir(), $this->app->config());
    }

    private function releases(): Releases
    {
        return new Releases($this->app->instanceSettings(), new GitHub($this->app->updateFetch));
    }

    private function backups(): Backups
    {
        return new Backups($this->installation());
    }

    private function updater(): Updater
    {
        // No database here: a step must open none before it runs (see the class comment).
        return new Updater($this->app, $this->installation(), $this->backups(), new GitHub($this->app->updateFetch));
    }
}

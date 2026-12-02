<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\App;
use Foliore\Paths;
use Foliore\Storage\Database;
use PDO;

/**
 * Updates and restores, one short step per request so that no request comes
 * near the host's time limit, with the administrator's page asking for the
 * next step. The job lives in data/updates/job.json, so a page closed halfway
 * can carry on (or undo) later.
 *
 * An update: download the ZIP from GitHub, verify it against the SHA-256
 * GitHub publishes and unpack it; back up the code, the configuration and
 * every library (from here on the site shows "Updating"); swap the files;
 * bring every library's database up to date (on the new version); check that
 * each opens. If the new version fails, the update undoes itself; if it does
 * not even answer, the page calls the rescue script the old version left.
 *
 * Going back to a backup: back up the present first; then, in one request,
 * swap the code to the backup's and put the backup's databases back if their
 * format changed since (otherwise they stay as they are). Both in one request
 * so that no request of this version opens a database the other version
 * wrote, and either both happen or neither.
 *
 * Fixing the installation (Settings › Updates › Installation): download this
 * same version again when its files need putting back, back up as for an
 * update, then in one request move what was ticked to the quarantine, put the
 * release's files back and take away permissions nobody needs; check that
 * every library opens. If the check fails, it is undone like an update.
 *
 * The steps of an update after the swap run on the new version: the job file
 * must stay readable by the versions that follow.
 */
final class Updater
{
    public const STEPS = [
        'update' => ['download', 'verify', 'backup', 'swap', 'migrate', 'check'],
        'restore' => ['backup', 'swap'],
        'repair' => ['download', 'verify', 'backup', 'swap', 'check'],
    ];
    /** Steps after which the files have changed: a failure there is undone. */
    private const SWAPPED = ['migrate', 'check'];
    private const ZIP_LIMIT = 100 * 1024 * 1024;
    /** How deep locked() is: a step that undoes an update runs further steps under the same lock. */
    private int $lockDepth = 0;

    public function __construct(
        private readonly App $app,
        private readonly Installation $installation,
        private readonly Backups $backups,
        private readonly GitHub $github,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function job(): ?array
    {
        $json = @file_get_contents($this->jobPath());
        $job = $json === false ? null : json_decode($json, true);
        return is_array($job) && isset($job['id'], $job['kind'], $job['step']) ? $job : null;
    }

    /**
     * Every library: the main database's and each other account's.
     *
     * @return list<array{key: string, dir: string, libraryDir: string}>
     */
    public function libraries(): array
    {
        $libraries = [['key' => 'main', 'dir' => $this->installation->dataDir, 'libraryDir' => '']];
        // Straight from the file: the app's own connection would bring the database up to this
        // version's format, which an update does only in its migrate step.
        $main = Backups::connect($this->app->config()->databasePath());
        $rows = $main->query("SELECT library_dir FROM users WHERE library_dir <> '' ORDER BY created_at")->fetchAll(PDO::FETCH_COLUMN);
        $main = null;
        foreach ($rows as $libraryDir) {
            if (\Foliore\Accounts\Libraries::isValidDir((string) $libraryDir)) {
                $libraries[] = ['key' => basename((string) $libraryDir), 'dir' => $this->installation->dataDir . '/' . $libraryDir, 'libraryDir' => (string) $libraryDir];
            }
        }
        return $libraries;
    }

    /**
     * What the last update or restore did, for the page: {kind, from, to, at,
     * backup, accounts, kept, databases, error}. A file, not a setting: going
     * back replaces the databases.
     */
    public function last(): ?array
    {
        $rescued = $this->rescuedPath();
        if (is_file($rescued)) {
            // The rescue script put the old version back; it could only leave this note.
            $marker = json_decode((string) @file_get_contents($rescued), true);
            @unlink($rescued);
            if (is_array($marker)) {
                $this->remember(['kind' => 'rescued', 'from' => (string) ($marker['to'] ?? ''), 'to' => (string) ($marker['from'] ?? ''),
                    'at' => (int) ($marker['at'] ?? 0), 'complete' => (bool) ($marker['complete'] ?? false)]);
            }
            Rescue::removeAll($this->installation->root);
        }
        $last = json_decode((string) @file_get_contents($this->lastPath()), true);
        return is_array($last) && isset($last['kind']) ? $last : null;
    }

    public function forgetLast(): void
    {
        @unlink($this->lastPath());
    }

    /**
     * Drops an update or a fix that stopped before its swap when the code was
     * replaced since (a new version installed by hand): going on would put the
     * files of the version it started from back. Nothing changed yet, so
     * nothing is undone; its backup and download go.
     */
    public function dropOutdated(): void
    {
        if ($this->job() === null) {
            return;
        }
        try {
            $this->locked(function (): void {
                $job = $this->job();
                if ($job === null || $job['kind'] === 'restore' || in_array($job['step'], self::SWAPPED, true)
                    || (string) $job['from'] === $this->app->runningVersion()) {
                    return;
                }
                error_log('[Foliore] The ' . ($job['kind'] === 'repair' ? 'fix of the installation' : 'update') . ' started on '
                    . $job['from'] . ' stopped before changing anything, and this is ' . $this->app->runningVersion() . ' now: it is dropped.');
                $this->discard($job);
            });
        } catch (UpdateError) {
            // A step is running: the next look decides.
        }
    }

    /** Work folders and rescue scripts left by an update that ended some other way (the rescue script, a crash). */
    public function cleanStale(): void
    {
        try {
            $this->locked(function (): void {
                if ($this->job() !== null) {
                    return;
                }
                foreach (Tree::entries($this->installation->workDir()) as $entry) {
                    if (preg_match('/^work-[a-f0-9]{16}$/', $entry) === 1) {
                        Tree::remove($this->installation->workDir() . '/' . $entry);
                    }
                }
                foreach (Tree::entries($this->installation->root) as $entry) {
                    if (preg_match('/^\.foliore-update-[a-f0-9]{32}$/', $entry) === 1) {
                        Tree::remove($this->installation->root . '/' . $entry);
                    }
                }
                Rescue::removeAll($this->installation->root);
            });
        } catch (UpdateError) {
            // A step is running: it cleans up after itself.
        }
    }

    /** @return array{job: array<string, mixed>, token: string} */
    public function start(string $version, string $userId, int $now): array
    {
        return $this->locked(function () use ($version, $userId, $now): array {
            $this->assertNoJob();
            $this->assertMode();
            $running = $this->app->runningVersion();
            $release = (new Releases($this->app->instanceSettings(), $this->github))->find($version);
            if ($release === null || $release['server'] === null) {
                throw new UpdateError('release_not_found', "Version $version is not in the list of releases. Check again.", [], 404);
            }
            if (!Releases::newer($version, $running)) {
                throw new UpdateError('release_not_newer', "Version $version is not newer than $running.");
            }
            if (version_compare(PHP_VERSION, (string) $release['php'], '<')) {
                throw new UpdateError('update_needs_php', "Version $version needs PHP {$release['php']} or newer.", ['php' => $release['php']]);
            }
            $this->forgetLast();
            return $this->newJob('update', $running, $version, $userId, $now, ['release' => $release['server'], 'php' => $release['php']]);
        });
    }

    /**
     * Starts fixing the installation with the findings the administrator
     * ticked. The folder is looked at again here: only what this server finds
     * now is done, never a path the page sends.
     *
     * @param list<string> $ids findings' ids
     * @return array{job: array<string, mixed>, token: string}
     */
    public function startRepair(array $ids, string $userId, int $now): array
    {
        return $this->locked(function () use ($ids, $userId, $now): array {
            $this->assertNoJob();
            $this->assertMode();
            $running = $this->app->runningVersion();
            $inspection = new Inspection($this->installation);
            $result = $inspection->run($running, $now);
            $inspection->keep($result);
            $chosen = array_values(array_filter($result['findings'], static fn (array $finding): bool => in_array($finding['id'], $ids, true)));
            $reinstall = false;
            $original = [];
            $quarantine = [];
            $permissions = false;
            foreach ($chosen as $finding) {
                match ($finding['fix']) {
                    'reinstall' => $reinstall = true,
                    'original' => $original[] = rtrim((string) $finding['path'], '/'),
                    'quarantine' => $quarantine[] = ['path' => $inspection->absolute((string) $finding['path']), 'kind' => $finding['kind']],
                    'permissions' => $permissions = true,
                    default => null,
                };
            }
            if ($original !== []) {
                $reinstall = true;
            }
            if ($reinstall) {
                // The folders come back whole: what they hold that the release doesn't goes to the quarantine, not away.
                foreach ($result['findings'] as $finding) {
                    if ($finding['kind'] === 'extra') {
                        $quarantine[] = ['path' => $inspection->absolute((string) $finding['path']), 'kind' => 'extra'];
                    }
                }
            }
            if (!$reinstall && $quarantine === [] && !$permissions) {
                throw new UpdateError('repair_nothing', 'Nothing to fix was chosen.', [], 400);
            }
            $extra = ['quarantine' => $quarantine, 'original' => $original, 'permissions' => $permissions, 'reinstall' => $reinstall,
                'fixes' => self::fixCounts($chosen, $reinstall ? $result['findings'] : [])];
            if ($reinstall) {
                $releases = new Releases($this->app->instanceSettings(), $this->github);
                $release = $releases->find($running);
                if ($release === null || $release['server'] === null) {
                    $releases->refresh($now);
                    $release = $releases->find($running);
                }
                if ($release === null || $release['server'] === null) {
                    throw new UpdateError('release_not_found', "Version $running is not on GitHub, so its files can't be put back.", [], 404);
                }
                $extra += ['release' => $release['server'], 'php' => $release['php']];
            } else {
                $extra['steps'] = ['backup', 'swap', 'check'];
            }
            $this->forgetLast();
            return $this->newJob('repair', $running, $running, $userId, $now, $extra);
        });
    }

    /** @return array{job: array<string, mixed>, token: string} */
    public function startRestore(string $backupId, string $userId, int $now): array
    {
        return $this->locked(function () use ($backupId, $userId, $now): array {
            $this->assertNoJob();
            $this->assertMode();
            $backup = $this->backups->find($backupId);
            if ($backup === null) {
                throw new UpdateError('backup_not_found', 'No such backup.', [], 404);
            }
            $this->forgetLast();
            return $this->newJob('restore', $this->app->runningVersion(), (string) $backup['version'], $userId, $now,
                ['restoreFrom' => $backupId, 'forceDatabases' => false]);
        });
    }

    /** A new token for the job, for a page that lost its own (closed and opened again). */
    public function resume(int $now): array
    {
        return $this->locked(function () use ($now): array {
            $job = $this->job() ?? throw new UpdateError('update_no_job', 'No update is under way.', [], 404);
            $token = bin2hex(random_bytes(32));
            $job['token'] = hash('sha256', $token);
            if (($job['backup'] ?? null) !== null) {
                Maintenance::begin($this->installation->root, $token, $now);
            }
            $this->save($job, $now);
            return ['job' => self::public($job), 'token' => $token];
        });
    }

    /**
     * Runs the job's next step.
     *
     * @return array<string, mixed> the job as the page sees it; done: true when it ended
     */
    public function step(string $token, int $now): array
    {
        // Hosts may turn these off (disable_functions): calling one then is a fatal error.
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        return $this->locked(function () use ($token, $now): array {
            $job = $this->authorized($token);
            $job['error'] = null;
            if (($job['backup'] ?? null) !== null) {
                // The site stays shut from the backup to the end; each step gives it ten more minutes.
                Maintenance::begin($this->installation->root, $token, $now);
            }
            try {
                $result = match ($job['kind'] . ' ' . $job['step']) {
                    'update download', 'repair download' => $this->download($job),
                    'update verify', 'repair verify' => $this->verify($job),
                    'update backup', 'restore backup', 'repair backup' => $this->backup($job, $token, $now),
                    'update swap' => $this->swapUpdate($job, $token, $now),
                    'repair swap' => $this->swapRepair($job, $token, $now),
                    'update migrate' => $this->migrate($job),
                    'update check', 'repair check' => $this->check($job, $now),
                    'restore swap' => $this->swapRestore($job, $now),
                    default => throw new UpdateError('update_no_job', 'Unknown step.'),
                };
            } catch (UpdateError $error) {
                if ($error->errorCode === 'update_stale_code') {
                    throw $error;
                }
                return $this->failed($job, $error, $token, $now);
            } catch (\Throwable $error) {
                error_log('[Foliore] Update step ' . $job['step'] . ' failed: ' . $error);
                return $this->failed($job, new UpdateError('update_failed', $error->getMessage()), $token, $now);
            }
            return $result;
        });
    }

    /**
     * Stops the job. Before the files are swapped nothing changed: the
     * download and the backup are dropped. After, the update is undone: a
     * restore of the backup taken before it, databases included, begins.
     *
     * @return array<string, mixed>|null the restore that undoes the update, or null
     */
    public function cancel(string $token, int $now): ?array
    {
        return $this->locked(function () use ($token, $now): ?array {
            $job = $this->authorized($token);
            if (isset($job['undoes'])) {
                throw new UpdateError('update_cannot_cancel', 'The update is being undone: that can only be finished.');
            }
            $before = !in_array($job['step'], self::SWAPPED, true) || $job['kind'] === 'restore';
            if ($before) {
                $this->discard($job);
                return null;
            }
            return $this->undo($job, $token, $now, null);
        });
    }

    /** The job without its secrets, for the page. */
    public static function public(array $job): array
    {
        return [
            'id' => $job['id'],
            'kind' => $job['kind'],
            'from' => $job['from'],
            'to' => $job['to'],
            'step' => $job['step'],
            'steps' => self::steps($job),
            'size' => $job['release']['size'] ?? null,
            'accounts' => $job['accounts'] ?? null,
            'rescue' => $job['rescue'] ?? null,
            'undoing' => isset($job['undoes']),
            'repair' => (bool) ($job['repair'] ?? false),
            'fixes' => $job['fixes'] ?? null,
            'error' => $job['error'] ?? null,
            'startedAt' => $job['startedAt'],
            'done' => false,
        ];
    }

    // --- Steps -----------------------------------------------------------

    private function download(array $job): array
    {
        $release = $job['release'];
        $zip = $job['staging'] . '/release.zip';
        $status = $this->github->download($release['url'], $zip, self::ZIP_LIMIT);
        if ($status !== 200) {
            @unlink($zip);
            throw new UpdateError('github_unreachable', "GitHub answered $status for {$release['name']}.");
        }
        if ($release['size'] > 0 && filesize($zip) !== $release['size']) {
            @unlink($zip);
            throw new UpdateError('release_damaged', 'The download is not the size GitHub lists.');
        }
        return $this->next($job);
    }

    private function verify(array $job): array
    {
        $release = $job['release'];
        $zip = $job['staging'] . '/release.zip';
        $expected = $release['sha256'];
        if ($expected === null && $release['sha256Url'] !== null) {
            $answer = $this->github->get($release['sha256Url'], 4096);
            if ($answer['status'] === 200 && preg_match('/^([a-f0-9]{64})\b/', trim($answer['body']), $match) === 1) {
                $expected = $match[1];
            }
        }
        if ($expected === null) {
            throw new UpdateError('release_unverified', 'GitHub gave no SHA-256 for this release, so it cannot be checked.');
        }
        if (!is_file($zip) || !hash_equals($expected, (string) hash_file('sha256', $zip))) {
            @unlink($zip);
            throw new UpdateError('release_damaged', 'The download does not match the SHA-256 GitHub publishes.');
        }
        $new = $job['staging'] . '/new';
        Tree::remove($new);
        (new ReleaseArchive($zip))->extract($new, $this->installation->filePermissions(), $this->installation->folderPermissions(), $job['to']);
        @unlink($zip);
        return $this->next($job);
    }

    private function backup(array $job, string $token, int $now): array
    {
        // From here on nobody else writes: what the backup holds is all there is.
        Maintenance::begin($this->installation->root, $token, $now);
        $libraries = $this->libraries();
        if ($job['kind'] === 'update' || ($job['kind'] === 'repair' && $job['reinstall'])) {
            $files = $this->releaseFiles($job['staging'] . '/new');
            $backup = $this->backups->create($job['kind'], $job['from'], $job['to'], $libraries, $files, $now);
            $job['added'] = array_values(array_filter($files, fn (string $file): bool => !file_exists($this->installation->root . '/' . $file)));
        } elseif ($job['kind'] === 'repair') {
            $backup = $this->backups->create('repair', $job['from'], $job['to'], $libraries, [], $now);
        } else {
            $backup = $this->backups->create('restore', $job['from'], $job['to'], $libraries, [], $now);
        }
        $job['backup'] = $backup['id'];
        $job['accounts'] = count($libraries);
        return $this->next($job);
    }

    private function swapUpdate(array $job, string $token, int $now): array
    {
        Maintenance::begin($this->installation->root, $token, $now);
        $backup = $this->backups->find((string) $job['backup']) ?? throw new UpdateError('backup_not_found', 'The backup taken before the update is gone.');
        $new = $job['staging'] . '/new';
        $files = $this->releaseFiles($new);
        $kept = array_values(array_filter(Installation::OWN_EDITS, fn (string $file): bool => in_array($file, $files, true) && $this->installation->edited($file)));
        $install = array_values(array_diff($files, $kept));
        $old = array_keys($this->installation->manifest()['files'] ?? []);
        $remove = array_values(array_filter($old, static fn (string $file): bool => !in_array($file, $files, true) && ReleaseArchive::safe($file)
            && !self::inFolder($file)));

        // The old version leaves the way back before it goes.
        $job['rescue'] = Rescue::write($this->installation->root, $this->rescuePlan($job, $backup, $token, $now));
        $job['kept'] = $kept;
        $this->save($job, $now);

        self::loadAllClasses();
        $swap = new Swap($this->installation->root, $job['staging'] . '/replaced-' . bin2hex(random_bytes(4)));
        try {
            $swap->apply($new, array_values(array_filter(Installation::FOLDERS, static fn (string $folder): bool => is_dir("$new/$folder"))),
                $install, $remove, $this->installation->folderPermissions());
        } catch (UpdateError $error) {
            // Nothing moved (Swap put it back). The site opens again while the job waits, so
            // trying again takes a new backup: the one taken would miss what happens meanwhile.
            Rescue::remove($this->installation->root, $job['rescue']);
            $this->backups->delete((string) $job['backup']);
            $job['rescue'] = null;
            $job['backup'] = null;
            $job['step'] = 'backup';
            throw new UpdateError($error->errorCode, $error->getMessage(), $error->details + ['job' => $job]);
        }
        // From the next request on, the new version answers.
        return $this->next($job);
    }

    /**
     * Fixing the installation, in one request: what was ticked goes to the
     * quarantine, the release's files come back (app/ and assets/ whole), and
     * the permissions nobody needs are taken away. If moving fails halfway,
     * all of it is put back.
     */
    private function swapRepair(array $job, string $token, int $now): array
    {
        Maintenance::begin($this->installation->root, $token, $now);
        $backup = $this->backups->find((string) $job['backup']) ?? throw new UpdateError('backup_not_found', 'The backup taken before the fix is gone.');
        $new = $job['staging'] . '/new';
        $install = [];
        $kept = [];
        if ($job['reinstall']) {
            $files = $this->releaseFiles($new);
            $kept = array_values(array_filter(Installation::OWN_EDITS, fn (string $file): bool => in_array($file, $files, true)
                && $this->installation->edited($file) && !in_array($file, (array) $job['original'], true)));
            $install = array_values(array_diff($files, $kept));
            $job['rescue'] = Rescue::write($this->installation->root, $this->rescuePlan($job, $backup, $token, $now));
        }
        $job['kept'] = $kept;
        $this->save($job, $now);

        self::loadAllClasses();
        $quarantine = new Quarantine($this->installation);
        $moved = [];
        $swap = new Swap($this->installation->root, $job['staging'] . '/replaced-' . bin2hex(random_bytes(4)));
        try {
            foreach ((array) $job['quarantine'] as $item) {
                $path = (string) $item['path'];
                if ((file_exists($path) || is_link($path)) && $this->movable($path)) {
                    $moved[] = $quarantine->put($path, (string) $item['kind'], $now)['id'];
                }
            }
            if ($job['reinstall']) {
                $swap->apply($new, array_values(array_filter(Installation::FOLDERS, static fn (string $folder): bool => is_dir("$new/$folder"))),
                    $install, [], $this->installation->folderPermissions());
            }
        } catch (\Throwable $error) {
            foreach (array_reverse($moved) as $id) {
                try {
                    $quarantine->putBack($id);
                } catch (\Throwable) {
                    // It stays in the quarantine, where the page lists it.
                }
            }
            Rescue::remove($this->installation->root, $job['rescue']);
            $this->backups->delete((string) $job['backup']);
            $job['rescue'] = null;
            $job['backup'] = null;
            $job['step'] = 'backup';
            $error = $error instanceof UpdateError ? $error : new UpdateError('update_cannot_write', $error->getMessage());
            throw new UpdateError($error->errorCode, $error->getMessage(), $error->details + ['job' => $job]);
        }
        $job['quarantined'] = count($moved);
        $job['permissionsFixed'] = $job['permissions'] ? $this->fixPermissions() : 0;
        return $this->next($job);
    }

    /** Only what is inside the folder or the data folder, and never the folders and files Foliore needs. */
    private function movable(string $path): bool
    {
        $root = $this->installation->root;
        $path = Paths::normalize($path);
        $inside = Paths::isInside($path, $root) || Paths::isInside($path, $this->installation->dataDir);
        $protected = [Paths::normalize($root), Paths::normalize($this->installation->dataDir), Paths::normalize($this->installation->workDir()),
            Paths::normalize(\Foliore\Config::path($root)), Paths::normalize($root . '/index.php')];
        return $inside && !in_array($path, $protected, true) && !Paths::isInside($path, $this->installation->workDir());
    }

    /** Takes away everyone's write permission where PHP owns the file, as the inspection finds it now. @return int how many changed */
    private function fixPermissions(): int
    {
        $inspection = new Inspection($this->installation);
        $inspection->run($this->app->runningVersion(), $this->app->now());
        $count = 0;
        foreach ($inspection->writablePaths() as $path) {
            $mode = @fileperms($path);
            if ($mode !== false && @chmod($path, ($mode & 0777) & ~0002)) {
                $count++;
            }
        }
        clearstatcache();
        return $count;
    }

    /** @param list<array<string, mixed>> $chosen @param list<array<string, mixed>> $all @return array<string, int> */
    private static function fixCounts(array $chosen, array $all): array
    {
        $counts = ['missing' => 0, 'changed' => 0, 'extra' => 0, 'original' => 0, 'quarantine' => 0, 'permissions' => 0];
        foreach ($all as $finding) {
            if (in_array($finding['kind'], ['missing', 'changed', 'extra'], true)) {
                $counts[$finding['kind']]++;
            }
        }
        foreach ($chosen as $finding) {
            match ($finding['fix']) {
                'original' => $counts['original']++,
                'quarantine' => $counts['quarantine']++,
                'permissions' => $counts['permissions'] = (int) ($finding['detail']['count'] ?? 1),
                default => null,
            };
        }
        return $counts;
    }

    /** @return list<string> */
    private static function steps(array $job): array
    {
        return is_array($job['steps'] ?? null) ? array_values($job['steps']) : self::STEPS[$job['kind']];
    }

    private function migrate(array $job): array
    {
        $this->app->instancePdo();
        foreach ($this->libraries() as $library) {
            if ($library['libraryDir'] !== '') {
                $this->app->libraries()->open($library['libraryDir']);
            }
        }
        return $this->next($job);
    }

    private function check(array $job, int $now): array
    {
        $onDisk = ReleaseArchive::versionOf((string) @file_get_contents($this->installation->root . '/app/src/Version.php'));
        if ($onDisk !== $job['to']) {
            throw new UpdateError('update_failed', "The files say version $onDisk, not {$job['to']}.");
        }
        if ($this->app->runningVersion() !== $job['to']) {
            // PHP still runs the old files from memory (OPcache); it reads the new ones soon.
            Swap::forgetCompiledCode();
            throw new UpdateError('update_stale_code', 'PHP still runs the previous version. Trying again in a moment.', ['retryAfter' => 3], 503);
        }
        $libraries = $this->libraries();
        foreach ($libraries as $library) {
            $pdo = Database::open($library['dir'] . '/foliore.sqlite');
            $result = (string) $pdo->query('PRAGMA quick_check')->fetchColumn();
            if ($result !== 'ok') {
                throw new UpdateError('update_failed', "The library {$library['key']} did not pass SQLite's check: $result");
            }
            $pdo->query('SELECT count(*) FROM book')->fetchColumn();
        }
        if ($job['kind'] === 'repair') {
            $this->remember(['kind' => 'repair', 'from' => $job['from'], 'to' => $job['to'], 'at' => $now, 'backup' => $job['backup'],
                'accounts' => count($libraries), 'kept' => $job['kept'] ?? [], 'reinstall' => $job['reinstall'],
                'quarantined' => $job['quarantined'] ?? 0, 'permissionsFixed' => $job['permissionsFixed'] ?? 0]);
            $inspection = new Inspection($this->installation);
            $inspection->keep($inspection->run($job['to'], $now));
        } else {
            $this->remember(['kind' => 'update', 'from' => $job['from'], 'to' => $job['to'], 'at' => $now, 'backup' => $job['backup'],
                'accounts' => count($libraries), 'kept' => $job['kept'] ?? []]);
        }
        return $this->finish($job);
    }

    /**
     * The backup's code in place of this version's, and its databases if
     * their format changed since. If the databases cannot come back, the code
     * goes back too: either both change or neither.
     */
    private function swapRestore(array $job, int $now): array
    {
        $target = $this->backups->find((string) $job['restoreFrom']) ?? throw new UpdateError('backup_not_found', 'No such backup.', [], 404);
        $libraries = $this->libraries();
        $databases = (bool) $job['forceDatabases'] || $this->backups->schemaChanged($target, $libraries);
        $code = $job['staging'] . '/code';
        Tree::remove($code);
        Tree::copy($this->backups->dir($target['id']) . '/code', $code, $this->installation->filePermissions(), $this->installation->folderPermissions());
        $files = array_values(array_filter((array) $target['files'], static fn (string $file): bool => is_file("$code/$file")));
        $current = array_keys($this->installation->manifest()['files'] ?? []);
        $remove = array_values(array_filter(array_unique([...Installation::FILES, ...$current]),
            static fn (string $file): bool => !in_array($file, $files, true) && !self::inFolder($file) && ReleaseArchive::safe($file)));

        self::loadAllClasses();
        // No database of this request stays open while it is replaced, and none opens again:
        // this version would bring an older one up to its own format.
        $this->app->reloadConfig();
        gc_collect_cycles();
        $swap = new Swap($this->installation->root, $job['staging'] . '/replaced-' . bin2hex(random_bytes(4)));
        $swap->apply($code, array_values((array) $target['folders']), $files, $remove, $this->installation->folderPermissions());
        if ($databases) {
            try {
                $this->backups->restoreDatabases($target, $libraries, $job['staging'] . '/databases');
            } catch (\Throwable $error) {
                $swap->undo();
                throw $error;
            }
        }
        $this->remember(['kind' => isset($job['undoes']) ? 'undone' : 'restore', 'from' => $job['from'], 'to' => $job['to'], 'at' => $now,
            'backup' => $job['backup'] ?? $job['restoreFrom'], 'accounts' => count($libraries), 'databases' => $databases,
            'error' => $job['undoes'] ?? null, 'repair' => (bool) ($job['repair'] ?? false)]);
        return $this->finish($job);
    }

    // --- Ending -----------------------------------------------------------

    private function next(array $job): array
    {
        $steps = self::steps($job);
        $job['step'] = $steps[array_search($job['step'], $steps, true) + 1];
        $this->save($job, $this->app->now());
        return self::public($job);
    }

    private function finish(array $job): array
    {
        Maintenance::end($this->installation->root);
        Rescue::remove($this->installation->root, $job['rescue'] ?? null);
        @unlink($this->jobPath());
        if ($this->installation->isOwnWork($job['staging'])) {
            Tree::remove($job['staging']);
        }
        $this->backups->prune(array_values(array_filter([$job['backup'] ?? null, $job['restoreFrom'] ?? null])));
        return ['done' => true] + self::public($job);
    }

    /** A step failed: before the swap the job waits (try again or cancel); after it, the update undoes itself. */
    private function failed(array $job, UpdateError $error, string $token, int $now): array
    {
        $job['error'] = ['code' => $error->errorCode, 'message' => $error->getMessage(), 'details' => $error->details];
        if (is_array($error->details['job'] ?? null)) {
            $job = ['error' => $job['error']] + $error->details['job'];
            unset($job['error']['details']['job']);
        }
        $swapped = $job['kind'] !== 'restore' && in_array($job['step'], self::SWAPPED, true);
        if ($swapped) {
            error_log('[Foliore] The ' . ($job['kind'] === 'repair' ? 'fix of the installation' : 'update to ' . $job['to'])
                . ' failed after the swap, going back: ' . $error->getMessage());
            return $this->undo($job, $token, $now, $job['error']);
        }
        // Nothing changed yet (or it was put back): the site opens again while the job waits.
        Maintenance::end($this->installation->root);
        $this->save($job, $now);
        return self::public($job);
    }

    /**
     * Undoes an update whose files are already swapped: the code and the
     * databases of the backup taken just before it come back, in this same
     * request. Nobody wrote since (the site was shut), so nothing is lost; no
     * new backup is taken. If even that fails, the job stays, to try again.
     */
    private function undo(array $job, string $token, int $now, ?array $error): array
    {
        // The rescue script stays until the old version is back.
        $this->newJob('restore', $job['to'], $job['from'], $job['by'], $now, [
            'restoreFrom' => (string) $job['backup'], 'forceDatabases' => true, 'undoes' => $error ?? ['code' => 'update_cancelled'],
            'step' => 'swap', 'staging' => $job['staging'], 'rescue' => $job['rescue'] ?? null, 'repair' => $job['kind'] === 'repair',
        ], $token);
        $result = $this->step($token, $now);
        return $result + ['undone' => $error];
    }

    private function discard(array $job): void
    {
        if (($job['backup'] ?? null) !== null) {
            $this->backups->delete((string) $job['backup']);
        }
        Maintenance::end($this->installation->root);
        Rescue::remove($this->installation->root, $job['rescue'] ?? null);
        if ($this->installation->isOwnWork($job['staging'])) {
            Tree::remove($job['staging']);
        }
        @unlink($this->jobPath());
    }

    // --- Helpers -----------------------------------------------------------

    /** @param array<string, mixed> $extra */
    private function newJob(string $kind, string $from, string $to, string $userId, int $now, array $extra, ?string $token = null): array
    {
        $token ??= bin2hex(random_bytes(32));
        $id = bin2hex(random_bytes(8));
        $job = $extra + [
            'id' => $id,
            'kind' => $kind,
            'from' => $from,
            'to' => $to,
            'step' => ($extra['steps'] ?? self::STEPS[$kind])[0],
            'token' => hash('sha256', $token),
            'by' => $userId,
            'startedAt' => $now,
            'staging' => $extra['staging'] ?? $this->installation->newStaging($id),
            'backup' => null,
            'rescue' => null,
            'error' => null,
        ];
        $this->save($job, $now);
        return ['job' => self::public($job), 'token' => $token];
    }

    private function authorized(string $token): array
    {
        $job = $this->job() ?? throw new UpdateError('update_no_job', 'No update is under way.', [], 404);
        if ($token === '' || !hash_equals((string) $job['token'], hash('sha256', $token))) {
            throw new UpdateError('update_other_page', 'This update was started on another page.', [], 403);
        }
        return $job;
    }

    private function assertNoJob(): void
    {
        if ($this->job() !== null) {
            throw new UpdateError('update_running', 'An update is already under way.');
        }
    }

    private function assertMode(): void
    {
        $mode = $this->installation->mode();
        if ($mode !== 'files') {
            throw new UpdateError('update_mode_' . $mode, 'This server cannot update its own files.', ['notWritable' => $this->installation->notWritable()]);
        }
    }

    private function save(array $job, int $now): void
    {
        $job['updatedAt'] = $now;
        Paths::writeAtomic($this->jobPath(), json_encode($job, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 0640);
    }

    private function remember(array $last): void
    {
        Paths::writeAtomic($this->lastPath(), json_encode($last, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 0640);
    }

    private function jobPath(): string
    {
        return $this->installation->workDir() . '/job.json';
    }

    private function lastPath(): string
    {
        return $this->installation->workDir() . '/last.json';
    }

    private function rescuedPath(): string
    {
        return $this->installation->workDir() . '/rescued.json';
    }

    /** @template T @param callable(): T $work @return T */
    private function locked(callable $work): mixed
    {
        $dir = $this->installation->workDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $dir);
        }
        if ($this->lockDepth > 0) {
            return $work();
        }
        $lock = @fopen($dir . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new UpdateError('update_busy', 'Another step of the update is running.', ['retryAfter' => 2], 409);
        }
        $this->lockDepth++;
        try {
            return $work();
        } finally {
            $this->lockDepth--;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The files of a release besides its folders, relative. @return list<string> */
    private function releaseFiles(string $dir): array
    {
        $files = [];
        $walk = static function (string $base, string $relative) use (&$walk, &$files): void {
            foreach (Tree::entries($base . ($relative === '' ? '' : '/' . $relative)) as $entry) {
                $path = $relative === '' ? $entry : $relative . '/' . $entry;
                if ($relative === '' && in_array($entry, Installation::FOLDERS, true)) {
                    continue;
                }
                if (is_dir($base . '/' . $path)) {
                    $walk($base, $path);
                } else {
                    $files[] = $path;
                }
            }
        };
        $walk($dir, '');
        sort($files);
        return $files;
    }

    private static function inFolder(string $file): bool
    {
        foreach (Installation::FOLDERS as $folder) {
            if (str_starts_with($file, $folder . '/')) {
                return true;
            }
        }
        return false;
    }

    private function rescuePlan(array $job, array $backup, string $token, int $now): array
    {
        $dir = $this->backups->dir($backup['id']);
        $databases = [];
        foreach ($backup['databases'] as $database) {
            $libraryDir = $this->installation->dataDir . ($database['libraryDir'] === '' ? '' : '/' . $database['libraryDir']);
            $databases[] = [$dir . '/db/' . $database['key'] . '.sqlite', $libraryDir . '/foliore.sqlite'];
        }
        return [
            'token' => hash('sha256', $token),
            'until' => $now + 3600,
            'root' => $this->installation->root,
            'code' => $dir . '/code',
            'folders' => array_values((array) $backup['folders']),
            'files' => array_values((array) $backup['files']),
            'added' => array_values($job['added'] ?? []),
            'databases' => $databases,
            'maintenance' => Maintenance::path($this->installation->root),
            'job' => $this->jobPath(),
            'trash' => $job['staging'] . '/rescue',
            'marker' => $this->rescuedPath(),
            'from' => $job['from'],
            'to' => $job['to'],
        ];
    }

    /**
     * Loads every class of this version before its files are moved away, so
     * the rest of the request never mixes in a file of the other version.
     */
    private static function loadAllClasses(): void
    {
        $base = dirname(__DIR__);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $class = 'Foliore\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($base) + 1, -4));
                if (!class_exists($class, false) && !interface_exists($class, false) && !enum_exists($class, false)) {
                    class_exists($class);
                }
            }
        }
    }
}

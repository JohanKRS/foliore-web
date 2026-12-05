<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Paths;

/**
 * Settings › Updates › Installation: this copy of Foliore compared with the
 * release it came from, and what else is in its folders.
 *
 * - The release's files (app/release.json, with each file's SHA-256): the
 *   ones missing, the ones changed, and in app/ and assets/ what the release
 *   doesn't have (left by an older version copied over, or put there).
 * - Next to index.php: scripts, libraries, archives and other copies of
 *   Foliore that anyone could open from the web, files of the release in the
 *   wrong place, the Docker and source packages' files, and anything else.
 * - In the data folder: scripts and web server rules (nothing there should
 *   run or open it to visitors), and what Foliore doesn't keep there.
 * - Files and folders anyone on the server can change, where PHP owns them
 *   (where it doesn't, that permission may be what lets PHP write).
 *
 * Each finding says how it can be fixed: the release's files put back
 * (reinstall, or original for a file people edit), moved to the quarantine,
 * or the permission taken away. What looks like Foliore's comes ticked;
 * what may belong to someone else, not.
 */
final class Inspection
{
    public const FILE = 'inspection.json';
    /** A result older than this is checked again when the page opens. */
    public const FRESH = 86400;

    /** Scripts a web server may run. */
    private const SCRIPT = '/\.(php\d?|phtml|phar|pht|phps|inc|cgi|pl|py|rb|sh|shtml|asp|aspx|jsp)$/i';
    /** Rules a web server reads in any folder. */
    private const RULES = ['.htaccess', '.user.ini', 'web.config', 'php.ini'];
    private const LIBRARY = '/(\.sqlite\d?(-wal|-shm|-journal)?|\.db|\.epub|\.mobi|\.azw3?|\.kfx)$/i';
    private const ARCHIVE = '/\.(zip|tar|tgz|gz|bz2|xz|7z|rar|sql|bak|old|orig|save|swp)$/i';
    /** What hosts put in a web folder themselves. */
    private const HOST = ['.well-known', 'cgi-bin', '.ftpquota', '.htpasswds', '.tmb', '.DS_Store', 'Thumbs.db'];
    /** What Foliore writes next to index.php. */
    private const OWN_ROOT = ['config.php', '.install.lock', Maintenance::FILE];
    /** The repository's files that the server package leaves out. */
    private const SOURCE = ['README.md', 'CHANGELOG.md', 'Dockerfile', 'compose.yaml', '.dockerignore', 'docker', 'docs', 'tests', 'tools',
        '.github', '.gitignore', 'dist'];
    /** What Foliore keeps in its data folder. */
    private const OWN_DATA = ['foliore.sqlite', 'foliore.sqlite-wal', 'foliore.sqlite-shm', 'foliore.sqlite-journal', 'blobs', 'tmp', 'shares',
        'backups', 'users', 'updates', '.htaccess', 'index.html', 'web.config', \Foliore\Install\DataFolder::PROBE_FILE,
        \Foliore\Dictionary\Dictionaries::FOLDER, \Foliore\Background\Spawn::FAILED_FILE,
        // Kept by earlier versions.
        'books', 'originals', 'cache', 'sync'];
    /** Entries walked in the data folder and in folders that aren't Foliore's. */
    private const LIMIT = 50000;
    /** Bigger files aren't hashed to recognise a release file. */
    private const HASH_LIMIT = 4 * 1024 * 1024;
    /** Findings listed one by one; past this they are counted. */
    private const SHOWN = 300;

    /** @var list<array<string, mixed>> */
    private array $findings = [];
    /** @var array<string, string> path => SHA-256 of the release's files */
    private array $release = [];
    /** @var array<string, string> SHA-256 => a release file with it */
    private array $byHash = [];
    /** @var list<string> */
    private array $writable = [];
    private ?int $owner = null;
    private int $walked = 0;
    private bool $truncated = false;

    public function __construct(private readonly Installation $installation)
    {
    }

    /**
     * @return array{version: string, at: int, manifest: bool, files: int, mode: string, findings: list<array<string, mixed>>, hidden: int, truncated: bool}
     */
    public function run(string $version, int $now): array
    {
        $this->findings = [];
        $this->writable = [];
        $this->walked = 0;
        $this->truncated = false;
        $manifest = $this->installation->manifest();
        $this->release = is_array($manifest['files'] ?? null) ? array_filter($manifest['files'], 'is_string') : [];
        $this->byHash = [];
        foreach ($this->release as $file => $hash) {
            $this->byHash[$hash] ??= $file;
        }
        $this->owner = $this->phpOwner();
        $mode = $this->installation->mode();
        $root = $this->installation->root;

        if ($this->release !== []) {
            $this->releaseFiles();
            foreach (Installation::FOLDERS as $folder) {
                $this->releaseFolder($folder);
            }
        }
        $this->top($mode);
        $this->thirdParty();
        $this->dataFolder();
        $this->permissionsOf($root);
        if (is_file(\Foliore\Config::path($root))) {
            $this->permissionsOf(\Foliore\Config::path($root));
        }
        if ($this->writable !== []) {
            $this->add('writable', $this->writable[0], 'warning', 'permissions', true, [
                'count' => count($this->writable),
                'paths' => array_map(fn (string $path): string => $this->display($path), array_slice($this->writable, 0, 20)),
            ]);
        }

        $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($this->findings, static fn (array $a, array $b): int => $order[$a['severity']] <=> $order[$b['severity']]
            ?: strcmp((string) $a['path'], (string) $b['path']));
        $hidden = max(0, count($this->findings) - self::SHOWN);
        return [
            'version' => $version,
            'at' => $now,
            'manifest' => $this->release !== [],
            'files' => count($this->release),
            'mode' => $mode,
            'findings' => array_slice($this->findings, 0, self::SHOWN),
            'hidden' => $hidden,
            'truncated' => $this->truncated,
        ];
    }

    /** Every file and folder the last run found anyone may change (not only the ones listed). @return list<string> */
    public function writablePaths(): array
    {
        return $this->writable;
    }

    /** The last result kept, or null. @return array<string, mixed>|null */
    public function last(): ?array
    {
        $json = @file_get_contents($this->path());
        $result = $json === false ? null : json_decode($json, true);
        return is_array($result) && isset($result['version'], $result['at'], $result['findings']) ? $result : null;
    }

    /** @param array<string, mixed> $result */
    public function keep(array $result): void
    {
        $dir = $this->installation->workDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return;
        }
        try {
            Paths::writeAtomic($this->path(), json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // Only a convenience: the page checks again next time.
        }
    }

    /** True when the kept result is for another version, or old. */
    public static function stale(?array $result, string $version, int $now): bool
    {
        return $result === null || $result['version'] !== $version || (int) $result['at'] < $now - self::FRESH;
    }

    /** The finding's path, absolute, from what the page shows. */
    public function absolute(string $display): string
    {
        if (str_starts_with($display, '/') || preg_match('~^[A-Za-z]:/~', $display) === 1) {
            return rtrim($display, '/');
        }
        return rtrim($this->installation->root . '/' . $display, '/');
    }

    // --- The release's files ---------------------------------------------

    private function releaseFiles(): void
    {
        $root = $this->installation->root;
        foreach ($this->release as $file => $hash) {
            if (!ReleaseArchive::safe($file)) {
                continue;
            }
            $path = $root . '/' . $file;
            if (is_link($path) || !is_file($path)) {
                $this->add('missing', $path, 'warning', 'reinstall', true);
                continue;
            }
            if (!hash_equals($hash, (string) hash_file('sha256', $path))) {
                if (in_array($file, Installation::OWN_EDITS, true)) {
                    $this->add('edited', $path, 'info', 'original', false);
                } else {
                    $this->add('changed', $path, preg_match(self::SCRIPT, $file) === 1 ? 'danger' : 'warning', 'reinstall', true);
                }
            }
            if (!self::inFolders($file)) {
                $this->permissionsOf($path);
            }
        }
    }

    /** app/ or assets/: everything the release doesn't have. The folder is put back whole, so its extras come out with it. */
    private function releaseFolder(string $folder): void
    {
        $base = $this->installation->root . '/' . $folder;
        if (!is_dir($base)) {
            return;
        }
        $this->permissionsOf($base);
        $prefixes = [];
        foreach (array_keys($this->release) as $file) {
            $parts = explode('/', $file);
            for ($i = 1; $i < count($parts); $i++) {
                $prefixes[implode('/', array_slice($parts, 0, $i))] = true;
            }
        }
        $walk = function (string $relative) use (&$walk, $prefixes): void {
            foreach (Tree::entries($this->installation->root . '/' . $relative) as $entry) {
                $path = $relative . '/' . $entry;
                $absolute = $this->installation->root . '/' . $path;
                if (is_link($absolute)) {
                    $this->add('extra', $absolute, 'warning', 'reinstall', true, ['link' => true]);
                } elseif (is_dir($absolute)) {
                    if (isset($prefixes[$path])) {
                        $this->permissionsOf($absolute);
                        $walk($path);
                    } else {
                        $scan = $this->scan($absolute, 2000);
                        $this->add('extra', $absolute, $scan['scripts'] > 0 ? 'danger' : 'warning', 'reinstall', true, ['folder' => true]);
                    }
                } elseif (!isset($this->release[$path]) && $path !== Installation::MANIFEST) {
                    $danger = preg_match(self::SCRIPT, $entry) === 1 || in_array($entry, self::RULES, true);
                    $this->add('extra', $absolute, $danger ? 'danger' : 'warning', 'reinstall', true);
                } else {
                    $this->permissionsOf($absolute);
                }
            }
        };
        $walk($folder);
    }

    // --- Next to index.php -------------------------------------------------

    private function top(string $mode): void
    {
        $root = $this->installation->root;
        $data = Paths::normalize($this->installation->dataDir);
        $releaseTop = [];
        foreach ([...array_keys($this->release), ...Installation::FILES] as $file) {
            $releaseTop[explode('/', $file)[0]] = true;
        }
        foreach (Tree::entries($root) as $entry) {
            $path = $root . '/' . $entry;
            if (in_array($entry, Installation::FOLDERS, true) || $entry === 'third-party' || in_array($entry, self::OWN_ROOT, true)
                || in_array($entry, self::HOST, true) || Paths::normalize($path) === $data) {
                continue;
            }
            if (isset($releaseTop[$entry]) && is_file($path) && !is_link($path)) {
                continue;
            }
            if ($entry === 'data' && is_dir($path) && !is_link($path)) {
                // The data folder is elsewhere: this one should hold only its protection files.
                $this->oldData($path);
                continue;
            }
            if (preg_match('/^(\.foliore-update-[a-f0-9]{32}|foliore-rescue-[a-f0-9]{32}\.php)$/', $entry) === 1) {
                // The updater's own work while an update runs; when none does, it removes them.
                continue;
            }
            if ($mode === 'git' && ($entry === '.git' || in_array($entry, self::SOURCE, true))) {
                continue;
            }
            if ($entry === '.git') {
                $this->add('foreign', $path, 'warning', 'quarantine', false, ['git' => true]);
                continue;
            }
            $this->entry($path, $entry);
        }
    }

    /** Something next to index.php that the release doesn't put there. */
    private function entry(string $path, string $name): void
    {
        if (is_link($path)) {
            $this->add('symlink', $path, 'warning', 'quarantine', false);
            return;
        }
        if (in_array($name, self::SOURCE, true)) {
            $this->add('unused', $path, 'info', 'quarantine', true, ['folder' => is_dir($path)]);
            return;
        }
        if (is_file($path)) {
            $match = $this->releaseCopy($path);
            if ($match !== null) {
                $this->add('misplaced', $path, 'warning', 'quarantine', true, ['of' => $match]);
            } elseif (preg_match(self::SCRIPT, $name) === 1) {
                $this->add('script', $path, 'danger', 'quarantine', false);
            } elseif (preg_match(self::LIBRARY, $name) === 1) {
                $this->add('library', $path, 'danger', 'quarantine', true);
            } elseif (preg_match(self::ARCHIVE, $name) === 1) {
                $this->add('archive', $path, 'warning', 'quarantine', true, ['size' => (int) @filesize($path)]);
            } elseif (in_array($name, self::RULES, true)) {
                $this->add('foreign', $path, 'warning', 'quarantine', false);
            } else {
                $this->add('foreign', $path, 'info', 'quarantine', false);
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $copy = $this->foliore($path);
        if ($copy !== null) {
            $scan = $this->scan($path, 5000);
            if ($copy['installed']) {
                $this->add('site', $path, 'info', 'quarantine', false, ['version' => $copy['version'], 'folder' => true]);
            } else {
                $this->add('copy', $path, $scan['ourLibrary'] ? 'danger' : 'warning', 'quarantine', true,
                    ['version' => $copy['version'], 'library' => $scan['ourLibrary'], 'folder' => true]);
            }
            return;
        }
        $scan = $this->scan($path, 5000);
        if ($scan['hashed'] > 0 && $scan['matches'] >= 3 && $scan['matches'] * 2 >= $scan['hashed']) {
            $this->add('misplaced', $path, 'warning', 'quarantine', true, ['folder' => true]);
        } elseif ($scan['ourLibrary']) {
            $this->add('library', $path, 'danger', 'quarantine', true, ['folder' => true]);
        } else {
            $this->add('foreign', $path, 'info', 'quarantine', false, ['folder' => true]);
        }
    }

    /** A data/ next to index.php while the data folder is elsewhere: anything but its protection files is left over. */
    private function oldData(string $path): void
    {
        foreach (Tree::entries($path) as $entry) {
            if (isset($this->release['data/' . $entry]) || in_array('data/' . $entry, Installation::FILES, true) || in_array($entry, self::HOST, true)) {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_link($child)) {
                $this->add('symlink', $child, 'warning', 'quarantine', false);
            } elseif (preg_match(self::SCRIPT, $entry) === 1) {
                $this->add('script', $child, 'danger', 'quarantine', true);
            } elseif (in_array($entry, self::OWN_DATA, true) || preg_match(self::LIBRARY, $entry) === 1) {
                $this->add('library', $child, 'danger', 'quarantine', true, ['folder' => is_dir($child), 'oldData' => true]);
            } else {
                $this->add('foreign', $child, 'info', 'quarantine', false, ['folder' => is_dir($child)]);
            }
        }
    }

    /** third-party/: the server package has only libmobi's notice; the rest is from the Docker or source package. */
    private function thirdParty(): void
    {
        $base = $this->installation->root . '/third-party';
        if (!is_dir($base) || is_link($base)) {
            return;
        }
        $walk = function (string $dir, string $relative) use (&$walk): void {
            foreach (Tree::entries($dir) as $entry) {
                $path = $dir . '/' . $entry;
                $file = $relative . '/' . $entry;
                if (isset($this->release[$file])) {
                    continue;
                }
                $isPrefix = false;
                foreach (array_keys($this->release) as $known) {
                    if (str_starts_with($known, $file . '/')) {
                        $isPrefix = true;
                        break;
                    }
                }
                if ($isPrefix && is_dir($path) && !is_link($path)) {
                    $walk($path, $file);
                    continue;
                }
                $scan = is_dir($path) && !is_link($path) ? $this->scan($path, 5000) : ['scripts' => preg_match(self::SCRIPT, $entry) === 1 ? 1 : 0];
                if ($scan['scripts'] > 0) {
                    $this->add('script', $path, 'danger', 'quarantine', true, ['folder' => is_dir($path)]);
                } else {
                    $this->add('unused', $path, 'info', 'quarantine', true, ['folder' => is_dir($path)]);
                }
            }
        };
        $walk($base, 'third-party');
    }

    // --- The data folder ---------------------------------------------------

    private function dataFolder(): void
    {
        $data = $this->installation->dataDir;
        if (!is_dir($data)) {
            return;
        }
        $this->permissionsOf($data);
        foreach (Tree::entries($data) as $entry) {
            $path = $data . '/' . $entry;
            if (is_link($path)) {
                $this->add('symlink', $path, 'warning', 'quarantine', false);
                continue;
            }
            if (!in_array($entry, self::OWN_DATA, true)) {
                if (preg_match(self::SCRIPT, $entry) === 1) {
                    $this->add('script', $path, 'danger', 'quarantine', true, ['data' => true]);
                } elseif (in_array($entry, self::RULES, true)) {
                    $this->add('rules', $path, 'danger', 'quarantine', true);
                } else {
                    $scan = is_dir($path) ? $this->scan($path, 5000) : ['scripts' => 0];
                    $this->add($scan['scripts'] > 0 ? 'script' : 'foreign', $path, $scan['scripts'] > 0 ? 'danger' : 'info', 'quarantine',
                        $scan['scripts'] > 0, ['folder' => is_dir($path), 'data' => true]);
                }
                continue;
            }
            if ($entry === 'updates' || !is_dir($path)) {
                // The updater's folder holds copies of the code, and the quarantine: they are meant to be there.
                $this->permissionsOf($path);
                continue;
            }
            $this->dataTree($path);
        }
    }

    /** Inside Foliore's own data folders: nothing runs and no rules file opens them. */
    private function dataTree(string $dir): void
    {
        $this->permissionsOf($dir);
        foreach (Tree::entries($dir) as $entry) {
            if (++$this->walked > self::LIMIT) {
                $this->truncated = true;
                return;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                $this->add('symlink', $path, 'warning', 'quarantine', false);
            } elseif (is_dir($path)) {
                $this->dataTree($path);
            } elseif (preg_match(self::SCRIPT, $entry) === 1) {
                $this->add('script', $path, 'danger', 'quarantine', true, ['data' => true]);
            } elseif (in_array($entry, self::RULES, true)) {
                $this->add('rules', $path, 'danger', 'quarantine', true);
            } else {
                $this->permissionsOf($path);
            }
        }
    }

    // --- Helpers -----------------------------------------------------------

    /** A file with the SHA-256 of one of the release's: which. */
    private function releaseCopy(string $path): ?string
    {
        $size = @filesize($path);
        if ($this->byHash === [] || $size === false || $size === 0 || $size > self::HASH_LIMIT) {
            return null;
        }
        return $this->byHash[(string) hash_file('sha256', $path)] ?? null;
    }

    /** Another copy of Foliore in this folder (or one level down, as its ZIP unpacks): its version and whether it was installed. */
    private function foliore(string $dir): ?array
    {
        foreach ([$dir, ...array_map(static fn (string $entry): string => $dir . '/' . $entry, array_slice(Tree::entries($dir), 0, 20))] as $candidate) {
            $version = $candidate . '/app/src/Version.php';
            if (is_file($candidate . '/index.php') && is_file($version)) {
                return [
                    'version' => ReleaseArchive::versionOf((string) @file_get_contents($version)) ?? '?',
                    'installed' => is_file($candidate . '/config.php'),
                ];
            }
        }
        return null;
    }

    /**
     * What a folder holds, up to $limit entries: scripts, Foliore's library,
     * and how many of its files are the release's.
     *
     * @return array{scripts: int, ourLibrary: bool, hashed: int, matches: int}
     */
    private function scan(string $dir, int $limit): array
    {
        $result = ['scripts' => 0, 'ourLibrary' => false, 'hashed' => 0, 'matches' => 0];
        $seen = 0;
        $walk = function (string $path) use (&$walk, &$result, &$seen, $limit): void {
            foreach (Tree::entries($path) as $entry) {
                if (++$seen > $limit) {
                    $this->truncated = true;
                    return;
                }
                $child = $path . '/' . $entry;
                if (is_link($child)) {
                    continue;
                }
                if (is_dir($child)) {
                    $walk($child);
                    continue;
                }
                if (preg_match(self::SCRIPT, $entry) === 1) {
                    $result['scripts']++;
                }
                if (str_starts_with($entry, 'foliore.sqlite')) {
                    $result['ourLibrary'] = true;
                }
                if ($result['hashed'] < 200 && $this->byHash !== []) {
                    $size = @filesize($child);
                    if ($size !== false && $size > 0 && $size <= self::HASH_LIMIT) {
                        $result['hashed']++;
                        if (isset($this->byHash[(string) hash_file('sha256', $child)])) {
                            $result['matches']++;
                        }
                    }
                }
            }
        };
        $walk($dir);
        return $result;
    }

    /** Notes a file or folder anyone on the server may change, when PHP owns it (so it doesn't need that). */
    private function permissionsOf(string $path): void
    {
        if ($this->owner === null || is_link($path)) {
            return;
        }
        $mode = @fileperms($path);
        if ($mode !== false && ($mode & 0002) !== 0 && @fileowner($path) === $this->owner) {
            $this->writable[] = $path;
        }
    }

    /** The user PHP runs as, from a file it creates (posix may be missing). */
    private function phpOwner(): ?int
    {
        $dir = $this->installation->workDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $probe = $dir . '/.owner-' . bin2hex(random_bytes(6));
        if (@file_put_contents($probe, '') === false) {
            return function_exists('posix_geteuid') ? posix_geteuid() : null;
        }
        $owner = @fileowner($probe);
        @unlink($probe);
        return $owner === false ? null : $owner;
    }

    /** @param array<string, mixed> $detail */
    private function add(string $kind, string $path, string $severity, ?string $fix, bool $selected, array $detail = []): void
    {
        $display = $this->display($path) . (($detail['folder'] ?? false) ? '/' : '');
        $this->findings[] = [
            'id' => substr(hash('sha256', $kind . "\0" . $display), 0, 16),
            'kind' => $kind,
            'path' => $display,
            'severity' => $severity,
            'fix' => $fix,
            'selected' => $selected,
        ] + ($detail === [] ? [] : ['detail' => $detail]);
    }

    /** Relative to the folder of index.php when inside it, else the whole path. */
    private function display(string $path): string
    {
        return $this->installation->relative($path);
    }

    private static function inFolders(string $file): bool
    {
        foreach (Installation::FOLDERS as $folder) {
            if (str_starts_with($file, $folder . '/')) {
                return true;
            }
        }
        return false;
    }

    private function path(): string
    {
        return $this->installation->workDir() . '/' . self::FILE;
    }
}

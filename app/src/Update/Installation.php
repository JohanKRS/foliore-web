<?php

declare(strict_types=1);

namespace Foliore\Update;

use Foliore\Config;
use Foliore\Paths;

/**
 * This server's copy of Foliore Web as the updater sees it: which files a
 * release owns, whether PHP may replace them, and where the updater keeps its
 * work (data/updates).
 *
 * A release owns app/ and assets/, which are replaced whole, and the files at
 * the top of its ZIP and in data/ and third-party/, which are replaced one by
 * one. Nothing else in the folder is touched: config.php, the data folder's
 * library, and anything a person put next to Foliore.
 *
 * Modes: files (updates in place), readonly (PHP may not write the files),
 * docker (the code is in the image), git (a clone, updated with git) and
 * disabled (config.php says 'updates' => false).
 */
final class Installation
{
    /** Folders a release replaces whole. */
    public const FOLDERS = ['app', 'assets'];
    /** What a release has had outside those folders. A newer release may add files, never folders. */
    public const FILES = [
        'index.php', '.htaccess', '.user.ini', 'LICENSE', 'favicon.ico',
        'data/.htaccess', 'data/index.html', 'data/web.config', 'third-party/libmobi/INTEGRATION.txt',
    ];
    /** Files people edit for their server: an edited one is kept as it is, and the page says so. */
    public const OWN_EDITS = ['.htaccess', '.user.ini'];
    /** The list of a release's files and their SHA-256 (tools/build-release.sh). */
    public const MANIFEST = 'app/release.json';

    public function __construct(
        public readonly string $root,
        public readonly string $dataDir,
        private readonly Config $config,
    ) {
    }

    public function mode(): string
    {
        if ($this->disabled()) {
            return 'disabled';
        }
        if (getenv('FOLIORE_DOCKER') === '1') {
            return 'docker';
        }
        if (file_exists($this->root . '/.git')) {
            return 'git';
        }
        return $this->notWritable() === [] ? 'files' : 'readonly';
    }

    /** config.php turns the updater off ('updates' => false): no checks with GitHub, no updates. */
    public function disabled(): bool
    {
        return $this->config->get('updates', true) === false;
    }

    /** PHP extensions an update needs that this server lacks. @return list<string> */
    public static function missingExtensions(): array
    {
        return array_values(array_filter(['curl', 'zip'], static fn (string $extension): bool => !extension_loaded($extension)));
    }

    /**
     * What PHP would have to change and may not: the folder itself (to put new
     * files in), app/ and assets/ (moved aside whole), data/ and
     * third-party/libmobi/ (their files replaced), and the updater's folder.
     *
     * @return list<string> paths relative to the folder, folders ending in /
     */
    public function notWritable(): array
    {
        $paths = ['' => $this->root];
        foreach ([...self::FOLDERS, 'data', 'third-party/libmobi'] as $folder) {
            if (is_dir($this->root . '/' . $folder)) {
                $paths[$folder . '/'] = $this->root . '/' . $folder;
            }
        }
        $missing = [];
        foreach ($paths as $name => $path) {
            if (!is_writable($path)) {
                $missing[] = $name === '' ? './' : $name;
            }
        }
        $work = $this->workDir();
        if (!is_dir($work) && !@mkdir($work, 0750, true) && !is_dir($work)) {
            $missing[] = $this->relative($this->dataDir) . '/';
        } elseif (!is_writable($work)) {
            $missing[] = $this->relative($work) . '/';
        }
        return $missing;
    }

    /** The updater's own folder in the data folder: the job, the downloads and the backups. */
    public function workDir(): string
    {
        return $this->dataDir . '/updates';
    }

    public function backupsDir(): string
    {
        return $this->workDir() . '/backups';
    }

    /**
     * A new, empty folder on the same disk as the code, so that moving app/
     * and assets/ in and out is a rename. In the data folder when it is on
     * that disk (it is hidden from visitors); otherwise next to index.php,
     * under a name nobody can guess, with its own .htaccess.
     */
    public function newStaging(string $id): string
    {
        $inData = $this->sameDisk($this->root, $this->workDir());
        $dir = $inData
            ? $this->workDir() . '/work-' . $id
            : $this->root . '/.foliore-update-' . bin2hex(random_bytes(16));
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            throw new UpdateError('update_cannot_write', 'Cannot create ' . $dir);
        }
        if (!$inData) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
            @file_put_contents($dir . '/index.html', '');
        }
        return $dir;
    }

    /** A path inside the folder or the updater's work, never anything else: what may be deleted. */
    public function isOwnWork(string $path): bool
    {
        $path = Paths::normalize($path);
        return Paths::isInside($path, $this->workDir())
            || (Paths::isInside($path, $this->root) && preg_match('~/\.foliore-update-[a-f0-9]{32}(/|$)~', $path) === 1);
    }

    /** The release's manifest of this copy: version and each file's SHA-256, when it came from a release. */
    public function manifest(): ?array
    {
        $json = @file_get_contents($this->root . '/' . self::MANIFEST);
        $manifest = $json === false ? null : json_decode($json, true);
        return is_array($manifest) && is_array($manifest['files'] ?? null) ? $manifest : null;
    }

    /** True when a file a person may edit differs from the one this copy's release shipped. */
    public function edited(string $file): bool
    {
        $expected = $this->manifest()['files'][$file] ?? null;
        $path = $this->root . '/' . $file;
        return is_string($expected) && is_file($path) && !hash_equals($expected, (string) hash_file('sha256', $path));
    }

    /** Free space where the backups go, in bytes, or null when the host does not say. */
    public function freeSpace(): ?int
    {
        if (!function_exists('disk_free_space')) {
            return null;
        }
        $free = @disk_free_space(is_dir($this->workDir()) ? $this->workDir() : $this->dataDir);
        return $free === false ? null : (int) $free;
    }

    /** Bytes of app/, assets/ and the files a backup copies. */
    public function codeSize(): int
    {
        $total = 0;
        foreach (self::FOLDERS as $folder) {
            $total += Tree::size($this->root . '/' . $folder);
        }
        foreach (self::FILES as $file) {
            $total += is_file($this->root . '/' . $file) ? (int) filesize($this->root . '/' . $file) : 0;
        }
        return $total;
    }

    /** The permissions to give new files and folders: the ones index.php and app/ have now. */
    public function filePermissions(): int
    {
        $mode = @fileperms($this->root . '/index.php');
        return $mode === false ? 0644 : $mode & 0777;
    }

    public function folderPermissions(): int
    {
        $mode = @fileperms($this->root . '/app');
        return $mode === false ? 0755 : $mode & 0777;
    }

    public function relative(string $path): string
    {
        $path = Paths::normalize($path);
        $root = rtrim(Paths::normalize($this->root), '/');
        return Paths::isInside($path, $root) ? ltrim(substr($path, strlen($root)), '/') : $path;
    }

    private function sameDisk(string $a, string $b): bool
    {
        if (!is_dir($b) && !@mkdir($b, 0750, true)) {
            return false;
        }
        $first = @stat($a);
        $second = @stat($b);
        return $first !== false && $second !== false && $first['dev'] === $second['dev'];
    }
}

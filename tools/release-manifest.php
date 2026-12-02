<?php

/*
 * Writes app/release.json into a release folder: its version, the oldest PHP
 * it runs on, and the SHA-256 of each of its files. The updater uses it to
 * tell a .htaccess someone edited from the one a release shipped, and to take
 * out the files a newer release no longer has.
 *
 *   php tools/release-manifest.php dist/server/foliore-web 0.12.0 8.1
 */

declare(strict_types=1);

[, $dir, $version, $php] = $argv + [null, null, null, null];
if (!is_string($dir) || !is_dir($dir) || !is_string($version) || !is_string($php)) {
    fwrite(STDERR, "Usage: php tools/release-manifest.php <folder> <version> <php>\n");
    exit(1);
}
$dir = rtrim($dir, '/');
$files = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if ($file->isFile()) {
        $files[substr($file->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $file->getPathname());
    }
}
ksort($files, SORT_STRING);
$manifest = ['version' => $version, 'php' => $php, 'files' => $files];
file_put_contents($dir . '/app/release.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");

<?php

declare(strict_types=1);

namespace Foliore\Update;

/**
 * The way back when a new version does not even start. Before the files are
 * replaced, the version being replaced writes a small script next to
 * index.php that needs nothing else: given the update's token in a POST, it
 * puts the backup's code and databases back, ends the "Updating" page and
 * deletes itself. Its name is random, it answers nothing else, and it stops
 * working after an hour. The administrator's page calls it only when the new
 * version fails to answer; the updater deletes it when the update ends.
 */
final class Rescue
{
    private const PATTERN = '/^foliore-rescue-[a-f0-9]{32}\.php$/';

    /**
     * @param array{token: string, until: int, root: string, code: string, folders: list<string>, files: list<string>,
     *   added: list<string>, databases: list<array{0: string, 1: string}>, maintenance: string, job: string, trash: string,
     *   from: string, to: string, marker: string} $plan
     * @return string the script's file name, next to index.php
     */
    public static function write(string $root, array $plan): string
    {
        $name = 'foliore-rescue-' . bin2hex(random_bytes(16)) . '.php';
        $script = "<?php\n\n// Foliore Web: puts version " . $plan['from'] . ' back if version ' . $plan['to'] . " does not start.\n"
            . "// Written by the updater and deleted when the update ends; it works only with the update's token, for an hour.\n\n"
            . 'const PLAN = ' . var_export($plan, true) . ";\n" . self::BODY;
        try {
            \Foliore\Paths::writeAtomic($root . '/' . $name, $script, 0644);
        } catch (\RuntimeException) {
            throw new UpdateError('update_cannot_write', 'Cannot write ' . $root . '/' . $name);
        }
        return $name;
    }

    public static function remove(string $root, ?string $name): void
    {
        if ($name !== null && preg_match(self::PATTERN, $name) === 1) {
            @unlink($root . '/' . $name);
        }
    }

    /** Scripts left by an update that ended some other way. */
    public static function removeAll(string $root): void
    {
        foreach (Tree::entries($root) as $entry) {
            self::remove($root, $entry);
        }
    }

    private const BODY = <<<'PHP'

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$token = (string) ($_SERVER['HTTP_X_FOLIORE_UPDATE'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || time() > PLAN['until'] || !hash_equals(PLAN['token'], hash('sha256', $token))) {
    http_response_code(404);
    echo '{"error":{"code":"not_found"}}';
    exit;
}
if (function_exists('ignore_user_abort')) {
    ignore_user_abort(true);
}
if (function_exists('set_time_limit')) {
    @set_time_limit(300);
}

function foliore_copy(string $from, string $to): bool
{
    if (is_link($from)) {
        return true;
    }
    if (is_dir($from)) {
        if (!is_dir($to) && !@mkdir($to, 0755, true)) {
            return false;
        }
        $ok = true;
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $entry) {
            $ok = foliore_copy($from . '/' . $entry, $to . '/' . $entry) && $ok;
        }
        return $ok;
    }
    $temporary = $to . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (!@copy($from, $temporary) || !@rename($temporary, $to)) {
        @unlink($temporary);
        return false;
    }
    @chmod($to, fileperms($from) & 0777);
    return true;
}

$plan = PLAN;
$ok = true;
@mkdir($plan['trash'], 0750, true);
foreach ($plan['folders'] as $folder) {
    $live = $plan['root'] . '/' . $folder;
    if (file_exists($live) && !@rename($live, $plan['trash'] . '/' . $folder . '-' . bin2hex(random_bytes(4)))) {
        $ok = false;
        continue;
    }
    $ok = foliore_copy($plan['code'] . '/' . $folder, $live) && $ok;
}
foreach ($plan['files'] as $file) {
    $ok = foliore_copy($plan['code'] . '/' . $file, $plan['root'] . '/' . $file) && $ok;
}
foreach ($plan['added'] as $file) {
    if (is_file($plan['root'] . '/' . $file)) {
        @rename($plan['root'] . '/' . $file, $plan['trash'] . '/' . str_replace('/', '__', $file) . '-' . bin2hex(random_bytes(4)));
    }
}
foreach ($plan['databases'] as [$copy, $live]) {
    $incoming = $live . '.' . bin2hex(random_bytes(4)) . '.restore';
    if (!@copy($copy, $incoming)) {
        $ok = false;
        continue;
    }
    foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
        if (file_exists($live . $suffix)) {
            @rename($live . $suffix, $plan['trash'] . '/' . basename(dirname($live)) . '-' . basename($live) . $suffix . '-' . bin2hex(random_bytes(4)));
        }
    }
    $ok = @rename($incoming, $live) && $ok;
}
@file_put_contents($plan['marker'], json_encode(['from' => $plan['from'], 'to' => $plan['to'], 'at' => time(), 'complete' => $ok]));
@unlink($plan['job']);
@unlink($plan['maintenance']);
clearstatcache(true);
if (function_exists('opcache_reset')) {
    @opcache_reset();
}
@unlink(__FILE__);
echo json_encode(['ok' => $ok, 'version' => $plan['from']]);

PHP;
}

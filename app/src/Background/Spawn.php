<?php

declare(strict_types=1);

namespace Foliore\Background;

/**
 * Starts the command line PHP process of a background job (app/job.php),
 * which outlives the web request that started it. The web server may stop
 * its own PHP processes after a while, whatever max_execution_time says (on
 * Hostinger's LiteSpeed, at 120 seconds: LSAPI_MAX_PROCESS_TIME). A process
 * started here is in a session of its own and is not the web server's, so it
 * goes on for as long as the work takes. The same approach as Atelier's.
 */
final class Spawn
{
    /** The PHP extensions the separate process needs: without them the work stays in the web request. */
    public const EXTENSIONS = ['pdo_sqlite', 'sodium', 'curl', 'mbstring', 'zip', 'dom', 'json'];
    /** The file that says why the last separate process failed; for an hour after, jobs stay in the web request. */
    public const FAILED_FILE = 'background-failed.txt';
    private const PAUSE = 3600;

    /**
     * How long the web server lets one of its PHP processes run, in seconds,
     * where it says so (LiteSpeed's LSAPI_MAX_PROCESS_TIME), or null. A
     * request that waits for a separate process answers before then.
     */
    public static function webLimit(): ?int
    {
        if (PHP_SAPI !== 'litespeed') {
            return null;
        }
        $value = getenv('LSAPI_MAX_PROCESS_TIME');
        if ($value === false) {
            $environment = @file_get_contents('/proc/self/environ');
            $value = is_string($environment) && preg_match('/(?:\A|\0)LSAPI_MAX_PROCESS_TIME=(\d{1,6})(?:\0|\z)/', $environment, $match) === 1 ? $match[1] : false;
        }
        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Why a separate process can't be started on this server, or null when it can. */
    public static function unavailable(): ?string
    {
        if (!function_exists('proc_open')) {
            return 'proc_open is turned off in this PHP';
        }
        if (!@is_file('/bin/sh')) {
            return 'the server has no /bin/sh';
        }
        if (self::php() === null) {
            return 'the command line PHP was not found';
        }
        return null;
    }

    /**
     * The command line PHP of the same version as the one serving the page, or
     * another one when there is none. On CloudLinux (Hostinger) the page's
     * PHP_BINARY may be lsphp, and the php next to it the account's default
     * command line PHP, which can be another version than the site's: versions
     * are checked, not assumed.
     */
    public static function php(): ?string
    {
        static $found = false;
        if ($found !== false) {
            return $found;
        }
        $candidates = [];
        if (in_array(PHP_SAPI, ['cli', 'cli-server'], true) && PHP_BINARY !== '') {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = '/opt/alt/php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/usr/bin/php';
        foreach ([PHP_BINARY !== '' ? dirname(PHP_BINARY) : '', PHP_BINDIR] as $dir) {
            if ($dir !== '' && $dir !== '.') {
                $candidates[] = $dir . '/php';
            }
        }
        array_push($candidates, '/usr/local/bin/php', '/usr/bin/php');
        $usable = array_values(array_filter(array_unique($candidates), static fn (string $path): bool => @is_file($path) && @is_executable($path)));
        foreach ($usable as $path) {
            if (self::version($path) === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) {
                return $found = $path;
            }
        }
        return $found = $usable[0] ?? null;
    }

    /** The major.minor version of a command line PHP, from its path where it says it, otherwise asked. */
    private static function version(string $path): ?string
    {
        if (in_array(PHP_SAPI, ['cli', 'cli-server'], true) && $path === PHP_BINARY) {
            return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        }
        if (preg_match('#\A/opt/alt/php(\d)(\d+)/#', $path, $match) === 1) {
            return $match[1] . '.' . $match[2];
        }
        try {
            $process = @proc_open([$path, '-n', '-r', 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        } catch (\Throwable) {
            return null;
        }
        if (!is_resource($process)) {
            return null;
        }
        $out = trim((string) stream_get_contents($pipes[1], 16));
        fclose($pipes[1]);
        proc_close($process);
        return preg_match('/\A\d+\.\d+\z/D', $out) === 1 ? $out : null;
    }

    /** setsid puts the process in a session of its own: then nothing sent to the web server's group reaches it. */
    private static function setsid(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $path) {
            if (@is_file($path) && @is_executable($path)) {
                return $path;
            }
        }
        return null;
    }

    /** The extensions this PHP lacks, of those the separate process needs. */
    public static function missing(): array
    {
        return array_values(array_filter(self::EXTENSIONS, static fn (string $name): bool => !extension_loaded($name)));
    }

    /** Whether a separate process failed here in the last hour: until then jobs stay in the web request. */
    public static function failedRecently(string $dataDir): bool
    {
        $time = @filemtime($dataDir . '/' . self::FAILED_FILE);
        return $time !== false && $time > time() - self::PAUSE;
    }

    /** Why the last separate process failed here, or null. */
    public static function lastFailure(string $dataDir): ?string
    {
        if (!self::failedRecently($dataDir)) {
            return null;
        }
        $why = @file_get_contents($dataDir . '/' . self::FAILED_FILE);
        return is_string($why) && trim($why) !== '' ? mb_substr(trim($why), 0, 300) : 'it did not answer in time';
    }

    /** Notes how a separate process went: null when it worked, otherwise why not. */
    public static function outcome(string $dataDir, ?string $failure): void
    {
        $file = $dataDir . '/' . self::FAILED_FILE;
        if ($failure === null) {
            if (is_file($file)) {
                @unlink($file);
            }
            return;
        }
        error_log('[Foliore] The separate process for background requests failed (' . $failure . '); they run in the web server for an hour.');
        @file_put_contents($file, $failure);
    }

    /**
     * Starts app/job.php for the job in the background and returns at once.
     * The session token reaches the process through a pipe it reads first,
     * never through the command line or the environment, which other
     * processes could read. False when nothing could be started.
     */
    public static function start(string $root, string $jobId, string $token): bool
    {
        if (self::unavailable() !== null) {
            return false;
        }
        $command = [self::php(), '-d', 'max_execution_time=0', '-d', 'display_errors=0', '-d', 'log_errors=1'];
        $memory = (string) ini_get('memory_limit');
        if ($memory !== '') {
            array_push($command, '-d', 'memory_limit=' . $memory);
        }
        // Its errors go to the same log as the web's.
        $log = (string) ini_get('error_log');
        if ($log !== '') {
            array_push($command, '-d', 'error_log=' . $log);
        }
        array_push($command, $root . '/app/job.php', $root, $jobId);
        $setsid = self::setsid();
        if ($setsid !== null) {
            array_unshift($command, $setsid);
        }
        // The folder of config.php, when the web server was told another one (the Docker image).
        $environment = '';
        $configDir = getenv(\Foliore\Config::DIRECTORY_VARIABLE);
        if (is_string($configDir) && trim($configDir) !== '') {
            $environment = \Foliore\Config::DIRECTORY_VARIABLE . '=' . escapeshellarg(trim($configDir)) . ' ';
        }
        // The shell starts it in the background and ends: the process is nobody's child here, so this one, when the
        // web server stops it, takes nothing along. Its input is the pipe on descriptor 3 (a background command's own
        // input would be /dev/null).
        $line = $environment . implode(' ', array_map('escapeshellarg', $command)) . ' <&3 3<&- >/dev/null 2>&1 &';
        try {
            $process = @proc_open(['/bin/sh', '-c', $line],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'r']],
                $pipes, $root);
        } catch (\Throwable) {
            return false;
        }
        if (!is_resource($process)) {
            return false;
        }
        @fwrite($pipes[3], $token . "\n");
        fclose($pipes[3]);
        return @proc_close($process) === 0;
    }
}

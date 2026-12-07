<?php

declare(strict_types=1);

namespace Foliore\Background;

/**
 * How a background job shows it is still alive while it waits for OpenAI:
 * the requests call tick() as they go (curl calls it about once a second),
 * and every few seconds the job notes the time, and may send a byte to keep
 * a waiting connection open. A job the page stopped (jobs/cancel) learns it
 * as it beats: it calls stop(), and the requests to the AI end there.
 */
final class Heartbeat
{
    /** Seconds between two beats; tests make it 0. */
    public static float $interval = 10.0;
    private static ?\Closure $beat = null;
    private static float $last = 0.0;
    private static bool $stopped = false;

    /** Ending the beat (null) also forgets a stop: it was the job's, which ends with it. */
    public static function set(?\Closure $beat): void
    {
        self::$beat = $beat;
        self::$last = microtime(true);
        if ($beat === null) {
            self::$stopped = false;
        }
    }

    /** What beats now, to beat as well when work inside the job beats on its own. */
    public static function current(): ?\Closure
    {
        return self::$beat;
    }

    /** Whether a background job is running in this process. */
    public static function active(): bool
    {
        return self::$beat !== null;
    }

    /** The job running here was stopped: what it asks the AI ends, and no new request starts. */
    public static function stop(): void
    {
        self::$stopped = true;
    }

    public static function stopped(): bool
    {
        return self::$stopped;
    }

    /** Beats when it is time to; false once the job was stopped. */
    public static function tick(): bool
    {
        if (self::$stopped) {
            return false;
        }
        if (self::$beat === null || microtime(true) - self::$last < self::$interval) {
            return true;
        }
        self::$last = microtime(true);
        try {
            (self::$beat)();
        } catch (\Throwable $error) {
            // A busy database must not stop the work it is about.
            error_log('[Foliore] Background heartbeat: ' . $error->getMessage());
        }
        return !self::$stopped;
    }
}

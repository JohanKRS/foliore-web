<?php

declare(strict_types=1);

namespace Foliore\Background;

/**
 * How a background job shows it is still alive while it waits for OpenAI:
 * the requests call tick() as they go (curl calls it about once a second),
 * and every few seconds the job notes the time, and may send a byte to keep
 * a waiting connection open.
 */
final class Heartbeat
{
    private const INTERVAL = 10.0;
    private static ?\Closure $beat = null;
    private static float $last = 0.0;

    public static function set(?\Closure $beat): void
    {
        self::$beat = $beat;
        self::$last = microtime(true);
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

    public static function tick(): void
    {
        if (self::$beat === null || microtime(true) - self::$last < self::INTERVAL) {
            return;
        }
        self::$last = microtime(true);
        try {
            (self::$beat)();
        } catch (\Throwable $error) {
            // A busy database must not stop the work it is about.
            error_log('[Foliore] Background heartbeat: ' . $error->getMessage());
        }
    }
}

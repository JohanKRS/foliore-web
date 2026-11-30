<?php

declare(strict_types=1);

namespace Foliore\Sync;

/**
 * A sync that has to stop. $reason is one of: unavailable (network or Google
 * busy, try later), authorization (sign in to Google again), quota (Drive is
 * full), unsupported (a newer app wrote this library), remote_removed (the
 * Drive library was deleted; recreating it needs the person's OK), changed
 * (something changed during the sync; run it again), failed.
 */
final class SyncError extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Sync;

/** A failed Drive request: GoogleDriveHttpException. Status 0 means the network failed. */
final class DriveError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $body)
    {
        parent::__construct($status === 0 ? $body : "Google Drive request failed: HTTP $status " . $body);
    }

    public function isAuthorization(): bool
    {
        return $this->status === 401 || ($this->status === 403 && stripos($this->getMessage(), 'insufficient') !== false);
    }

    public function isQuota(): bool
    {
        return $this->status === 403 && stripos($this->getMessage(), 'storageQuotaExceeded') !== false;
    }

    public function isRetryable(): bool
    {
        if ($this->status === 0 || $this->status === 429 || ($this->status >= 500 && $this->status <= 599)) {
            return true;
        }
        if ($this->status === 403) {
            foreach (['rateLimitExceeded', 'userRateLimitExceeded', 'backendError'] as $reason) {
                if (stripos($this->getMessage(), $reason) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    public function toSyncError(): SyncError
    {
        return match (true) {
            $this->isAuthorization() => new SyncError('authorization', $this->getMessage(), $this),
            $this->isQuota() => new SyncError('quota', $this->getMessage(), $this),
            $this->isRetryable() => new SyncError('unavailable', $this->getMessage(), $this),
            default => new SyncError('failed', $this->getMessage(), $this),
        };
    }
}

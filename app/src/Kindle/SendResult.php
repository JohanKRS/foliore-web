<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/**
 * What became of one e-mail (KindleSendResult in the app). "unknown" means the
 * connection broke while the message was going up: it may have arrived, so it
 * is never sent again on its own. The reason says where a failure happened:
 * connect (the server could not be reached), tls, auth (the user name or
 * password was refused), rejected (the server refused the message) or invalid.
 */
final class SendResult
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';
    public const TOO_LARGE = 'too_large';

    public function __construct(
        public readonly string $result,
        public readonly ?string $reason = null,
        public readonly ?string $detail = null,
    ) {
    }

    /** @return array{result: string, reason: ?string, detail: ?string} */
    public function toArray(): array
    {
        return ['result' => $this->result, 'reason' => $this->reason, 'detail' => $this->detail];
    }
}

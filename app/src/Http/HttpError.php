<?php

declare(strict_types=1);

namespace Foliore\Http;

/** An error the API reports to the browser as {"error": {"code", "message"}}. */
final class HttpError extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message = '',
        public readonly array $details = [],
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}

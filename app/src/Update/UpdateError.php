<?php

declare(strict_types=1);

namespace Foliore\Update;

/**
 * Something that stops an update or a restore, with the code the page
 * translates (error.<code>) and, for some, details such as when to try again.
 */
final class UpdateError extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        public readonly array $details = [],
        public readonly int $status = 409,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}

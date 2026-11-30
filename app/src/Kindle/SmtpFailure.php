<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/** A step of the SMTP conversation that did not go as expected. */
final class SmtpFailure extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly string $detail,
        /** The server answered with a refusal, so the outcome is certain. */
        public readonly bool $replied = false,
    ) {
        parent::__construct($reason . ': ' . $detail);
    }
}

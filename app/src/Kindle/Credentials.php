<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/** Everything one SMTP send needs, with the password opened for this request only. */
final class Credentials
{
    public function __construct(
        public readonly string $kindleEmail,
        public readonly string $senderEmail,
        public readonly string $smtpHost,
        public readonly int $smtpPort,
        public readonly string $smtpUsername,
        public readonly string $smtpPassword,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['kindleEmail' => $this->kindleEmail, 'senderEmail' => $this->senderEmail, 'smtpHost' => $this->smtpHost, 'smtpPort' => $this->smtpPort];
    }
}

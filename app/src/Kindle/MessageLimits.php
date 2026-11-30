<?php

declare(strict_types=1);

namespace Foliore\Kindle;

/**
 * How much one e-mail may carry (KindleMessageLimits in the app). The bounds
 * include the MIME and base64 overhead, worked out from the file sizes, so no
 * attachment is read to decide.
 */
final class MessageLimits
{
    public const MAX_FILES = 25;

    public function __construct(
        public readonly int $attachmentBytes,
        public readonly int $messageBytes,
    ) {
    }

    /** SMTP providers vary; the encoded message stays below the common 25 MB ceiling. */
    public static function smtp(): self
    {
        return new self(24_000_000, 24_000_000);
    }

    /** @param list<int> $sizes */
    public function accepts(array $sizes): bool
    {
        if ($sizes === [] || count($sizes) > self::MAX_FILES) {
            return false;
        }
        foreach ($sizes as $size) {
            if ($size < 1 || $size > $this->attachmentBytes) {
                return false;
            }
        }
        return array_sum($sizes) <= $this->attachmentBytes && self::estimatedBytes($sizes) <= $this->messageBytes;
    }

    /** @param list<int> $sizes */
    public static function estimatedBytes(array $sizes): int
    {
        $total = 65_536;
        foreach ($sizes as $size) {
            $base64 = intdiv($size + 2, 3) * 4;
            $total += $base64 + intdiv($base64 + 75, 76) * 2 + 8_192;
        }
        return $total;
    }
}

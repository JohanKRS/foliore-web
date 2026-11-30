<?php

declare(strict_types=1);

namespace Foliore\Epub;

/** Caps the bytes read across several entries, against ZIP bombs. */
final class ReadBudget
{
    public function __construct(private int $remaining)
    {
    }

    public function consume(int $bytes): void
    {
        if ($bytes < 0 || $bytes > $this->remaining) {
            throw new EpubError('too_large');
        }
        $this->remaining -= $bytes;
    }
}

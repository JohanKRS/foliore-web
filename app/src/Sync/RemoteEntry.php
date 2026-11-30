<?php

declare(strict_types=1);

namespace Foliore\Sync;

final class RemoteEntry
{
    public function __construct(
        public readonly string $name,
        public readonly bool $isDirectory,
        public readonly int $modifiedAtMillis,
    ) {
    }
}

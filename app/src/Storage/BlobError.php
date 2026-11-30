<?php

declare(strict_types=1);

namespace Foliore\Storage;

/** A stored book file is missing, damaged or locked with another key. */
final class BlobError extends \RuntimeException
{
}

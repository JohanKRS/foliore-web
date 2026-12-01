<?php

declare(strict_types=1);

namespace Foliore\Sharing;

/** A share link's file that is missing, damaged, or locked with another link's key. */
final class ShareError extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Foliore\Dictionary;

/**
 * A dictionary that cannot be read, downloaded or added, with the code the
 * page translates (error.<code>).
 */
final class DictionaryError extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'dictionary_damaged', public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}

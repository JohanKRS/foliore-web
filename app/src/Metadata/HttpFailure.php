<?php

declare(strict_types=1);

namespace Foliore\Metadata;

/** A catalog request that did not answer with its content: an HTTP status, or 0 when there was no answer in time. */
final class HttpFailure extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : ($status === 0 ? 'Metadata provider unavailable' : "Metadata provider returned HTTP $status"));
    }

    /** A JSON object from a catalog, or a failure the provider handles like any other. */
    public static function json(string $text): array
    {
        try {
            $value = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new self(0, 'Metadata provider sent invalid JSON');
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new self(0, 'Metadata provider sent an unexpected answer');
        }
        return $value;
    }
}

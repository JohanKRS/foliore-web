<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Why an AI request did not give an answer (AiErrorCodes in the app):
 * rate_limited, key_rejected, quota, request_failed. The detail is OpenAI's
 * own message, shown under the explanation when there is no better one.
 */
final class AiFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct($reason . ($detail === null ? '' : ': ' . $detail));
    }

    /** An error answer from OpenAI, by its status and error code. */
    public static function fromResponse(int $status, string $body): self
    {
        $root = json_decode($body, true);
        $error = is_array($root) && is_array($root['error'] ?? null) ? $root['error'] : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : (is_string($error['type'] ?? null) ? $error['type'] : null);
        $message = is_string($error['message'] ?? null) ? $error['message'] : (is_array($root) && is_string($root['detail'] ?? null) ? $root['detail'] : null);
        $reason = match (true) {
            in_array($code, ['slow_down', 'rate_limit_exceeded'], true) => 'rate_limited',
            $code === 'insufficient_quota' => 'quota',
            $code === 'invalid_api_key' || $status === 401 => 'key_rejected',
            $status === 429 => 'rate_limited',
            default => 'request_failed',
        };
        return new self($reason, $message === null ? null : mb_substr(trim($message), 0, 500));
    }
}

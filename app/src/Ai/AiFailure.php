<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Why an AI request did not give an answer (AiErrorCodes in the app):
 * rate_limited, key_rejected, quota, request_failed; anthropic_key_rejected
 * and anthropic_quota for Anthropic's key, gemini_key_rejected and
 * gemini_quota for Google's; openai_needed when a cover is to be drawn with
 * no OpenAI or Gemini key; stopped when the page stopped the background
 * job it ran in (jobs/cancel). The detail is the provider's own message,
 * shown under the explanation when there is no better one.
 */
final class AiFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $detail = null)
    {
        parent::__construct($reason . ($detail === null ? '' : ': ' . $detail));
    }

    /** The background job was stopped: its request to the AI ended there, or never started. */
    public static function stopped(): self
    {
        return new self('stopped', 'The request was stopped.');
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

    /**
     * An error answer from Anthropic: {"type": "error", "error": {"type", "message"}}.
     * A spent balance comes back as a request error that says so.
     */
    public static function fromAnthropic(int $status, string $body): self
    {
        $root = json_decode($body, true);
        $error = is_array($root) && is_array($root['error'] ?? null) ? $root['error'] : [];
        $type = is_string($error['type'] ?? null) ? $error['type'] : null;
        $message = is_string($error['message'] ?? null) ? $error['message'] : null;
        $reason = match (true) {
            $type === 'authentication_error' || $status === 401 => 'anthropic_key_rejected',
            $type === 'billing_error' || $status === 402 || $message !== null && stripos($message, 'credit balance') !== false => 'anthropic_quota',
            in_array($type, ['rate_limit_error', 'overloaded_error'], true) || in_array($status, [429, 529], true) => 'rate_limited',
            default => 'request_failed',
        };
        return new self($reason, $message === null ? ($status >= 500 ? 'Anthropic answered HTTP ' . $status : null) : mb_substr(trim($message), 0, 500));
    }

    /**
     * An error answer from Google: {"error": {"code", "message"}}, the code
     * a word in the Interactions API ("authentication") and a number in the
     * older ones, with a status ("INVALID_ARGUMENT") and a reason
     * ("API_KEY_INVALID") beside it.
     */
    public static function fromGemini(int $status, string $body): self
    {
        $root = json_decode($body, true);
        $error = is_array($root) && is_array($root['error'] ?? null) ? $root['error'] : [];
        $code = is_string($error['code'] ?? null) ? strtolower($error['code']) : (is_string($error['status'] ?? null) ? strtolower($error['status']) : null);
        $message = is_string($error['message'] ?? null) ? $error['message'] : null;
        $badKey = $message !== null && (stripos($message, 'API key not valid') !== false || stripos($message, 'API_KEY_INVALID') !== false
            || stripos($message, 'API key expired') !== false) || str_contains($body, 'API_KEY_INVALID');
        $reason = match (true) {
            $code === 'authentication' || $code === 'unauthenticated' || $status === 401 || $badKey => 'gemini_key_rejected',
            $code === 'payment_required' || $status === 402 || $code === 'quota_exceeded' => 'gemini_quota',
            $code === 'permission_denied' || $status === 403 => 'gemini_key_rejected',
            in_array($code, ['rate_limit_exceeded', 'too_many_requests', 'resource_exhausted', 'service_unavailable', 'unavailable'], true)
                || in_array($status, [429, 503], true) => 'rate_limited',
            default => 'request_failed',
        };
        return new self($reason, $message === null ? ($status >= 500 ? 'Google answered HTTP ' . $status : null) : mb_substr(trim($message), 0, 500));
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Background\Heartbeat;
use Foliore\Metadata\Fetcher;

/**
 * One HTTPS request to an AI provider (OpenAI, Anthropic, Google) with PHP's curl:
 * a JSON body, a multipart form (an array) or a GET (null), answered whole
 * up to $maxBytes. A request can take a minute or more, and longer in the
 * background, where no web server or CDN cuts the wait.
 */
final class AiHttp
{
    private const TIMEOUT = 240;
    private const BACKGROUND_TIMEOUT = 600;

    /**
     * @param list<string> $headers the provider's own headers (the key, the API version)
     * @return array{status: int, body: string}
     * @throws AiFailure when the provider can't be reached or answers too much
     */
    public static function request(string $url, array $headers, string|array|null $payload, int $maxBytes, string $provider,
        string $accept = 'application/json'): array
    {
        if (!extension_loaded('curl')) {
            throw new AiFailure('request_failed', 'PHP\'s curl extension is not available.');
        }
        $timeout = Heartbeat::active() ? self::BACKGROUND_TIMEOUT : self::TIMEOUT;
        // Waiting for the network does not count towards PHP's time limit on Linux; elsewhere, ask for more.
        if (function_exists('set_time_limit')) {
            @set_time_limit($timeout + 30);
        }
        $body = '';
        $tooLarge = false;
        $handle = curl_init($url);
        if ($payload !== null) {
            // An array is sent as multipart/form-data, with its own boundary in the type.
            curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload]);
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => array_merge(
                $headers,
                ['Accept: ' . $accept],
                is_string($payload) ? ['Content-Type: application/json'] : [],
            ),
            CURLOPT_USERAGENT => Fetcher::userAgent(),
            CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $timeout,
            // Called about once a second while the request waits: a background job shows it is alive, and ends the request once stopped.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn (): int => Heartbeat::tick() ? 0 : 1,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if (Heartbeat::stopped()) {
            throw AiFailure::stopped();
        }
        if ($tooLarge) {
            throw new AiFailure('request_failed', 'The answer from ' . $provider . ' was too large.');
        }
        if ($ok === false) {
            throw new AiFailure('request_failed', $error !== '' ? $error : $provider . ' could not be reached.');
        }
        return ['status' => $status, 'body' => $body];
    }
}

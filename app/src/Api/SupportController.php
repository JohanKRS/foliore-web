<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Metadata\Fetcher;

/**
 * Support, as in the app's ContentReportDialog: a question, a problem or
 * AI-generated content to report goes to Foliore's support address. Only the
 * message is sent, from this server (the page may only talk to its own
 * server). When it does not arrive, the page keeps the text and offers to
 * send it by e-mail instead.
 */
final class SupportController
{
    public const ENDPOINT = 'https://foliore.johankrs.com/api/content-reports';
    /** The app's limit, in UTF-16 code units like Kotlin's String.length. */
    public const MAX_MESSAGE = 4000;
    private const TIMEOUT = 15;

    public function __construct(private readonly App $app)
    {
    }

    public function report(Request $request): Response
    {
        Guard::session($this->app, $request);
        $message = trim(Guard::string($request->json(), 'message', self::MAX_MESSAGE * 4));
        if ($message === '' || !mb_check_encoding($message, 'UTF-8') || intdiv(strlen((string) mb_convert_encoding($message, 'UTF-16LE', 'UTF-8')), 2) > self::MAX_MESSAGE) {
            throw new HttpError(400, 'invalid_field', 'Write a message of up to 4000 characters.', ['field' => 'message']);
        }
        $json = json_encode(['message' => $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $status = $this->app->supportPost !== null ? ($this->app->supportPost)(self::ENDPOINT, $json) : self::post(self::ENDPOINT, $json);
        // The support service answers 201 only once the message is stored.
        if ($status !== 201) {
            throw new HttpError(502, 'support_not_received');
        }
        return Response::json(['received' => true]);
    }

    private static function post(string $url, string $json): int
    {
        if (!extension_loaded('curl')) {
            return 0;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'],
            CURLOPT_USERAGENT => Fetcher::userAgent(),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_MAXFILESIZE => 64 * 1024,
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return $ok === false ? 0 : $status;
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Background\Heartbeat;
use Foliore\Metadata\Fetcher;

/**
 * OpenAI's Responses and Images APIs with the person's own API key, as the
 * app's OpenAiApiService and OpenAiHttp do. A request can take a minute or
 * more (the model checks details on the web, an image takes long to draw), so
 * each browser request makes only one of them.
 */
final class OpenAi
{
    public const RESPONSES = 'https://api.openai.com/v1/responses';
    public const IMAGES = 'https://api.openai.com/v1/images/generations';
    public const IMAGE_EDITS = 'https://api.openai.com/v1/images/edits';
    public const MODELS = 'https://api.openai.com/v1/models';
    public const SPEECH = 'https://api.openai.com/v1/audio/speech';
    public const REALTIME_CALLS = 'https://api.openai.com/v1/realtime/calls';
    /** Only when the key lists no transcription model: the one Foliore was tested with. */
    public const FALLBACK_TRANSCRIBE = 'gpt-4o-mini-transcribe';
    /** Only when the key lists no speech model: the one Foliore was tested with. */
    public const FALLBACK_SPEECH = 'gpt-4o-mini-tts';
    private const MAX_SPEECH_BYTES = 2 * 1024 * 1024;
    public const IMAGE_SIZE = '1024x1536';
    public const MAX_BODY_BYTES = 4 * 1024 * 1024;
    /** A 1024 x 1536 PNG can take over 8 MiB once base64-encoded in JSON. */
    public const MAX_IMAGE_RESPONSE_BYTES = 16 * 1024 * 1024;
    private const TIMEOUT = 240;
    /** In the background no web server or CDN cuts the wait, so OpenAI gets longer (a long answer with web searches). */
    private const BACKGROUND_TIMEOUT = 600;

    /**
     * @param (\Closure(string $url, string $apiKey, string|array|null $body, int $maxBytes): array{status: int, body: string})|null $post
     *   tests answer here instead of OpenAI; $body is the JSON, the
     *   multipart form's fields for an image edit, or null for a GET
     * @param string|null $effort the reasoning effort, for models that have one
     * @param string $quality the Images API's quality; auto is not sent
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly ?\Closure $post = null,
        public readonly string $textModel = AiModels::FALLBACK_TEXT,
        public readonly ?string $effort = AiModels::DEFAULT_EFFORT,
        public readonly string $imageModel = AiModels::FALLBACK_IMAGE,
        public readonly string $quality = AiModels::DEFAULT_QUALITY,
    ) {
    }

    /**
     * A Responses API request with the chosen text model and effort, answered whole.
     *
     * Requests of one kind (the schema's name) share a prompt_cache_key: they
     * start alike (the instructions first, then what a set of covers shares),
     * and OpenAI sends them to the same servers, which read that start from
     * their prompt cache at a fraction of the price.
     *
     * @throws AiFailure
     */
    public function response(array $body): array
    {
        $request = $body + ['model' => $this->textModel];
        if ($this->effort !== null && AiModels::reasons($this->textModel)) {
            $request['reasoning'] = ['effort' => $this->effort];
        }
        // A key given with the request (one conversation's), or else the schema's name.
        $kind = $request['prompt_cache_key'] ?? $body['text']['format']['name'] ?? null;
        unset($request['prompt_cache_key']);
        if (is_string($kind)) {
            try {
                return $this->post(self::RESPONSES, $request + ['prompt_cache_key' => $kind], self::MAX_BODY_BYTES);
            } catch (AiFailure $failure) {
                // A model or endpoint that does not know the parameter refuses it; the request goes again without.
                if ($failure->reason !== 'request_failed' || !str_contains((string) $failure->detail, 'prompt_cache_key')) {
                    throw $failure;
                }
                error_log('[Foliore] AI request again without prompt_cache_key: ' . $failure->detail);
            }
        }
        return $this->post(self::RESPONSES, $request, self::MAX_BODY_BYTES);
    }

    /**
     * A short text spoken in one of the voices, as MP3: the samples of the
     * voices in Settings.
     *
     * @throws AiFailure
     */
    public function speech(string $model, string $voice, string $input, string $instructions): string
    {
        $bytes = $this->send(self::SPEECH, ['model' => $model, 'voice' => $voice, 'input' => $input, 'instructions' => $instructions, 'response_format' => 'mp3'],
            self::MAX_SPEECH_BYTES, 'audio/mpeg');
        if (strlen($bytes) < 64) {
            throw new AiFailure('request_failed', 'Empty speech response');
        }
        return $bytes;
    }

    /**
     * A voice conversation started: the browser's offer (SDP) and the
     * session, sent with the key, which stays on the server; OpenAI's answer
     * (SDP) goes back to the browser, whose sound and events then go
     * straight to OpenAI.
     *
     * @throws AiFailure
     */
    public function realtimeCall(string $offer, array $session): string
    {
        // A form of two fields, as OpenAI's own example sends it.
        $answer = $this->send(self::REALTIME_CALLS, [
            'sdp' => $offer,
            'session' => json_encode($session, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ], 64 * 1024, 'application/sdp', true);
        if (!str_starts_with(ltrim($answer), 'v=0')) {
            throw new AiFailure('request_failed', 'No SDP answer for the voice conversation');
        }
        return $answer;
    }

    /**
     * The models the API key can use, as the Models API lists them.
     *
     * @return list<array{id: string, created: int}>
     * @throws AiFailure
     */
    public function models(): array
    {
        $answer = $this->post(self::MODELS, null, self::MAX_BODY_BYTES);
        $models = [];
        foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $model) {
            if (is_array($model) && is_string($model['id'] ?? null)) {
                $models[] = ['id' => $model['id'], 'created' => is_int($model['created'] ?? null) ? $model['created'] : 0];
            }
        }
        return $models;
    }

    /**
     * One image for the prompt, as PNG bytes.
     *
     * @throws AiFailure
     */
    public function image(string $prompt): string
    {
        return self::imageBytes($this->post(self::IMAGES, [
            'model' => $this->imageModel,
            'prompt' => $prompt,
            'size' => self::IMAGE_SIZE,
            'n' => 1,
        ] + $this->imageQuality(), self::MAX_IMAGE_RESPONSE_BYTES));
    }

    /**
     * One image for the prompt drawn from another image (JPEG, PNG or WebP
     * bytes), as PNG bytes: the Images API's edit, which takes it as a
     * multipart form. $options set other form fields (size, quality,
     * input_fidelity) over the defaults.
     *
     * @param array<string, string> $options
     * @throws AiFailure
     */
    public function editImage(string $prompt, string $image, array $options = []): string
    {
        $size = @getimagesizefromstring($image);
        $type = $size === false ? 'image/png' : image_type_to_mime_type($size[2]);
        $extension = match ($type) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
        return self::imageBytes($this->post(self::IMAGE_EDITS, $options + [
            'model' => $this->imageModel,
            'prompt' => $prompt,
            'size' => self::IMAGE_SIZE,
            'n' => '1',
            'image' => new \CURLStringFile($image, 'reference.' . $extension, $type),
        ] + $this->imageQuality(), self::MAX_IMAGE_RESPONSE_BYTES));
    }

    /**
     * One image for the prompt drawn from several others (JPEG, PNG or WebP
     * bytes), as PNG bytes: the Images API's edit with the images in JSON,
     * as data URLs. $options set other fields over the defaults.
     *
     * @param list<string> $images
     * @param array<string, string> $options
     * @throws AiFailure
     */
    public function editImages(string $prompt, array $images, array $options = []): string
    {
        return self::imageBytes($this->post(self::IMAGE_EDITS, $options + [
            'model' => $this->imageModel,
            'prompt' => $prompt,
            'size' => self::IMAGE_SIZE,
            'n' => 1,
            'images' => array_map(static fn (string $image): array => ['image_url' => self::dataUrl($image)], array_values($images)),
        ] + $this->imageQuality(), self::MAX_IMAGE_RESPONSE_BYTES));
    }

    /** An image as a data URL, to send inside JSON. */
    public static function dataUrl(string $image): string
    {
        $size = @getimagesizefromstring($image);
        return 'data:' . ($size === false ? 'image/jpeg' : image_type_to_mime_type($size[2])) . ';base64,' . base64_encode($image);
    }

    /** @return array<string, string> */
    private function imageQuality(): array
    {
        return $this->quality === 'auto' ? [] : ['quality' => $this->quality];
    }

    /** @throws AiFailure */
    private static function imageBytes(array $answer): string
    {
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $b64 = is_array($data[0] ?? null) && is_string($data[0]['b64_json'] ?? null) ? $data[0]['b64_json'] : null;
        $bytes = $b64 === null ? false : base64_decode($b64, true);
        if (!is_string($bytes) || $bytes === '') {
            throw new AiFailure('request_failed', 'Empty cover response');
        }
        return $bytes;
    }

    /**
     * The text of the answer's message (the SDK's output_text is not in raw
     * JSON); reasoning items can carry text too, so only message parts count.
     */
    public static function outputText(array $response): ?string
    {
        if (is_string($response['output_text'] ?? null)) {
            return $response['output_text'];
        }
        $last = null;
        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            if (!is_array($item) || ($item['type'] ?? 'message') !== 'message') {
                continue;
            }
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $part) {
                if (is_array($part) && ($part['type'] ?? 'output_text') === 'output_text' && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                    $last = $part['text'];
                }
            }
        }
        return $last;
    }

    /**
     * @param array<string, mixed>|null $body JSON, a multipart form when a field is a file, or null for a GET
     * @throws AiFailure
     */
    private function post(string $url, ?array $body, int $maxBytes): array
    {
        $decoded = json_decode($this->send($url, $body, $maxBytes), true);
        if (!is_array($decoded)) {
            throw new AiFailure('request_failed', 'Unreadable answer from OpenAI');
        }
        return $decoded;
    }

    /** The answer's body as it came, for a request that went through. */
    private function send(string $url, ?array $body, int $maxBytes, string $accept = 'application/json', bool $form = false): string
    {
        $multipart = $body !== null && ($form || array_filter($body, static fn (mixed $value): bool => $value instanceof \CURLStringFile) !== []);
        $payload = $body === null || $multipart ? $body : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        Heartbeat::tick();
        ['status' => $status, 'body' => $text] = $this->post !== null
            ? ($this->post)($url, $this->apiKey, $payload, $maxBytes)
            : self::curl($url, $this->apiKey, $payload, $maxBytes, $accept);
        Heartbeat::tick();
        if ($status < 200 || $status > 299) {
            throw AiFailure::fromResponse($status, $text);
        }
        return $text;
    }

    /** @return array{status: int, body: string} */
    private static function curl(string $url, string $apiKey, string|array|null $payload, int $maxBytes, string $accept = 'application/json'): array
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
                ['Authorization: Bearer ' . $apiKey, 'Accept: ' . $accept],
                is_string($payload) ? ['Content-Type: application/json'] : [],
            ),
            CURLOPT_USERAGENT => Fetcher::userAgent(),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $timeout,
            // Called about once a second while the request waits: a background job shows it is alive.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function (): int {
                Heartbeat::tick();
                return 0;
            },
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
        if ($tooLarge) {
            throw new AiFailure('request_failed', 'The answer from OpenAI was too large.');
        }
        if ($ok === false) {
            throw new AiFailure('request_failed', $error !== '' ? $error : 'OpenAI could not be reached.');
        }
        return ['status' => $status, 'body' => $body];
    }
}

<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Background\Heartbeat;

/**
 * Anthropic's Messages API with the person's own API key, for the text of
 * the AI features: the book's details, the research of a book and the
 * prompts of its covers, the review of the covers drawn. AiService writes
 * its requests in the shape of OpenAI's Responses API (instructions, input,
 * a JSON schema, web search, an effort); this sends one as a Messages
 * request and gives the answer back as the part AiService reads
 * (output_text), so the providers work from the same prompts. Claude does
 * not draw: the covers are drawn by OpenAI or Gemini.
 */
final class Claude
{
    public const MESSAGES = 'https://api.anthropic.com/v1/messages';
    public const MODELS = 'https://api.anthropic.com/v1/models';
    public const VERSION = '2026-10-21';
    /** Only when the key cannot list its models: the model Foliore was tested with. */
    public const FALLBACK_MODEL = 'claude-opus-5-5';
    public const MAX_BODY_BYTES = 8 * 1024 * 1024;
    /** A declined request goes again on the model Anthropic chooses for it, in the same call. */
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
    private const MAX_TOKENS = 16000;
    /** Times a long search turn the API paused (pause_turn) is resumed. */
    private const MAX_RESUMES = 4;
    /** Changes made to a request the API refused for a setting it does not take, before giving up. */
    private const MAX_RETRIES = 4;
    /** An image goes as base64, at most 5 MB: a larger one is made smaller first. */
    private const MAX_IMAGE_BYTES = 3_600_000;
    private const IMAGE_EDGE = 1568;
    /** A preview OpenAI would read at low detail: small, for the covers of a conversation to cost little. */
    private const LOW_DETAIL_EDGE = 384;
    /** The kinds of blocks that carry no answer: what comes after the last other one is the answer. */
    private const THINKING = ['thinking', 'redacted_thinking'];

    /** Server-side fallbacks, until the model turns them down. */
    private bool $fallbacks = true;
    /** Web tools that run from code (dynamic filtering), until the model turns that down. */
    private bool $filtering = true;

    /**
     * @param (\Closure(string $url, string $apiKey, string|array|null $body, int $maxBytes): array{status: int, body: string})|null $post
     *   tests answer here instead of Anthropic; $body is the JSON, or null for a GET
     * @param string|null $effort the effort, for models that have one
     * @param bool $adaptive whether the model thinks as it needs (adaptive thinking)
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly ?\Closure $post = null,
        public readonly string $model = self::FALLBACK_MODEL,
        public readonly ?string $effort = AiModels::DEFAULT_EFFORT,
        private readonly bool $adaptive = true,
    ) {
    }

    /**
     * A request written for OpenAI's Responses API (AiService), sent to
     * Claude and answered whole: ['output_text' => the answer's text].
     *
     * @throws AiFailure
     */
    public function response(array $body): array
    {
        $request = $this->request($body);
        for ($resumes = 0; ; $resumes++) {
            $answer = $this->send($request);
            $content = is_array($answer['content'] ?? null) ? array_values($answer['content']) : [];
            if (($answer['stop_reason'] ?? null) !== 'pause_turn') {
                break;
            }
            if ($resumes >= self::MAX_RESUMES) {
                throw new AiFailure('request_failed', 'Claude\'s search on the web did not finish.');
            }
            // A long search turn paused: it goes on where it stopped, with its own blocks sent back as they came.
            $last = count($request['messages']) - 1;
            if ($request['messages'][$last]['role'] === 'assistant') {
                $request['messages'][$last]['content'] = [...$request['messages'][$last]['content'], ...$content];
            } else {
                $request['messages'][] = ['role' => 'assistant', 'content' => $content];
            }
        }
        $stop = $answer['stop_reason'] ?? null;
        if ($stop === 'refusal') {
            $category = is_array($answer['stop_details'] ?? null) && is_string($answer['stop_details']['category'] ?? null) ? ' (' . $answer['stop_details']['category'] . ')' : '';
            throw new AiFailure('request_failed', 'Claude declined this request' . $category . '.');
        }
        if ($stop === 'max_tokens') {
            throw new AiFailure('request_failed', 'The answer from Claude was cut off.');
        }
        return [
            'status' => 'completed',
            'model' => is_string($answer['model'] ?? null) ? $answer['model'] : $this->model,
            'output_text' => self::answerText($content),
            'usage' => is_array($answer['usage'] ?? null) ? $answer['usage'] : null,
        ];
    }

    /**
     * The models the API key can use, as the Models API lists them, newest
     * first.
     *
     * @return list<array{id: string, created: int, capabilities: ?array}>
     * @throws AiFailure
     */
    public function models(): array
    {
        $models = [];
        $after = null;
        // A page holds up to a thousand: one is enough today, a few more never hurt.
        for ($page = 0; $page < 5; $page++) {
            $answer = $this->call(self::MODELS . '?limit=1000' . ($after === null ? '' : '&after_id=' . rawurlencode($after)), null);
            foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $model) {
                if (is_array($model) && is_string($model['id'] ?? null)) {
                    $created = is_string($model['created_at'] ?? null) ? strtotime($model['created_at']) : false;
                    $models[] = ['id' => $model['id'], 'created' => $created === false ? 0 : $created,
                        'capabilities' => is_array($model['capabilities'] ?? null) ? $model['capabilities'] : null];
                }
            }
            $after = is_string($answer['last_id'] ?? null) ? $answer['last_id'] : null;
            if (($answer['has_more'] ?? false) !== true || $after === null) {
                break;
            }
        }
        return $models;
    }

    /** The Messages request for a Responses one: the instructions, the conversation, the answer's schema, the web, the effort. */
    private function request(array $body): array
    {
        $request = ['model' => $this->model, 'max_tokens' => self::MAX_TOKENS];
        $instructions = is_string($body['instructions'] ?? null) ? trim($body['instructions']) : '';
        if ($instructions !== '') {
            // The instructions are the same for every request of a kind: Anthropic reads them from its prompt cache.
            $request['system'] = [['type' => 'text', 'text' => $instructions, 'cache_control' => ['type' => 'ephemeral']]];
        }
        $request['messages'] = self::messages($body['input'] ?? '');
        if (count($request['messages']) > 1) {
            // A conversation: what was said so far is read from the cache on the next message.
            $last = count($request['messages']) - 1;
            $block = count($request['messages'][$last]['content']) - 1;
            $request['messages'][$last]['content'][$block]['cache_control'] = ['type' => 'ephemeral'];
        }
        foreach (is_array($body['tools'] ?? null) ? $body['tools'] : [] as $tool) {
            $type = is_array($tool) ? ($tool['type'] ?? null) : null;
            if ($type === 'web_search') {
                // Claude checks facts on the web as OpenAI's model does, and can read a page it found.
                $request['tools'] = [
                    ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 8],
                    ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'max_uses' => 6, 'max_content_tokens' => 20000],
                ];
            } elseif ($type !== null) {
                throw new \LogicException('Claude takes no ' . $type . ' tool here.');
            }
        }
        $format = is_array($body['text']['format'] ?? null) ? $body['text']['format'] : null;
        if ($format !== null && ($format['type'] ?? null) === 'json_schema' && is_array($format['schema'] ?? null)) {
            $request['output_config']['format'] = ['type' => 'json_schema', 'schema' => $format['schema']];
        }
        if ($this->effort !== null) {
            $request['output_config']['effort'] = $this->effort;
        }
        if ($this->adaptive) {
            $request['thinking'] = ['type' => 'adaptive'];
        }
        return $request;
    }

    /**
     * The conversation as Messages: user and assistant turns of text and
     * images, two turns of one side in a row made one, starting and ending
     * with the reader.
     *
     * @return list<array{role: string, content: list<array>}>
     */
    private static function messages(mixed $input): array
    {
        $items = is_string($input) ? [['role' => 'user', 'content' => $input]] : (is_array($input) ? $input : []);
        $messages = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['type'] ?? 'message') !== 'message') {
                throw new \LogicException('Claude takes no ' . $item['type'] . ' items here.');
            }
            $role = ($item['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $blocks = self::blocks($item['content'] ?? '');
            if ($blocks === []) {
                continue;
            }
            $last = count($messages) - 1;
            if ($last >= 0 && $messages[$last]['role'] === $role) {
                $messages[$last]['content'] = [...$messages[$last]['content'], ...$blocks];
            } else {
                $messages[] = ['role' => $role, 'content' => $blocks];
            }
        }
        if ($messages === [] || $messages[0]['role'] !== 'user') {
            array_unshift($messages, ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Begin.']]]);
        }
        // An answer of its own is never the last word: the model does not take one to continue.
        if ($messages[count($messages) - 1]['role'] === 'assistant') {
            $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Go on.']]];
        }
        return $messages;
    }

    /** @return list<array> the text and image blocks of one turn, without empty text */
    private static function blocks(mixed $content): array
    {
        if (is_string($content)) {
            return trim($content) === '' ? [] : [['type' => 'text', 'text' => $content]];
        }
        $blocks = [];
        foreach (is_array($content) ? $content : [] as $part) {
            $type = is_array($part) ? ($part['type'] ?? null) : null;
            if (in_array($type, ['input_text', 'output_text', 'text'], true) && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                $blocks[] = ['type' => 'text', 'text' => $part['text']];
            } elseif ($type === 'input_image' && is_string($part['image_url'] ?? null)) {
                $image = self::image($part['image_url'], ($part['detail'] ?? 'auto') === 'low');
                if ($image !== null) {
                    $blocks[] = $image;
                }
            }
        }
        return $blocks;
    }

    /** An image block from a data URL: JPEG, PNG, GIF or WebP, small enough to send. */
    private static function image(string $dataUrl, bool $small): ?array
    {
        if (preg_match('#^data:(image/(?:jpeg|png|gif|webp));base64,(.+)$#s', $dataUrl, $match) !== 1) {
            return null;
        }
        $type = $match[1];
        $bytes = base64_decode($match[2], true);
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }
        $edge = $small ? self::LOW_DETAIL_EDGE : (strlen($bytes) > self::MAX_IMAGE_BYTES ? self::IMAGE_EDGE : null);
        if ($edge !== null && ($smaller = self::shrink($bytes, $edge)) !== null) {
            [$type, $bytes] = ['image/jpeg', $smaller];
        }
        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($bytes)]];
    }

    /** The image as a JPEG at most $edge pixels on its longer side, or null when PHP can't (no GD) or it is small already. */
    private static function shrink(string $bytes, int $edge): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $edge / max($width, $height, 1));
        if ($scale >= 1 && strlen($bytes) <= self::MAX_IMAGE_BYTES) {
            return null;
        }
        $canvas = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);
        ob_start();
        imagejpeg($canvas, null, 88);
        $jpeg = (string) ob_get_clean();
        return $jpeg === '' ? null : $jpeg;
    }

    /**
     * The answer: the text after the last search or page read (Claude may
     * write a few words before it searches), its blocks joined, since a
     * cited answer comes in pieces.
     */
    private static function answerText(array $content): ?string
    {
        $text = '';
        $all = '';
        foreach ($content as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
                $all .= $block['text'];
            } elseif (!in_array($type, self::THINKING, true)) {
                $text = '';
            }
        }
        $text = trim($text) !== '' ? $text : $all;
        return trim($text) === '' ? null : $text;
    }

    /**
     * Sends the request; when the API refuses a setting this model does not
     * take (fallbacks, web tools run from code, a structured answer, the
     * effort or the thinking), sends it again without it.
     *
     * @throws AiFailure
     */
    private function send(array $request): array
    {
        for ($retries = 0; ; $retries++) {
            $sent = $request;
            if ($this->fallbacks) {
                $sent['fallbacks'] = 'default';
            }
            if (!$this->filtering && isset($sent['tools'])) {
                foreach ($sent['tools'] as $index => $tool) {
                    $sent['tools'][$index]['allowed_callers'] = ['direct'];
                }
            }
            try {
                return $this->call(self::MESSAGES, $sent, $this->fallbacks ? [self::FALLBACK_BETA] : []);
            } catch (AiFailure $failure) {
                $detail = strtolower((string) $failure->detail);
                if ($failure->reason !== 'request_failed' || $retries >= self::MAX_RETRIES || !$this->adjust($request, $detail)) {
                    throw $failure;
                }
                error_log('[Foliore] Claude request again, adjusted: ' . $failure->detail);
            }
        }
    }

    /** Takes out of the request what the API's error refused; false when nothing fits it. */
    private function adjust(array &$request, string $detail): bool
    {
        if ($this->fallbacks && str_contains($detail, 'fallback')) {
            $this->fallbacks = false;
            return true;
        }
        if ($this->filtering && isset($request['tools']) && (str_contains($detail, 'allowed_callers') || str_contains($detail, 'programmatic'))) {
            $this->filtering = false;
            return true;
        }
        if (isset($request['tools']) && str_contains($detail, 'web_fetch')) {
            $request['tools'] = array_values(array_filter($request['tools'], static fn (array $tool): bool => $tool['name'] !== 'web_fetch'));
            return true;
        }
        if (isset($request['output_config']['format']) && (str_contains($detail, 'schema') || str_contains($detail, 'output_config.format')
            || str_contains($detail, 'structured'))) {
            // The answer's form goes in the instructions instead, and AiService reads the JSON from the text.
            $schema = json_encode($request['output_config']['format']['schema'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            unset($request['output_config']['format']);
            $request['system'][] = ['type' => 'text', 'text' => 'Answer with a single JSON object, and nothing else, that matches this JSON schema: ' . $schema];
            return true;
        }
        if (isset($request['output_config']['effort']) && str_contains($detail, 'effort')) {
            unset($request['output_config']['effort']);
            return true;
        }
        if (isset($request['thinking']) && str_contains($detail, 'thinking')) {
            unset($request['thinking']);
            return true;
        }
        return false;
    }

    /**
     * @param list<string> $betas
     * @throws AiFailure
     */
    private function call(string $url, ?array $body, array $betas = []): array
    {
        if (isset($body['output_config']) && $body['output_config'] === []) {
            unset($body['output_config']);
        }
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // A stopped job asks nothing more, and keeps nothing it was answered.
        if (!Heartbeat::tick()) {
            throw AiFailure::stopped();
        }
        ['status' => $status, 'body' => $text] = $this->post !== null
            ? ($this->post)($url, $this->apiKey, $payload, self::MAX_BODY_BYTES)
            : AiHttp::request($url, array_merge(['x-api-key: ' . $this->apiKey, 'anthropic-version: ' . self::VERSION],
                $betas === [] ? [] : ['anthropic-beta: ' . implode(',', $betas)]), $payload, self::MAX_BODY_BYTES, 'Anthropic');
        if (!Heartbeat::tick()) {
            throw AiFailure::stopped();
        }
        if ($status < 200 || $status > 299) {
            throw AiFailure::fromAnthropic($status, $text);
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new AiFailure('request_failed', 'Unreadable answer from Anthropic');
        }
        return $decoded;
    }
}

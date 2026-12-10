<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Background\Heartbeat;

/**
 * Google's Gemini API (the Interactions API) with the person's own API key:
 * the text of the AI features, as Claude writes it, and the covers, drawn
 * by Gemini's image models (Nano Banana) as OpenAI's Images API draws them.
 * AiService writes its text requests in the shape of OpenAI's Responses API;
 * this sends one as an interaction and gives the answer back as the part
 * AiService reads (output_text). When Gemini searched Google for an answer,
 * Google's search suggestions come with it (suggestions()): its terms ask
 * that they are shown with the answer.
 */
final class Gemini
{
    public const INTERACTIONS = 'https://generativelanguage.googleapis.com/v1/interactions';
    public const MODELS = 'https://generativelanguage.googleapis.com/v1/models';
    /** Only when the key cannot list its models: the models Foliore was tested with. */
    public const FALLBACK_MODEL = 'gemini-4-hydrogen';
    public const FALLBACK_IMAGE = 'gemini-nano-banana-3';
    public const FALLBACK_VOICE = 'gemini-4-live';
    /** The Live API's ephemeral tokens, and the list of models with the Live ones. */
    public const AUTH_TOKENS = 'https://generativelanguage.googleapis.com/v1beta/auth_tokens';
    public const BETA_MODELS = 'https://generativelanguage.googleapis.com/v1beta/models';
    /** Where the browser talks with the Live API, with a token (the key never leaves the server). */
    public const LIVE_SOCKET = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';
    public const MAX_BODY_BYTES = 8 * 1024 * 1024;
    /** A 4K image, base64-encoded in JSON. */
    public const MAX_IMAGE_RESPONSE_BYTES = 48 * 1024 * 1024;
    /** The proportions of a new cover (CoverDesign::RATIOS) the image models draw as they are; 5:8 is not one of them. */
    public const COVER_RATIOS = ['2:3', '3:4', '1:1'];
    /** The proportions the image models draw, from which the closest to a size asked for is taken. */
    private const RATIOS = ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];
    /** The resolutions they draw, by the side of a square one. */
    private const SIZES = ['1K' => 1024, '2K' => 2048, '4K' => 4096];
    /** The size a cover is drawn at when none is asked for, as OpenAI's. */
    private const IMAGE_SIZE = '1024x1536';
    /** Changes made to a request the API refused for a setting it does not take, before giving up. */
    private const MAX_RETRIES = 4;
    /** An image sent larger than this is made smaller first: a request holds at most about 20 MB. */
    private const MAX_IMAGE_BYTES = 2_500_000;
    private const IMAGE_EDGE = 2048;
    /** The steps of an answer that are not its text: what comes after the last of them is the answer. */
    private const NOT_ANSWER = ['google_search_call', 'google_search_result', 'url_context_call', 'url_context_result'];
    /** How Gemini's thinking is kept in a conversation's items (as OpenAI's encrypted reasoning is). */
    public const THOUGHT = 'gemini:';
    /** A plan without this model (the free tier, a model only paid plans have): the next model is tried. */
    private const PLAN = '/free[ _-]?tier|limit: ?0\b|paid (plan|tier)|billing|not available (on|in|for) (your|the free)/i';

    /**
     * The last image request sent: its prompt word for word and how many
     * images went with it, kept so a cover can show what drew it.
     *
     * @var array{prompt: string, images: int}|null
     */
    public ?array $lastImage = null;
    /** @var list<string> Google's search suggestions (HTML) of the answers since suggestions() was last read. */
    private array $suggestions = [];
    /** The text model in use: the one chosen, or the next of $stepDown when the plan can't use it. */
    private string $writing;
    /** @var list<string> */
    private array $stepDown;
    /** Settings the API took until it said otherwise. */
    private bool $thinking = true;
    private bool $imageThinking = true;
    private bool $imageSizes = true;
    private bool $urlContext = true;

    /**
     * @param (\Closure(string $url, string $apiKey, string|array|null $body, int $maxBytes): array{status: int, body: string})|null $post
     *   tests answer here instead of Google; $body is the JSON, or null for a GET
     * @param string|null $effort the thinking level of the text
     * @param string $quality the image's thinking level (AiModels::QUALITIES); auto is not sent
     * @param list<string> $stepDown when the model is the newest and not chosen: the models to write with instead, in order,
     *   when the key's plan can't use it (the most capable ones are only on paid plans)
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly ?\Closure $post = null,
        public readonly string $model = self::FALLBACK_MODEL,
        public readonly ?string $effort = AiModels::DEFAULT_EFFORT,
        public readonly string $imageModel = self::FALLBACK_IMAGE,
        public readonly string $quality = AiModels::DEFAULT_QUALITY,
        array $stepDown = [],
    ) {
        $this->writing = $model;
        $this->stepDown = array_values(array_filter($stepDown, static fn (string $id): bool => $id !== $model));
    }

    /**
     * A request written for OpenAI's Responses API (AiService), sent to
     * Gemini and answered whole: ['output_text' => the answer's text].
     *
     * @throws AiFailure
     */
    public function response(array $body): array
    {
        $request = $this->request($body);
        while (true) {
            try {
                $answer = $this->send($request, self::MAX_BODY_BYTES);
                break;
            } catch (AiFailure $failure) {
                if ($this->stepDown === [] || preg_match(self::PLAN, (string) $failure->detail) !== 1) {
                    throw $failure;
                }
                error_log('[Foliore] Gemini: ' . $this->writing . ' is not in this key\'s plan, ' . $this->stepDown[0] . ' writes instead.');
                $this->writing = array_shift($this->stepDown);
                $request['model'] = $this->writing;
            }
        }
        $steps = self::steps($answer);
        foreach ($steps as $step) {
            if (($step['type'] ?? null) === 'google_search_result') {
                foreach (is_array($step['result'] ?? null) ? $step['result'] : [] as $result) {
                    $html = is_array($result) && is_string($result['search_suggestions'] ?? null) ? trim($result['search_suggestions']) : '';
                    if ($html !== '' && !in_array($html, $this->suggestions, true)) {
                        $this->suggestions[] = $html;
                    }
                }
            }
        }
        $text = self::answerText($steps);
        $output = self::output($steps, $text);
        if ($text === null && !in_array('function_call', array_column($output, 'type'), true)) {
            throw new AiFailure('request_failed', 'Empty answer from Gemini');
        }
        return [
            'status' => 'completed',
            'model' => is_string($answer['model'] ?? null) ? $answer['model'] : $this->writing,
            'output_text' => $text,
            'output' => $output,
            'usage' => is_array($answer['usage'] ?? null) ? $answer['usage'] : null,
        ];
    }

    /**
     * The answer as the Responses API's items, for a conversation that keeps
     * them (BookChat): the thinking (its signature, which Gemini needs back
     * with the calls it made), the calls of tools, and the answer's text.
     *
     * @return list<array>
     */
    private static function output(array $steps, ?string $text): array
    {
        $output = [];
        foreach ($steps as $step) {
            $type = $step['type'] ?? null;
            if ($type === 'thought' && is_string($step['signature'] ?? null)) {
                $output[] = ['type' => 'reasoning', 'summary' => [],
                    'encrypted_content' => self::THOUGHT . base64_encode(json_encode(['type' => 'thought', 'signature' => $step['signature']], JSON_THROW_ON_ERROR))];
            } elseif ($type === 'function_call' && is_string($step['id'] ?? null) && is_string($step['name'] ?? null)) {
                $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
                $output[] = ['type' => 'function_call', 'call_id' => $step['id'], 'name' => $step['name'],
                    'arguments' => json_encode($arguments === [] ? new \stdClass() : $arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            }
        }
        if ($text !== null) {
            $output[] = ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]];
        }
        return $output;
    }

    /**
     * Google's search suggestions of the answers given since the last time
     * they were read, each an HTML snippet to show as it is.
     *
     * @return list<string>
     */
    public function suggestions(): array
    {
        $suggestions = $this->suggestions;
        $this->suggestions = [];
        return $suggestions;
    }

    /**
     * The models the API key can use, as the Models API lists them.
     *
     * @return list<array{id: string, methods: ?list<string>, thinking: ?bool}>
     * @throws AiFailure
     */
    public function models(): array
    {
        $models = $this->listModels(self::MODELS);
        // The Live models (the voice conversation) are only on the v1beta API.
        try {
            $known = array_column($models, 'id');
            foreach ($this->listModels(self::BETA_MODELS) as $model) {
                if (GeminiModels::isVoice($model['id']) && !in_array($model['id'], $known, true)) {
                    $models[] = $model;
                }
            }
        } catch (AiFailure $failure) {
            if ($failure->reason === 'stopped') {
                throw $failure;
            }
            error_log('[Foliore] Gemini\'s Live models could not be listed: ' . $failure->reason);
        }
        return $models;
    }

    /**
     * A token for one voice conversation in the browser, with its whole
     * setup locked in it (the model, the voice, the instructions, the
     * tools): the page can start one conversation with it in the next
     * minute, and talk for half an hour.
     *
     * @throws AiFailure
     */
    public function liveToken(array $setup): string
    {
        $answer = $this->send(['uses' => 1, 'bidiGenerateContentSetup' => $setup], self::MAX_BODY_BYTES, self::AUTH_TOKENS);
        $token = is_string($answer['name'] ?? null) ? $answer['name'] : '';
        if ($token === '') {
            throw new AiFailure('request_failed', 'No token for the voice conversation');
        }
        return $token;
    }

    /** @return list<array{id: string, methods: ?list<string>, thinking: ?bool}> @throws AiFailure */
    private function listModels(string $url): array
    {
        $models = [];
        $token = null;
        for ($page = 0; $page < 5; $page++) {
            $answer = $this->send(null, self::MAX_BODY_BYTES, $url . '?pageSize=1000' . ($token === null ? '' : '&pageToken=' . rawurlencode($token)));
            foreach (is_array($answer['models'] ?? null) ? $answer['models'] : [] as $model) {
                if (!is_array($model) || !is_string($model['name'] ?? null)) {
                    continue;
                }
                $methods = is_array($model['supportedGenerationMethods'] ?? null) ? array_values(array_filter($model['supportedGenerationMethods'], 'is_string')) : null;
                $models[] = ['id' => preg_replace('#^models/#', '', $model['name']), 'methods' => $methods,
                    'thinking' => is_bool($model['thinking'] ?? null) ? $model['thinking'] : null];
            }
            $token = is_string($answer['nextPageToken'] ?? null) && $answer['nextPageToken'] !== '' ? $answer['nextPageToken'] : null;
            if ($token === null) {
                break;
            }
        }
        return $models;
    }

    /**
     * One image for the prompt, as JPEG bytes. $options['size'] ("1024x1536")
     * is the size it comes out at; the rest of OpenAI's options are not
     * Gemini's, but its quality is the image's thinking level.
     *
     * @param array<string, string|int> $options
     * @throws AiFailure
     */
    public function image(string $prompt, array $options = []): string
    {
        return $this->draw($prompt, [], $options);
    }

    /**
     * One image for the prompt drawn from another image (JPEG, PNG or WebP
     * bytes), as JPEG bytes.
     *
     * @param array<string, string|int> $options
     * @throws AiFailure
     */
    public function editImage(string $prompt, string $image, array $options = []): string
    {
        return $this->draw($prompt, [$image], $options);
    }

    /**
     * One image for the prompt drawn from several others, as JPEG bytes:
     * the images go with the prompt in the order given.
     *
     * @param list<string> $images
     * @param array<string, string|int> $options
     * @throws AiFailure
     */
    public function editImages(string $prompt, array $images, array $options = []): string
    {
        return $this->draw($prompt, array_values($images), $options);
    }

    /**
     * The proportions and resolution Gemini draws for a size: the closest
     * proportions it has, and the smallest resolution about as large.
     *
     * @return array{0: string, 1: string}
     */
    public static function drawnAs(int $width, int $height): array
    {
        $wanted = $width / max(1, $height);
        $ratio = self::RATIOS[0];
        foreach (self::RATIOS as $candidate) {
            if (abs(log(self::ratioValue($candidate) / $wanted)) < abs(log(self::ratioValue($ratio) / $wanted)) - 1e-9) {
                $ratio = $candidate;
            }
        }
        $size = array_key_last(self::SIZES);
        foreach (self::SIZES as $name => $side) {
            if ($side * $side >= 0.9 * $width * $height) {
                $size = $name;
                break;
            }
        }
        return [$ratio, $size];
    }

    /**
     * Whether an image model draws a cover's proportions as they are
     * (COVER_RATIOS); the others become 2:3.
     */
    public static function drawsRatio(string $ratio): bool
    {
        return in_array($ratio, self::COVER_RATIOS, true);
    }

    /** @param list<string> $images @param array<string, string|int> $options @throws AiFailure */
    private function draw(string $prompt, array $images, array $options): string
    {
        $size = is_string($options['size'] ?? null) && preg_match('/^(\d{2,5})x(\d{2,5})$/', $options['size'], $match) === 1
            ? [(int) $match[1], (int) $match[2]] : array_map('intval', explode('x', self::IMAGE_SIZE));
        [$ratio, $resolution] = self::drawnAs($size[0], $size[1]);
        $quality = is_string($options['quality'] ?? null) ? $options['quality'] : $this->quality;
        $this->lastImage = ['prompt' => $prompt, 'images' => count($images)];
        $input = [['type' => 'text', 'text' => $prompt]];
        foreach ($images as $image) {
            $input[] = self::inline($image);
        }
        for ($retries = 0; ; $retries++) {
            $request = [
                'model' => $this->imageModel,
                'input' => $input,
                'response_format' => ['type' => 'image', 'mime_type' => 'image/jpeg', 'aspect_ratio' => $ratio]
                    + ($this->imageSizes ? ['image_size' => $resolution] : []),
                'store' => false,
            ];
            $level = match ($quality) {
                'low' => 'minimal',
                'medium' => 'medium',
                'high' => 'high',
                default => null,
            };
            if ($level !== null && $this->imageThinking) {
                $request['generation_config'] = ['thinking_level' => $level];
            }
            try {
                $answer = $this->send($request, self::MAX_IMAGE_RESPONSE_BYTES);
                break;
            } catch (AiFailure $failure) {
                $detail = strtolower((string) $failure->detail);
                if ($failure->reason !== 'request_failed' || $retries >= self::MAX_RETRIES) {
                    throw $failure;
                }
                if ($this->imageSizes && str_contains($detail, 'image_size')) {
                    $this->imageSizes = false;
                } elseif ($this->imageThinking && isset($request['generation_config']) && str_contains($detail, 'thinking')) {
                    $this->imageThinking = false;
                } else {
                    throw $failure;
                }
                error_log('[Foliore] Gemini image again, adjusted: ' . $failure->detail);
            }
        }
        $bytes = null;
        $said = '';
        foreach (self::steps($answer) as $step) {
            if (($step['type'] ?? null) !== 'model_output') {
                continue;
            }
            foreach (is_array($step['content'] ?? null) ? $step['content'] : [] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? null) === 'image' && is_string($part['data'] ?? null)) {
                    $decoded = base64_decode($part['data'], true);
                    $bytes = is_string($decoded) && $decoded !== '' ? $decoded : $bytes;
                } elseif (($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                    $said .= $part['text'];
                }
            }
        }
        if ($bytes === null) {
            $said = trim($said);
            throw new AiFailure('request_failed', $said === '' ? 'Gemini drew no image.' : 'Gemini drew no image: ' . mb_substr($said, 0, 400));
        }
        return self::fitted($bytes, $size[0], $size[1]);
    }

    /**
     * The image at exactly the size asked for: when Gemini drew other
     * proportions (it has fewer), the middle of it is kept, then it is
     * scaled. As it came when PHP can't (no GD).
     */
    private static function fitted(string $bytes, int $width, int $height): string
    {
        if (!function_exists('imagecreatefromstring')) {
            return $bytes;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return $bytes;
        }
        $drawnWidth = imagesx($image);
        $drawnHeight = imagesy($image);
        if ($drawnWidth === $width && $drawnHeight === $height) {
            return $bytes;
        }
        [$x, $y, $cropWidth, $cropHeight] = [0, 0, $drawnWidth, $drawnHeight];
        $wanted = $width / $height;
        if (abs(($drawnWidth / $drawnHeight) / $wanted - 1) > 0.01) {
            if ($drawnWidth / $drawnHeight > $wanted) {
                $cropWidth = (int) round($drawnHeight * $wanted);
                $x = intdiv($drawnWidth - $cropWidth, 2);
            } else {
                $cropHeight = (int) round($drawnWidth / $wanted);
                $y = intdiv($drawnHeight - $cropHeight, 2);
            }
        }
        $canvas = imagecreatetruecolor($width, $height);
        imagecopyresampled($canvas, $image, 0, 0, $x, $y, $width, $height, $cropWidth, $cropHeight);
        ob_start();
        imagejpeg($canvas, null, 92);
        $jpeg = (string) ob_get_clean();
        return $jpeg === '' ? $bytes : $jpeg;
    }

    /** An image to send with the prompt: as it is, or a JPEG of at most IMAGE_EDGE pixels when it is large. */
    private static function inline(string $bytes, ?string $resolution = null): array
    {
        $size = @getimagesizefromstring($bytes);
        $type = $size === false ? 'image/jpeg' : image_type_to_mime_type($size[2]);
        if (strlen($bytes) > self::MAX_IMAGE_BYTES || !in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $smaller = self::shrink($bytes, self::IMAGE_EDGE);
            if ($smaller !== null) {
                [$type, $bytes] = ['image/jpeg', $smaller];
            }
        }
        return ['type' => 'image', 'data' => base64_encode($bytes), 'mime_type' => $type] + ($resolution === null ? [] : ['resolution' => $resolution]);
    }

    /** The image as a JPEG at most $edge pixels on its longer side, or null when PHP can't (no GD). */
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
        $canvas = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, imagesx($canvas), imagesy($canvas), $width, $height);
        ob_start();
        imagejpeg($canvas, null, 90);
        $jpeg = (string) ob_get_clean();
        return $jpeg === '' ? null : $jpeg;
    }

    private static function ratioValue(string $ratio): float
    {
        [$width, $height] = array_map('floatval', explode(':', $ratio));
        return $width / $height;
    }

    /** The interaction for a Responses request: the instructions, the conversation, the answer's schema, Google Search, the thinking. */
    private function request(array $body): array
    {
        $request = ['model' => $this->writing];
        $instructions = is_string($body['instructions'] ?? null) ? trim($body['instructions']) : '';
        if ($instructions !== '') {
            $request['system_instruction'] = $instructions;
        }
        $request['input'] = self::input($body['input'] ?? '');
        $request['tools'] = [];
        foreach (is_array($body['tools'] ?? null) ? $body['tools'] : [] as $tool) {
            $type = is_array($tool) ? ($tool['type'] ?? null) : null;
            if ($type === 'web_search') {
                // Gemini checks facts on Google as OpenAI's model does on the web, and can read a page it found.
                array_push($request['tools'], ['type' => 'google_search'], ['type' => 'url_context']);
            } elseif ($type === 'function') {
                // A tool the page runs (BookChat's): the same JSON schema.
                $request['tools'][] = ['type' => 'function', 'name' => $tool['name'], 'description' => $tool['description'] ?? '', 'parameters' => $tool['parameters']];
            } elseif ($type !== null) {
                throw new \LogicException('Gemini takes no ' . $type . ' tool here.');
            }
        }
        if (($request['tools'] ?? []) === []) {
            unset($request['tools']);
        }
        $format = is_array($body['text']['format'] ?? null) ? $body['text']['format'] : null;
        if ($format !== null && ($format['type'] ?? null) === 'json_schema' && is_array($format['schema'] ?? null)) {
            $request['response_format'] = ['type' => 'text', 'mime_type' => 'application/json', 'schema' => $format['schema']];
        }
        if ($this->effort !== null) {
            $request['generation_config'] = ['thinking_level' => $this->effort];
        }
        if (($body['tool_choice'] ?? null) === 'none' && isset($request['tools'])) {
            // The model has looked enough: it answers with what it has.
            $request['generation_config']['tool_choice'] = 'none';
        }
        // Nothing is kept at Google beyond the answer (an interaction is otherwise kept 55 days).
        $request['store'] = false;
        return $request;
    }

    /**
     * The conversation as steps: the reader's turns and the model's, text
     * and images, two turns of one side in a row made one, starting and
     * ending with the reader.
     *
     * @return list<array{type: string, content: list<array>}>
     */
    private static function input(mixed $input): array
    {
        $items = is_string($input) ? [['role' => 'user', 'content' => $input]] : (is_array($input) ? $input : []);
        $steps = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = $item['type'] ?? 'message';
            if ($kind === 'function_call') {
                $arguments = json_decode((string) ($item['arguments'] ?? '{}'), true);
                $steps[] = ['type' => 'function_call', 'id' => (string) $item['call_id'], 'name' => (string) $item['name'],
                    'arguments' => is_array($arguments) && $arguments !== [] ? $arguments : new \stdClass()];
                continue;
            }
            if ($kind === 'function_call_output') {
                $steps[] = ['type' => 'function_result', 'call_id' => (string) $item['call_id'], 'result' => (string) ($item['output'] ?? '')];
                continue;
            }
            if ($kind === 'reasoning') {
                // Gemini's own thinking goes back as it came; another provider's is left out.
                $secret = (string) ($item['encrypted_content'] ?? '');
                $thought = str_starts_with($secret, self::THOUGHT) ? json_decode((string) base64_decode(substr($secret, strlen(self::THOUGHT)), true), true) : null;
                if (is_array($thought) && ($thought['type'] ?? null) === 'thought' && is_string($thought['signature'] ?? null)) {
                    $steps[] = ['type' => 'thought', 'signature' => $thought['signature']];
                }
                continue;
            }
            if ($kind !== 'message') {
                throw new \LogicException('Gemini takes no ' . $kind . ' items here.');
            }
            $type = ($item['role'] ?? 'user') === 'assistant' ? 'model_output' : 'user_input';
            $content = self::content($item['content'] ?? '', $type === 'user_input');
            if ($content === []) {
                continue;
            }
            $last = count($steps) - 1;
            if ($last >= 0 && $steps[$last]['type'] === $type) {
                $steps[$last]['content'] = [...$steps[$last]['content'], ...$content];
            } else {
                $steps[] = ['type' => $type, 'content' => $content];
            }
        }
        // The person speaks first (a conversation the AI opened starts with a word of theirs)…
        if ($steps !== [] && $steps[0]['type'] === 'model_output') {
            array_unshift($steps, ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'Begin.']]]);
        }
        // …and an answer of its own is never the last word; the tools' answers are, until it answers.
        $last = $steps === [] ? null : $steps[count($steps) - 1]['type'];
        if ($last === null || $last === 'model_output' || $last === 'thought') {
            $steps[] = ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => $last === null ? 'Begin.' : 'Go on.']]];
        }
        return $steps;
    }

    /** @return list<array> the text and images of one turn, without empty text; images only from the reader */
    private static function content(mixed $content, bool $reader): array
    {
        if (is_string($content)) {
            return trim($content) === '' ? [] : [['type' => 'text', 'text' => $content]];
        }
        $parts = [];
        foreach (is_array($content) ? $content : [] as $part) {
            $type = is_array($part) ? ($part['type'] ?? null) : null;
            if (in_array($type, ['input_text', 'output_text', 'text'], true) && is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                $parts[] = ['type' => 'text', 'text' => $part['text']];
            } elseif ($reader && $type === 'input_image' && is_string($part['image_url'] ?? null)
                && preg_match('#^data:image/[a-z]+;base64,(.+)$#s', $part['image_url'], $match) === 1) {
                $bytes = base64_decode($match[1], true);
                if (is_string($bytes) && $bytes !== '') {
                    $detail = $part['detail'] ?? 'auto';
                    $parts[] = self::inline($bytes, $detail === 'low' ? 'low' : ($detail === 'high' ? 'high' : null));
                }
            }
        }
        return $parts;
    }

    /** @return list<array> the answer's steps */
    private static function steps(array $answer): array
    {
        return is_array($answer['steps'] ?? null) ? array_values(array_filter($answer['steps'], 'is_array')) : [];
    }

    /**
     * The answer: the text after the last search or page read (Gemini may
     * write a few words before it searches), its pieces joined.
     */
    private static function answerText(array $steps): ?string
    {
        $text = '';
        $all = '';
        foreach ($steps as $step) {
            $type = $step['type'] ?? null;
            if ($type === 'model_output') {
                foreach (is_array($step['content'] ?? null) ? $step['content'] : [] as $part) {
                    if (is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                        $text .= $part['text'];
                        $all .= $part['text'];
                    }
                }
            } elseif (in_array($type, self::NOT_ANSWER, true)) {
                $text = '';
            }
        }
        $text = trim($text) !== '' ? $text : $all;
        return trim($text) === '' ? null : $text;
    }

    /**
     * Sends a request (or, with $url and no body, a GET) and gives back the
     * finished interaction; when the API refuses a setting this model does
     * not take (the page reader, a structured answer with Google Search,
     * the thinking level), sends it again without it.
     *
     * @throws AiFailure
     */
    private function send(?array $request, int $maxBytes, string $url = self::INTERACTIONS): array
    {
        if ($request === null || $url !== self::INTERACTIONS || isset($request['response_format']['type']) && $request['response_format']['type'] === 'image') {
            return $this->finished($this->call($url, $request, $maxBytes));
        }
        for ($retries = 0; ; $retries++) {
            $sent = $request;
            if (!$this->thinking) {
                unset($sent['generation_config']);
            }
            if (!$this->urlContext && isset($sent['tools'])) {
                $sent['tools'] = array_values(array_filter($sent['tools'], static fn (array $tool): bool => $tool['type'] !== 'url_context'));
            }
            try {
                return $this->finished($this->call($url, $sent, $maxBytes));
            } catch (AiFailure $failure) {
                $detail = strtolower((string) $failure->detail);
                if ($failure->reason !== 'request_failed' || $retries >= self::MAX_RETRIES || !$this->adjust($request, $detail)) {
                    throw $failure;
                }
                error_log('[Foliore] Gemini request again, adjusted: ' . $failure->detail);
            }
        }
    }

    /** Takes out of the request what the API's error refused; false when nothing fits it. */
    private function adjust(array &$request, string $detail): bool
    {
        if ($this->urlContext && isset($request['tools']) && str_contains($detail, 'url_context')) {
            $this->urlContext = false;
            return true;
        }
        if (isset($request['response_format']) && (str_contains($detail, 'schema') || str_contains($detail, 'response_format')
            || str_contains($detail, 'mime_type') || str_contains($detail, 'structured'))) {
            // The answer's form goes in the instructions instead, and AiService reads the JSON from the text.
            $schema = json_encode($request['response_format']['schema'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            unset($request['response_format']);
            $request['system_instruction'] = trim(($request['system_instruction'] ?? '') . "\n\n"
                . 'Answer with a single JSON object, and nothing else, that matches this JSON schema: ' . $schema);
            return true;
        }
        if ($this->thinking && isset($request['generation_config']) && str_contains($detail, 'thinking')) {
            $this->thinking = false;
            return true;
        }
        return false;
    }

    /**
     * The interaction once it finished: an answer cut short, refused or
     * failed is a failure.
     *
     * @throws AiFailure
     */
    private function finished(array $answer): array
    {
        if (!isset($answer['status'])) {
            // The Models API's list.
            return $answer;
        }
        $status = $answer['status'];
        if ($status === 'completed') {
            return $answer;
        }
        if ($status === 'incomplete' || $status === 'requires_continuation') {
            throw new AiFailure('request_failed', 'The answer from Gemini was cut off.');
        }
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $message = is_string($error['message'] ?? null) ? $error['message'] : 'Gemini did not finish (' . (is_string($status) ? $status : '?') . ').';
        throw new AiFailure('request_failed', mb_substr(trim($message), 0, 500));
    }

    /** @throws AiFailure */
    private function call(string $url, ?array $body, int $maxBytes): array
    {
        $payload = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // A stopped job asks nothing more, and keeps nothing it was answered.
        if (!Heartbeat::tick()) {
            throw AiFailure::stopped();
        }
        ['status' => $status, 'body' => $text] = $this->post !== null
            ? ($this->post)($url, $this->apiKey, $payload, $maxBytes)
            : AiHttp::request($url, ['x-goog-api-key: ' . $this->apiKey], $payload, $maxBytes, 'Google');
        if (!Heartbeat::tick()) {
            throw AiFailure::stopped();
        }
        if ($status < 200 || $status > 299) {
            throw AiFailure::fromGemini($status, $text);
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new AiFailure('request_failed', 'Unreadable answer from Google');
        }
        return $decoded;
    }
}

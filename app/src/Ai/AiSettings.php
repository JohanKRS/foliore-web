<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Security\LibraryKey;
use Foliore\Storage\Settings;

/**
 * The optional OpenAI and Anthropic API keys (AiPreferenceRepository in the
 * app), sealed with the library's public key like the SMTP password, so
 * they only open while someone is signed in, and the models of each use.
 * The covers' text (their research, plan, prompts and review) and the
 * book's details are written by OpenAI or by Claude, as chosen; the covers
 * are drawn, and the reader's conversations held, by OpenAI.
 */
final class AiSettings
{
    private const API_KEY = 'ai.openai.apiKey';
    private const ANTHROPIC_KEY = 'ai.anthropic.apiKey';
    public const PROVIDERS = ['openai', 'anthropic'];
    /** Which provider writes the covers' text and the book's details; none saved means OpenAI's when its key is there. */
    private const COVERS_PROVIDER = 'ai.coversProvider';
    private const METADATA_PROVIDER = 'ai.metadataProvider';
    /** The Claude model of each, kept apart from OpenAI's so switching back keeps both; none saved means the newest. */
    private const CLAUDE_COVERS_MODEL = 'ai.claude.coversModel';
    private const CLAUDE_METADATA_MODEL = 'ai.claude.metadataModel';
    /** The Anthropic key's models as last listed: {"at": ms, "models": [...]}. */
    private const CLAUDE_MODEL_LIST = 'ai.claude.modelList';
    private const TEXT_LANGUAGE = 'ai.textLanguage';
    /** Tags and the About text in each book's own language, or in the language Foliore is shown in. */
    public const TEXT_LANGUAGES = ['book', 'app'];
    /** The chosen models; none saved means the newest the key lists. The text model and effort are the covers'. */
    private const TEXT_MODEL = 'ai.textModel';
    private const TEXT_EFFORT = 'ai.textEffort';
    private const IMAGE_MODEL = 'ai.imageModel';
    private const IMAGE_QUALITY = 'ai.imageQuality';
    /** The text model and effort of the book's details; none saved means the covers'. */
    private const METADATA_MODEL = 'ai.metadataModel';
    private const METADATA_EFFORT = 'ai.metadataEffort';
    /** The text model and effort of the conversation in the reader; none saved means the newest, at a low effort, for quick answers. */
    private const CHAT_MODEL = 'ai.chatModel';
    private const CHAT_EFFORT = 'ai.chatEffort';
    public const CHAT_DEFAULT_EFFORT = 'low';
    /** The voice conversation: its model (none saved means the newest), the language it speaks ('' the page's, 'book' the book's, or a BCP 47 tag) and its voice. */
    private const VOICE_MODEL = 'ai.voiceModel';
    private const VOICE_LANGUAGE = 'ai.voiceLanguage';
    private const VOICE = 'ai.voice';
    /** The Realtime API's voices, its newest first. */
    public const VOICES = ['marin', 'cedar', 'alloy', 'ash', 'ballad', 'coral', 'echo', 'sage', 'shimmer', 'verse'];
    /** What each use of the AI writes its text with: the covers (and finding them), the book's details, the conversation in the reader. */
    public const USES = ['covers', 'metadata', 'chat'];
    /** The key's models as last listed: {"at": ms, "text": [...], "image": [...]}. */
    private const MODEL_LIST = 'ai.modelList';

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * What the page shows and sends: which keys are saved, the provider and
     * models chosen (null for the newest) and the ones in use as last
     * listed, for each use.
     *
     * @return array{hasApiKey: bool, imageAnySize: ?bool, textLanguage: string, textModel: ?string, textEffort: string, imageModel: ?string, imageQuality: string,
     *   metadataModel: ?string, metadataEffort: string, chatModel: ?string, chatEffort: string, voiceModel: ?string, voiceLanguage: string, voice: string,
     *   inUse: array{text: ?string, image: ?string, reasoning: bool, metadata: ?string, metadataReasoning: bool, chat: ?string, chatReasoning: bool, voice: ?string}}
     */
    public function status(): array
    {
        $models = $this->models();
        $list = $this->modelList(PHP_INT_MAX, 0);
        $newest = static fn (string $kind): ?string => $list === null ? null : AiModels::newest($list[$kind] ?? []);
        $covers = $this->inUse('covers');
        $metadata = $this->inUse('metadata');
        $chat = $models['chatModel'] ?? $newest('text');
        $openAi = $this->hasKey('openai');
        $anthropic = $this->hasKey('anthropic');
        $image = $models['imageModel'] ?? $newest('image');
        return [
            'hasApiKey' => $openAi || $anthropic,
            'hasOpenAiKey' => $openAi,
            'hasAnthropicKey' => $anthropic,
            // Whether the image model in use draws covers in any proportions (AiModels::anySize); null while no list says which it is.
            'imageAnySize' => $image === null ? null : AiModels::anySize($image),
            'textLanguage' => $this->textLanguage(),
        ] + $models + [
            'inUse' => [
                'text' => $covers['model'],
                'textProvider' => $covers['provider'],
                'image' => $image,
                'reasoning' => $covers['reasoning'],
                'metadata' => $metadata['model'],
                'metadataProvider' => $metadata['provider'],
                'metadataReasoning' => $metadata['reasoning'],
                'chat' => $chat,
                'chatReasoning' => $chat === null || AiModels::reasons($chat),
                'voice' => $models['voiceModel'] ?? $newest('voice'),
            ],
        ];
    }

    /**
     * The provider and text model one use ('covers' or 'metadata') writes
     * with, as last listed (null when no list says which is the newest),
     * and whether it takes an effort.
     *
     * @return array{provider: string, model: ?string, reasoning: bool}
     */
    public function inUse(string $use): array
    {
        $usage = $this->forUse($use);
        if ($usage['provider'] === 'anthropic') {
            $list = $this->claudeModelList(PHP_INT_MAX, 0) ?? [];
            $model = $usage['model'] ?? ClaudeModels::newest($list);
            $listed = array_values(array_filter($list, static fn (array $choice): bool => $choice['id'] === $model))[0] ?? null;
            return ['provider' => 'anthropic', 'model' => $model, 'reasoning' => $listed === null || ($listed['reasoning'] ?? true)];
        }
        $list = $this->modelList(PHP_INT_MAX, 0);
        $model = $usage['model'] ?? ($list === null ? null : AiModels::newest($list['text'] ?? []));
        return ['provider' => 'openai', 'model' => $model, 'reasoning' => $model === null || AiModels::reasons($model)];
    }

    /**
     * @return array{textModel: ?string, textEffort: string, imageModel: ?string, imageQuality: string, metadataModel: ?string, metadataEffort: string,
     *   chatModel: ?string, chatEffort: string, voiceModel: ?string, voiceLanguage: string, voice: string, coversProvider: string, metadataProvider: string,
     *   claudeCoversModel: ?string, claudeMetadataModel: ?string}
     */
    public function models(): array
    {
        $model = function (string $setting): ?string {
            $value = $this->settings->get($setting);
            return $value !== null && AiModels::validId($value) ? $value : null;
        };
        $effort = function (string $setting): ?string {
            $value = $this->settings->get($setting);
            return in_array($value, AiModels::EFFORTS, true) ? $value : null;
        };
        $quality = $this->settings->get(self::IMAGE_QUALITY);
        $language = (string) $this->settings->get(self::VOICE_LANGUAGE);
        $voice = $this->settings->get(self::VOICE);
        $textEffort = $effort(self::TEXT_EFFORT) ?? AiModels::DEFAULT_EFFORT;
        return [
            'textModel' => $model(self::TEXT_MODEL),
            'textEffort' => $textEffort,
            'imageModel' => $model(self::IMAGE_MODEL),
            'imageQuality' => in_array($quality, AiModels::QUALITIES, true) ? $quality : AiModels::DEFAULT_QUALITY,
            // Chosen before each use had its own: the book's details keep the covers' choice until one is made for them ("" is the newest).
            'metadataModel' => $this->settings->get(self::METADATA_MODEL) === null ? $model(self::TEXT_MODEL) : $model(self::METADATA_MODEL),
            'metadataEffort' => $effort(self::METADATA_EFFORT) ?? $textEffort,
            'chatModel' => $model(self::CHAT_MODEL),
            'chatEffort' => $effort(self::CHAT_EFFORT) ?? self::CHAT_DEFAULT_EFFORT,
            'voiceModel' => $model(self::VOICE_MODEL),
            'voiceLanguage' => self::validVoiceLanguage($language) ? $language : '',
            'voice' => in_array($voice, self::VOICES, true) ? $voice : self::VOICES[0],
            'coversProvider' => $this->provider('covers'),
            'metadataProvider' => $this->provider('metadata'),
            'claudeCoversModel' => $model(self::CLAUDE_COVERS_MODEL),
            'claudeMetadataModel' => $model(self::CLAUDE_METADATA_MODEL),
        ];
    }

    /**
     * Who writes one use's text: the provider chosen while its key is
     * there, or else the one whose key is; OpenAI when none is chosen and
     * both are there, as before Anthropic's key could be added. The
     * conversation in the reader is OpenAI's only.
     */
    public function provider(string $use): string
    {
        if ($use !== 'covers' && $use !== 'metadata') {
            return 'openai';
        }
        $chosen = $this->settings->get($use === 'covers' ? self::COVERS_PROVIDER : self::METADATA_PROVIDER);
        if (in_array($chosen, self::PROVIDERS, true) && $this->hasKey($chosen)) {
            return $chosen;
        }
        return !$this->hasKey('openai') && $this->hasKey('anthropic') ? 'anthropic' : 'openai';
    }

    /**
     * The provider, its text model (null for the newest) and the effort of
     * one use: 'covers', 'metadata' or 'chat'.
     *
     * @return array{provider: string, model: ?string, effort: string}
     */
    public function forUse(string $use): array
    {
        $models = $this->models();
        $provider = $this->provider($use);
        $claude = $provider === 'anthropic';
        return ['provider' => $provider] + match ($use) {
            'metadata' => ['model' => $claude ? $models['claudeMetadataModel'] : $models['metadataModel'], 'effort' => $models['metadataEffort']],
            'chat' => ['model' => $models['chatModel'], 'effort' => $models['chatEffort']],
            default => ['model' => $claude ? $models['claudeCoversModel'] : $models['textModel'], 'effort' => $models['textEffort']],
        };
    }

    /** '' (the page's language), 'book' (the book's) or a BCP 47 tag such as "pt-BR". */
    public static function validVoiceLanguage(string $value): bool
    {
        return $value === '' || $value === 'book' || preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8}){0,2}$/', $value) === 1;
    }

    /**
     * Saves the choices given; a model of null or "" goes back to the newest.
     * False when a value is not one Foliore can send.
     */
    public function saveModels(array $data): bool
    {
        $changes = [];
        $models = ['textModel' => self::TEXT_MODEL, 'imageModel' => self::IMAGE_MODEL, 'metadataModel' => self::METADATA_MODEL,
            'chatModel' => self::CHAT_MODEL, 'voiceModel' => self::VOICE_MODEL, 'claudeCoversModel' => self::CLAUDE_COVERS_MODEL,
            'claudeMetadataModel' => self::CLAUDE_METADATA_MODEL];
        foreach ($models as $field => $setting) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if ($value !== null && !is_string($value) || is_string($value) && $value !== '' && !AiModels::validId($value)) {
                return false;
            }
            // The newest for the book's details is saved, or they would follow the covers' choice again.
            $changes[$setting] = $value === '' || $value === null ? ($setting === self::METADATA_MODEL ? '' : null) : $value;
        }
        $choices = ['textEffort' => [self::TEXT_EFFORT, AiModels::EFFORTS], 'imageQuality' => [self::IMAGE_QUALITY, AiModels::QUALITIES],
            'metadataEffort' => [self::METADATA_EFFORT, AiModels::EFFORTS], 'chatEffort' => [self::CHAT_EFFORT, AiModels::EFFORTS], 'voice' => [self::VOICE, self::VOICES],
            'coversProvider' => [self::COVERS_PROVIDER, self::PROVIDERS], 'metadataProvider' => [self::METADATA_PROVIDER, self::PROVIDERS]];
        foreach ($choices as $field => [$setting, $allowed]) {
            if (array_key_exists($field, $data)) {
                if (!in_array($data[$field], $allowed, true)) {
                    return false;
                }
                $changes[$setting] = $data[$field];
            }
        }
        if (array_key_exists('voiceLanguage', $data)) {
            if (!is_string($data['voiceLanguage']) || !self::validVoiceLanguage($data['voiceLanguage'])) {
                return false;
            }
            $changes[self::VOICE_LANGUAGE] = $data['voiceLanguage'] === '' ? null : $data['voiceLanguage'];
        }
        foreach ($changes as $setting => $value) {
            if ($value === null) {
                $this->settings->delete($setting);
            } else {
                $this->settings->set($setting, $value);
            }
        }
        return true;
    }

    /**
     * The key's models as last listed, when listed less than $maxAge ms ago.
     *
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>, voice: list<array{id: string}>}|null
     */
    public function modelList(int $maxAge, int $now): ?array
    {
        $saved = json_decode((string) $this->settings->get(self::MODEL_LIST), true);
        if (!is_array($saved) || !is_int($saved['at'] ?? null) || !is_array($saved['text'] ?? null) || !is_array($saved['image'] ?? null)) {
            return null;
        }
        // A list kept before the voice models were listed has none.
        $list = static fn (string $kind): array => is_array($saved[$kind] ?? null) ? $saved[$kind] : [];
        return $now - $saved['at'] <= $maxAge ? ['text' => $saved['text'], 'image' => $saved['image'], 'voice' => $list('voice'),
            'transcribe' => $list('transcribe')] : null;
    }

    public function saveModelList(array $choices, int $now): void
    {
        $this->settings->set(self::MODEL_LIST, json_encode(['at' => $now, 'text' => $choices['text'], 'image' => $choices['image'], 'voice' => $choices['voice'] ?? [],
            'transcribe' => $choices['transcribe'] ?? []], JSON_THROW_ON_ERROR));
    }

    /**
     * The Anthropic key's models as last listed (ClaudeModels::choices), when
     * listed less than $maxAge ms ago.
     *
     * @return list<array{id: string, reasoning: bool, adaptive: bool}>|null
     */
    public function claudeModelList(int $maxAge, int $now): ?array
    {
        $saved = json_decode((string) $this->settings->get(self::CLAUDE_MODEL_LIST), true);
        if (!is_array($saved) || !is_int($saved['at'] ?? null) || !is_array($saved['models'] ?? null)) {
            return null;
        }
        return $now - $saved['at'] <= $maxAge ? $saved['models'] : null;
    }

    /** @param list<array{id: string, reasoning: bool, adaptive: bool}> $choices */
    public function saveClaudeModelList(array $choices, int $now): void
    {
        $this->settings->set(self::CLAUDE_MODEL_LIST, json_encode(['at' => $now, 'models' => $choices], JSON_THROW_ON_ERROR));
    }

    /** 'book' (the default) or 'app'. */
    public function textLanguage(): string
    {
        $value = $this->settings->get(self::TEXT_LANGUAGE);
        return in_array($value, self::TEXT_LANGUAGES, true) ? $value : 'book';
    }

    public function saveTextLanguage(string $value): bool
    {
        if (!in_array($value, self::TEXT_LANGUAGES, true)) {
            return false;
        }
        $this->settings->set(self::TEXT_LANGUAGE, $value);
        return true;
    }

    /** Printable ASCII without spaces, as OpenAI's and Anthropic's keys are. */
    public static function validKey(string $key): bool
    {
        return strlen($key) >= 8 && strlen($key) <= 512 && preg_match('/^[\x21-\x7E]+$/', $key) === 1;
    }

    /** Whether a key of the provider ('openai' or 'anthropic') is saved. */
    public function hasKey(string $provider): bool
    {
        return $this->settings->get($provider === 'anthropic' ? self::ANTHROPIC_KEY : self::API_KEY) !== null;
    }

    public function saveApiKey(string $apiKey, string $publicKey, string $provider = 'openai'): bool
    {
        $clean = trim($apiKey);
        if (!self::validKey($clean)) {
            return false;
        }
        $anthropic = $provider === 'anthropic';
        $this->settings->set($anthropic ? self::ANTHROPIC_KEY : self::API_KEY, base64_encode(sodium_crypto_box_seal($clean, $publicKey)));
        $this->settings->delete($anthropic ? self::CLAUDE_MODEL_LIST : self::MODEL_LIST);
        return true;
    }

    public function clearApiKey(string $provider = 'openai'): void
    {
        $anthropic = $provider === 'anthropic';
        $this->settings->delete($anthropic ? self::ANTHROPIC_KEY : self::API_KEY);
        // Another key may list other models.
        $this->settings->delete($anthropic ? self::CLAUDE_MODEL_LIST : self::MODEL_LIST);
    }

    /** The provider's key ('openai' or 'anthropic'), or null when there is none or it does not open. */
    public function apiKey(LibraryKey $key, string $provider = 'openai'): ?string
    {
        $sealed = $this->settings->get($provider === 'anthropic' ? self::ANTHROPIC_KEY : self::API_KEY);
        $raw = $sealed === null ? false : base64_decode($sealed, true);
        $apiKey = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        return is_string($apiKey) ? $apiKey : null;
    }
}

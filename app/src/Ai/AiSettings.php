<?php

declare(strict_types=1);

namespace Foliore\Ai;

use Foliore\Security\LibraryKey;
use Foliore\Storage\Settings;

/**
 * The optional OpenAI API key (AiPreferenceRepository in the app), sealed
 * with the library's public key like the SMTP password, so it only opens
 * while someone is signed in.
 */
final class AiSettings
{
    private const API_KEY = 'ai.openai.apiKey';
    private const TEXT_LANGUAGE = 'ai.textLanguage';
    /** Tags and the About text in each book's own language, or in the language Foliore is shown in. */
    public const TEXT_LANGUAGES = ['book', 'app'];
    /** The chosen models; none saved means the newest the key lists. */
    private const TEXT_MODEL = 'ai.textModel';
    private const TEXT_EFFORT = 'ai.textEffort';
    private const IMAGE_MODEL = 'ai.imageModel';
    private const IMAGE_QUALITY = 'ai.imageQuality';
    /** The key's models as last listed: {"at": ms, "text": [...], "image": [...]}. */
    private const MODEL_LIST = 'ai.modelList';

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * What the page shows and sends: the models chosen (null for the
     * newest), the ones in use as last listed, and how many books a batch
     * request takes with them.
     *
     * @return array{hasApiKey: bool, textLanguage: string, textModel: ?string, textEffort: string, imageModel: ?string, imageQuality: string, inUse: array{text: ?string, image: ?string, reasoning: bool}, batchBooks: int}
     */
    public function status(): array
    {
        $models = $this->models();
        $list = $this->modelList(PHP_INT_MAX, 0);
        $text = $models['textModel'] ?? ($list === null ? null : AiModels::newest($list['text']));
        $reasoning = $text === null || AiModels::reasons($text);
        return [
            'hasApiKey' => $this->settings->get(self::API_KEY) !== null,
            'textLanguage' => $this->textLanguage(),
        ] + $models + [
            'inUse' => [
                'text' => $text,
                'image' => $models['imageModel'] ?? ($list === null ? null : AiModels::newest($list['image'])),
                'reasoning' => $reasoning,
            ],
            'batchBooks' => AiModels::batchBooks($models['textEffort'], $reasoning),
        ];
    }

    /** @return array{textModel: ?string, textEffort: string, imageModel: ?string, imageQuality: string} */
    public function models(): array
    {
        $text = $this->settings->get(self::TEXT_MODEL);
        $effort = $this->settings->get(self::TEXT_EFFORT);
        $image = $this->settings->get(self::IMAGE_MODEL);
        $quality = $this->settings->get(self::IMAGE_QUALITY);
        return [
            'textModel' => $text !== null && AiModels::validId($text) ? $text : null,
            'textEffort' => in_array($effort, AiModels::EFFORTS, true) ? $effort : AiModels::DEFAULT_EFFORT,
            'imageModel' => $image !== null && AiModels::validId($image) ? $image : null,
            'imageQuality' => in_array($quality, AiModels::QUALITIES, true) ? $quality : AiModels::DEFAULT_QUALITY,
        ];
    }

    /**
     * Saves the choices given; a model of null or "" goes back to the newest.
     * False when a value is not one Foliore can send.
     */
    public function saveModels(array $data): bool
    {
        $changes = [];
        foreach (['textModel' => self::TEXT_MODEL, 'imageModel' => self::IMAGE_MODEL] as $field => $setting) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if ($value !== null && !is_string($value) || is_string($value) && $value !== '' && !AiModels::validId($value)) {
                return false;
            }
            $changes[$setting] = $value === '' ? null : $value;
        }
        foreach (['textEffort' => [self::TEXT_EFFORT, AiModels::EFFORTS], 'imageQuality' => [self::IMAGE_QUALITY, AiModels::QUALITIES]] as $field => [$setting, $allowed]) {
            if (array_key_exists($field, $data)) {
                if (!in_array($data[$field], $allowed, true)) {
                    return false;
                }
                $changes[$setting] = $data[$field];
            }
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
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>}|null
     */
    public function modelList(int $maxAge, int $now): ?array
    {
        $saved = json_decode((string) $this->settings->get(self::MODEL_LIST), true);
        if (!is_array($saved) || !is_int($saved['at'] ?? null) || !is_array($saved['text'] ?? null) || !is_array($saved['image'] ?? null)) {
            return null;
        }
        return $now - $saved['at'] <= $maxAge ? ['text' => $saved['text'], 'image' => $saved['image']] : null;
    }

    public function saveModelList(array $choices, int $now): void
    {
        $this->settings->set(self::MODEL_LIST, json_encode(['at' => $now, 'text' => $choices['text'], 'image' => $choices['image']], JSON_THROW_ON_ERROR));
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

    /** Printable ASCII without spaces, as OpenAI's keys are. */
    public static function validKey(string $key): bool
    {
        return strlen($key) >= 8 && strlen($key) <= 512 && preg_match('/^[\x21-\x7E]+$/', $key) === 1;
    }

    public function saveApiKey(string $apiKey, string $publicKey): bool
    {
        $clean = trim($apiKey);
        if (!self::validKey($clean)) {
            return false;
        }
        $this->settings->set(self::API_KEY, base64_encode(sodium_crypto_box_seal($clean, $publicKey)));
        $this->settings->delete(self::MODEL_LIST);
        return true;
    }

    public function clearApiKey(): void
    {
        $this->settings->delete(self::API_KEY);
        // Another key may list other models.
        $this->settings->delete(self::MODEL_LIST);
    }

    /** The key, or null when there is none or it does not open. */
    public function apiKey(LibraryKey $key): ?string
    {
        $sealed = $this->settings->get(self::API_KEY);
        $raw = $sealed === null ? false : base64_decode($sealed, true);
        $apiKey = $raw === false ? false : sodium_crypto_box_seal_open($raw, $key->keypair());
        return is_string($apiKey) ? $apiKey : null;
    }
}

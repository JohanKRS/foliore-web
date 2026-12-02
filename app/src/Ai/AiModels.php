<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * Which OpenAI models write the text and draw the covers. The choices come
 * from the models the person's API key lists, so a new model shows up
 * without a new Foliore; "newest" picks the latest of each family when the
 * request is made.
 */
final class AiModels
{
    /** How hard a reasoning model thinks: longer, and dearer, but better text. */
    public const EFFORTS = ['low', 'medium', 'high'];
    public const DEFAULT_EFFORT = 'medium';
    /** The Images API's quality; auto lets the model choose. */
    public const QUALITIES = ['auto', 'low', 'medium', 'high'];
    public const DEFAULT_QUALITY = 'auto';
    /**
     * Only when the key cannot list its models (a key restricted to some
     * endpoints): the models Foliore was last tested with.
     */
    public const FALLBACK_TEXT = 'gpt-5.5';
    public const FALLBACK_IMAGE = 'gpt-image-1.5';

    /**
     * The tiers of OpenAI's general-purpose models, best first: a bare
     * version ("gpt-5.5"), or a version and one of these words
     * ("gpt-6.2-astra", "gpt-image-2.6-flare"). Any other word is a model
     * for one field (health, finance, cyber, code, voice…), which the
     * lists leave out.
     */
    private const TIERS = ['' => 0, 'astra' => 0, 'sunburst' => 0, 'sol' => 1, 'flare' => 1, 'terra' => 2, 'luna' => 3, 'mini' => 4];
    /** Only when the key lists no model of a known tier: models that can't write the book's details with web search and a JSON answer. */
    private const NOT_TEXT = ['image', 'audio', 'realtime', 'tts', 'transcribe', 'search', 'embedding', 'moderation',
        'codex', 'instruct', 'deep-research', 'computer-use', 'chat', 'nano', 'pro', 'oss', 'preview', 'live', 'translate',
        'cyber', 'health', 'finance'];

    /**
     * The general-purpose text models, newest family first and its best
     * tier first, and the image models, from the Models API's list. A key
     * that lists none of a known tier gets every model of that kind.
     *
     * @param list<array{id: string, created: int}> $models
     * @return array{text: list<array{id: string, reasoning: bool}>, image: list<array{id: string}>, voice: list<array{id: string}>, speech: list<array{id: string}>, transcribe: list<array{id: string}>}
     */
    public static function choices(array $models): array
    {
        $text = [];
        $image = [];
        $otherText = [];
        $otherImage = [];
        $voice = [];
        $speech = [];
        $transcribe = [];
        foreach ($models as $model) {
            $id = $model['id'];
            if (!self::validId($id) || preg_match('/-\d{4}-\d{2}-\d{2}$/', $id) === 1) {
                continue;
            }
            if (preg_match('/^gpt-(.+-)?realtime(-|$)/', $id) === 1) {
                // The models that talk in the voice conversation.
                $voice[] = $model;
            } elseif (preg_match('/^gpt-.+-tts(-|$)/', $id) === 1) {
                // The models that read a text aloud: the voices' samples.
                $speech[] = $model;
            } elseif (preg_match('/^gpt-.+-transcribe(-|$)/', $id) === 1) {
                // The models that write down what is said: the person's words in the voice conversation.
                if (!str_contains($id, 'diarize')) {
                    $transcribe[] = $model;
                }
            } elseif (preg_match('/^(chatgpt-)?gpt-image(-|$)/', $id) === 1) {
                if (self::general($id)) {
                    $image[] = $model;
                } else {
                    $otherImage[] = $model;
                }
            } elseif (self::isText($id)) {
                if (self::general($id)) {
                    $text[] = $model;
                } else {
                    $otherText[] = $model;
                }
            }
        }
        $text = $text !== [] ? $text : $otherText;
        $image = $image !== [] ? $image : $otherImage;
        usort($text, [self::class, 'newestFirst']);
        usort($image, [self::class, 'newestFirst']);
        // The voice models: the released ones before previews, the full ones before the minis, the newest first.
        $kind = static fn (string $id): int => (str_contains($id, 'preview') ? 2 : 0) + (preg_match('/-mini(-|$)/', $id) === 1 ? 1 : 0);
        usort($voice, static fn (array $a, array $b): int => ($kind($a['id']) <=> $kind($b['id'])) ?: (($b['created'] ?? 0) <=> ($a['created'] ?? 0)) ?: strcmp($a['id'], $b['id']));
        usort($speech, static fn (array $a, array $b): int => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
        usort($transcribe, static fn (array $a, array $b): int => ($kind($a['id']) <=> $kind($b['id'])) ?: (($b['created'] ?? 0) <=> ($a['created'] ?? 0)) ?: strcmp($a['id'], $b['id']));
        return [
            'text' => array_map(static fn (array $model): array => ['id' => $model['id'], 'reasoning' => self::reasons($model['id'])], $text),
            'image' => array_map(static fn (array $model): array => ['id' => $model['id']], $image),
            'voice' => array_map(static fn (array $model): array => ['id' => $model['id']], $voice),
            'speech' => array_map(static fn (array $model): array => ['id' => $model['id']], $speech),
            'transcribe' => array_map(static fn (array $model): array => ['id' => $model['id']], $transcribe),
        ];
    }

    /**
     * The newest flagship of the list ("gpt-6.2-astra" before "gpt-6.2-sol",
     * "gpt-6.1-terra" and "gpt-5.5"), or else its first model; null for an
     * empty list.
     *
     * @param list<array{id: string}> $choices as choices() sorts them
     */
    public static function newest(array $choices): ?string
    {
        foreach ($choices as $choice) {
            if (self::rank($choice['id']) === 0 && self::version($choice['id']) !== null) {
                return $choice['id'];
            }
        }
        return $choices[0]['id'] ?? null;
    }

    /** Models with a reasoning effort: GPT-5 and later, and the o-series. */
    public static function reasons(string $id): bool
    {
        if (preg_match('/^o\d/', $id) === 1) {
            return true;
        }
        $version = self::version($id);
        return $version !== null && version_compare($version, '5', '>=');
    }

    /** Image models that draw any size (ImageSizes): GPT Image 2 and later; the ones before draw three. */
    public static function anySize(string $id): bool
    {
        $version = preg_match('/^gpt-image-/', $id) === 1 ? self::version($id) : null;
        return $version !== null && version_compare($version, '2', '>=');
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/', $id) === 1;
    }

    /** A model for everything, of a known tier: "gpt-6.2-sol", "gpt-5.5", "o3", "gpt-image-2.6-sunburst"; not "gpt-6.2-health". */
    private static function general(string $id): bool
    {
        return self::rank($id) < 9;
    }

    /** The place of the model's tier, 0 for a flagship; 9 for a model of another kind. */
    private static function rank(string $id): int
    {
        if (preg_match('/^(?:gpt-image|gpt)-\d+(?:\.\d+)*o?(?:-([a-z]+))?$/', $id, $match) !== 1
            && preg_match('/^o\d+(?:-([a-z]+))?$/', $id, $match) !== 1) {
            return 9;
        }
        return self::TIERS[$match[1] ?? ''] ?? 9;
    }

    private static function isText(string $id): bool
    {
        if (preg_match('/^(gpt-\d|o[3-9])/', $id) !== 1) {
            return false;
        }
        foreach (self::NOT_TEXT as $word) {
            if (preg_match('/(^|-)' . preg_quote($word, '/') . '(-|$)/', $id) === 1) {
                return false;
            }
        }
        $version = self::version($id);
        // GPT-4o, GPT-4.1 and later answer with a JSON schema and search the web; GPT-4 and 3.5 do not.
        return $version === null || str_starts_with($id, 'gpt-4o') || version_compare($version, '4.1', '>=');
    }

    /** "5.5" for gpt-5.5-mini, "1.5" for gpt-image-1.5, null for o3. */
    private static function version(string $id): ?string
    {
        return preg_match('/^(?:chatgpt-)?gpt-(?:image-)?(\d+(?:\.\d+)*)/', $id, $match) === 1 ? $match[1] : null;
    }

    /** Higher versions first; within one, the best tier first, then the newest. */
    private static function newestFirst(array $a, array $b): int
    {
        $versions = version_compare(self::version($b['id']) ?? '0', self::version($a['id']) ?? '0');
        if ($versions !== 0) {
            return $versions;
        }
        return (self::rank($a['id']) <=> self::rank($b['id'])) ?: (($b['created'] ?? 0) <=> ($a['created'] ?? 0)) ?: strcmp($a['id'], $b['id']);
    }
}
